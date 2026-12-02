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
 * The app's proof is that key ({storeIdKey}, and the add-on's Store ID as productId where the app has it; without one,
 * the key holder's newest live subscription). Microsoft checks the key on the call, and its claims then say whose it
 * is: the userId the app passed when it made the key, which must be the
 * session's account id, and our Entra app's client id. The subscription's id is the purchase key: it stays the same
 * for the subscription's whole life.
 *
 * What the other stores give and Microsoft does not, and what stands in:
 * - No id per charge: a period's order id is the subscription's id and the period's end, so a renewal, which moves
 *   the end, is a new charge exactly once, as the cron and RenewalService book them.
 * - No way to ask by the subscription's id: the key is kept (MicrosoftStoreKeys) and renewed before its 30 days.
 * - No notifications: the daily reconciliation's refresh sees renewals, lapses and cancellations.
 * - No acknowledgement: finalize() does nothing.
 * - No amount: the catalog's price stands in, as for a store that does not say.
 */
class MicrosoftStoreAdapter implements StoreAdapterInterface
{
    public const STORE = 'microsoft';

    /** A key this close to its end is renewed before it is used. */
    private const KEY_RENEW_MARGIN = 7 * 86400;

    /** @var callable(array):MicrosoftStoreApiClient */
    private $apiClientFactory;
    /** @var callable():object with find(store, purchaseKey) and save(appId, store, purchaseKey, key, expiresAt) */
    private $keysFactory;
    private ?int $now;

    public function __construct(?callable $apiClientFactory = null, ?callable $keysFactory = null, ?int $now = null)
    {
        $this->apiClientFactory = $apiClientFactory
            ?? fn (array $app): MicrosoftStoreApiClient => MicrosoftStoreApiClient::fromApp($app, new IapRepository());
        $this->keysFactory = $keysFactory ?? fn (): MicrosoftStoreKeys => new MicrosoftStoreKeys(new IapRepository());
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

        // the call is what proves the key: Microsoft refuses one it did not sign. Without a product, the
        // newest live subscription: the one just bought, or the one a restore is after
        $items = $client->querySubscriptions($key);
        if ($productId !== '') {
            $items = array_filter($items, fn (array $item): bool => (string) ($item['productId'] ?? '') === $productId);
        }
        $live = array_filter($items, fn (array $item): bool
            => in_array((string) ($item['recurrenceState'] ?? ''), ['Active', 'InDunning', 'None'], true));
        $item = self::latest($live ?: $items);
        if ($item === null) {
            throw new \RuntimeException('The Store ID key holds no such subscription.');
        }

        ($this->keysFactory)()->save((int) $app['id'], self::STORE, (string) $item['id'], $key, (int) ($claims['exp'] ?? 0));
        return $this->record($item, $claims);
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
            $key = $client->renewPurchaseKey($key);
            $keys->save((int) $app['id'], self::STORE, $purchaseKey, $key,
                (int) (MicrosoftStoreApiClient::keyClaims($key)['exp'] ?? 0));
        }

        foreach ($client->querySubscriptions($key) as $item) {
            if ((string) ($item['id'] ?? '') === $purchaseKey) {
                return $this->record($item, MicrosoftStoreApiClient::keyClaims($key));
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

    /** One subscription item as a purchase record. */
    private function record(array $item, array $claims): PurchaseRecord
    {
        $state = (string) ($item['recurrenceState'] ?? '');
        $expiry = self::unixTime($item['expirationTime'] ?? null);
        $graceExpiry = self::unixTime($item['expirationTimeWithGrace'] ?? null) ?? $expiry;
        $autoRenew = (bool) ($item['autoRenew'] ?? false);

        [$normalized, $entitledUntil] = match ($state) {
            'Active'    => [$autoRenew ? PurchaseRecord::STATE_ACTIVE : PurchaseRecord::STATE_CANCELED, $expiry],
            'None'      => [PurchaseRecord::STATE_ACTIVE, null], // a subscription without an end
            'InDunning' => [PurchaseRecord::STATE_IN_GRACE, $graceExpiry],
            'Inactive', 'Failed' => [PurchaseRecord::STATE_EXPIRED, $expiry],
            // ended before its paid time, a refund among the reasons: the store did not say how much
            'Canceled'  => [PurchaseRecord::STATE_REVOKED, $expiry],
            default     => throw new \RuntimeException("Unknown Microsoft Store subscription state: '$state'."),
        };

        $id = (string) ($item['id'] ?? '');
        $userId = $claims[MicrosoftStoreApiClient::CLAIM_USER_ID] ?? null;
        return new PurchaseRecord(
            store: self::STORE,
            purchaseKey: $id,
            // a charge per paid period: the period's end names it, and a renewal moves the end
            storeOrderId: $id !== '' && $expiry !== null ? $id . ':' . gmdate('Y-m-d\TH:i:s\Z', $expiry) : null,
            storeProductId: (string) ($item['productId'] ?? ''),
            basePlanId: '',
            obfuscatedUid: is_string($userId) && $userId !== '' ? $userId : null,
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

    /** The newest of a product's subscriptions: a repurchase after a lapse is a new one beside the old. */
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
