<?php

namespace WHMCS\Module\Addon\VpnHoodIap\Stores\GalaxyStore;

use WHMCS\Module\Addon\VpnHoodIap\Http;
use WHMCS\Module\Addon\VpnHoodIap\IapRepository;
use WHMCS\Module\Addon\VpnHoodIap\Jwt;

if (!defined('WHMCS') && !defined('VPNHOODIAP_TEST')) {
    die('This file cannot be accessed directly');
}

/**
 * Samsung IAP's server APIs for one Galaxy Store app:
 * - the receipt (iap.samsungapps.com, no auth): a purchase ID's package, item, mode, state, acknowledgement and
 *   the obfuscated account id the app paid with;
 * - the Galaxy Store Developer API (devapi.samsungapps.com, the seller's service account): a subscription's status,
 *   and the acknowledgement of a purchase.
 *
 * The access token comes from a JWT the service account signs (RS256, at most 20 minutes, scope "publishing").
 * Samsung's token does not expire until revoked; it is cached per process all the same and minted again after a
 * 401. The HTTP transport is injectable for tests.
 */
class GalaxyStoreApiClient
{
    private const RECEIPT_URL = 'https://iap.samsungapps.com/iap/v6/receipt';
    private const DEVAPI = 'https://devapi.samsungapps.com';
    private const SCOPE = 'publishing';

    /** @var array{serviceAccountId:string, privateKey:string} */
    private array $serviceAccount;
    private string $packageName;
    /** @var callable(string,string,array,?string):array{status:int,body:string,json:?array} */
    private $http;

    /** @var array<string,string> access token per service account id */
    private static array $tokenCache = [];

    public function __construct(array $serviceAccount, string $packageName, ?callable $http = null)
    {
        foreach (['serviceAccountId', 'privateKey'] as $required) {
            if (empty($serviceAccount[$required]) || !is_string($serviceAccount[$required])) {
                throw new \RuntimeException("The Galaxy Store credentials are missing '$required'.");
            }
        }
        $this->serviceAccount = $serviceAccount;
        $this->packageName = $packageName;
        $this->http = $http ?? [Http::class, 'request'];
    }

    /** Build a client for an app row (decrypts the stored credentials). */
    public static function fromApp(array $app, IapRepository $repo): self
    {
        return new self(self::credentials($app, $repo), (string) $app['package_name']);
    }

    /**
     * The app row's credentials: {serviceAccountId, privateKey, iapPublicKey}, as Seller Portal's API Service page
     * gives them (the service account's ID and private key, and the IAP key's public key).
     */
    public static function credentials(array $app, IapRepository $repo): array
    {
        $credentials = json_decode($repo->decryptSecret((string) ($app['credentials'] ?? '')), true);
        if (!is_array($credentials)) {
            throw new \RuntimeException('The stored Galaxy Store credentials are not valid JSON.');
        }
        return $credentials;
    }

    // ------------------------------------------------------------- reads --

    /**
     * iap/v6/receipt — the purchase as Samsung recorded it. Its "status" is "success", "fail" or "cancel"
     * (a canceled transaction comes with its details); a purchase ID Samsung does not know answers "fail".
     */
    public function getReceipt(string $purchaseId): array
    {
        $response = ($this->http)('GET', self::RECEIPT_URL . '?purchaseID=' . rawurlencode($purchaseId), [], null);
        if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($response['json'])) {
            throw new \RuntimeException("Samsung's receipt API failed (HTTP {$response['status']}): "
                . substr($response['body'], 0, 300));
        }
        return $response['json'];
    }

    /** The subscription a purchase ID belongs to: its status, its first purchase, its end and its latest order. */
    public function getSubscription(string $purchaseId): array
    {
        return $this->call('GET', '/iap/seller/v6/applications/' . rawurlencode($this->packageName)
            . '/purchases/subscriptions/' . rawurlencode($purchaseId));
    }

    // ------------------------------------------------------- acknowledges --

    /**
     * Tells Samsung the subscription is delivered. Idempotent: a purchase already acknowledged is success, as the
     * pipeline repeats this at every refresh until Samsung has it. A refused call is success only where the receipt
     * says Samsung has the acknowledgement (its wording for "already done" is not a contract).
     */
    public function acknowledge(string $purchaseId): void
    {
        try {
            $answer = $this->call('PATCH', '/iap/v6/applications/' . rawurlencode($this->packageName)
                . '/purchases/' . rawurlencode($purchaseId), json_encode(['action' => 'acknowledge']));
            // Samsung's success is its code "0000"; any other answer is checked against the receipt
            if ((string) ($answer['code'] ?? '') === '0000') {
                return;
            }
            $failure = new \RuntimeException('Galaxy Store gave no success code for the acknowledgement.');
        } catch (\RuntimeException $e) {
            $failure = $e;
        }

        $receipt = $this->getReceipt($purchaseId);
        if (strtoupper((string) ($receipt['acknowledgeYN'] ?? 'N')) !== 'Y') {
            throw $failure;
        }
    }

    // ----------------------------------------------------------- plumbing --

    /** @return array decoded JSON body ([] for an empty 2xx answer) */
    private function call(string $method, string $path, ?string $body = null, bool $retried = false): array
    {
        $headers = [
            'Authorization'      => 'Bearer ' . $this->accessToken(),
            'service-account-id' => $this->serviceAccount['serviceAccountId'],
            'Content-Type'       => 'application/json',
        ];
        $response = ($this->http)($method, self::DEVAPI . $path, $headers, $body);

        // a token Samsung no longer takes (revoked, or the account's key replaced): mint a new one once
        if ($response['status'] === 401 && !$retried) {
            unset(self::$tokenCache[$this->serviceAccount['serviceAccountId']]);
            return $this->call($method, $path, $body, true);
        }

        $json = $response['json'] ?? [];
        if ($response['status'] < 200 || $response['status'] >= 300) {
            $reason = (string) ($json['message'] ?? $json['error']['message'] ?? substr($response['body'], 0, 300));
            throw new \RuntimeException("Galaxy Store API error (HTTP {$response['status']}): $reason");
        }

        // an answer that is not JSON is no answer: read as empty, a subscription's status would say it expired
        if (!is_array($response['json'] ?? null) && trim((string) $response['body']) !== '') {
            throw new \RuntimeException("Galaxy Store API answered with no JSON (HTTP {$response['status']}): "
                . substr((string) $response['body'], 0, 300));
        }

        // the IAP APIs answer 200 with a code of their own: "0000" is success
        if (isset($json['code']) && (string) $json['code'] !== '0000' && (string) $json['code'] !== '') {
            throw new \RuntimeException('Galaxy Store API error ' . $json['code'] . ': ' . (string) ($json['message'] ?? ''));
        }
        return $json;
    }

    private function accessToken(): string
    {
        $cacheKey = $this->serviceAccount['serviceAccountId'];
        if (isset(self::$tokenCache[$cacheKey])) {
            return self::$tokenCache[$cacheKey];
        }

        $now = time();
        $assertion = Jwt::signRs256([
            'iss'    => $this->serviceAccount['serviceAccountId'],
            'scopes' => [self::SCOPE],
            'iat'    => $now,
            'exp'    => $now + 1200, // Samsung's limit: 20 minutes
        ], self::pem($this->serviceAccount['privateKey'], 'PRIVATE KEY'));

        $response = ($this->http)('POST', self::DEVAPI . '/auth/accessToken', [
            'Authorization' => 'Bearer ' . $assertion,
            'Content-Type'  => 'application/json',
        ], null);
        $token = $response['json']['createdItem']['accessToken'] ?? null;
        if ($response['status'] !== 200 || empty($response['json']['ok']) || !is_string($token) || $token === '') {
            throw new \RuntimeException("Galaxy Store token exchange failed (HTTP {$response['status']}).");
        }
        return self::$tokenCache[$cacheKey] = $token;
    }

    /** Seller Portal shows its keys as bare base64 at times: wrap one in its PEM armor. */
    public static function pem(string $key, string $label): string
    {
        $key = trim($key);
        if (str_contains($key, '-----BEGIN')) {
            return $key;
        }
        return "-----BEGIN $label-----\n" . chunk_split(preg_replace('/\s+/', '', $key), 64, "\n") . "-----END $label-----\n";
    }
}
