<?php

namespace WHMCS\Module\Addon\VpnHoodIap\Stores\MicrosoftStore;

use WHMCS\Module\Addon\VpnHoodIap\IapRepository;
use WHMCS\Module\Addon\VpnHoodIap\Stores\Dto\PurchaseRecord;
use WHMCS\Module\Addon\VpnHoodIap\Stores\Dto\StoreNotification;
use WHMCS\Module\Addon\VpnHoodIap\Stores\StoreAdapterInterface;

if (!defined('WHMCS') && !defined('VPNHOODIAP_TEST')) {
    die('This file cannot be accessed directly');
}

/**
 * Microsoft Store subscriptions, read from Microsoft's recurrence API with the buyer's purchase Store ID key.
 *
 * The app's proof is that key ({storeIdKey}, and the add-on's Store ID as productId on a purchase; a restore sends
 * none and gets the key holder's newest live subscription). Microsoft checks the key on the call, and its claims then
 * say whose it is: the userId the app passed when it made the key, the session's account id, and our Entra app's
 * client id. The subscription's id is the purchase key: it stays the same for the subscription's whole life.
 *
 * The key names whichever account the app made it for, never one fixed at the purchase as Play's and Apple's ids
 * are, so the purchases ledger's holder is whose a subscription is: EntitlementService's holder guard refuses a key
 * made later for another account, on a Microsoft account two of ours share. Only the holder's key is kept
 * (keepKey(), once the redemption has settled who that is).
 *
 * What the other stores give and Microsoft does not, and what stands in:
 * - No id per charge: a period's order id is the subscription's id and the period's end, so a renewal, which moves
 *   the end, is a new charge exactly once, as the cron and RenewalService book them.
 * - No way to ask by the subscription's id: the holder's key is kept (MicrosoftStoreKeys) and renewed before its
 *   30 days, as Microsoft renews a key only while it lasts.
 * - No notifications: the daily reconciliation's refresh sees renewals, lapses and cancellations.
 * - No acknowledgement: finalize() does nothing.
 * - No amount: the catalog's price stands in, as for a store that does not say.
 */
class MicrosoftStoreAdapter implements StoreAdapterInterface
{
    public const STORE = 'microsoft';

    /**
     * A kept key this close to its end is renewed: half its 30 days, so a row the nightly batch reaches only every
     * few days still gets several tries before the key dies.
     */
    private const KEY_RENEW_MARGIN = 15 * 86400;

    /** @var callable(array):MicrosoftStoreApiClient */
    private $apiClientFactory;
    /** @var callable():object with MicrosoftStoreKeys' find, save, holder, hasAccount and locked */
    private $keysFactory;
    /** @var callable(string):void the module's log, for what goes wrong without stopping the work */
    private $log;
    private ?int $now;

    public function __construct(?callable $apiClientFactory = null, ?callable $keysFactory = null, ?int $now = null,
        ?callable $log = null)
    {
        $this->apiClientFactory = $apiClientFactory
            ?? fn (array $app): MicrosoftStoreApiClient => MicrosoftStoreApiClient::fromApp($app, new IapRepository());
        $this->keysFactory = $keysFactory ?? fn (): MicrosoftStoreKeys => new MicrosoftStoreKeys(new IapRepository());
        $this->log = $log ?? fn (string $message) => (new IapRepository())->log(null, 'microsoft.key', '', 0, null, $message);
        $this->now = $now;
    }

    public function storeId(): string
    {
        return self::STORE;
    }

    public function verifyPurchase(array $app, array $proof): PurchaseRecord
    {
        $key = (string) ($proof['storeIdKey'] ?? '');
        $productId = (string) ($proof['productId'] ?? '');
        if ($key === '') {
            throw new \RuntimeException('The purchase proof needs storeIdKey.');
        }

        $client = ($this->apiClientFactory)($app);
        $claims = MicrosoftStoreApiClient::keyClaims($key);
        if ((string) ($claims[MicrosoftStoreApiClient::CLAIM_CLIENT_ID] ?? '') !== $client->clientId()) {
            throw new \RuntimeException('The Store ID key was made for another publisher.');
        }
        // the app makes its key for the signed-in account: one naming no account was made elsewhere
        $keyUid = (string) ($claims[MicrosoftStoreApiClient::CLAIM_USER_ID] ?? '');
        $keys = ($this->keysFactory)();
        if ($keyUid === '' || !$keys->hasAccount($keyUid)) {
            throw new \RuntimeException('The Store ID key names no account.');
        }

        // the call is what proves the key: Microsoft refuses one it did not sign
        $items = $client->querySubscriptions($key);
        $item = $productId !== ''
            ? self::latestLive(array_filter($items, fn (array $item): bool => (string) ($item['productId'] ?? '') === $productId))
            : $this->restorable($keys, $items, $keyUid);
        if ($item === null) {
            throw new \RuntimeException('The Store ID key holds no such subscription.');
        }
        return $this->record($item, $keyUid);
    }

    /**
     * Keeps the key a redemption proved, for the cron to read the subscription with: the holder's alone, which the
     * ledger names once the redemption has settled it (a refused one leaves another account the holder), and the
     * newest of the holder's. Under the purchase's lock, as the cron's renewal writes it too.
     */
    public function keepKey(array $app, PurchaseRecord $record, string $key): void
    {
        $claims = MicrosoftStoreApiClient::keyClaims($key);
        $keyUid = (string) ($claims[MicrosoftStoreApiClient::CLAIM_USER_ID] ?? '');
        $expiresAt = (int) ($claims['exp'] ?? 0);
        $keys = ($this->keysFactory)();
        $keys->locked(self::STORE, $record->purchaseKey, function () use ($keys, $app, $record, $key, $keyUid, $expiresAt): void {
            $holder = $keys->holder(self::STORE, $record->purchaseKey);
            if ($keyUid === '' || $holder === null || $holder['uid'] !== $keyUid) {
                return;
            }
            $kept = $keys->find(self::STORE, $record->purchaseKey);
            if ($kept === null || self::keyUid($kept['key']) !== $keyUid || $expiresAt > $kept['expiresAt']) {
                $keys->save((int) $app['id'], self::STORE, $record->purchaseKey, $key, $expiresAt);
            }
        });
    }

    public function refresh(array $app, string $purchaseKey, string $storeProductId): PurchaseRecord
    {
        $keys = ($this->keysFactory)();
        $stored = $keys->find(self::STORE, $purchaseKey);
        if ($stored === null) {
            throw new \RuntimeException('No Store ID key is kept for this subscription.');
        }

        $client = ($this->apiClientFactory)($app);
        $key = $stored['key'];
        if ($stored['expiresAt'] < $this->now() + self::KEY_RENEW_MARGIN) {
            try {
                $key = $this->renewKept($app, $keys, $client, $purchaseKey, $stored);
            } catch (\RuntimeException $e) {
                // Microsoft renews a key only while it lasts: a dead one waits for the holder's next restore, and the
                // log line is what the ops digest counts
                if ($stored['expiresAt'] <= $this->now()) {
                    $message = 'The kept Store ID key has expired unrenewed; the holder\'s next restore keeps a new one. '
                        . 'Renewal: ' . $e->getMessage();
                    ($this->log)("Subscription $purchaseKey: $message");
                    throw new \RuntimeException($message, $e->getCode(), $e);
                }
                // the old key still answers: read with it, and the next read tries the renewal again
                ($this->log)("The Store ID key of subscription $purchaseKey was not renewed: " . $e->getMessage());
            }
        }

        foreach ($client->querySubscriptions($key) as $item) {
            if ((string) ($item['id'] ?? '') === $purchaseKey) {
                $uid = self::keyUid($key);
                return $this->record($item, $uid !== '' ? $uid : null);
            }
        }
        throw new \RuntimeException('The subscription is no longer among the key holder\'s subscriptions.');
    }

    public function parseNotification(array $app, array $headers, string $rawBody, array $query): StoreNotification
    {
        throw new \RuntimeException('The Microsoft Store sends no purchase notifications.');
    }

    public function finalize(array $app, PurchaseRecord $record): void
    {
        // nothing to acknowledge: Microsoft keeps no purchase waiting for one
    }

    public function listVoidedPurchases(array $app, int $sinceUnix): array
    {
        // a refund ends the subscription as Canceled, which the daily refresh reads as revoked
        return [];
    }

    /**
     * The kept key renewed and kept in its place, once it reads as a key of the same publisher and account that
     * lasts. Kept only while the kept key is still the one renewed: a restore meanwhile may have kept a newer one, or
     * another holder's, which is then the key to read with.
     *
     * @param array{key:string, expiresAt:int} $stored
     */
    private function renewKept(array $app, object $keys, MicrosoftStoreApiClient $client, string $purchaseKey,
        array $stored): string
    {
        $renewed = $client->renewPurchaseKey($stored['key']);
        $claims = MicrosoftStoreApiClient::keyClaims($renewed);
        $expiresAt = (int) ($claims['exp'] ?? 0);
        if ($expiresAt <= $this->now() || self::keyUid($renewed) !== self::keyUid($stored['key'])
            || (string) ($claims[MicrosoftStoreApiClient::CLAIM_CLIENT_ID] ?? '') !== $client->clientId()) {
            throw new \RuntimeException('The Microsoft Store renewed the key into one for another publisher or account, '
                . 'or with no time left.');
        }
        return $keys->locked(self::STORE, $purchaseKey, function () use ($keys, $app, $purchaseKey, $stored, $renewed, $expiresAt): string {
            $current = $keys->find(self::STORE, $purchaseKey)['key'] ?? null;
            if ($current !== $stored['key']) {
                return $current ?? $stored['key'];
            }
            $keys->save((int) $app['id'], self::STORE, $purchaseKey, $renewed, $expiresAt);
            return $renewed;
        });
    }

    /**
     * What a restore takes: the newest live subscription no other account holds, the one this account holds or
     * nobody does yet; then the newest live one, which the holder guard refuses where another account holds it;
     * then, with none live, the newest of any.
     */
    private function restorable(object $keys, array $items, string $keyUid): ?array
    {
        $live = array_filter($items, fn (array $item): bool => self::isLive($item));
        $free = array_filter($live, function (array $item) use ($keys, $keyUid): bool {
            $holder = $keys->holder(self::STORE, (string) ($item['id'] ?? ''));
            return $holder === null || $holder['uid'] === $keyUid;
        });
        return self::latest($free) ?? self::latest($live) ?? self::latest($items);
    }

    /** The product's newest live subscription, else its newest: a repurchase after a lapse is a new one beside the old. */
    private static function latestLive(array $items): ?array
    {
        return self::latest(array_filter($items, fn (array $item): bool => self::isLive($item))) ?? self::latest($items);
    }

    private static function isLive(array $item): bool
    {
        return in_array((string) ($item['recurrenceState'] ?? ''), ['Active', 'InDunning', 'None'], true);
    }

    /** The account a key was made for, '' when it names none. */
    private static function keyUid(string $key): string
    {
        return (string) (MicrosoftStoreApiClient::keyClaims($key)[MicrosoftStoreApiClient::CLAIM_USER_ID] ?? '');
    }

    /** One subscription item as a purchase record. */
    private function record(array $item, ?string $uid): PurchaseRecord
    {
        $state = (string) ($item['recurrenceState'] ?? '');
        $expiry = self::unixTime($item['expirationTime'] ?? null);
        $autoRenew = (bool) ($item['autoRenew'] ?? false);

        // Microsoft gives expirationTime "only in certain states": a state that grants access until a time needs
        // one, never read as no end; an ended one takes the first time it gives, where the cron's grace starts,
        // and a revocation, which ends at once, needs none
        [$normalized, $entitledUntil] = match ($state) {
            'Active'    => [$autoRenew ? PurchaseRecord::STATE_ACTIVE : PurchaseRecord::STATE_CANCELED,
                self::requiredTime($item, 'expirationTime')],
            'None'      => [PurchaseRecord::STATE_ACTIVE, null], // a subscription without an end
            'InDunning' => [PurchaseRecord::STATE_IN_GRACE,
                self::requiredTime($item, 'expirationTimeWithGrace', 'expirationTime')],
            'Inactive', 'Failed' => [PurchaseRecord::STATE_EXPIRED,
                self::requiredTime($item, 'expirationTime', 'expirationTimeWithGrace', 'cancellationDate', 'lastModified')],
            // terminated before its end "with or without a refund": the store does not say which
            'Canceled'  => [PurchaseRecord::STATE_REVOKED,
                self::firstTime($item, 'expirationTime', 'cancellationDate', 'expirationTimeWithGrace', 'lastModified')],
            default     => throw new \RuntimeException("Unknown Microsoft Store subscription state: '$state'."),
        };

        $id = (string) ($item['id'] ?? '');
        return new PurchaseRecord(
            store: self::STORE,
            purchaseKey: $id,
            // a charge per paid period: the period's end names it, and a renewal moves the end
            storeOrderId: $id !== '' && $expiry !== null ? $id . ':' . gmdate('Y-m-d\TH:i:s\Z', $expiry) : null,
            storeProductId: (string) ($item['productId'] ?? ''),
            basePlanId: '',
            obfuscatedUid: $uid,
            state: $normalized,
            expiryTimeUnix: $entitledUntil,
            autoRenewing: $autoRenew && in_array($state, ['Active', 'InDunning'], true),
            acknowledged: true,
            linkedPurchaseKey: null,
            isTest: false,
            amount: null,
            currency: null,
            raw: ['item' => $item],
            // Canceled names no charge: it moves expirationTime to the cancellation, so the paid period's
            // order id is gone, and it does not say whether money went back. The service still ends.
            refundedOrderId: null,
            refundShare: null,
        );
    }

    /** The newest by start: a repurchase after a lapse is a new subscription beside the old. */
    private static function latest(array $items): ?array
    {
        $best = null;
        foreach ($items as $item) {
            if ($best === null || (self::unixTime($item['startTime'] ?? null) ?? 0) > (self::unixTime($best['startTime'] ?? null) ?? 0)) {
                $best = $item;
            }
        }
        return $best;
    }

    /** The first of the item's times that reads as one. */
    private static function firstTime(array $item, string ...$fields): ?int
    {
        foreach ($fields as $field) {
            $time = self::unixTime($item[$field] ?? null);
            if ($time !== null) {
                return $time;
            }
        }
        return null;
    }

    /** firstTime(), for a state that cannot be read without one: refused with none. */
    private static function requiredTime(array $item, string ...$fields): int
    {
        return self::firstTime($item, ...$fields) ?? throw new \RuntimeException('A Microsoft Store subscription in state '
            . ($item['recurrenceState'] ?? '') . ' gave none of ' . implode(', ', $fields) . '.');
    }

    private static function unixTime(mixed $value): ?int
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $time = strtotime($value);
        return $time === false ? null : $time;
    }

    private function now(): int
    {
        return $this->now ?? time();
    }
}
