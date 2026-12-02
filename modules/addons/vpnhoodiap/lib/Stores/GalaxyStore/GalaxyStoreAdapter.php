<?php

namespace WHMCS\Module\Addon\VpnHoodIap\Stores\GalaxyStore;

use WHMCS\Module\Addon\VpnHoodIap\IapRepository;
use WHMCS\Module\Addon\VpnHoodIap\Jwt;
use WHMCS\Module\Addon\VpnHoodIap\Stores\Dto\PurchaseRecord;
use WHMCS\Module\Addon\VpnHoodIap\Stores\Dto\StoreNotification;
use WHMCS\Module\Addon\VpnHoodIap\Stores\StoreAdapterInterface;

if (!defined('WHMCS') && !defined('VPNHOODIAP_TEST')) {
    die('This file cannot be accessed directly');
}

/**
 * Galaxy Store (Samsung IAP): purchases re-fetched with Samsung's receipt API and the Galaxy Store Developer API's
 * subscription status; Instant Server Notifications (ISN) arrive as JWTs, RS256-signed by Samsung and verified with
 * the app's IAP public key from Seller Portal.
 *
 * A subscription is known by its first purchase ID: each renewal gets a purchase ID and an order ID of its own,
 * and Samsung's notifications name the first one ("firstPurchaseId"), which is also what the app gets at its
 * purchase. A proof naming a renewal's purchase ID is mapped to the first one through the subscription's status.
 *
 * The api-client factory is injectable for tests; the default builds the real thing from the app row's encrypted
 * credentials.
 */
class GalaxyStoreAdapter implements StoreAdapterInterface
{
    public const STORE = 'galaxystore';

    /** ISN "sub" → normalized event. */
    private const EVENTS = [
        'ITEM_PURCHASED'         => StoreNotification::PURCHASED,
        'ITEM_REFUNDED'          => StoreNotification::REVOKED,
        'ARS_SUBSCRIBED'         => StoreNotification::PURCHASED,
        'ARS_UNSUBSCRIBED'       => StoreNotification::CANCELED,
        'ARS_UPDOWNGRADED'       => StoreNotification::PURCHASED,
        'ARS_REFUNDED'           => StoreNotification::REVOKED,
        'ARS_RENEWED'            => StoreNotification::RENEWED,
        'ARS_RESUBSCRIBED'       => StoreNotification::RESTARTED,
        'ARS_PRICECHANGE_AGREED' => StoreNotification::UNKNOWN,
        'ARS_IN_GRACE_PERIOD'    => StoreNotification::IN_GRACE,
        'ARS_OUT_GRACE_PERIOD'   => StoreNotification::RECOVERED,
        'ORDER_HISTORY_DELETED'  => StoreNotification::UNKNOWN,
        'TEST'                   => StoreNotification::TEST,
    ];

    /** @var callable(array):GalaxyStoreApiClient */
    private $apiClientFactory;
    /** @var callable(array):array the app row's credentials, decrypted */
    private $credentialsReader;
    private ?int $now;

    public function __construct(?callable $apiClientFactory = null, ?callable $credentialsReader = null, ?int $now = null)
    {
        $this->apiClientFactory = $apiClientFactory
            ?? fn (array $app): GalaxyStoreApiClient => GalaxyStoreApiClient::fromApp($app, new IapRepository());
        $this->credentialsReader = $credentialsReader
            ?? fn (array $app): array => GalaxyStoreApiClient::credentials($app, new IapRepository());
        $this->now = $now;
    }

    public function storeId(): string
    {
        return self::STORE;
    }

    public function verifyPurchase(array $app, array $proof): PurchaseRecord
    {
        $purchaseId = (string) ($proof['purchaseId'] ?? '');
        if ($purchaseId === '') {
            throw new \RuntimeException('The purchase proof has no purchaseId.');
        }
        return $this->fetchRecord($app, $purchaseId);
    }

    public function refresh(array $app, string $purchaseKey, string $storeProductId): PurchaseRecord
    {
        return $this->fetchRecord($app, $purchaseKey);
    }

    public function parseNotification(array $app, array $headers, string $rawBody, array $query): StoreNotification
    {
        // the body is the JWT itself; a JSON wrapper of it is taken too
        $jwt = trim($rawBody);
        $wrapped = json_decode($jwt, true);
        if (is_array($wrapped)) {
            $jwt = (string) ($wrapped['jwt'] ?? $wrapped['token'] ?? $wrapped['data'] ?? '');
        }
        if (substr_count($jwt, '.') !== 2) {
            throw new \RuntimeException('Not a Samsung IAP notification (JWT).');
        }

        $claims = $this->verifyNotification($app, $jwt);
        $data = is_array($claims['data'] ?? null) ? $claims['data'] : [];
        $event = (string) ($claims['sub'] ?? '');
        $eventType = self::EVENTS[$event] ?? StoreNotification::UNKNOWN;
        $packageName = self::audience($claims);
        $eventTime = isset($claims['iat']) ? (int) $claims['iat'] : null;

        // Samsung gives no message id: the event, its purchase and its time name one delivery
        $purchaseKey = self::firstPurchaseId($event, $data);
        $messageId = hash('sha256', $event . '|' . ($purchaseKey ?? '') . '|'
            . ($data['renewedOrderId'] ?? $data['refundedOrderId'] ?? $data['orderId'] ?? $data['newOrderId'] ?? '')
            . '|' . ($eventTime ?? ''));

        $refundedOrderId = match ($event) {
            'ARS_REFUNDED'  => isset($data['refundedOrderId']) ? (string) $data['refundedOrderId'] : null,
            'ITEM_REFUNDED' => isset($data['orderId']) ? (string) $data['orderId'] : null,
            default         => null,
        };

        return new StoreNotification(
            self::STORE,
            $messageId,
            $eventType,
            $purchaseKey,
            isset($data['itemId']) ? (string) $data['itemId'] : (isset($data['newItemId']) ? (string) $data['newItemId'] : null),
            $packageName,
            $eventTime,
            $claims,
            $refundedOrderId,
            $refundedOrderId !== null ? 100000 : null,
        );
    }

    public function finalize(array $app, PurchaseRecord $record): void
    {
        if ($record->acknowledged) {
            return;
        }
        ($this->apiClientFactory)($app)->acknowledge($record->purchaseKey);
    }

    public function listVoidedPurchases(array $app, int $sinceUnix): array
    {
        // Samsung has no list of refunds: they come by notification (ARS_REFUNDED, ITEM_REFUNDED), and the
        // nightly refresh of every live purchase finds a revoked one whose notification was lost
        return [];
    }

    // ----------------------------------------------------------- internal --

    /**
     * The receipt says whose purchase it is and whether Samsung took it; the subscription's status says where it
     * stands now, and which purchase it started from.
     */
    private function fetchRecord(array $app, string $purchaseId): PurchaseRecord
    {
        $client = ($this->apiClientFactory)($app);
        $receipt = $client->getReceipt($purchaseId);
        $status = strtolower((string) ($receipt['status'] ?? ''));
        if (!in_array($status, ['success', 'cancel'], true)) {
            throw new \RuntimeException('Samsung does not know this purchase: '
                . (string) ($receipt['errorMessage'] ?? $receipt['errorCode'] ?? $status));
        }
        if ((string) ($receipt['packageName'] ?? '') !== (string) $app['package_name']) {
            throw new \RuntimeException('The purchase belongs to another app.');
        }
        $itemId = (string) ($receipt['itemId'] ?? '');
        if ($itemId === '') {
            throw new \RuntimeException('The receipt names no item.');
        }

        $isSubscription = strcasecmp((string) ($receipt['itemType'] ?? ''), 'Subscription') === 0;
        $subscription = $isSubscription ? $client->getSubscription($purchaseId) : null;
        $firstPurchaseId = (string) ($subscription['subscriptionFirstPurchaseID'] ?? $purchaseId);

        // a renewal's purchase ID: the first purchase's receipt carries the account and the acknowledgement
        if ($firstPurchaseId !== $purchaseId) {
            $firstReceipt = $client->getReceipt($firstPurchaseId);
            if (in_array(strtolower((string) ($firstReceipt['status'] ?? '')), ['success', 'cancel'], true)) {
                $receipt = $firstReceipt;
            }
        }

        $isTest = strtoupper((string) ($receipt['mode'] ?? '')) === 'TEST'
            || strtoupper((string) ($subscription['realMode'] ?? 'Y')) === 'N';

        $record = $subscription !== null
            ? $this->mapSubscription($firstPurchaseId, $itemId, $receipt, $subscription, $isTest)
            : $this->mapItem($purchaseId, $itemId, $receipt, $isTest);

        // a canceled transaction is a refunded one: Samsung took the charge back
        if (strtolower((string) ($receipt['status'] ?? '')) === 'cancel') {
            $record = $record->with(
                state: PurchaseRecord::STATE_REVOKED,
                refundedOrderId: isset($receipt['orderId']) ? (string) $receipt['orderId'] : null,
                refundShare: 100000,
            );
        }
        return $record;
    }

    private function mapSubscription(string $firstPurchaseId, string $itemId, array $receipt, array $subscription,
        bool $isTest): PurchaseRecord
    {
        $now = $this->now ?? time();
        $endDate = self::gmtTime($subscription['subscriptionEndDate'] ?? null);
        $graceEnd = self::gmtTime($subscription['gracePeriodEndDate'] ?? null);
        $inGrace = strtoupper((string) ($subscription['gracePeriodYN'] ?? 'N')) === 'Y';
        $active = strtoupper((string) ($subscription['subscriptionStatus'] ?? '')) === 'ACTIVE';

        $state = match (true) {
            $active && $inGrace                 => PurchaseRecord::STATE_IN_GRACE,
            $active                             => PurchaseRecord::STATE_ACTIVE,
            $endDate !== null && $endDate > $now => PurchaseRecord::STATE_CANCELED,
            default                             => PurchaseRecord::STATE_EXPIRED,
        };

        // the price of the latest payment, as the store charged it
        $price = (array) (((array) ($subscription['price'] ?? []))[0] ?? []);

        return new PurchaseRecord(
            store: self::STORE,
            purchaseKey: $firstPurchaseId,
            storeOrderId: isset($subscription['latestOrderId']) ? (string) $subscription['latestOrderId']
                : (isset($receipt['orderId']) ? (string) $receipt['orderId'] : null),
            storeProductId: (string) ($subscription['itemID'] ?? $itemId),
            basePlanId: '',
            obfuscatedUid: self::accountId($receipt),
            state: $state,
            expiryTimeUnix: $inGrace && $graceEnd !== null ? max($graceEnd, (int) $endDate) : $endDate,
            autoRenewing: $active,
            acknowledged: strtoupper((string) ($receipt['acknowledgeYN'] ?? 'N')) === 'Y',
            linkedPurchaseKey: null,
            isTest: $isTest,
            amount: isset($price['localPrice']) ? (string) $price['localPrice']
                : (isset($receipt['paymentAmount']) ? (string) $receipt['paymentAmount'] : null),
            currency: isset($price['localCurrencyCode']) ? (string) $price['localCurrencyCode']
                : (isset($receipt['currencyCode']) ? (string) $receipt['currencyCode'] : null),
            raw: ['receipt' => $receipt, 'subscription' => $subscription],
        );
    }

    private function mapItem(string $purchaseId, string $itemId, array $receipt, bool $isTest): PurchaseRecord
    {
        return new PurchaseRecord(
            store: self::STORE,
            purchaseKey: $purchaseId,
            storeOrderId: isset($receipt['orderId']) ? (string) $receipt['orderId'] : null,
            storeProductId: $itemId,
            basePlanId: '',
            obfuscatedUid: self::accountId($receipt),
            state: PurchaseRecord::STATE_ACTIVE,
            expiryTimeUnix: null,
            autoRenewing: false,
            acknowledged: strtoupper((string) ($receipt['acknowledgeYN'] ?? $receipt['consumeYN'] ?? 'N')) === 'Y',
            linkedPurchaseKey: null,
            isTest: $isTest,
            amount: isset($receipt['paymentAmount']) ? (string) $receipt['paymentAmount'] : null,
            currency: isset($receipt['currencyCode']) ? (string) $receipt['currencyCode'] : null,
            raw: ['receipt' => $receipt],
        );
    }

    /**
     * The account the app paid with: the app sends its account's UUID as the obfuscated account id. Samsung's
     * documents show the field base64-encoded in places: a value that is not a UUID but decodes to one is taken so.
     */
    private static function accountId(array $receipt): ?string
    {
        $value = trim((string) ($receipt['obfuscatedAccountId'] ?? ''));
        if ($value === '') {
            return null;
        }
        $uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
        if (!preg_match($uuid, $value)) {
            $decoded = base64_decode($value, true);
            if ($decoded !== false && preg_match($uuid, $decoded)) {
                $value = $decoded;
            }
        }
        return strtolower($value);
    }

    /** The first purchase an ISN names: subscription events say it outright; a purchase or a change names its own. */
    private static function firstPurchaseId(string $event, array $data): ?string
    {
        $id = match ($event) {
            'ARS_UPDOWNGRADED' => $data['newPurchaseId'] ?? null,
            'ARS_RESUBSCRIBED' => $data['resubscribedPurchaseId'] ?? null,
            default            => $data['firstPurchaseId'] ?? $data['purchaseId'] ?? null,
        };
        return $id !== null && $id !== '' ? (string) $id : null;
    }

    /** "aud" is the app's package, as a string or a one-item list. */
    private static function audience(array $claims): ?string
    {
        $aud = $claims['aud'] ?? null;
        if (is_array($aud)) {
            $aud = $aud[0] ?? null;
        }
        return is_string($aud) && $aud !== '' ? $aud : null;
    }

    /**
     * RS256 with the app's IAP public key, Samsung's issuer, the app's package as the audience, and a time Samsung
     * issued it in; any other algorithm is refused by Jwt::verifyRs256.
     */
    private function verifyNotification(array $app, string $jwt): array
    {
        $credentials = ($this->credentialsReader)($app);
        $publicKey = (string) ($credentials['iapPublicKey'] ?? '');
        if ($publicKey === '') {
            throw new \RuntimeException('No IAP public key is configured for this app.');
        }

        $header = json_decode(Jwt::base64UrlDecode(explode('.', $jwt)[0]), true);
        $kid = is_array($header) && isset($header['kid']) ? (string) $header['kid'] : '';
        $claims = Jwt::verifyRs256($jwt, [$kid => GalaxyStoreApiClient::pem($publicKey, 'PUBLIC KEY')]);

        if ((string) ($claims['iss'] ?? '') !== 'iap.samsungapps.com') {
            throw new \RuntimeException("Unexpected ISN issuer: '" . ($claims['iss'] ?? '') . "'.");
        }
        if (self::audience($claims) !== (string) $app['package_name']) {
            throw new \RuntimeException('The notification is for another app.');
        }

        // Samsung sets iat and nbf, no exp: refuse one from the future, take a late delivery (it retries)
        $now = $this->now ?? time();
        if (isset($claims['nbf']) && (int) $claims['nbf'] > $now + 300) {
            throw new \RuntimeException('The notification is not valid yet.');
        }
        return $claims;
    }

    /** Samsung's dates: "YYYY-MM-DD HH:mm:ss" in GMT. */
    private static function gmtTime(mixed $value): ?int
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $time = strtotime(trim($value) . ' GMT');
        return $time === false ? null : $time;
    }
}
