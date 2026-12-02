<?php

namespace WHMCS\Module\Addon\VpnHoodIap\Stores\MicrosoftStore;

use WHMCS\Module\Addon\VpnHoodIap\Http;
use WHMCS\Module\Addon\VpnHoodIap\IapRepository;

if (!defined('WHMCS') && !defined('VPNHOODIAP_TEST')) {
    die('This file cannot be accessed directly');
}

/**
 * The Microsoft Store's purchase services, called as the publisher: Entra ID access tokens by client credentials,
 * the subscriptions of the person a Store ID key names, and the key's renewal.
 *
 * Microsoft hands the app no receipt. The app makes a purchase Store ID key instead, with a service ticket this
 * client mints (StoreContext.GetCustomerPurchaseIdAsync), and that key is the proof: a JWT Microsoft signed, naming
 * our Entra app and the account id the app passed. Only Microsoft's own services read it, so its claims are taken as
 * true once a call made with it succeeded.
 *
 * Credentials JSON stored on the app row, the Entra app whose client id Partner Center lists under the product's
 * Product collections and purchases:
 *   { "tenantId": "...", "clientId": "...", "clientSecret": "..." }
 */
class MicrosoftStoreApiClient
{
    /** The service's own calls: never handed to an app. */
    public const AUDIENCE_SERVICE = 'https://onestore.microsoft.com';
    /** The service ticket an app makes a purchase Store ID key with. */
    public const AUDIENCE_PURCHASE_KEY = 'https://onestore.microsoft.com/b2b/keys/create/purchase';

    public const CLAIM_USER_ID = 'http://schemas.microsoft.com/marketplace/2015/08/claims/key/userId';
    public const CLAIM_CLIENT_ID = 'http://schemas.microsoft.com/marketplace/2015/08/claims/key/clientId';

    private const PURCHASE_BASE = 'https://purchase.mp.microsoft.com';

    /** @var array{tenantId:string, clientId:string, clientSecret:string} */
    private array $credentials;
    /** @var callable(string,string,array,?string):array{status:int,body:string,json:?array} */
    private $http;
    /** @var array<string,array{token:string, expiresAt:int}> per client id and audience */
    private static array $tokenCache = [];

    public function __construct(array $credentials, ?callable $http = null)
    {
        foreach (['tenantId', 'clientId', 'clientSecret'] as $required) {
            if (empty($credentials[$required]) || !is_string($credentials[$required])) {
                throw new \RuntimeException("Microsoft Store credentials JSON is missing '$required'.");
            }
        }
        $this->credentials = $credentials;
        $this->http = $http ?? [Http::class, 'request'];
    }

    public static function fromApp(array $app, IapRepository $repo): self
    {
        $credentials = json_decode($repo->decryptSecret((string) ($app['credentials'] ?? '')), true);
        if (!is_array($credentials)) {
            throw new \RuntimeException('The stored Microsoft Store credentials are not valid JSON.');
        }
        return new self($credentials);
    }

    public function clientId(): string
    {
        return $this->credentials['clientId'];
    }

    /**
     * An Entra ID access token for one of the Store's audiences, cached until a minute before it expires (Microsoft
     * issues them for 60 minutes).
     *
     * @return array{token:string, expiresAt:int}
     */
    public function accessToken(string $audience): array
    {
        $cacheKey = $this->credentials['clientId'] . '|' . $audience;
        $cached = self::$tokenCache[$cacheKey] ?? null;
        if ($cached !== null && $cached['expiresAt'] > time() + 60) {
            return $cached;
        }

        $url = 'https://login.microsoftonline.com/' . rawurlencode($this->credentials['tenantId']) . '/oauth2/token';
        $body = http_build_query([
            'grant_type'    => 'client_credentials',
            'client_id'     => $this->credentials['clientId'],
            'client_secret' => $this->credentials['clientSecret'],
            'resource'      => $audience,
        ]);
        $response = $this->send($url, ['Content-Type' => 'application/x-www-form-urlencoded'], $body);
        $token = (string) ($response['json']['access_token'] ?? '');
        if ($response['status'] !== 200 || $token === '') {
            // the error's code and first line only: the body may echo the request
            $reason = (string) ($response['json']['error'] ?? '') . ' '
                . strtok((string) ($response['json']['error_description'] ?? ''), "\r\n");
            // our own credentials, never the customer's proof: a purchase checked with them waits, as for an outage
            throw new \RuntimeException("Entra ID refused the Store's token (HTTP {$response['status']}): " . trim($reason),
                IapRepository::RETRY_LATER);
        }

        $cached = ['token' => $token, 'expiresAt' => time() + (int) ($response['json']['expires_in'] ?? 3600)];
        self::$tokenCache[$cacheKey] = $cached;
        return $cached;
    }

    /**
     * Every subscription of the person the purchase key names, each page followed (recurrences/query).
     *
     * @return list<array<string,mixed>> the items: id, productId, skuId, recurrenceState, autoRenew, startTime,
     *         expirationTime, expirationTimeWithGrace, cancellationDate, isTrial, market, lastModified
     */
    public function querySubscriptions(string $purchaseKey): array
    {
        $items = [];
        $continuation = null;
        do {
            $payload = ['b2bKey' => $purchaseKey];
            if ($continuation !== null) {
                $payload['continuationToken'] = $continuation;
            }
            $json = $this->call('/v8.0/b2b/recurrences/query', $payload);
            foreach ((array) ($json['items'] ?? []) as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
            $next = $json['continuationToken'] ?? null;
            $continuation = is_string($next) && $next !== '' && $next !== $continuation ? $next : null;
        } while ($continuation !== null);
        return $items;
    }

    /**
     * A purchase key renewed for 30 more days. Microsoft promises a renewal only while the key lasts and may revoke
     * one before its end; a key it refuses is replaced only by one the app makes.
     */
    public function renewPurchaseKey(string $purchaseKey): string
    {
        $json = $this->call('/v6.0/b2b/keys/renew', [
            'serviceTicket' => $this->accessToken(self::AUDIENCE_SERVICE)['token'],
            'key'           => $purchaseKey,
        ], withBearer: false);
        $key = (string) ($json['key'] ?? '');
        if ($key === '') {
            throw new \RuntimeException('The Microsoft Store renewed no key.');
        }
        return $key;
    }

    /**
     * A Store ID key's claims, read without a signature check: the key is Microsoft's, which checks it on every
     * call, so these are trusted only after a call made with the key succeeded.
     */
    public static function keyClaims(string $key): array
    {
        $parts = explode('.', $key);
        if (count($parts) !== 3) {
            throw new \RuntimeException('Not a Store ID key.');
        }
        $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);
        if (!is_array($claims)) {
            throw new \RuntimeException('Not a Store ID key.');
        }
        return $claims;
    }

    // ----------------------------------------------------------- plumbing --

    private function call(string $path, array $payload, bool $withBearer = true): array
    {
        $headers = ['Content-Type' => 'application/json'];
        if ($withBearer) {
            $headers['Authorization'] = 'Bearer ' . $this->accessToken(self::AUDIENCE_SERVICE)['token'];
        }
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $response = $this->send(self::PURCHASE_BASE . $path, $headers, $body);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            $reason = (string) ($response['json']['code'] ?? $response['json']['error']['code'] ?? '')
                . ' ' . (string) ($response['json']['message'] ?? $response['json']['error']['message'] ?? '');
            throw new \RuntimeException("Microsoft Store API error (HTTP {$response['status']}): " . trim($reason),
                self::failureCode($response['status']));
        }
        return $response['json'] ?? [];
    }

    /** A POST; no answer at all is a failure worth retrying, as an outage is. */
    private function send(string $url, array $headers, string $body): array
    {
        try {
            return ($this->http)('POST', $url, $headers, $body);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException($e->getMessage(), IapRepository::RETRY_LATER, $e);
        }
    }

    /**
     * Microsoft's outage or throttling is IapRepository::RETRY_LATER, so a paid purchase whose proof could not be
     * checked yet is never called invalid; any other refusal of a call is final.
     */
    private static function failureCode(int $status): int
    {
        return $status === 429 || $status >= 500 ? IapRepository::RETRY_LATER : 0;
    }
}
