<?php

namespace WHMCS\Module\Addon\VpnHoodIap\Provisioning;

use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\VpnHoodIap\ApiException;
use WHMCS\Module\Addon\VpnHoodIap\IapRepository;
use WHMCS\Module\Addon\VpnHoodIap\Stores\Dto\PurchaseRecord;
use WHMCS\Module\Addon\VpnHoodIap\Stores\StoreAdapterInterface;

if (!defined('WHMCS') && !defined('VPNHOODIAP_TEST')) {
    die('This file cannot be accessed directly');
}

/**
 * The single idempotent redemption core. Both POST /billing/purchases (client path,
 * with a session user) and webhook PURCHASED (no session) converge here.
 *
 * Serialization: a MySQL advisory lock on (store, purchase_key) — NOT a DB
 * transaction, because the flow spans localAPI calls (AddOrder/AcceptOrder)
 * whose own commits would silently end an outer transaction. Replays return
 * the existing entitlement without a second order.
 *
 * The store adapter's finalize (acknowledge) runs ONLY after provisioning
 * succeeded — an unacknowledged purchase is auto-refunded by the store,
 * which is the customer's fail-safe against a wedged backend.
 */
class EntitlementService
{
    public function __construct(private readonly IapRepository $repo)
    {
    }

    /**
     * @param array $app the mod_vpnhood_iap_apps row
     * @param PurchaseRecord $record freshly fetched from the store API
     * @param ?array $sessionUser the module user on the client path; null on the webhook path
     * @param ?string $clientLanguage the website language of the app asking (ClientProvisioner::languageFor),
     *                                which a client this purchase creates, or finds without one, takes;
     *                                null off the app's requests
     * @return array{state:string, accessCode:?string, expiresAt:?string, planId:?string,
     *               purchasedAt:?string, autoRenewing:?bool, priceAmount:?string,
     *               priceCurrency:?string, billingPeriod:?string}
     * @throws ApiException
     */
    public function redeem(array $app, PurchaseRecord $record, ?array $sessionUser, StoreAdapterInterface $adapter,
        ?string $clientLanguage = null): array
    {
        $record = $this->withLedgerOwnerUid($record);

        // ---- binding guard (client path): the purchase must carry the session
        // user's own external uid, or someone is replaying a stolen token. Two
        // carve-outs: a uid whose owner deleted their account — restore after
        // account deletion is the same person holding the same store account,
        // and must not dead-end on a 403 (see relinkErasedOwner for the rules) —
        // and, TEMPORARILY, a purchase sold before this backend existed
        // (see adoptLegacyPurchase for the rules and the removal condition).
        if ($sessionUser !== null && $record->obfuscatedUid !== $sessionUser['external_uid']
            && !$this->relinkErasedOwner($record, $sessionUser)
            && !$this->adoptLegacyPurchase($record, $sessionUser)
        ) {
            throw new ApiException('This purchase belongs to a different account.', 403, 'purchase_account_mismatch');
        }

        // ---- attribute the purchase to a module user
        $user = $sessionUser;
        if ($user === null && $record->obfuscatedUid !== null) {
            $user = $this->repo->getUserByExternalUid($record->obfuscatedUid);
        }

        $this->ensurePurchaseRow($app, $record, $user);

        // the purchase's lifecycle lock, shared with renewals and refunds (IapRepository::purchaseLockName)
        $lockName = IapRepository::purchaseLockName($record->store, $record->purchaseKey);
        $acquired = (int) (Capsule::select('SELECT GET_LOCK(?, 30) AS l', [$lockName])[0]->l ?? 0);
        if ($acquired !== 1) {
            throw new ApiException('This purchase is being processed. Try again shortly.', 503, 'purchase_in_progress');
        }
        try {
            return $this->redeemLocked($app, $record, $user, $adapter, $sessionUser !== null, $clientLanguage);
        } finally {
            Capsule::select('SELECT RELEASE_LOCK(?)', [$lockName]);
        }
    }

    /** The lock-holding body of redeem(). */
    private function redeemLocked(array $app, PurchaseRecord $record, ?array $user, StoreAdapterInterface $adapter,
        bool $bySession, ?string $clientLanguage): array
    {
            $row = (array) Capsule::table('mod_vpnhood_iap_purchases')
                ->where('store', $record->store)
                ->where('purchase_key', $record->purchaseKey)
                ->first();

            // ---- holder guard (client path), under the lock: the ledger's holder is whose the purchase
            // is. It settles what the attribution check above cannot: two first redemptions racing, two
            // restores taking over one erased owner's purchase, and a store whose attribution names
            // whichever account the app chose (the Microsoft Store's key), where a held purchase must not
            // move to another account. An erased holder's purchase goes over by relinkErasedOwner's rules.
            if ($bySession && $row['user_id'] !== null && (int) $row['user_id'] !== (int) $user['id']) {
                if (!$this->handOverFromErased((int) $row['id'], (int) $row['user_id'], $record, $user)) {
                    throw new ApiException('This purchase belongs to a different account.', 403, 'purchase_account_mismatch');
                }
                $row['user_id'] = (int) $user['id'];
            }

            // webhook-driven re-provisioning has no session and old records may
            // carry no uid — the ledger row remembers who bought it
            if ($user === null && !empty($row['user_id'])) {
                $user = $this->repo->getUser((int) $row['user_id']);
            }

            // ---- already redeemed: idempotent replay onto a service that still exists, for a
            // purchase the store still grants. The row's status is the store's billing word
            // (provisioned, held, a legacy "canceled") and none of them calls for a new service
            // — a status of its own once sent a cancelled-then-restarted subscription into a
            // second order. Only a terminated/deleted service (late renewal, out-of-order
            // events) falls through and provisions anew; a status flip is never attempted.
            if ($row['service_id'] !== null && $record->isEntitled()
                && in_array($row['status'], ['provisioned', 'canceled', 'on_hold'], true)
            ) {
                $serviceId = (int) $row['service_id'];
                $serviceStatus = (string) Capsule::table('tblhosting')->where('id', $serviceId)->value('domainstatus');
                if (in_array($serviceStatus, ['Active', 'Suspended'], true)) {
                    // Persist the record's rolling facts before answering: a lapsed lineage that
                    // just RESUBSCRIBED arrives on this same purchase_key carrying a new future
                    // expiry, and the account snapshot reads the LEDGER's expiry
                    // (isStoreStillCharging). A hold the store recovered from re-enables the
                    // service, and the term follows the store's paid time either way. The charge
                    // the ledger last booked stays: a renewal a restore sees first is still the
                    // nightly reconciliation's to book (RenewalService), which a new charge id
                    // here would hide from it. A ledger that never had one takes the record's:
                    // its first order was booked under the purchase key, and the same period's
                    // id arriving late is no renewal.
                    $this->updateRow($row, ['status' => 'provisioned', 'last_error' => null,
                        'store_order_id' => $row['store_order_id'] ?? $record->storeOrderId], $record);
                    if ($serviceStatus === 'Suspended') {
                        (new OrderProvisioner($this->repo))->unsuspendService($serviceId);
                    }
                    (new TermSync($this->repo))->sync($serviceId, $record);
                    return $this->entitlementFor($record, $serviceId, $row['created_at'] ?? null);
                }
            }

            // ---- store-side state gates
            if ($record->state === PurchaseRecord::STATE_PENDING) {
                $this->updateRow($row, ['status' => 'pending', 'last_error' => null], $record);
                return [
                    'state'         => 'pending',
                    'accessCode'    => null,
                    'expiresAt'     => null,
                    'planId'        => null,
                    'purchasedAt'   => null,
                    'autoRenewing'  => null,
                    'priceAmount'   => null,
                    'priceCurrency' => null,
                    'billingPeriod' => null,
                ];
            }
            if (!$record->isEntitled()) {
                // Refused — and the ledger keeps the store's word: a hold or pause is recoverable
                // (the RECOVERED charge is a renewal onto the suspended service), an expiry is
                // final. A row whose service is still live keeps its status: the nightly
                // reconciliation ends such a service with the configured grace, which a relabel
                // here would skip — and leave the service behind as a live orphan.
                $serviceLive = $row['service_id'] !== null && in_array((string) Capsule::table('tblhosting')
                    ->where('id', (int) $row['service_id'])->value('domainstatus'), ['Active', 'Suspended'], true);
                $changes = ['last_error' => 'not entitled at redeem time: ' . $record->state];
                if (!$serviceLive) {
                    $changes['status'] = in_array($record->state, [PurchaseRecord::STATE_ON_HOLD, PurchaseRecord::STATE_PAUSED], true)
                        ? 'on_hold' : 'expired';
                }
                $this->updateRow($row, $changes, $record);
                throw new ApiException('This purchase is no longer active.', 410, 'purchase_inactive');
            }

            // ---- catalog gate: an unsafe mapping parks before any new order or acknowledgment
            [$mapping, $catalogError] = $this->catalogMappingForPurchase($row, $app, $record);
            if ($catalogError !== null) {
                $this->updateRow($row, [
                    'status'     => 'pending',
                    'last_error' => $catalogError,
                ], $record);
                $this->repo->alert("vpnhoodiap: purchase for {$record->storeProductId}/{$record->basePlanId} parked (app #{$app['id']}): $catalogError");
                throw new ApiException('This product is not available yet. Please contact support.', 422, 'plan_not_available');
            }

            // ---- account gate
            if ($user === null) {
                $this->updateRow($row, ['status' => 'pending', 'last_error' => 'no signed-in user for this purchase uid'], $record);
                $this->repo->alert("vpnhoodiap: purchase {$record->purchaseKey} has no attributable user; parked.");
                throw new ApiException('This purchase cannot be attributed to an account.', 409, 'purchase_unattributed');
            }
            // ---- NOTHING IS REFUSED HERE (lifecycle §8: prevent before the money,
            // never refuse after).
            //
            // Two 409 gates used to live at this point — "the account already holds
            // a live store subscription" and "the account is already served by its
            // default key" — both leaving the purchase unacknowledged so the store
            // would auto-refund it. That is a Google Play behaviour, not a universal
            // one: Apple has no acknowledgement deadline, no automatic refund, and no
            // cancel we can call, so there a refusal is simply the buyer's money kept
            // for nothing. Prevention now carries the whole weight (checkout never
            // opens for a served account, checked against the server BEFORE the store's
            // payment sheet), and whatever still arrives paid is provisioned like any
            // other purchase: both subscriptions are real, each serves its own store's
            // devices, and the client area shows both rather than one being unwound by
            // force. An anomalous second purchase is worth SAYING, not refusing.
            $liveRows = Capsule::table('mod_vpnhood_iap_purchases')
                ->where('user_id', (int) $user['id'])
                ->where('status', 'provisioned')
                ->where('purchase_key', '!=', $record->purchaseKey)
                ->where(function ($query) {
                    $query->whereNull('expiry_time')->orWhere('expiry_time', '>', date('Y-m-d H:i:s'));
                })
                ->get(['purchase_key', 'store'])->map(fn ($liveRow) => (array) $liveRow)->all();
            $liveKeys = array_column($liveRows, 'purchase_key');
            $supersedes = $record->linkedPurchaseKey !== null
                && in_array($record->linkedPurchaseKey, $liveKeys, true);
            $doubledWith = $liveKeys !== [] && !$supersedes ? $liveRows : [];
            if ($doubledWith !== []) {
                $this->repo->alert("vpnhoodiap: purchase {$record->purchaseKey} accepted for user #{$user['id']}"
                    . ' which already holds an active store subscription — the account now holds two.');
            }

            // ---- account step: the client of the login with this address, that login secured if it never
            // confirmed the address (AccountService::attachIdentity); else a new client, owned by that login
            // when it owns none (secured the same way), or by a new one. One request per address at a time;
            // the buyer's own session stays open. The money has moved, so a failure parks like the gates above.
            $accounts = new AccountService();
            $clients = new ClientProvisioner();
            $email = (string) $user['email'];
            try {
                $clientId = IapRepository::withAddressLock($email, function () use ($accounts, $clients, $user, $email, $clientLanguage) {
                    $clientId = $accounts->attachIdentity($this->repo, $user, $email,
                        isset($user['session_id']) ? (int) $user['session_id'] : null);
                    if ($clientId === null) {
                        $clientId = $clients->createClient($email, $user['display_name'] ?? null, $clientLanguage,
                            $accounts->loginForNewClient($this->repo, $user, $email));
                        $this->repo->linkUserClient((int) $user['id'], $clientId);
                        if ((string) Capsule::table('tblclients')->where('id', $clientId)->value('email') === '') {
                            $this->repo->alert("vpnhoodiap: client #$clientId was made for app account #{$user['id']} with no"
                                . ' contact address, as another client uses the address its login proved and WHMCS keeps a'
                                . ' contact address to one client. WHMCS mails this client nothing until an administrator'
                                . ' settles which client keeps the address.');
                        }
                    }

                    return $clientId;
                });
            } catch (\Throwable $e) {
                $this->updateRow($row, ['status' => 'pending',
                    'last_error' => substr("the buyer's WHMCS account: " . ApiException::logMessage($e), 0, 500)], $record);
                $this->repo->alert("vpnhoodiap: purchase {$record->purchaseKey} parked: the WHMCS account for app account"
                    . " #{$user['id']} could not be settled: " . ApiException::logMessage($e));
                throw new ApiException('The account could not be prepared. Please try again shortly.', 502, 'provisioning_failed');
            }
            // keep the client in step with the account's latest known name; the app's language if it has none
            $clients->syncClient($clientId, $user['display_name'] ?? null, $clientLanguage);

            // A live service the ledger still points at while a NEW order is placed is this
            // same purchase's previous life (an expired lineage that resubscribed, a termination
            // that failed, a delivery cut short before the ledger said provisioned): it is retired
            // once the new one is delivered, so one purchase never runs two codes — and the
            // replacement is said out loud, never silent.
            $supersededServiceId = null;
            if ($row['service_id'] !== null) {
                $previousStatus = (string) Capsule::table('tblhosting')
                    ->where('id', (int) $row['service_id'])->value('domainstatus');
                if (in_array($previousStatus, ['Active', 'Suspended'], true)) {
                    $supersededServiceId = (int) $row['service_id'];
                }
            }

            // ---- order + provision: one order, as the catalog maps a SKU to one product. The ledger
            // learns it as soon as its code exists, unless it still points at the service to retire:
            // that pointer is what retires it.
            $orders = new OrderProvisioner($this->repo);
            $transactionId = $record->storeOrderId ?? $record->purchaseKey;
            $appBrand = trim((string) ($app['brand_id'] ?? ''));
            try {
                if (array_key_exists('brand_binding', $row)) {
                    Capsule::table('mod_vpnhood_iap_purchases')->where('id', $row['id'])->update([
                        'brand_binding' => json_encode([
                            'brandId' => $appBrand,
                            'productId' => (int) $mapping['whmcs_product_id'],
                            'billingCycleMonths' => (int) $mapping['billing_cycle_months'],
                        ], JSON_THROW_ON_ERROR),
                    ]);
                }
                $order = $orders->placeOrder(
                    $clientId,
                    (int) $mapping['whmcs_product_id'],
                    (int) $mapping['billing_cycle_months'],
                    $transactionId,
                    TermSync::dueDateFor($record),
                    $supersededServiceId === null ? (int) $row['id'] : null,
                    $appBrand
                );
            } catch (\Throwable $e) {
                $this->updateRow($row, ['status' => 'failed', 'last_error' => substr(ApiException::logMessage($e), 0, 500)], $record);
                throw $e instanceof ApiException ? $e : new ApiException('Provisioning failed.', 502, 'provisioning_failed');
            }

            $orders->annotateInvoice((int) $order['invoiceId'], $record->store, $record->amount, $record->currency);
            $orders->applyStoreValue((int) $order['invoiceId'], $transactionId, $record->amount, $record->currency, $clientId);
            $orders->tagServiceStore((int) $order['serviceId'], $record->store);

            $this->updateRow($row, [
                'status'         => 'provisioned',
                'user_id'        => (int) $user['id'],
                'client_id'      => $clientId,
                'service_id'     => $order['serviceId'],
                'whmcs_order_id' => $order['orderId'],
                'last_error'     => null,
            ], $record);

            // ---- only now is the store told the purchase was delivered
            $adapter->finalize($app, $record);

            if ($supersededServiceId !== null) {
                $ended = $orders->terminateService($supersededServiceId, 'replaced by a new service of the same purchase');
                $this->repo->alert("vpnhoodiap: service #$supersededServiceId (ledger status '{$row['status']}') was still live "
                    . "when its purchase was provisioned anew as service #{$order['serviceId']} — "
                    . ($ended ? 'terminated.' : 'and could NOT be terminated; two codes are live.'));
            }

            // The acceptance is never silent (lifecycle §8): the person now holds two real
            // subscriptions, and the one email tells them so — and where each one cancels.
            // Sent only after delivery succeeded: a rolled-back order must never be announced.
            if ($doubledWith !== []) {
                $this->notifyDoubleSubscription($clientId, $record->store, $doubledWith);
            }

            return $this->entitlementFor($record, $order['serviceId'], $row['created_at'] ?? null);
    }

    private function catalogMappingForPurchase(array $row, array $app, PurchaseRecord $record): array
    {
        $appId = (int) $row['app_id'];
        $saved = (string) ($row['brand_binding'] ?? '');
        $binding = json_decode($saved, true);
        if ($saved !== '' && !is_string($binding['brandId'] ?? null)) {
            return [null, 'The purchase’s saved brand binding is invalid.'];
        }
        $brandId = trim((string) ($app['brand_id'] ?? ''));
        // Older purchase rows have no binding. Their original app used the implicit default.
        $currentApp = $this->repo->getApp($appId);
        if ($currentApp === null || $appId !== (int) $app['id']
            || trim((string) ($currentApp['brand_id'] ?? '')) !== $brandId || ($binding['brandId'] ?? '') !== $brandId) {
            return [null, 'The current app does not match the purchase’s original app and brand.'];
        }

        if (isset($binding['productId'], $binding['billingCycleMonths'])) {
            $mapping = [
                'whmcs_product_id' => $binding['productId'],
                'billing_cycle_months' => $binding['billingCycleMonths'],
            ];
        } else {
            $mapping = $this->repo->findMapping($appId, $record->storeProductId, $record->basePlanId);
        }
        if ($mapping === null) {
            return [null, "no catalog mapping for {$record->storeProductId}/{$record->basePlanId}"];
        }
        return [$mapping, $this->repo->productBrandError($brandId, (int) $mapping['whmcs_product_id'])];
    }

    /**
     * Tell the owner their account now holds more than one active subscription — what each one is,
     * and that each is cancelled only at the store that sold it (lifecycle §8: surfaced, never
     * silent; whether to keep both is their decision, our job is to make it a decision rather than
     * a surprise). Best-effort — mail must never fail a delivered purchase.
     */
    private function notifyDoubleSubscription(int $clientId, string $newStore, array $liveRows): void
    {
        $this->repo->log(null, 'double_subscription', '', 0, ['clientid' => $clientId],
            ['new' => $newStore, 'existing' => array_column($liveRows, 'store')]);
        if ($clientId <= 0 || !function_exists('localAPI')) {
            return;
        }
        try {
            $items = '';
            foreach (array_merge([['store' => $newStore]], $liveRows) as $sub) {
                $label = htmlspecialchars(OrderProvisioner::storeLabel((string) $sub['store']), ENT_QUOTES);
                $items .= "<li>A subscription bought at <strong>$label</strong> — it renews there,"
                    . " serves that store's apps, and can only be cancelled there.</li>";
            }
            localAPI('SendEmail', [
                'id'            => $clientId,
                'customtype'    => 'general',
                'customsubject' => ucfirst(IapRepository::yourAccount()) . ' now has two active subscriptions',
                'custommessage' => '<p>A new subscription from '
                    . htmlspecialchars(OrderProvisioner::storeLabel($newStore), ENT_QUOTES)
                    . ' was just added to ' . htmlspecialchars(IapRepository::yourAccount(), ENT_QUOTES)
                    . ' — and the account already had an active'
                    . ' subscription. Both purchases are real; nothing needs to be undone.</p>'
                    . "<ul>$items</ul>"
                    . '<p>Keeping both is your choice. If you did not mean to pay twice, cancel the one'
                    . ' you do not want <strong>at the store that sold it</strong> — cancelling one never'
                    . ' affects the other, and time already paid for keeps working until it runs out.</p>'
                    . '<p>You can see everything your account holds on the website, under'
                    . ' <em>Your premium codes</em>.</p>',
            ]);
        } catch (\Throwable) {
            // tolerated — the log row above is the durable trace
        }
    }

    /**
     * Portal-neutral entitlement payload (no WHMCS ids on the wire).
     *
     * Everything past `accessCode` exists so the app can describe the subscription
     * without asking the store a second time: what was paid, whether it renews, and
     * since when. `billingPeriod` is an ISO-8601 duration rather than a WHMCS cycle
     * name — the wire vocabulary stays portal-neutral.
     *
     * @param ?string $purchasedAt the ledger row's created_at (when we first saw the purchase)
     */
    private function entitlementFor(PurchaseRecord $record, int $serviceId, ?string $purchasedAt = null): array
    {
        return [
            'state'         => 'provisioned',
            'accessCode'    => (new DeliveryReader())->readAccessCode($serviceId),
            'expiresAt'     => $record->expiryTimeUnix !== null ? gmdate('c', $record->expiryTimeUnix) : null,
            'planId'        => $record->basePlanId !== ''
                ? $record->storeProductId . '/' . $record->basePlanId
                : $record->storeProductId,
            'purchasedAt'   => $purchasedAt !== null ? gmdate('c', strtotime($purchasedAt)) : null,
            'autoRenewing'  => $record->autoRenewing,
            'priceAmount'   => $record->amount,
            'priceCurrency' => $record->currency,
            'billingPeriod' => IapRepository::billingPeriodForService($serviceId),
        ];
    }

    /**
     * A purchase without a uid of ours is bound to its owner on the ledger: its own row once
     * attributed, else the lapsed purchase it resubscribes. Google Play's subscription center sends
     * no uid, only that lapsed purchase, and drops even that at acknowledgement; without this the
     * purchase parks unattributed and the store refunds it.
     */
    private function withLedgerOwnerUid(PurchaseRecord $record): PurchaseRecord
    {
        if ($record->obfuscatedUid !== null) {
            return $record;
        }
        foreach (array_filter([$record->purchaseKey, $record->expiredPurchaseKey]) as $purchaseKey) {
            $ownerId = Capsule::table('mod_vpnhood_iap_purchases')
                ->where('store', $record->store)
                ->where('purchase_key', $purchaseKey)
                ->value('user_id');
            $owner = $ownerId !== null ? $this->repo->getUser((int) $ownerId) : null;
            if ($owner !== null) {
                return $record->with(obfuscatedUid: (string) $owner['external_uid']);
            }
        }
        return $record;
    }

    /**
     * Restore after account deletion: may THIS session take over a purchase whose uid
     * does not match? Only when every one of these holds:
     *
     *   1. the record's uid resolves to NO live account — a live owner is the
     *      stolen-token case, and it keeps its 403;
     *   2. the purchase is already on the ledger, its remembered owner is gone,
     *      AND that owner is journalled as deleted — erasure is the only way a
     *      user row disappears legitimately; anything else stays fail-closed;
     *   3. the session account holds no other live subscription — the take-over
     *      may only re-deliver, never stack a second entitlement.
     *
     * Passing hands the ledger row to the session user and lets the normal flow
     * continue: the idempotent replay then returns the purchase's EXISTING
     * service and access code — never a new order, never a new code. That is
     * what makes deletion useless as a code mint: the store proof always leads
     * back to the one service the purchase already paid for, and a person who
     * shared their old code before deleting gains nothing they could not have
     * gained by sharing it without deleting.
     *
     * GDPR: nothing erased is resurrected. The person proves the purchase with
     * the store's own receipt (possession of the store account that paid); the
     * old identity, client and invoices stay anonymized.
     */
    private function relinkErasedOwner(PurchaseRecord $record, array $sessionUser): bool
    {
        // rule 1 — the uid must be orphaned
        if ($record->obfuscatedUid === null
            || $this->repo->getUserByExternalUid($record->obfuscatedUid) !== null) {
            return false;
        }

        $row = Capsule::table('mod_vpnhood_iap_purchases')
            ->where('store', $record->store)
            ->where('purchase_key', $record->purchaseKey)
            ->first(['id', 'user_id']);
        if ($row === null || $row->user_id === null) {
            return false;
        }
        if ((int) $row->user_id === (int) $sessionUser['id']) {
            return true; // this account already took it over — repeat restore
        }
        return $this->handOverFromErased((int) $row->id, (int) $row->user_id, $record, $sessionUser);
    }

    /**
     * relinkErasedOwner's rules 2 and 3, and the hand-over: the ledger row goes to the session account only
     * while it is still the erased holder's, so of two restores racing one wins.
     */
    private function handOverFromErased(int $rowId, int $holderId, PurchaseRecord $record, array $sessionUser): bool
    {
        // rule 2 — the remembered owner must be gone AND journalled as deleted
        if ($this->repo->getUser($holderId) !== null) {
            return false;
        }
        $ownerWasErased = Capsule::table('mod_vpnhood_iap_deletions')
            ->where('user_id', $holderId)
            ->exists();
        if (!$ownerWasErased) {
            return false;
        }

        // rule 3 — the session account must not already hold a live subscription
        $hasLiveSubscription = Capsule::table('mod_vpnhood_iap_purchases')
            ->where('user_id', (int) $sessionUser['id'])
            ->where('status', 'provisioned')
            ->where('purchase_key', '!=', $record->purchaseKey)
            ->where(function ($query) {
                $query->whereNull('expiry_time')->orWhere('expiry_time', '>', date('Y-m-d H:i:s'));
            })
            ->exists();
        if ($hasLiveSubscription) {
            return false;
        }

        $moved = Capsule::table('mod_vpnhood_iap_purchases')
            ->where('id', $rowId)
            ->where('user_id', $holderId)
            ->update(['user_id' => (int) $sessionUser['id'], 'updated_at' => date('Y-m-d H:i:s')]);
        if ($moved !== 1) {
            return false;
        }
        $this->repo->log(null, 'purchase.relinked', '', 0,
            ['store' => $record->store, 'purchase' => $rowId,
                'erased_user' => $holderId, 'new_user' => (int) $sessionUser['id']],
            'restore after account deletion: the ledger row was handed to the new account');
        return true;
    }

    /**
     * TEMPORARY (legacy-store migration): may THIS session adopt a purchase
     * sold before this backend existed?
     *
     * Such a purchase carries either no account uid or the retired backend's
     * uid — one that can never match a module account. Its buyer is real, still
     * paying, and proves ownership the only way that matters: possession of the
     * store account holding the receipt. Adoption accepts the purchase for the
     * signed-in account when ALL of these hold:
     *
     *   1. the record's uid resolves to NO module account — a live owner is
     *      the stolen-token case, and it keeps its 403;
     *   2. no OTHER account holds it in the ledger. An unknown key can only
     *      predate this backend; a row parked by the webhook with no owner
     *      (RTDN before the first sign-in) is the same purchase still waiting.
     *      (A row already adopted by this same account passes — repeat restore;
     *      a row owned by anyone else is refused — the first adopter wins.)
     *   3. the session account holds no other live subscription — adoption may
     *      only migrate an entitlement, never stack a second one.
     *
     * Every adoption is logged as `purchase.legacy-adopted`, so "drained" is
     * measured, not guessed. REMOVE this method and its call in redeem() with
     * LegacyStoreHandover — the drain condition and the removal list are there.
     */
    private function adoptLegacyPurchase(PurchaseRecord $record, array $sessionUser): bool
    {
        // rule 1 — the uid must not belong to any module account
        if ($record->obfuscatedUid !== null
            && $this->repo->getUserByExternalUid($record->obfuscatedUid) !== null) {
            return false;
        }

        // rule 2 — nobody else may hold it (an owned row only passes when this
        // same account already adopted it — repeat restore on a new device)
        $row = Capsule::table('mod_vpnhood_iap_purchases')
            ->where('store', $record->store)
            ->where('purchase_key', $record->purchaseKey)
            ->first(['user_id']);
        if ($row !== null && $row->user_id !== null) {
            return (int) $row->user_id === (int) $sessionUser['id'];
        }
        // A row the webhook parked before anyone signed in (user_id NULL, last_error
        // "no signed-in user for this purchase uid") is the ledger remembering that the
        // purchase EXISTS, not that anyone holds it. Reading NULL as "someone else"
        // would strand a legacy buyer: a renewal's RTDN lands before their first
        // sign-in, parks the row, and adoption is then refused forever. Fall through.

        // rule 3 — the session account must not already hold a live subscription
        $hasLiveSubscription = Capsule::table('mod_vpnhood_iap_purchases')
            ->where('user_id', (int) $sessionUser['id'])
            ->where('status', 'provisioned')
            ->where(function ($query) {
                $query->whereNull('expiry_time')->orWhere('expiry_time', '>', date('Y-m-d H:i:s'));
            })
            ->exists();
        if ($hasLiveSubscription) {
            return false;
        }

        $this->repo->log(null, 'purchase.legacy-adopted', '', 0,
            ['store' => $record->store, 'purchase_key' => $record->purchaseKey,
                'record_uid' => $record->obfuscatedUid, 'user' => (int) $sessionUser['id']],
            'legacy-store migration: a pre-backend purchase was adopted by the signed-in account');
        return true;
    }

    /** Insert the ledger row if it does not exist yet (unique (store, purchase_key)). */
    private function ensurePurchaseRow(array $app, PurchaseRecord $record, ?array $user): void
    {
        $exists = Capsule::table('mod_vpnhood_iap_purchases')
            ->where('store', $record->store)
            ->where('purchase_key', $record->purchaseKey)
            ->exists();
        if ($exists) {
            return;
        }
        $values = [
            'app_id'       => (int) $app['id'],
            'store'        => $record->store,
            'purchase_key' => $record->purchaseKey,
            'user_id'      => $user['id'] ?? null,
            'status'       => 'pending',
            'created_at'   => date('Y-m-d H:i:s'),
            'updated_at'   => date('Y-m-d H:i:s'),
        ];
        $brandId = trim((string) ($app['brand_id'] ?? ''));
        if ($brandId !== '' && $this->repo->supportsPurchaseBrandBinding()) {
            $values['brand_binding'] = json_encode(['brandId' => $brandId], JSON_THROW_ON_ERROR);
        }
        try {
            Capsule::table('mod_vpnhood_iap_purchases')->insert($values);
        } catch (\Throwable $e) {
            // concurrent insert lost the unique-key race — the row exists, which is all we need
        }
    }

    /** Update the ledger row with state + the record's rolling facts. */
    private function updateRow(array $row, array $changes, PurchaseRecord $record): void
    {
        $rolling = [
            'store_order_id' => $record->storeOrderId,
            'expiry_time'    => $record->expiryTimeUnix !== null ? date('Y-m-d H:i:s', $record->expiryTimeUnix) : null,
            'auto_renewing'  => $record->autoRenewing ? 1 : 0,
            'is_test'        => $record->isTest ? 1 : 0,
            'linked_purchase_key' => $record->linkedPurchaseKey,
            'raw_payload'    => json_encode($record->raw),
            'updated_at'     => date('Y-m-d H:i:s'),
        ];
        // informational: the store's real charge; a fetch miss keeps the last known value
        if ($record->amount !== null) {
            $rolling['store_amount'] = $record->amount;
            $rolling['store_currency'] = $record->currency;
        }
        Capsule::table('mod_vpnhood_iap_purchases')->where('id', $row['id'])->update(array_merge($rolling, $changes));
    }
}
