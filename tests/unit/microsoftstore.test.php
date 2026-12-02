<?php
/**
 * microsoftstore.test.php — MicrosoftStoreApiClient (the Entra token by client credentials, cached per audience; the
 * recurrence query, its pages; the key's renewal) and MicrosoftStoreAdapter (the key's publisher and holder, the
 * product's newest subscription, the kept key renewed near its end, the states, a charge per period) against a fake
 * HTTP transport and an in-memory key store. No network.
 */

require_once IAP_LIB . '/Http.php';
require_once IAP_LIB . '/IapRepository.php';
require_once IAP_LIB . '/Stores/Dto/PurchaseRecord.php';
require_once IAP_LIB . '/Stores/Dto/StoreNotification.php';
require_once IAP_LIB . '/Stores/StoreAdapterInterface.php';
require_once IAP_LIB . '/Stores/MicrosoftStore/MicrosoftStoreApiClient.php';
require_once IAP_LIB . '/Stores/MicrosoftStore/MicrosoftStoreAdapter.php';

use WHMCS\Module\Addon\VpnHoodIap\IapRepository;
use WHMCS\Module\Addon\VpnHoodIap\Stores\Dto\PurchaseRecord;
use WHMCS\Module\Addon\VpnHoodIap\Stores\MicrosoftStore\MicrosoftStoreAdapter;
use WHMCS\Module\Addon\VpnHoodIap\Stores\MicrosoftStore\MicrosoftStoreApiClient;

const MS_UID = 'c0ffee00-0000-4000-8000-0000000000aa';
const MS_PRODUCT = '9NMONTHLYPREMIUM';
const MS_NOW = 1_800_000_000;

/** Credentials of their own per test: the client caches its token per client id, for the process. */
function msCredentials(): array
{
    static $n = 0;
    return ['tenantId' => 'tenant-1', 'clientId' => 'client-' . (++$n), 'clientSecret' => 'secret'];
}

/** A Store ID key as Microsoft shapes it: a JWT whose signature only Microsoft checks. */
function msKey(string $clientId, ?string $userId = MS_UID, int $exp = MS_NOW + 30 * 86400): string
{
    $b64 = fn (array $part): string => rtrim(strtr(base64_encode(json_encode($part, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    $claims = ['aud' => 'https://purchase.mp.microsoft.com/v6.0/keys', 'exp' => $exp,
        MicrosoftStoreApiClient::CLAIM_CLIENT_ID => $clientId];
    if ($userId !== null) {
        $claims[MicrosoftStoreApiClient::CLAIM_USER_ID] = $userId;
    }
    return $b64(['alg' => 'RS256', 'typ' => 'JWT']) . '.' . $b64($claims) . '.signature';
}

function msItem(array $overrides = []): array
{
    return array_merge([
        'id' => 'rec-1', 'productId' => MS_PRODUCT, 'skuId' => '0010', 'recurrenceState' => 'Active', 'autoRenew' => true,
        'startTime' => '2027-01-01T00:00:00Z', 'expirationTime' => '2027-02-01T00:00:00Z',
        'expirationTimeWithGrace' => '2027-02-08T00:00:00Z', 'isTrial' => false, 'market' => 'US',
    ], $overrides);
}

/** A scripted HTTP fake: answers the token endpoint itself, then the queued responses by URL fragment, in order. */
function msFakeHttp(array &$log, array $responses = []): callable
{
    return function (string $method, string $url, array $headers, ?string $body) use (&$log, &$responses): array {
        $log[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        if (str_contains($url, 'login.microsoftonline.com')) {
            parse_str((string) $body, $form);
            return ['status' => 200, 'body' => '', 'json' => ['access_token' => 'tok:' . $form['resource'], 'expires_in' => 3599]];
        }
        foreach ($responses as $i => $response) {
            if (str_contains($url, $response['match'])) {
                unset($responses[$i]);
                return $response['response'];
            }
        }
        return ['status' => 404, 'body' => '', 'json' => null];
    };
}

/** An in-memory MicrosoftStoreKeys: the kept keys, the ledger's holders, the accounts there are; and the log. */
function msKeys(): object
{
    return new class {
        public array $rows = [];
        /** @var array<string, array{uid:?string}> by subscription id */
        public array $holders = [];
        public array $accounts = [MS_UID];
        public array $logged = [];
        public function find(string $store, string $purchaseKey): ?array
        {
            return $this->rows["$store|$purchaseKey"] ?? null;
        }
        public function save(int $appId, string $store, string $purchaseKey, string $key, int $expiresAt): void
        {
            $this->rows["$store|$purchaseKey"] = ['key' => $key, 'expiresAt' => $expiresAt, 'appId' => $appId];
        }
        public function holder(string $store, string $purchaseKey): ?array
        {
            return $this->holders[$purchaseKey] ?? null;
        }
        public function hasAccount(string $uid): bool
        {
            return in_array($uid, $this->accounts, true);
        }
        /** @var ?callable what another request does just before this one takes the lock */
        public $beforeLock = null;
        public function locked(string $store, string $purchaseKey, callable $work): mixed
        {
            if ($this->beforeLock !== null) {
                ($this->beforeLock)();
                $this->beforeLock = null;
            }
            return $work();
        }
    };
}

function msAdapter(array $credentials, callable $http, object $keys): MicrosoftStoreAdapter
{
    return new MicrosoftStoreAdapter(fn (array $app) => new MicrosoftStoreApiClient($credentials, $http), fn () => $keys, MS_NOW,
        function (string $message) use ($keys): void {
            $keys->logged[] = $message;
        });
}

/** A recurrence query answering these items. */
function msQuery(array $items): array
{
    return ['match' => 'recurrences/query', 'response' => ['status' => 200, 'body' => '', 'json' => ['items' => $items]]];
}

$msApp = ['id' => 7, 'store' => 'microsoft', 'package_name' => '9N7BHBG7XT5S'];

test('microsoft: the token comes by client credentials for its audience, once per audience, and rides the call', function () {
    $log = [];
    $client = new MicrosoftStoreApiClient(msCredentials(), msFakeHttp($log, [
        ['match' => '/v8.0/b2b/recurrences/query', 'response' => ['status' => 200, 'body' => '', 'json' => ['items' => []]]],
        ['match' => '/v8.0/b2b/recurrences/query', 'response' => ['status' => 200, 'body' => '', 'json' => ['items' => []]]],
    ]));
    $client->querySubscriptions('key-1');
    $client->querySubscriptions('key-1');
    $tokens = array_values(array_filter($log, fn ($r) => str_contains($r['url'], 'login.microsoftonline.com')));
    assertSame(1, count($tokens), 'minted once and cached');
    assertTrue(str_contains($tokens[0]['url'], '/tenant-1/oauth2/token'), 'the tenant\'s endpoint');
    parse_str($tokens[0]['body'], $form);
    assertSame('client_credentials', $form['grant_type']);
    assertSame(MicrosoftStoreApiClient::AUDIENCE_SERVICE, $form['resource']);
    $query = $log[1];
    assertSame('https://purchase.mp.microsoft.com/v8.0/b2b/recurrences/query', $query['url']);
    assertSame('Bearer tok:' . MicrosoftStoreApiClient::AUDIENCE_SERVICE, $query['headers']['Authorization']);
    assertSame(['b2bKey' => 'key-1'], json_decode($query['body'], true));
});

test('microsoft: the purchase key\'s service ticket is a token of its own audience', function () {
    $log = [];
    $client = new MicrosoftStoreApiClient(msCredentials(), msFakeHttp($log));
    $ticket = $client->accessToken(MicrosoftStoreApiClient::AUDIENCE_PURCHASE_KEY);
    assertSame('tok:' . MicrosoftStoreApiClient::AUDIENCE_PURCHASE_KEY, $ticket['token']);
    assertTrue($ticket['expiresAt'] > time(), 'it says when it ends');
});

test('microsoft: a refused token names Entra\'s error and never the secret', function () {
    $client = new MicrosoftStoreApiClient(msCredentials(), fn () => ['status' => 401, 'body' => '',
        'json' => ['error' => 'invalid_client', 'error_description' => "AADSTS7000215: Invalid client secret.\r\nTrace ID: x"]]);
    $e = assertThrows(fn () => $client->accessToken(MicrosoftStoreApiClient::AUDIENCE_SERVICE), \RuntimeException::class, 'invalid_client');
    assertTrue(!str_contains($e->getMessage(), 'Trace ID'), 'the first line only');
});

test('microsoft: the subscriptions query follows its continuation token', function () {
    $log = [];
    $client = new MicrosoftStoreApiClient(msCredentials(), msFakeHttp($log, [
        ['match' => 'recurrences/query', 'response' => ['status' => 200, 'body' => '', 'json' => ['items' => [msItem()], 'continuationToken' => 'page-2']]],
        ['match' => 'recurrences/query', 'response' => ['status' => 200, 'body' => '', 'json' => ['items' => [msItem(['id' => 'rec-2'])]]]],
    ]));
    $items = $client->querySubscriptions('key-1');
    assertSame(['rec-1', 'rec-2'], array_column($items, 'id'));
    assertSame('page-2', json_decode($log[2]['body'], true)['continuationToken']);
});

test('microsoft: a purchase is the product\'s newest subscription, for the key\'s account, its key kept once it holds it', function () use ($msApp) {
    $credentials = msCredentials();
    $key = msKey($credentials['clientId']);
    $log = [];
    $keys = msKeys();
    $adapter = msAdapter($credentials, msFakeHttp($log, [['match' => 'recurrences/query', 'response' => ['status' => 200, 'body' => '', 'json' => ['items' => [
        msItem(['id' => 'rec-old', 'startTime' => '2026-01-01T00:00:00Z', 'recurrenceState' => 'Inactive']),
        msItem(['id' => 'rec-other', 'productId' => '9NYEARLY']),
        msItem(),
    ]]]]]), $keys);

    $record = $adapter->verifyPurchase($msApp, ['storeIdKey' => $key, 'productId' => MS_PRODUCT]);
    assertSame('rec-1', $record->purchaseKey);
    assertSame(MS_PRODUCT, $record->storeProductId);
    assertSame(MS_UID, $record->obfuscatedUid, 'the userId the app made the key with');
    assertSame(PurchaseRecord::STATE_ACTIVE, $record->state);
    assertSame(strtotime('2027-02-01T00:00:00Z'), $record->expiryTimeUnix);
    assertSame('rec-1:2027-02-01T00:00:00Z', $record->storeOrderId, 'a charge per period');
    assertTrue($record->autoRenewing && $record->acknowledged, 'renewing, nothing to acknowledge');
    assertSame(null, $keys->find('microsoft', 'rec-1'), 'nothing kept before the redemption settles the holder');
    $adapter->keepKey($msApp, $record, $key);
    assertSame(null, $keys->find('microsoft', 'rec-1'), 'nor while nobody holds it');
    $keys->holders['rec-1'] = ['uid' => MS_UID];
    $adapter->keepKey($msApp, $record, $key);
    assertSame($key, $keys->find('microsoft', 'rec-1')['key'], 'the holder\'s key is kept for the cron');
    assertSame(7, $keys->rows['microsoft|rec-1']['appId']);
});

test('microsoft: a key made for another publisher is refused before Microsoft is asked', function () use ($msApp) {
    $log = [];
    $adapter = msAdapter(msCredentials(), msFakeHttp($log), msKeys());
    assertThrows(fn () => $adapter->verifyPurchase($msApp, ['storeIdKey' => msKey('someone-else'), 'productId' => MS_PRODUCT]),
        \RuntimeException::class, 'another publisher');
    assertSame(0, count($log), 'no call made');
});

test('microsoft: a proof without the key, or a key holding no such subscription, is refused', function () use ($msApp) {
    $credentials = msCredentials();
    $log = [];
    $adapter = msAdapter($credentials, msFakeHttp($log, [
        ['match' => 'recurrences/query', 'response' => ['status' => 200, 'body' => '', 'json' => ['items' => [msItem(['productId' => '9NYEARLY'])]]]],
        ['match' => 'recurrences/query', 'response' => ['status' => 200, 'body' => '', 'json' => ['items' => []]]],
    ]), msKeys());
    assertThrows(fn () => $adapter->verifyPurchase($msApp, ['productId' => MS_PRODUCT]), \RuntimeException::class, 'storeIdKey');
    assertThrows(fn () => $adapter->verifyPurchase($msApp, ['storeIdKey' => msKey($credentials['clientId']), 'productId' => MS_PRODUCT]),
        \RuntimeException::class, 'no such subscription');
    assertThrows(fn () => $adapter->verifyPurchase($msApp, ['storeIdKey' => msKey($credentials['clientId'])]),
        \RuntimeException::class, 'no such subscription');
});

test('microsoft: the key alone proves the holder\'s newest live subscription, a lapsed one only when none lives', function () use ($msApp) {
    $credentials = msCredentials();
    $log = [];
    $adapter = msAdapter($credentials, msFakeHttp($log, [
        ['match' => 'recurrences/query', 'response' => ['status' => 200, 'body' => '', 'json' => ['items' => [
            msItem(['id' => 'rec-live', 'startTime' => '2027-01-01T00:00:00Z']),
            msItem(['id' => 'rec-newer-lapsed', 'startTime' => '2027-01-20T00:00:00Z', 'recurrenceState' => 'Failed']),
        ]]]],
        ['match' => 'recurrences/query', 'response' => ['status' => 200, 'body' => '', 'json' => ['items' => [
            msItem(['id' => 'rec-a', 'startTime' => '2026-01-01T00:00:00Z', 'recurrenceState' => 'Inactive']),
            msItem(['id' => 'rec-b', 'startTime' => '2026-06-01T00:00:00Z', 'recurrenceState' => 'Inactive']),
        ]]]],
    ]), msKeys());
    assertSame('rec-live', $adapter->verifyPurchase($msApp, ['storeIdKey' => msKey($credentials['clientId'])])->purchaseKey);
    assertSame('rec-b', $adapter->verifyPurchase($msApp, ['storeIdKey' => msKey($credentials['clientId'])])->purchaseKey);
});

test('microsoft: Microsoft\'s refusal of a key surfaces as the store\'s error', function () use ($msApp) {
    $credentials = msCredentials();
    $log = [];
    $adapter = msAdapter($credentials, msFakeHttp($log, [['match' => 'recurrences/query',
        'response' => ['status' => 401, 'body' => '', 'json' => ['code' => 'AuthenticationTokenInvalid', 'message' => 'The key is invalid.']]]]), msKeys());
    assertThrows(fn () => $adapter->verifyPurchase($msApp, ['storeIdKey' => msKey($credentials['clientId']), 'productId' => MS_PRODUCT]),
        \RuntimeException::class, 'AuthenticationTokenInvalid');
});

test('microsoft: the states, the grace end in dunning, and auto-renew off as canceled', function () use ($msApp) {
    $cases = [
        ['Active', true, PurchaseRecord::STATE_ACTIVE, '2027-02-01T00:00:00Z'],
        ['Active', false, PurchaseRecord::STATE_CANCELED, '2027-02-01T00:00:00Z'],
        ['InDunning', true, PurchaseRecord::STATE_IN_GRACE, '2027-02-08T00:00:00Z'],
        ['Inactive', false, PurchaseRecord::STATE_EXPIRED, '2027-02-01T00:00:00Z'],
        ['Failed', false, PurchaseRecord::STATE_EXPIRED, '2027-02-01T00:00:00Z'],
        ['Canceled', false, PurchaseRecord::STATE_REVOKED, '2027-02-01T00:00:00Z'],
    ];
    foreach ($cases as [$state, $autoRenew, $expected, $until]) {
        $credentials = msCredentials();
        $log = [];
        $adapter = msAdapter($credentials, msFakeHttp($log, [['match' => 'recurrences/query', 'response' => ['status' => 200,
            'body' => '', 'json' => ['items' => [msItem(['recurrenceState' => $state, 'autoRenew' => $autoRenew])]]]]]), msKeys());
        $record = $adapter->verifyPurchase($msApp, ['storeIdKey' => msKey($credentials['clientId']), 'productId' => MS_PRODUCT]);
        assertSame($expected, $record->state, $state);
        assertSame(strtotime($until), $record->expiryTimeUnix, "$state's end");
        assertSame(null, $record->refundedOrderId, 'Microsoft names no refunded charge');
    }
});

test('microsoft: refresh asks with the kept key, renewing it in the second half of its life', function () use ($msApp) {
    $credentials = msCredentials();
    $keys = msKeys();
    $old = msKey($credentials['clientId'], MS_UID, MS_NOW + 3 * 86400);
    $renewed = msKey($credentials['clientId'], MS_UID, MS_NOW + 30 * 86400);
    $keys->save(7, 'microsoft', 'rec-1', $old, MS_NOW + 3 * 86400);
    $log = [];
    $adapter = msAdapter($credentials, msFakeHttp($log, [
        ['match' => '/v6.0/b2b/keys/renew', 'response' => ['status' => 200, 'body' => '', 'json' => ['key' => $renewed]]],
        ['match' => 'recurrences/query', 'response' => ['status' => 200, 'body' => '', 'json' => ['items' => [
            msItem(['expirationTime' => '2027-03-01T00:00:00Z'])]]]],
    ]), $keys);

    $record = $adapter->refresh($msApp, 'rec-1', '');
    $renew = array_values(array_filter($log, fn ($r) => str_contains($r['url'], 'keys/renew')))[0];
    assertSame('https://purchase.mp.microsoft.com/v6.0/b2b/keys/renew', $renew['url']);
    assertTrue(!isset($renew['headers']['Authorization']), 'the ticket rides in the body');
    assertSame($old, json_decode($renew['body'], true)['key']);
    assertSame($renewed, $keys->find('microsoft', 'rec-1')['key'], 'the renewed key is kept');
    $query = array_values(array_filter($log, fn ($r) => str_contains($r['url'], 'recurrences/query')))[0];
    assertSame($renewed, json_decode($query['body'], true)['b2bKey'], 'asked with the renewed key');
    assertSame('rec-1:2027-03-01T00:00:00Z', $record->storeOrderId, 'a renewal is a new charge');
});

test('microsoft: refresh keeps a key far from its end, and fails without one or when the subscription is gone', function () use ($msApp) {
    $credentials = msCredentials();
    $keys = msKeys();
    $log = [];
    $adapter = msAdapter($credentials, msFakeHttp($log, [['match' => 'recurrences/query',
        'response' => ['status' => 200, 'body' => '', 'json' => ['items' => [msItem(['id' => 'rec-9'])]]]]]), $keys);
    assertThrows(fn () => $adapter->refresh($msApp, 'rec-1', ''), \RuntimeException::class, 'No Store ID key');
    $keys->save(7, 'microsoft', 'rec-1', msKey($credentials['clientId']), MS_NOW + 16 * 86400);
    assertThrows(fn () => $adapter->refresh($msApp, 'rec-1', ''), \RuntimeException::class, 'no longer');
    assertSame(0, count(array_filter($log, fn ($r) => str_contains($r['url'], 'keys/renew'))), 'no renewal far from its end');
});

test('microsoft: another holder\'s subscription: the record names the key\'s account for the holder guard, and its key is not kept', function () use ($msApp) {
    $credentials = msCredentials();
    $keys = msKeys();
    $holderKey = msKey($credentials['clientId'], 'uid-holder');
    $keys->save(7, 'microsoft', 'rec-1', $holderKey, MS_NOW + 10 * 86400);
    $keys->holders['rec-1'] = ['uid' => 'uid-holder'];
    $log = [];
    $adapter = msAdapter($credentials, msFakeHttp($log, [msQuery([msItem()])]), $keys);

    $key = msKey($credentials['clientId']);
    $record = $adapter->verifyPurchase($msApp, ['storeIdKey' => $key, 'productId' => MS_PRODUCT]);
    assertSame(MS_UID, $record->obfuscatedUid, 'whom the key names; the ledger\'s holder decides');
    $adapter->keepKey($msApp, $record, $key);
    assertSame($holderKey, $keys->find('microsoft', 'rec-1')['key'], 'the holder\'s key stays');
});

test('microsoft: once a restore takes over an erased holder\'s subscription, the new holder\'s key replaces the old', function () use ($msApp) {
    $credentials = msCredentials();
    $keys = msKeys();
    $erasedKey = msKey($credentials['clientId'], 'uid-erased', MS_NOW + 29 * 86400);
    $keys->save(7, 'microsoft', 'rec-1', $erasedKey, MS_NOW + 29 * 86400);
    $keys->holders['rec-1'] = ['uid' => MS_UID]; // the holder guard handed the ledger row over
    $log = [];
    $adapter = msAdapter($credentials, msFakeHttp($log, [msQuery([msItem()])]), $keys);

    $key = msKey($credentials['clientId'], MS_UID, MS_NOW + 20 * 86400);
    $adapter->keepKey($msApp, $adapter->verifyPurchase($msApp, ['storeIdKey' => $key]), $key);
    assertSame($key, $keys->find('microsoft', 'rec-1')['key'], 'kept though it ends sooner: it is the holder\'s');
});

test('microsoft: a restore takes the newest live subscription no other account holds', function () use ($msApp) {
    $credentials = msCredentials();
    $keys = msKeys();
    $keys->holders['rec-theirs'] = ['uid' => 'uid-other'];
    $keys->holders['rec-mine'] = ['uid' => MS_UID];
    $log = [];
    $adapter = msAdapter($credentials, msFakeHttp($log, [
        msQuery([
            msItem(['id' => 'rec-mine', 'startTime' => '2026-01-01T00:00:00Z', 'productId' => '9NYEARLY']),
            msItem(['id' => 'rec-theirs', 'startTime' => '2027-01-01T00:00:00Z']),
        ]),
        msQuery([msItem(['id' => 'rec-theirs', 'startTime' => '2027-01-01T00:00:00Z'])]),
    ]), $keys);
    $proof = ['storeIdKey' => msKey($credentials['clientId'])];
    assertSame('rec-mine', $adapter->verifyPurchase($msApp, $proof)->purchaseKey, 'the account\'s own, though older');
    assertSame('rec-theirs', $adapter->verifyPurchase($msApp, $proof)->purchaseKey, 'only another\'s: the holder guard refuses it');
});

test('microsoft: a key naming no account, or an account there is not, is refused', function () use ($msApp) {
    $credentials = msCredentials();
    $log = [];
    $adapter = msAdapter($credentials, msFakeHttp($log, [msQuery([msItem()])]), msKeys());
    assertThrows(fn () => $adapter->verifyPurchase($msApp, ['storeIdKey' => msKey($credentials['clientId'], null)]),
        \RuntimeException::class, 'names no account');
    assertSame(0, count($log), 'refused before Microsoft is asked');
    assertThrows(fn () => $adapter->verifyPurchase($msApp, ['storeIdKey' => msKey($credentials['clientId'], 'uid-nobody')]),
        \RuntimeException::class, 'names no account');
});

test('microsoft: an older key of the holder does not replace a newer kept one', function () use ($msApp) {
    $credentials = msCredentials();
    $keys = msKeys();
    $newer = msKey($credentials['clientId'], MS_UID, MS_NOW + 29 * 86400);
    $keys->save(7, 'microsoft', 'rec-1', $newer, MS_NOW + 29 * 86400);
    $keys->holders['rec-1'] = ['uid' => MS_UID];
    $log = [];
    $adapter = msAdapter($credentials, msFakeHttp($log, [msQuery([msItem()])]), $keys);
    $older = msKey($credentials['clientId'], MS_UID, MS_NOW + 5 * 86400);
    $adapter->keepKey($msApp, $adapter->verifyPurchase($msApp, ['storeIdKey' => $older]), $older);
    assertSame($newer, $keys->find('microsoft', 'rec-1')['key']);
});

test('microsoft: a renewal refused while the kept key lasts reads with the old key and is logged; after its end it fails', function () use ($msApp) {
    $credentials = msCredentials();
    $keys = msKeys();
    $old = msKey($credentials['clientId'], MS_UID, MS_NOW + 3 * 86400);
    $keys->save(7, 'microsoft', 'rec-1', $old, MS_NOW + 3 * 86400);
    $keys->holders['rec-1'] = ['uid' => MS_UID];
    $refused = ['match' => '/v6.0/b2b/keys/renew', 'response' => ['status' => 401, 'body' => '',
        'json' => ['code' => 'AuthenticationTokenInvalid', 'message' => 'Revoked.']]];
    $log = [];
    $adapter = msAdapter($credentials, msFakeHttp($log, [$refused, msQuery([msItem()])]), $keys);

    $record = $adapter->refresh($msApp, 'rec-1', '');
    assertSame('rec-1', $record->purchaseKey, 'read with the old key');
    assertSame($old, $keys->find('microsoft', 'rec-1')['key']);
    assertTrue(str_contains($keys->logged[0] ?? '', 'AuthenticationTokenInvalid'), 'the failed renewal is logged');

    // an answer that is no lasting key for the same account is no renewal either
    foreach (['not-a-key', msKey($credentials['clientId'], MS_UID, MS_NOW - 60), msKey($credentials['clientId'], 'uid-other'),
        msKey('another-publisher')] as $bad) {
        $log = [];
        $adapter = msAdapter($credentials, msFakeHttp($log, [
            ['match' => '/v6.0/b2b/keys/renew', 'response' => ['status' => 200, 'body' => '', 'json' => ['key' => $bad]]],
            msQuery([msItem()]),
        ]), $keys);
        assertSame('rec-1', $adapter->refresh($msApp, 'rec-1', '')->purchaseKey, 'read with the old key');
        assertSame($old, $keys->find('microsoft', 'rec-1')['key'], 'the old key stays');
        $query = array_values(array_filter($log, fn ($r) => str_contains($r['url'], 'recurrences/query')))[0];
        assertSame($old, json_decode($query['body'], true)['b2bKey']);
    }

    $keys->save(7, 'microsoft', 'rec-1', $old, MS_NOW - 1);
    $log = [];
    $adapter = msAdapter($credentials, msFakeHttp($log, [$refused]), $keys);
    assertThrows(fn () => $adapter->refresh($msApp, 'rec-1', ''), \RuntimeException::class, 'expired unrenewed');
    assertTrue(str_contains(end($keys->logged), 'expired unrenewed'), 'logged where the ops digest counts it');
});

test('microsoft: a renewal that lost to a restore keeps the restore\'s key and reads with it', function () use ($msApp) {
    $credentials = msCredentials();
    $keys = msKeys();
    $old = msKey($credentials['clientId'], MS_UID, MS_NOW + 3 * 86400);
    $keys->save(7, 'microsoft', 'rec-1', $old, MS_NOW + 3 * 86400);
    $restored = msKey($credentials['clientId'], MS_UID, MS_NOW + 29 * 86400);
    $keys->beforeLock = fn () => $keys->save(7, 'microsoft', 'rec-1', $restored, MS_NOW + 29 * 86400);
    $log = [];
    $adapter = msAdapter($credentials, msFakeHttp($log, [
        ['match' => '/v6.0/b2b/keys/renew', 'response' => ['status' => 200, 'body' => '',
            'json' => ['key' => msKey($credentials['clientId'], MS_UID, MS_NOW + 30 * 86400)]]],
        msQuery([msItem()]),
    ]), $keys);

    $adapter->refresh($msApp, 'rec-1', '');
    assertSame($restored, $keys->find('microsoft', 'rec-1')['key'], 'the restore\'s key stays');
    $query = array_values(array_filter($log, fn ($r) => str_contains($r['url'], 'recurrences/query')))[0];
    assertSame($restored, json_decode($query['body'], true)['b2bKey'], 'and is the one read with');
});

test('microsoft: a state that grants access needs its end; an ended state takes the latest time it gives', function () use ($msApp) {
    $credentials = msCredentials();
    $log = [];
    $adapter = msAdapter($credentials, msFakeHttp($log, [
        msQuery([msItem(['expirationTime' => null])]),
        msQuery([msItem(['recurrenceState' => 'InDunning', 'expirationTime' => null, 'expirationTimeWithGrace' => null])]),
        msQuery([msItem(['recurrenceState' => 'Inactive', 'expirationTime' => null])]),
        msQuery([msItem(['recurrenceState' => 'Failed', 'expirationTime' => null, 'expirationTimeWithGrace' => null,
            'cancellationDate' => '2027-01-20T00:00:00Z'])]),
        msQuery([msItem(['recurrenceState' => 'Canceled', 'expirationTime' => null, 'cancellationDate' => '2027-01-15T00:00:00Z'])]),
        msQuery([msItem(['recurrenceState' => 'Canceled', 'expirationTime' => null, 'expirationTimeWithGrace' => null])]),
    ]), msKeys());
    $proof = ['storeIdKey' => msKey($credentials['clientId'])];
    assertThrows(fn () => $adapter->verifyPurchase($msApp, $proof), \RuntimeException::class, 'gave none of expirationTime');
    assertThrows(fn () => $adapter->verifyPurchase($msApp, $proof), \RuntimeException::class, 'gave none of');
    assertSame(strtotime('2027-02-08T00:00:00Z'), $adapter->verifyPurchase($msApp, $proof)->expiryTimeUnix, 'the grace end');
    assertSame(strtotime('2027-01-20T00:00:00Z'), $adapter->verifyPurchase($msApp, $proof)->expiryTimeUnix, 'the cancellation');
    assertSame(strtotime('2027-01-15T00:00:00Z'), $adapter->verifyPurchase($msApp, $proof)->expiryTimeUnix, 'the cancellation');
    $revoked = $adapter->verifyPurchase($msApp, $proof);
    assertTrue($revoked->state === PurchaseRecord::STATE_REVOKED && $revoked->expiryTimeUnix === null,
        'a revocation ends at once and needs no time');
});

test('microsoft: Microsoft not answering is retry-later; its refusal is final', function () {
    $client = new MicrosoftStoreApiClient(msCredentials(), function (string $method, string $url): array {
        if (str_contains($url, 'login.microsoftonline.com')) {
            return ['status' => 200, 'body' => '', 'json' => ['access_token' => 't', 'expires_in' => 3599]];
        }
        return ['status' => 503, 'body' => '', 'json' => null];
    });
    $e = assertThrows(fn () => $client->querySubscriptions('key-1'), \RuntimeException::class, 'HTTP 503');
    assertSame(IapRepository::RETRY_LATER, $e->getCode());

    $client = new MicrosoftStoreApiClient(msCredentials(), fn () => throw new \RuntimeException('HTTP request failed: timeout'));
    $e = assertThrows(fn () => $client->accessToken(MicrosoftStoreApiClient::AUDIENCE_SERVICE), \RuntimeException::class, 'timeout');
    assertSame(IapRepository::RETRY_LATER, $e->getCode());

    // our own credentials refused are no verdict on the customer's proof either
    $client = new MicrosoftStoreApiClient(msCredentials(), fn () => ['status' => 401, 'body' => '', 'json' => ['error' => 'invalid_client']]);
    $e = assertThrows(fn () => $client->accessToken(MicrosoftStoreApiClient::AUDIENCE_SERVICE), \RuntimeException::class, 'invalid_client');
    assertSame(IapRepository::RETRY_LATER, $e->getCode());

    $client = new MicrosoftStoreApiClient(msCredentials(), function (string $method, string $url): array {
        if (str_contains($url, 'login.microsoftonline.com')) {
            return ['status' => 200, 'body' => '', 'json' => ['access_token' => 't', 'expires_in' => 3599]];
        }
        return ['status' => 401, 'body' => '', 'json' => ['code' => 'AuthenticationTokenInvalid']];
    });
    $e = assertThrows(fn () => $client->querySubscriptions('key-1'), \RuntimeException::class, 'AuthenticationTokenInvalid');
    assertSame(0, $e->getCode(), 'Microsoft refusing the key is final');
});

test('microsoft: no notifications, nothing to acknowledge, no voided list', function () use ($msApp) {
    $adapter = msAdapter(msCredentials(), fn () => ['status' => 500, 'body' => '', 'json' => null], msKeys());
    assertThrows(fn () => $adapter->parseNotification($msApp, [], '{}', []), \RuntimeException::class, 'no purchase notifications');
    assertSame([], $adapter->listVoidedPurchases($msApp, 0));
    assertSame('microsoft', $adapter->storeId());
});
