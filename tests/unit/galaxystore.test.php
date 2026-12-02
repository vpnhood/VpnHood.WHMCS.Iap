<?php
/**
 * galaxystore.test.php — GalaxyStoreApiClient (service-account token, request shape, 401 renewal, idempotent
 * acknowledge) and GalaxyStoreAdapter (receipt + subscription mapping, the first purchase as the key, ISN
 * verification and events) against a fake HTTP transport and runtime-generated keys. No network.
 */

require_once IAP_LIB . '/Jwt.php';
require_once IAP_LIB . '/Stores/Dto/PurchaseRecord.php';
require_once IAP_LIB . '/Stores/Dto/StoreNotification.php';
require_once IAP_LIB . '/Stores/StoreAdapterInterface.php';
require_once IAP_LIB . '/Stores/GalaxyStore/GalaxyStoreApiClient.php';
require_once IAP_LIB . '/Stores/GalaxyStore/GalaxyStoreAdapter.php';

use WHMCS\Module\Addon\VpnHoodIap\Jwt;
use WHMCS\Module\Addon\VpnHoodIap\Stores\Dto\PurchaseRecord;
use WHMCS\Module\Addon\VpnHoodIap\Stores\Dto\StoreNotification;
use WHMCS\Module\Addon\VpnHoodIap\Stores\GalaxyStore\GalaxyStoreAdapter;
use WHMCS\Module\Addon\VpnHoodIap\Stores\GalaxyStore\GalaxyStoreApiClient;

$gsAccountKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($gsAccountKey, $gsAccountPrivatePem);
$gsAccountPublicPem = openssl_pkey_get_details($gsAccountKey)['key'];
$gsIapKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($gsIapKey, $gsIapPrivatePem);
$gsIapPublicPem = openssl_pkey_get_details($gsIapKey)['key'];

const GS_PACKAGE = 'com.vpnhood.connect.android.samsung';
const GS_UID = 'c0ffee00-0000-4000-8000-000000000001';
const GS_FIRST = 'first0000purchase';
const GS_RENEWAL = 'renewal111purchase';

/** A service account of its own per test: the client caches its token per account id, for the process. */
function gsServiceAccount(string $privatePem): array
{
    static $n = 0;
    return ['serviceAccountId' => 'sa-' . (++$n), 'privateKey' => $privatePem];
}

/** A scripted HTTP fake: records every request; answers the token endpoint, then the queue by URL fragment. */
function gsFakeHttp(array &$log, array $responses = []): callable
{
    return function (string $method, string $url, array $headers, ?string $body) use (&$log, &$responses): array {
        $log[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        if (str_ends_with($url, '/auth/accessToken')) {
            return ['status' => 200, 'body' => '', 'json' => ['ok' => true, 'createdItem' => ['accessToken' => 'tok-' . count($log)]]];
        }
        foreach ($responses as $i => $response) {
            if (str_contains($url, $response['match'])) {
                unset($responses[$i]);
                return $response['response'];
            }
        }
        return ['status' => 200, 'body' => '{}', 'json' => []];
    };
}

function gsReceipt(array $overrides = []): array
{
    return array_merge([
        'itemId' => 'vpnhood_1_month_subscription', 'paymentId' => 'P1', 'orderId' => 'S20261201USA0000001',
        'packageName' => GS_PACKAGE, 'itemType' => 'Subscription', 'status' => 'success', 'mode' => 'PRODUCTION',
        'acknowledgeYN' => 'N', 'obfuscatedAccountId' => GS_UID, 'paymentAmount' => '7.99', 'currencyCode' => 'USD',
    ], $overrides);
}

function gsSubscription(array $overrides = []): array
{
    return array_merge([
        'subscriptionPurchaseDate' => gmdate('Y-m-d H:i:s', time() - 86400),
        'subscriptionEndDate' => gmdate('Y-m-d H:i:s', time() + 29 * 86400),
        'subscriptionStatus' => 'ACTIVE', 'subscriptionFirstPurchaseID' => GS_FIRST,
        'itemID' => 'vpnhood_1_month_subscription', 'realMode' => 'Y', 'latestOrderId' => 'S20261201USA0000001',
        'gracePeriodYN' => 'N', 'price' => [['localCurrencyCode' => 'USD', 'localPrice' => 7.99, 'supplyPrice' => 7.99]],
    ], $overrides);
}

/** An adapter whose client answers the given receipts (by purchase id) and subscription. */
function gsAdapter(array &$log, string $privatePem, array $receipts, ?array $subscription, string $iapPublicPem = ''): GalaxyStoreAdapter
{
    $responses = [];
    foreach ($receipts as $purchaseId => $receipt) {
        $responses[] = ['match' => 'receipt?purchaseID=' . $purchaseId, 'response' => ['status' => 200, 'body' => '', 'json' => $receipt]];
    }
    if ($subscription !== null) {
        $responses[] = ['match' => '/purchases/subscriptions/', 'response' => ['status' => 200, 'body' => '', 'json' => $subscription]];
    }
    // one client, whose requests land in the caller's log (an arrow function would log into its own copy)
    $client = new GalaxyStoreApiClient(gsServiceAccount($privatePem), GS_PACKAGE, gsFakeHttp($log, $responses));
    return new GalaxyStoreAdapter(
        fn (array $app) => $client,
        fn (array $app) => ['iapPublicKey' => $iapPublicPem]
    );
}

function gsApp(): array
{
    return ['id' => 7, 'store' => 'galaxystore', 'package_name' => GS_PACKAGE, 'credentials' => ''];
}

/** An ISN as Samsung sends it: an RS256 JWT of the event, its data and the app's package. */
function gsNotification(string $privatePem, string $event, array $data, array $claims = []): string
{
    return Jwt::signRs256(array_merge([
        'iss' => 'iap.samsungapps.com', 'sub' => $event, 'aud' => [GS_PACKAGE],
        'nbf' => time(), 'iat' => time(), 'data' => $data, 'version' => '2.0',
    ], $claims), $privatePem);
}

// ------------------------------------------------------------- api client --

test('galaxy: the token comes from an RS256 assertion of the service account, once, and rides every call', function () use ($gsAccountPrivatePem, $gsAccountPublicPem) {
    $log = [];
    $account = gsServiceAccount($gsAccountPrivatePem);
    $client = new GalaxyStoreApiClient($account, GS_PACKAGE, gsFakeHttp($log));
    $client->getSubscription('p-1');
    $client->getSubscription('p-2');

    $tokenCalls = array_values(array_filter($log, fn ($r) => str_ends_with($r['url'], '/auth/accessToken')));
    assertSame(1, count($tokenCalls), 'the token is minted once and cached');
    $assertion = substr($tokenCalls[0]['headers']['Authorization'], strlen('Bearer '));
    $claims = Jwt::verifyRs256($assertion, ['sa' => $gsAccountPublicPem]);
    assertSame($account['serviceAccountId'], $claims['iss']);
    assertSame(['publishing'], $claims['scopes']);
    assertTrue($claims['exp'] - $claims['iat'] <= 1200, 'Samsung takes at most 20 minutes');

    $apiCalls = array_values(array_filter($log, fn ($r) => str_contains($r['url'], '/iap/seller/')));
    assertSame('Bearer tok-1', $apiCalls[0]['headers']['Authorization']);
    assertSame($account['serviceAccountId'], $apiCalls[0]['headers']['service-account-id']);
    assertTrue(str_contains($apiCalls[1]['url'], '/iap/seller/v6/applications/' . GS_PACKAGE . '/purchases/subscriptions/p-2'), 'status URL shape');
});

test('galaxy: a 401 mints a new token once and repeats the call', function () use ($gsAccountPrivatePem) {
    $log = [];
    $client = new GalaxyStoreApiClient(gsServiceAccount($gsAccountPrivatePem), GS_PACKAGE, gsFakeHttp($log, [
        ['match' => '/purchases/subscriptions/', 'response' => ['status' => 401, 'body' => '', 'json' => ['code' => 'AUTH_REQUIRE']]],
    ]));
    $client->getSubscription('p-1');
    $tokenCalls = array_filter($log, fn ($r) => str_ends_with($r['url'], '/auth/accessToken'));
    assertSame(2, count($tokenCalls), 'a second token after the 401');
});

test("galaxy: acknowledge PATCHes the purchase and takes Samsung's 'already' as done", function () use ($gsAccountPrivatePem) {
    $log = [];
    $client = new GalaxyStoreApiClient(gsServiceAccount($gsAccountPrivatePem), GS_PACKAGE, gsFakeHttp($log, [
        ['match' => '/purchases/first', 'response' => ['status' => 200, 'body' => '', 'json' => ['code' => '9204', 'message' => 'Already acknowledged']]],
    ]));
    $client->acknowledge('first0000purchase');
    $call = array_values(array_filter($log, fn ($r) => $r['method'] === 'PATCH'))[0];
    assertTrue(str_contains($call['url'], '/iap/v6/applications/' . GS_PACKAGE . '/purchases/first0000purchase'), 'acknowledge URL shape');
    assertSame(['action' => 'acknowledge'], json_decode($call['body'], true));
});

test('galaxy: an IAP error code in a 200 answer fails the call', function () use ($gsAccountPrivatePem) {
    $log = [];
    $client = new GalaxyStoreApiClient(gsServiceAccount($gsAccountPrivatePem), GS_PACKAGE, gsFakeHttp($log, [
        ['match' => '/purchases/subscriptions/', 'response' => ['status' => 200, 'body' => '', 'json' => ['code' => '106', 'message' => 'not connected']]],
    ]));
    assertThrows(fn () => $client->getSubscription('p-1'), \RuntimeException::class, '106');
});

// ---------------------------------------------------------------- adapter --

test('galaxy: a subscription verifies to its first purchase, active, attributed, not acknowledged', function () use ($gsAccountPrivatePem) {
    $log = [];
    $adapter = gsAdapter($log, $gsAccountPrivatePem, [GS_FIRST => gsReceipt()], gsSubscription());
    $record = $adapter->verifyPurchase(gsApp(), ['purchaseId' => GS_FIRST]);
    assertSame('galaxystore', $record->store);
    assertSame(GS_FIRST, $record->purchaseKey);
    assertSame(PurchaseRecord::STATE_ACTIVE, $record->state);
    assertSame(GS_UID, $record->obfuscatedUid);
    assertSame('vpnhood_1_month_subscription', $record->storeProductId);
    assertSame(false, $record->acknowledged);
    assertSame(false, $record->isTest);
    assertSame(true, $record->autoRenewing);
    assertSame('7.99', $record->amount);
    assertSame('USD', $record->currency);
    assertTrue($record->isEntitled(), 'entitled until its end');
});

test("galaxy: a renewal's purchase ID maps to the first purchase, whose receipt carries the account", function () use ($gsAccountPrivatePem) {
    $log = [];
    $adapter = gsAdapter($log, $gsAccountPrivatePem, [
        GS_RENEWAL => gsReceipt(['obfuscatedAccountId' => null, 'orderId' => 'S20261231USA0000002']),
        GS_FIRST   => gsReceipt(['acknowledgeYN' => 'Y']),
    ], gsSubscription(['latestOrderId' => 'S20261231USA0000002']));
    $record = $adapter->verifyPurchase(gsApp(), ['purchaseId' => GS_RENEWAL]);
    assertSame(GS_FIRST, $record->purchaseKey);
    assertSame(GS_UID, $record->obfuscatedUid);
    assertSame(true, $record->acknowledged);
    assertSame('S20261231USA0000002', $record->storeOrderId);
});

test('galaxy: a purchase of another app, or one Samsung does not know, is refused', function () use ($gsAccountPrivatePem) {
    $log = [];
    $other = gsAdapter($log, $gsAccountPrivatePem, [GS_FIRST => gsReceipt(['packageName' => 'com.other.app'])], gsSubscription());
    assertThrows(fn () => $other->verifyPurchase(gsApp(), ['purchaseId' => GS_FIRST]), \RuntimeException::class, 'another app');
    $unknown = gsAdapter($log, $gsAccountPrivatePem, [GS_FIRST => ['status' => 'fail', 'errorCode' => 9135, 'errorMessage' => 'not found']], null);
    assertThrows(fn () => $unknown->verifyPurchase(gsApp(), ['purchaseId' => GS_FIRST]), \RuntimeException::class, 'not found');
    assertThrows(fn () => $unknown->verifyPurchase(gsApp(), []), \RuntimeException::class, 'purchaseId');
});

test('galaxy: canceled, expired, in grace, test and refunded subscriptions map to their states', function () use ($gsAccountPrivatePem) {
    $log = [];
    $map = fn (array $receipt, array $subscription) => gsAdapter($log, $gsAccountPrivatePem, [GS_FIRST => gsReceipt($receipt)], gsSubscription($subscription))
        ->refresh(gsApp(), GS_FIRST, 'vpnhood_1_month_subscription');

    $canceled = $map([], ['subscriptionStatus' => 'CANCEL']);
    assertSame(PurchaseRecord::STATE_CANCELED, $canceled->state);
    assertSame(false, $canceled->autoRenewing);
    assertTrue($canceled->isEntitled(), 'a canceled subscription serves until its end');

    $expired = $map([], ['subscriptionStatus' => 'CANCEL', 'subscriptionEndDate' => gmdate('Y-m-d H:i:s', time() - 60)]);
    assertSame(PurchaseRecord::STATE_EXPIRED, $expired->state);

    $grace = $map([], ['gracePeriodYN' => 'Y', 'gracePeriodEndDate' => gmdate('Y-m-d H:i:s', time() + 3 * 86400),
        'subscriptionEndDate' => gmdate('Y-m-d H:i:s', time() - 3600)]);
    assertSame(PurchaseRecord::STATE_IN_GRACE, $grace->state);
    assertTrue($grace->isEntitled(), 'grace keeps the service until the grace ends');

    assertSame(true, $map(['mode' => 'TEST'], [])->isTest);
    assertSame(true, $map([], ['realMode' => 'N'])->isTest);

    $refunded = $map(['status' => 'cancel', 'orderId' => 'S20261201USA0000001'], []);
    assertSame(PurchaseRecord::STATE_REVOKED, $refunded->state);
    assertSame('S20261201USA0000001', $refunded->refundedOrderId);
    assertSame(100000, $refunded->refundShare);
});

test('galaxy: a base64 account id that decodes to a UUID is taken as the UUID', function () use ($gsAccountPrivatePem) {
    $log = [];
    $adapter = gsAdapter($log, $gsAccountPrivatePem, [GS_FIRST => gsReceipt(['obfuscatedAccountId' => base64_encode(GS_UID)])], gsSubscription());
    assertSame(GS_UID, $adapter->verifyPurchase(gsApp(), ['purchaseId' => GS_FIRST])->obfuscatedUid);
});

test('galaxy: finalize acknowledges the first purchase once, and never an acknowledged one', function () use ($gsAccountPrivatePem) {
    $log = [];
    $adapter = gsAdapter($log, $gsAccountPrivatePem, [GS_FIRST => gsReceipt()], gsSubscription());
    $record = $adapter->verifyPurchase(gsApp(), ['purchaseId' => GS_FIRST]);
    $adapter->finalize(gsApp(), $record);
    $patches = array_values(array_filter($log, fn ($r) => $r['method'] === 'PATCH'));
    assertSame(1, count($patches));
    assertTrue(str_ends_with($patches[0]['url'], '/purchases/' . GS_FIRST), 'the first purchase is acknowledged');
    $adapter->finalize(gsApp(), $record->with(acknowledged: true));
    assertSame(1, count(array_filter($log, fn ($r) => $r['method'] === 'PATCH')), 'an acknowledged purchase is left alone');
});

test('galaxy: notifications verify with the IAP key and map to events on the first purchase', function () use ($gsAccountPrivatePem, $gsIapPrivatePem, $gsIapPublicPem) {
    $log = [];
    $adapter = gsAdapter($log, $gsAccountPrivatePem, [], null, $gsIapPublicPem);

    $renewed = $adapter->parseNotification(gsApp(), [], gsNotification($gsIapPrivatePem, 'ARS_RENEWED', [
        'itemId' => 'vpnhood_1_month_subscription', 'firstPurchaseId' => GS_FIRST, 'renewedOrderId' => 'S2', 'renewedPurchaseId' => GS_RENEWAL,
    ]), []);
    assertSame(StoreNotification::RENEWED, $renewed->eventType);
    assertSame(GS_FIRST, $renewed->purchaseKey);
    assertSame('vpnhood_1_month_subscription', $renewed->storeProductId);
    assertSame(GS_PACKAGE, $renewed->packageName);

    $refunded = $adapter->parseNotification(gsApp(), [], gsNotification($gsIapPrivatePem, 'ARS_REFUNDED', [
        'firstPurchaseId' => GS_FIRST, 'refundedOrderId' => 'S3', 'refundedPurchaseId' => 'r3',
    ]), []);
    assertSame(StoreNotification::REVOKED, $refunded->eventType);
    assertSame('S3', $refunded->refundedOrderId);
    assertSame(100000, $refunded->refundShare);

    $subscribed = $adapter->parseNotification(gsApp(), [], gsNotification($gsIapPrivatePem, 'ARS_SUBSCRIBED', [
        'itemId' => 'vpnhood_1_month_subscription', 'purchaseId' => GS_FIRST, 'orderId' => 'S1',
    ]), []);
    assertSame(StoreNotification::PURCHASED, $subscribed->eventType);
    assertSame(GS_FIRST, $subscribed->purchaseKey);

    $test = $adapter->parseNotification(gsApp(), [], gsNotification($gsIapPrivatePem, 'TEST', ['sellerName' => 'x']), []);
    assertSame(StoreNotification::TEST, $test->eventType);
    assertTrue($test->messageId !== $renewed->messageId, 'each delivery has its own id');

    $again = $adapter->parseNotification(gsApp(), [], gsNotification($gsIapPrivatePem, 'ARS_RENEWED', [
        'itemId' => 'vpnhood_1_month_subscription', 'firstPurchaseId' => GS_FIRST, 'renewedOrderId' => 'S2', 'renewedPurchaseId' => GS_RENEWAL,
    ], ['iat' => $renewed->eventTimeUnix]), []);
    assertSame($renewed->messageId, $again->messageId, 'a redelivery has the same id');
});

test('galaxy: a notification signed by another key, for another app, or from another issuer is refused', function () use ($gsAccountPrivatePem, $gsIapPrivatePem, $gsIapPublicPem) {
    $log = [];
    $adapter = gsAdapter($log, $gsAccountPrivatePem, [], null, $gsIapPublicPem);
    $forger = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($forger, $forgerPem);
    assertThrows(fn () => $adapter->parseNotification(gsApp(), [], gsNotification($forgerPem, 'ARS_RENEWED', ['firstPurchaseId' => GS_FIRST]), []),
        \RuntimeException::class, 'signature');

    assertThrows(fn () => $adapter->parseNotification(gsApp(), [], gsNotification($gsIapPrivatePem, 'ARS_RENEWED', ['firstPurchaseId' => GS_FIRST], ['aud' => ['com.other.app']]), []),
        \RuntimeException::class, 'another app');
    assertThrows(fn () => $adapter->parseNotification(gsApp(), [], gsNotification($gsIapPrivatePem, 'ARS_RENEWED', ['firstPurchaseId' => GS_FIRST], ['iss' => 'evil.example']), []),
        \RuntimeException::class, 'issuer');
    assertThrows(fn () => $adapter->parseNotification(gsApp(), [], 'not-a-jwt', []), \RuntimeException::class, 'JWT');

    $noKey = gsAdapter($log, $gsAccountPrivatePem, [], null, '');
    assertThrows(fn () => $noKey->parseNotification(gsApp(), [], gsNotification($gsIapPrivatePem, 'TEST', []), []),
        \RuntimeException::class, 'IAP public key');
});

test('galaxy: Samsung has no refund list, so the voided sweep finds none', function () use ($gsAccountPrivatePem) {
    $log = [];
    assertSame([], gsAdapter($log, $gsAccountPrivatePem, [], null)->listVoidedPurchases(gsApp(), time() - 86400));
});
