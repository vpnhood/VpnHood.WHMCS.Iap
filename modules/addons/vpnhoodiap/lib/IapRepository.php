<?php

namespace WHMCS\Module\Addon\VpnHoodIap;

use WHMCS\Database\Capsule;

if (!defined('WHMCS') && !defined('VPNHOODIAP_TEST')) {
    die('This file cannot be accessed directly');
}

/**
 * Data access for the mod_vpnhood_iap_* tables plus addon settings and secrets.
 *
 * Write rule (house rule shared with vpnhoodpartnerhub): orders/invoices/services are
 * only ever touched through localAPI (by the provisioning services, not here); Capsule
 * writes are restricted to this module's own tables. WHMCS core tables are read-only.
 */
class IapRepository
{
    /**
     * Store ids an app row may carry. `web` is the odd one and deliberate: a direct-download
     * build (our own site, a sideloaded APK) belongs to no store, but its package still has to
     * be registered here or sign-in answers `unknown_app`. Such a row holds no credentials and
     * no adapter, so it can never validate a purchase or receive a webhook — registration, and
     * nothing else. It is an install-side label only: `web` is never a storeId on the wire.
     */
    public const STORES = ['googleplay', 'appstore', 'galaxystore', 'microsoft', 'web'];
    public const MODULE = 'vpnhoodiap';

    /** @throws \RuntimeException when the store id is unknown */
    public static function assertStore(string $store): string
    {
        if (!in_array($store, self::STORES, true)) {
            throw new \RuntimeException("Unknown store: $store");
        }
        return $store;
    }

    /**
     * Whether the addon is activated on this install. The public endpoints fail closed
     * (404) when it is not — shipped-but-unactivated code must expose nothing.
     */
    public static function isModuleActive(): bool
    {
        return Capsule::table('tbladdonmodules')
            ->where('module', self::MODULE)
            ->exists();
    }

    /** The exception code of work to retry later: the store's redelivery (webhook 503) or the nightly run. */
    public const RETRY_LATER = 4290;

    /**
     * A purchase's lifecycle lock, a database named lock on (store, purchase key), held by everything
     * that changes which charge and which service a purchase has, or books its money: redeeming it
     * (EntitlementService), renewing it (RenewalService), ending its entitlement and booking its
     * refunds (RefundService). Re-entrant on MariaDB and MySQL 5.7+, so a renewal's re-provisioning
     * redeem nests in it.
     */
    public static function purchaseLockName(string $store, string $purchaseKey): string
    {
        return 'vpnhoodiap.' . $store . '.' . sha1($purchaseKey);
    }

    /**
     * Runs $work holding the purchase's lifecycle lock. Throws RETRY_LATER when it is not free within
     * $timeout seconds: the work is retried by the store's redelivery or the nightly run.
     */
    public static function withPurchaseLock(string $store, string $purchaseKey, callable $work, int $timeout = 30): mixed
    {
        $name = self::purchaseLockName($store, $purchaseKey);
        if ((int) (Capsule::select('SELECT GET_LOCK(?, ?) AS l', [$name, $timeout])[0]->l ?? 0) !== 1) {
            throw new \RuntimeException('This purchase is being processed elsewhere: try again later.', self::RETRY_LATER);
        }
        try {
            return $work();
        } finally {
            try {
                Capsule::select('SELECT RELEASE_LOCK(?)', [$name]);
            } catch (\Throwable) {
                // the lock ends with the connection anyway
            }
        }
    }

    /**
     * Runs $work holding the lock of an address, so the requests that attach app accounts to the
     * WHMCS account behind it (a purchase, a sign-in) decide one at a time. Throws RETRY_LATER when
     * it is not free within $timeout seconds.
     */
    public static function withAddressLock(string $email, callable $work, int $timeout = 30): mixed
    {
        $name = 'vpnhoodiap.address.' . sha1(mb_strtolower(trim($email), 'UTF-8'));
        if ((int) (Capsule::select('SELECT GET_LOCK(?, ?) AS l', [$name, $timeout])[0]->l ?? 0) !== 1) {
            throw new \RuntimeException('Another request is settling this account: try again later.', self::RETRY_LATER);
        }
        try {
            return $work();
        } finally {
            try {
                Capsule::select('SELECT RELEASE_LOCK(?)', [$name]);
            } catch (\Throwable) {
                // the lock ends with the connection anyway
            }
        }
    }

    /**
     * The one comparison of two addresses: case-blind, otherwise exact. A plus-tag, an accent or
     * any other difference makes another address; the database's collation, which may fold
     * accents, only ever narrows the candidates this decides between.
     */
    public static function sameAddress(string $a, string $b): bool
    {
        return mb_strtolower(trim($a), 'UTF-8') === mb_strtolower(trim($b), 'UTF-8');
    }

    /** Read one addon setting (tbladdonmodules), '' when unset. */
    public function setting(string $name): string
    {
        $value = Capsule::table('tbladdonmodules')
            ->where('module', self::MODULE)
            ->where('setting', $name)
            ->value('value');
        return $value === null ? '' : (string) $value;
    }

    // -- secrets ------------------------------------------------------------

    /** Encrypt a secret for storage via WHMCS's own mechanism. */
    public function encryptSecret(string $plain): string
    {
        $result = localAPI('EncryptPassword', ['password2' => $plain]);
        $encrypted = (string) ($result['password'] ?? '');
        if ($encrypted === '') {
            throw new \RuntimeException('Could not encrypt the credential.');
        }
        return $encrypted;
    }

    /**
     * Decrypt a stored secret, tolerating plaintext storage. DecryptPassword does not fail
     * on a value that was never encrypted — it returns binary garbage, so the decrypted
     * value is only trusted when printable. (Ported from VpnHood.WHMCS.Partner HubClient.)
     */
    public function decryptSecret(string $value): string
    {
        if ($value === '') {
            return '';
        }
        try {
            $result = localAPI('DecryptPassword', ['password2' => $value]);
            // WHMCS HTML-escapes API output, credentials included: a JSON secret comes
            // back with &quot; for every quote and fails to parse. Undo it — a real
            // secret never contains literal HTML entities, a JSON one cannot.
            $plain = html_entity_decode((string) ($result['password'] ?? ''), ENT_QUOTES | ENT_HTML5);
            if ($plain !== '' && !preg_match('/[^\x20-\x7E\r\n\t]/', $plain)) {
                return $plain;
            }
        } catch (\Throwable $e) {
            // fall back to the raw value below
        }
        return $value;
    }

    // -- apps ---------------------------------------------------------------

    /** @return array<int,array> */
    public function allApps(): array
    {
        return Capsule::table('mod_vpnhood_iap_apps')->orderBy('id')->get()
            ->map(fn ($row) => (array) $row)->all();
    }

    public function getApp(int $id): ?array
    {
        $row = Capsule::table('mod_vpnhood_iap_apps')->find($id);
        return $row === null ? null : (array) $row;
    }

    public function findAppByWebhookToken(string $store, string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        $row = Capsule::table('mod_vpnhood_iap_apps')
            ->where('store', $store)
            ->where('webhook_token', $token)
            ->where('status', 'active')
            ->first();
        return $row === null ? null : (array) $row;
    }

    public function findAppByPackageName(string $store, string $packageName): ?array
    {
        $row = Capsule::table('mod_vpnhood_iap_apps')
            ->where('store', $store)
            ->where('package_name', $packageName)
            ->where('status', 'active')
            ->first();
        return $row === null ? null : (array) $row;
    }

    /**
     * Sign-in requests carry only the package/bundle name (the store is not
     * known yet at sign-in time); package names are unique across stores in
     * practice, and the unique (store, package_name) index bounds this to one
     * row per store.
     */
    public function findAppByPackageAnyStore(string $packageName): ?array
    {
        $row = Capsule::table('mod_vpnhood_iap_apps')
            ->where('package_name', $packageName)
            ->where('status', 'active')
            ->orderBy('id')
            ->first();
        return $row === null ? null : (array) $row;
    }

    public function createApp(array $data): array
    {
        $data = $this->withAppBrand($data);
        $data['webhook_token'] = bin2hex(random_bytes(24));
        $data['created_at'] = date('Y-m-d H:i:s');
        $data['updated_at'] = $data['created_at'];
        $id = Capsule::table('mod_vpnhood_iap_apps')->insertGetId($data);
        $app = $this->getApp((int) $id);
        if ($app === null) {
            throw new \RuntimeException('App row disappeared right after insert.');
        }
        return $app;
    }

    public function updateApp(int $id, array $data): void
    {
        $data = $this->withAppBrand($data);
        $data['updated_at'] = date('Y-m-d H:i:s');
        Capsule::table('mod_vpnhood_iap_apps')->where('id', $id)->update($data);
    }

    private function withAppBrand(array $data): array
    {
        if (!array_key_exists('brand_id', $data)) {
            return $data;
        }
        $brandId = trim((string) $data['brand_id']);
        if ($brandId !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $brandId)) {
            throw new \RuntimeException('Enter a valid VpnHood brand ID.');
        }
        if ($brandId !== '' && !$this->supportsPurchaseBrandBinding()) {
            throw new \RuntimeException('The database must have the purchase brand column before a brand can be saved.');
        }
        if (Capsule::schema()->hasColumn('mod_vpnhood_iap_apps', 'brand_id')) {
            $data['brand_id'] = $brandId === '' ? null : $brandId;
        } elseif ($brandId === '') {
            unset($data['brand_id']);
        } else {
            throw new \RuntimeException('The database must have the app brand column before a brand can be saved.');
        }
        return $data;
    }

    public function supportsPurchaseBrandBinding(): bool
    {
        return Capsule::schema()->hasColumn('mod_vpnhood_iap_purchases', 'brand_binding');
    }

    /** Removes the app and its catalog mappings. Purchase history is deliberately kept. */
    public function deleteApp(int $id): void
    {
        Capsule::table('mod_vpnhood_iap_products')->where('app_id', $id)->delete();
        Capsule::table('mod_vpnhood_iap_apps')->where('id', $id)->delete();
    }

    /** Public webhook URL for an app row (secret path token included). */
    public function webhookUrl(array $app): string
    {
        return $this->systemUrl() . '/modules/addons/vpnhoodiap/webhook.php?store='
            . rawurlencode((string) $app['store']) . '&t=' . rawurlencode((string) $app['webhook_token']);
    }

    /** Base URL of the Portal API — what an app is configured to talk to. */
    public function portalApiUrl(): string
    {
        return $this->systemUrl() . '/modules/addons/vpnhoodiap/api.php';
    }

    private function systemUrl(): string
    {
        return rtrim((string) Capsule::table('tblconfiguration')
            ->where('setting', 'SystemURL')->value('value'), '/');
    }

    /**
     * The portal's host, used as the restore-credential relying-party id. One
     * value per install, stable across requests — derived from SystemURL, never
     * from request headers, so a spoofed Host can not mint a parallel rp.
     */
    public function portalHost(): string
    {
        $host = parse_url($this->systemUrl(), PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            throw new \RuntimeException('SystemURL carries no host.');
        }
        return strtolower($host);
    }

    /** SystemURL without a trailing slash — the base every portal link hangs off. */
    public function portalBaseUrl(): string
    {
        return rtrim($this->systemUrl(), '/');
    }

    // -- catalog ------------------------------------------------------------

    /** @return array<int,array> joined with app + product names for the admin UI */
    public function allProductMappings(): array
    {
        return Capsule::table('mod_vpnhood_iap_products as m')
            ->leftJoin('mod_vpnhood_iap_apps as a', 'a.id', '=', 'm.app_id')
            ->leftJoin('tblproducts as p', 'p.id', '=', 'm.whmcs_product_id')
            ->orderBy('m.id')
            ->get(['m.*', 'a.package_name', 'a.store', 'p.name as product_name', 'p.id as product_id',
                'p.servertype as servertype', 'p.configoption2 as configoption2', 'p.configoption6 as configoption6'])
            ->map(fn ($row) => (array) $row)->all();
    }

    /**
     * Only an explicit product brand can match an explicitly branded app. Empty settings retain
     * the legacy behavior. Other providers have no VpnHood brand contract.
     */
    public static function matchesProductBrand(?string $appBrand, array $product): bool
    {
        $appBrand = trim((string) $appBrand);
        $productBrand = match ($product['servertype'] ?? '') {
            'vpnhoodpartner' => trim((string) ($product['configoption2'] ?? '')),
            'vpnhoodstore' => trim((string) ($product['configoption6'] ?? '')),
            default => '',
        };
        return $appBrand === $productBrand;
    }

    public function productBrandError(?string $appBrand, int $productId): ?string
    {
        $product = Capsule::table('tblproducts')->where('id', $productId)->first(['servertype', 'configoption2', 'configoption6']);
        if ($product === null) {
            return 'That WHMCS product no longer exists.';
        }
        return self::matchesProductBrand($appBrand, (array) $product)
            ? null : 'The app and the WHMCS product must use the same brand.';
    }

    private function assertBindable(int $appId, int $productId): void
    {
        $app = $this->getApp($appId);
        if ($app === null) {
            throw new \RuntimeException('That app no longer exists.');
        }
        $error = $this->productBrandError($app['brand_id'] ?? null, $productId);
        if ($error !== null) {
            throw new \RuntimeException($error);
        }
    }

    public function addProductMapping(array $data): void
    {
        $this->assertBindable((int) $data['app_id'], (int) $data['whmcs_product_id']);
        $exists = Capsule::table('mod_vpnhood_iap_products')
            ->where('app_id', $data['app_id'])
            ->where('store_product_id', $data['store_product_id'])
            ->where('store_base_plan_id', $data['store_base_plan_id'] ?? '')
            ->exists();
        if ($exists) {
            throw new \RuntimeException('That store product is already mapped for this app.');
        }
        Capsule::table('mod_vpnhood_iap_products')->insert($data);
    }

    public function deleteProductMapping(int $id): void
    {
        Capsule::table('mod_vpnhood_iap_products')->where('id', $id)->delete();
    }

    /** Flip whether the app offers this plan; redemption is untouched either way. */
    public function setProductSellable(int $id, bool $sellable): void
    {
        if ($sellable) {
            $mapping = Capsule::table('mod_vpnhood_iap_products')->find($id);
            if ($mapping !== null) {
                $this->assertBindable((int) $mapping->app_id, (int) $mapping->whmcs_product_id);
            }
        }
        Capsule::table('mod_vpnhood_iap_products')->where('id', $id)
            ->update(['sellable' => $sellable ? 1 : 0]);
    }

    /**
     * The distinct product ids one app OFFERS for sale: enabled AND sellable rows.
     * A redemption-only row (sellable=0, e.g. a retired legacy SKU whose buyers
     * still renew) keeps mapping purchases via findMapping but never appears here.
     */
    public function sellableProductIds(int $appId): array
    {
        return array_values(array_unique(array_column($this->findSellableMappings($appId), 'store_product_id')));
    }

    /** The sellable rows themselves, shortest cycle first — the plans-page order. */
    public function findSellableMappings(int $appId): array
    {
        $app = $this->getApp($appId);
        if ($app === null) {
            return [];
        }
        return Capsule::table('mod_vpnhood_iap_products as m')
            ->join('tblproducts as p', 'p.id', '=', 'm.whmcs_product_id')
            ->where('m.app_id', $appId)
            ->where('m.enabled', 1)
            ->where('m.sellable', 1)
            ->orderBy('m.billing_cycle_months')
            ->get(['m.*', 'p.servertype', 'p.configoption2', 'p.configoption6'])
            ->map(fn ($row) => (array) $row)
            ->filter(fn ($row) => self::matchesProductBrand($app['brand_id'] ?? null, $row))
            ->values()->all();
    }

    // -- pricing (read-only core access, the same rows the cart bills from) --

    /** The install's default currency (id + code + the display prefix the cart itself shows). */
    public function defaultCurrency(): array
    {
        $row = Capsule::table('tblcurrencies')->where('default', 1)->first(['id', 'code', 'prefix'])
            ?? Capsule::table('tblcurrencies')->orderBy('id')->first(['id', 'code', 'prefix']);
        if ($row === null) {
            throw new \RuntimeException('WHMCS has no currencies configured.');
        }
        return ['id' => (int) $row->id, 'code' => (string) $row->code, 'prefix' => (string) $row->prefix];
    }

    /** The locked currency of one client, or null when client or currency is gone. */
    public function clientCurrency(int $clientId): ?array
    {
        $currencyId = Capsule::table('tblclients')->where('id', $clientId)->value('currency');
        if ($currencyId === null) {
            return null;
        }
        $row = Capsule::table('tblcurrencies')->where('id', (int) $currencyId)->first(['id', 'code', 'prefix']);
        return $row === null ? null
            : ['id' => (int) $row->id, 'code' => (string) $row->code, 'prefix' => (string) $row->prefix];
    }

    /**
     * One product's recurring price for one cycle in one currency, or null when
     * that cycle is disabled there (WHMCS stores -1) or simply unpriced. The
     * column name comes from PlanService's fixed cycle table, never from input.
     */
    public function productPrice(int $productId, string $cycleColumn, int $currencyId): ?string
    {
        $row = Capsule::table('tblpricing')
            ->where('type', 'product')
            ->where('relid', $productId)
            ->where('currency', $currencyId)
            ->first([$cycleColumn]);
        $value = $row?->{$cycleColumn};
        if ($value === null || (float) $value < 0) {
            return null;
        }
        return number_format((float) $value, 2, '.', '');
    }

    /**
     * The order a purchase's code was just delivered on, recorded before anything else can fail: a
     * retry after a crash finds the live service and retires it once its own delivery succeeds
     * (EntitlementService), so one purchase never keeps two codes. The status stays the caller's.
     */
    public function recordPurchaseDelivery(int $purchaseId, int $orderId, int $serviceId): void
    {
        Capsule::table('mod_vpnhood_iap_purchases')->where('id', $purchaseId)->update([
            'service_id'     => $serviceId,
            'whmcs_order_id' => $orderId,
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);
    }

    /** The enabled mapping of one app + store SKU, if any (the catalog's unique key allows one row per SKU). */
    public function findMapping(int $appId, string $storeProductId, string $basePlanId): ?array
    {
        $row = Capsule::table('mod_vpnhood_iap_products')
            ->where('app_id', $appId)
            ->where('store_product_id', $storeProductId)
            ->where('store_base_plan_id', $basePlanId)
            ->where('enabled', 1)
            ->first();
        return $row === null ? null : (array) $row;
    }

    /** WHMCS products for the admin dropdown (read-only core access). */
    public function whmcsProducts(): array
    {
        return Capsule::table('tblproducts')->orderBy('id')
            ->get(['id', 'name', 'paytype'])->map(fn ($row) => (array) $row)->all();
    }

    /**
     * The provisioned service's recurrence as an ISO-8601 duration ('P1M', 'P1Y', …),
     * or null for a one-off or unrecognised cycle.
     *
     * Read from the service WHMCS actually created rather than from the store: that
     * service is what the order was placed against, and it spares the entitlement
     * endpoints a round trip to the store API. The duration form keeps a WHMCS cycle
     * name off the wire, and it is already the vocabulary the app speaks for store
     * plan periods.
     */
    public static function billingPeriodForService(int $serviceId): ?string
    {
        $cycle = (string) Capsule::table('tblhosting')->where('id', $serviceId)->value('billingcycle');
        return [
            'Monthly'       => 'P1M',
            'Quarterly'     => 'P3M',
            'Semi-Annually' => 'P6M',
            'Annually'      => 'P1Y',
            'Biennially'    => 'P2Y',
            'Triennially'   => 'P3Y',
        ][$cycle] ?? null;
    }

    // -- users --------------------------------------------------------------

    /** RFC 4122 v4 UUID — the external_uid format (Apple appAccountToken requires UUID). */
    public static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public function getUser(int $id): ?array
    {
        $row = Capsule::table('mod_vpnhood_iap_users')->find($id);
        return $row === null ? null : (array) $row;
    }

    public function getUserByExternalUid(string $externalUid): ?array
    {
        $row = Capsule::table('mod_vpnhood_iap_users')->where('external_uid', $externalUid)->first();
        return $row === null ? null : (array) $row;
    }

    /**
     * The app account bound to a WHMCS client, the oldest if several are. A client-area page
     * finds the person's app account this way, never by the account row's email: that one is
     * a contact snapshot, and an address a WHMCS login carries proves nothing until confirmed.
     */
    public function findUserByClient(int $clientId): ?array
    {
        $row = Capsule::table('mod_vpnhood_iap_users')->where('client_id', $clientId)->orderBy('id')->first();
        return $row === null ? null : (array) $row;
    }

    /**
     * Accounts whose SIGN-IN METHODS currently report this address, oldest first.
     * Resolution matches against these, never against the account row's own email:
     * that one is a contact snapshot, and a snapshot goes stale — an address the
     * owner abandoned (and an employer may since have handed to someone else) must
     * stop opening the account the moment no sign-in method carries it any more.
     */
    public function findUsersByIdentityEmail(string $email): array
    {
        $userIds = [];
        $identities = Capsule::table('mod_vpnhood_iap_identities')
            ->where('email', self::normalizeEmail($email))
            ->get(['user_id', 'provider', 'provider_subject', 'email']);
        foreach ($identities as $identity) {
            if (!self::sameAddress((string) $identity->email, $email)) {
                continue;
            }
            if ($identity->provider === 'whmcs'
                && !$this->passwordSignInHolds((int) $identity->provider_subject, (int) $identity->user_id, $email)) {
                continue;
            }
            $userIds[(int) $identity->user_id] = true;
        }
        $userIds = array_keys($userIds);
        if ($userIds === []) {
            return [];
        }
        return Capsule::table('mod_vpnhood_iap_users')
            ->whereIn('id', $userIds)
            ->orderBy('id')
            ->get()->map(fn ($row) => (array) $row)->all();
    }

    /**
     * A password sign-in speaks for its address only while its WHMCS login still signs in with that
     * address and owns the account's client: a login that moved to another address, or an account
     * that is no longer on its client, says nothing more about who owns the mailbox.
     */
    private function passwordSignInHolds(int $loginId, int $userId, string $email): bool
    {
        $loginEmail = Capsule::table('tblusers')->where('id', $loginId)->value('email');
        if ($loginEmail === null || !self::sameAddress((string) $loginEmail, $email)) {
            return false;
        }
        $clientId = Capsule::table('mod_vpnhood_iap_users')->where('id', $userId)->value('client_id');

        return $clientId !== null && Capsule::table('tblusers_clients')
            ->where('auth_user_id', $loginId)->where('client_id', (int) $clientId)->where('owner', 1)->exists();
    }

    /**
     * Read a WHMCS service property (the hidden per-product custom-field
     * mechanism serviceProperties uses) for ANY service — module code can only
     * reach its own service's properties through the model, and the account/key
     * features need to read other services'. Read-only, ever.
     */
    public static function serviceProperty(int $serviceId, string $name): ?string
    {
        $row = Capsule::table('tblcustomfieldsvalues as v')
            ->join('tblcustomfields as f', 'f.id', '=', 'v.fieldid')
            ->where('v.relid', $serviceId)
            ->where('f.type', 'product')
            ->whereRaw("LOWER(SUBSTRING_INDEX(f.fieldname, '|', 1)) = ?", [strtolower($name)])
            ->first(['v.value']);
        $value = $row?->value;
        return $value === null || $value === '' ? null : (string) $value;
    }

    /**
     * The one canonical hash of an access code (claim-by-code lookups). The hub
     * stores only this — never the code — so its "codes are not persisted"
     * stance survives the feature; a hash opens nothing.
     */
    public static function codeHash(string $accessCode): string
    {
        return hash('sha256', trim($accessCode));
    }

    /**
     * An access code's SHAPE, and nothing about whether it exists — the same rule the apps apply
     * before they send one (AccessCodeUtils): separators are ignored, version 1 is 20 digits, and
     * the second digit is a checksum over the other eighteen.
     *
     * Shape is not validity. The portal must never be an authority on whether a code works — that
     * is the access server's answer, given at use time — but it must not store a string the
     * access server could not possibly accept, and the slot column is 64 characters wide.
     *
     * @return string|null the normalized code, or null when the string is not one
     */
    public static function normalizeAccessCode(string $accessCode): ?string
    {
        // separators are decoration; the app strips them the same way before validating
        $code = preg_replace('/[^a-zA-Z0-9]/', '', trim($accessCode)) ?? '';
        if (strlen($code) !== 20 || !ctype_alnum($code)) {
            return null;
        }
        // version 1, then one checksum DIGIT, then eighteen alphanumerics. The random part is not
        // digits-only — AccessCodeUtils sums character codes, so letters are legal there and a
        // stricter rule here would refuse codes the apps accept.
        if ($code[0] !== '1' || !ctype_digit($code[1])) {
            return null;
        }
        return (int) $code[1] === self::accessCodeChecksum(substr($code, 2)) ? $code : null;
    }

    /** Sum the character codes, then fold to one digit — AccessCodeUtils.CalculateChecksum. */
    private static function accessCodeChecksum(string $input): int
    {
        $sum = 0;
        for ($i = 0, $len = strlen($input); $i < $len; $i++) {
            $sum += ord($input[$i]);
        }
        while ($sum >= 10) {
            $sum = array_sum(str_split((string) $sum));
        }
        return $sum;
    }

    /** Case and surrounding space never distinguish two people. */
    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * Resolve a verified sign-in to THE account — the person — creating it when new.
     *
     *   1. A known identity (provider, subject) always wins. This is what keeps an
     *      account stable when the provider changes its email address.
     *   2. A NEW identity joins an existing account only when its verified email
     *      matches an address one of that account's sign-in methods CURRENTLY
     *      reports: Google today, Apple or a password login tomorrow, same address,
     *      same account, same external_uid — so a purchase made under one provider
     *      is still bound (the stores echo external_uid back) after signing in with
     *      another. Matching is against the identities, never the account row's
     *      email: that is a contact snapshot, and a stale snapshot is how a
     *      recycled work address would open its previous owner's account. Only
     *      safe because the caller has already rejected sign-ins the provider did
     *      not mark email_verified — an unverified address would let anyone claim
     *      someone else's account by naming it. The owner is told whenever a
     *      sign-in method is added: a silent join is what turns a mistaken or
     *      hostile link into a quiet takeover.
     *   3. An address that several accounts currently answer to joins NONE of
     *      them (split accounts from the pre-email era): guessing would hand one
     *      person's purchases to another. A fresh account is created and the
     *      collision reported loudly; merging is a human decision.
     *   4. Otherwise this is a new person: account + first linked identity.
     *
     * The account row's email mirrors the most recent sign-in, like
     * provider/provider_subject — contact and display only, never resolution.
     */
    public function findOrCreateUser(string $provider, string $subject, string $email, bool $emailVerifiedClaim, ?string $displayName): array
    {
        $now = date('Y-m-d H:i:s');
        $email = self::normalizeEmail($email);
        $displayName = trim((string) $displayName) === '' ? null : trim((string) $displayName);

        // -- 1. known identity
        $identity = Capsule::table('mod_vpnhood_iap_identities')
            ->where('provider', $provider)
            ->where('provider_subject', $subject)
            ->first();
        if ($identity !== null) {
            $user = $this->getUser((int) $identity->user_id);
            if ($user === null) {
                throw new \RuntimeException("Identity #{$identity->id} points at a missing user row.");
            }
            if ((string) $identity->email !== $email) {
                Capsule::table('mod_vpnhood_iap_identities')
                    ->where('id', $identity->id)
                    ->update(['email' => $email, 'updated_at' => $now]);
            }
            return $this->recordSignIn($user, $provider, $subject, $email, $emailVerifiedClaim, $displayName, $now);
        }

        // -- 2. new identity, address currently reported by exactly one account
        $candidates = $this->findUsersByIdentityEmail($email);
        if (count($candidates) === 1) {
            $user = $candidates[0];
            $this->linkIdentity((int) $user['id'], $provider, $subject, $email, $now);
            $this->notifyNewSignInMethod($user, $provider);
            return $this->recordSignIn($user, $provider, $subject, $email, $emailVerifiedClaim, $displayName, $now);
        }

        // -- 3. several accounts answer to this address: join none, say so loudly
        if (count($candidates) > 1) {
            $ids = implode(', #', array_map(fn ($candidate) => $candidate['id'], $candidates));
            $this->alert("vpnhoodiap: sign-in address {$email} is currently reported by the sign-in methods of "
                . count($candidates) . " accounts (#{$ids}); linked none — a new account was created. Merge by hand.");
        }

        // -- 4. new person
        return $this->createUserWithIdentity($provider, $subject, $email, $emailVerifiedClaim, $displayName, null, $now);
    }

    /**
     * Join-only resolution for the password grant (lifecycle: that grant never
     * creates an account — this method only ever finds one that exists):
     *
     *   1. the account already carrying this 'whmcs' identity;
     *   2. the ONE account bound to a client this login owns — ownership of the
     *      client is a stronger proof than any email match;
     *   3. the ONE account whose sign-in methods currently report this email —
     *      only when WHMCS itself verified the address (`$emailVerified`); an
     *      unverified address must never join, or squatting a victim's email in
     *      a WHMCS signup would open their app account.
     *
     * Ambiguity on the email (rule 3 of findOrCreateUser) joins none and falls
     * through to null; ambiguity on the CLIENT link throws, because the caller
     * must refuse rather than guess or create a further account on that client.
     *
     * @param array<int,int> $ownedClientIds
     * @param ?callable $vet called with the account found, before it is joined or recorded; it refuses by throwing
     * @return ?array the account, or null when nothing matches
     * @throws \RuntimeException when several accounts sit on this login's own clients
     */
    public function findUserForWhmcsSignIn(string $subject, array $ownedClientIds, string $email, bool $emailVerified, ?string $displayName, ?callable $vet = null): ?array
    {
        $now = date('Y-m-d H:i:s');
        $email = self::normalizeEmail($email);
        $displayName = trim((string) $displayName) === '' ? null : trim((string) $displayName);
        $provider = 'whmcs';

        // -- 1. known identity
        $identity = Capsule::table('mod_vpnhood_iap_identities')
            ->where('provider', $provider)
            ->where('provider_subject', $subject)
            ->first();
        if ($identity !== null) {
            $user = $this->getUser((int) $identity->user_id);
            if ($user === null) {
                throw new \RuntimeException("Identity #{$identity->id} points at a missing user row.");
            }
            if ($vet !== null) {
                $vet($user);
            }
            if ((string) $identity->email !== $email) {
                Capsule::table('mod_vpnhood_iap_identities')
                    ->where('id', $identity->id)
                    ->update(['email' => $email, 'updated_at' => $now]);
            }
            return $this->recordSignIn($user, $provider, $subject, $email, $emailVerified, $displayName, $now);
        }

        // -- 2. the account bound to a client this login owns
        if ($ownedClientIds !== []) {
            $rows = Capsule::table('mod_vpnhood_iap_users')
                ->whereIn('client_id', $ownedClientIds)
                ->get();
            if (count($rows) === 1) {
                $user = (array) $rows->first();
                if ($vet !== null) {
                    $vet($user);
                }
                $this->linkIdentity((int) $user['id'], $provider, $subject, $email, $now);
                $this->notifyNewSignInMethod($user, $provider);
                return $this->recordSignIn($user, $provider, $subject, $email, $emailVerified, $displayName, $now);
            }
            if (count($rows) > 1) {
                $ids = implode(', #', $rows->pluck('id')->all());
                $this->alert("vpnhoodiap: WHMCS user {$subject} ({$email}) signed in with a password, but "
                    . count($rows) . " app accounts (#{$ids}) sit on clients that login owns; refused — merge by hand.");
                throw new \RuntimeException('Several app accounts on this login\'s own clients.');
            }
        }

        // -- 3. verified-email join, same rules as findOrCreateUser but never creating
        if ($emailVerified) {
            $candidates = $this->findUsersByIdentityEmail($email);
            if (count($candidates) === 1) {
                $user = $candidates[0];
                if ($vet !== null) {
                    $vet($user);
                }
                $this->linkIdentity((int) $user['id'], $provider, $subject, $email, $now);
                $this->notifyNewSignInMethod($user, $provider);
                return $this->recordSignIn($user, $provider, $subject, $email, $emailVerified, $displayName, $now);
            }
            if (count($candidates) > 1) {
                $ids = implode(', #', array_map(fn ($candidate) => $candidate['id'], $candidates));
                $this->alert("vpnhoodiap: password sign-in address {$email} is currently reported by the "
                    . 'sign-in methods of ' . count($candidates) . " accounts (#{$ids}); joined none. Merge by hand.");
            }
        }
        return null;
    }

    /**
     * The app-side row for an EXISTING WHMCS client, for the password grant's
     * pure-web-customer case: bound to the client from birth, so this is not a
     * new account — the client is the account, this row is its handle here.
     */
    public function createUserForWhmcsClient(string $subject, string $email, bool $emailVerified, ?string $displayName, int $clientId): array
    {
        $now = date('Y-m-d H:i:s');
        $email = self::normalizeEmail($email);
        $displayName = trim((string) $displayName) === '' ? null : trim((string) $displayName);
        return $this->createUserWithIdentity('whmcs', $subject, $email, $emailVerified, $displayName, $clientId, $now);
    }

    /** Account row + first linked identity, with the concurrent-race handling both creators need. */
    private function createUserWithIdentity(string $provider, string $subject, string $email, bool $emailVerifiedClaim, ?string $displayName, ?int $clientId, string $now): array
    {
        $id = (int) Capsule::table('mod_vpnhood_iap_users')->insertGetId([
            'provider'             => $provider,
            'provider_subject'     => $subject,
            'email'                => $email,
            'display_name'         => $displayName,
            'email_verified_claim' => $emailVerifiedClaim ? 1 : 0,
            'client_id'            => $clientId,
            'external_uid'         => self::uuidV4(),
            'created_at'           => $now,
            'updated_at'           => $now,
        ]);
        if (!$this->linkIdentity($id, $provider, $subject, $email, $now)) {
            // lost a concurrent race for this same identity: the winner's account is
            // the account. Drop the row just created for nothing and use theirs.
            Capsule::table('mod_vpnhood_iap_users')->where('id', $id)->delete();
            $identity = Capsule::table('mod_vpnhood_iap_identities')
                ->where('provider', $provider)
                ->where('provider_subject', $subject)
                ->first();
            $user = $identity === null ? null : $this->getUser((int) $identity->user_id);
            if ($user === null) {
                throw new \RuntimeException('Lost the identity race but the winning identity is gone.');
            }
            return $this->recordSignIn($user, $provider, $subject, $email, $emailVerifiedClaim, $displayName, $now);
        }
        $user = $this->getUser($id);
        if ($user === null) {
            throw new \RuntimeException('User row disappeared right after insert.');
        }
        return $user;
    }

    /** Mirror the sign-in onto the account row (contact and display only — never resolution). */
    private function recordSignIn(array $user, string $provider, string $subject, string $email, bool $emailVerifiedClaim, ?string $displayName, string $now): array
    {
        $update = [];
        if ($user['provider'] !== $provider || $user['provider_subject'] !== $subject) {
            $update = ['provider' => $provider, 'provider_subject' => $subject];
        }
        // keep the contact address at the one the person actually signs in with, so
        // notices reach a live mailbox instead of a years-old snapshot
        if ((string) $user['email'] !== $email) {
            $update['email'] = $email;
        }
        if ((bool) $user['email_verified_claim'] !== $emailVerifiedClaim) {
            $update['email_verified_claim'] = $emailVerifiedClaim ? 1 : 0;
        }
        // the IdP is the source of truth for the person's name; a sign-in that
        // carries none (Apple after the first) leaves the last known name alone
        if ($displayName !== null && ($user['display_name'] ?? null) !== $displayName) {
            $update['display_name'] = $displayName;
        }
        if ($update !== []) {
            $update['updated_at'] = $now;
            Capsule::table('mod_vpnhood_iap_users')->where('id', $user['id'])->update($update);
            $user = array_merge($user, $update);
        }
        return $user;
    }

    /** Attach a sign-in proof to an account. False = lost the unique-insert race (the identity already exists). */
    private function linkIdentity(int $userId, string $provider, string $subject, string $email, string $now): bool
    {
        try {
            Capsule::table('mod_vpnhood_iap_identities')->insert([
                'user_id'          => $userId,
                'provider'         => $provider,
                'provider_subject' => $subject,
                'email'            => $email,
                'created_at'       => $now,
                'updated_at'       => $now,
            ]);
            return true;
        } catch (\Throwable) {
            // unique (provider, subject) already present — a concurrent request linked it
            return false;
        }
    }

    /**
     * Tell the owner a sign-in method was added: a silent join is what turns a
     * mistaken or hostile link into a quiet takeover, and this mail is the one
     * trace the rightful owner would ever see. Best-effort — mail must never break
     * sign-in — and an account that never bought has no client to write to (and
     * nothing worth taking). The log row is the durable trace either way.
     */
    /**
     * How mail to a customer names their account: "your <Company Name> account", from the
     * install's own General Settings, so a white-label partner's customers never read VpnHood's
     * name — or just "your account" when the setting is empty.
     */
    public static function yourAccount(): string
    {
        try {
            $company = trim((string) \WHMCS\Config\Setting::getValue('CompanyName'));
        } catch (\Throwable) {
            $company = '';
        }
        return $company !== '' ? "your $company account" : 'your account';
    }

    private function notifyNewSignInMethod(array $user, string $provider): void
    {
        $this->log((int) $user['id'], 'identity_linked', '', 0, null, $provider);
        if (empty($user['client_id']) || !function_exists('localAPI')) {
            return;
        }
        try {
            localAPI('SendEmail', [
                'id'            => (int) $user['client_id'],
                'customtype'    => 'general',
                'customsubject' => 'A new sign-in method was added to your account',
                'custommessage' => '<p>A new way of signing in (' . htmlspecialchars($provider, ENT_QUOTES)
                    . ') was just added to ' . htmlspecialchars(self::yourAccount(), ENT_QUOTES) . '.</p>'
                    . '<p>If this was you, there is nothing to do. If it was not, contact support immediately.</p>',
            ]);
        } catch (\Throwable) {
            // tolerated — see above
        }
    }

    /** Loud ops: system activity log + module log — the one alert channel of the module. */
    public function alert(string $message): void
    {
        try {
            if (function_exists('localAPI')) {
                localAPI('LogActivity', ['description' => $message]);
            }
        } catch (\Throwable) {
            // the alert must never take sign-in down
        }
        $this->log(null, 'alert', '', 0, null, $message);
    }

    /** All sign-in proofs attached to an account, oldest first. */
    public function identitiesForUser(int $userId): array
    {
        return Capsule::table('mod_vpnhood_iap_identities')
            ->where('user_id', $userId)
            ->orderBy('id')
            ->get()->map(fn ($row) => (array) $row)->all();
    }

    public function linkUserClient(int $userId, int $clientId): void
    {
        Capsule::table('mod_vpnhood_iap_users')->where('id', $userId)->update([
            'client_id'  => $clientId,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** Whether a Google or Apple sign-in is among the account's sign-in methods. */
    public function hasProviderSignIn(int $userId): bool
    {
        return Capsule::table('mod_vpnhood_iap_identities')
            ->where('user_id', $userId)
            ->where('provider', '!=', 'whmcs')
            ->exists();
    }

    /**
     * The clients whose owner login never confirmed its address while an app account bound to the
     * client has a Google or Apple sign-in reporting that address: what attaching before 1.8.24
     * left unsecured (AccountService::secureAccountsFromEarlierVersions).
     *
     * @return array<int, array{client_id: int, login_id: int, user_ids: array<int,int>}> user_ids: the accounts that vouch
     */
    public function clientsVouchedForUnconfirmedOwners(): array
    {
        $rows = Capsule::table('mod_vpnhood_iap_users as u')
            ->join('tblusers_clients as uc', function ($join) {
                $join->on('uc.client_id', '=', 'u.client_id')->where('uc.owner', '=', 1);
            })
            ->join('tblusers as w', 'w.id', '=', 'uc.auth_user_id')
            ->join('mod_vpnhood_iap_identities as i', 'i.user_id', '=', 'u.id')
            ->where('i.provider', '!=', 'whmcs')
            ->whereNull('w.email_verified_at')
            ->orderBy('u.id')
            ->get(['u.id as user_id', 'u.client_id', 'w.id as login_id', 'w.email as login_email', 'i.email as identity_email']);
        $found = [];
        foreach ($rows as $row) {
            if (!self::sameAddress((string) $row->login_email, (string) $row->identity_email)) {
                continue;
            }
            $key = $row->client_id . ':' . $row->login_id;
            $found[$key] ??= ['client_id' => (int) $row->client_id, 'login_id' => (int) $row->login_id, 'user_ids' => []];
            if (!in_array((int) $row->user_id, $found[$key]['user_ids'], true)) {
                $found[$key]['user_ids'][] = (int) $row->user_id;
            }
        }

        return array_values($found);
    }

    /** Whether one of the account's Google or Apple sign-ins currently reports this address: its provider vouched for it. */
    public function providerReportsAddress(int $userId, string $email): bool
    {
        $reported = Capsule::table('mod_vpnhood_iap_identities')
            ->where('user_id', $userId)
            ->where('provider', '!=', 'whmcs')
            ->pluck('email')->all();
        foreach ($reported as $address) {
            if (self::sameAddress((string) $address, $email)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The app accounts a secured WHMCS login reaches, closed to whoever held it
     * (AccountService::secureLogin): the accounts on the client being attached, and any carrying
     * the login's password sign-in, lose their sessions, their restore keys and those keys' pending
     * challenges; the attaching request's session stays when a Google or Apple sign-in with the
     * proven address of a retained account opened it. Those but the retained ones lose their client
     * and the login's password sign-in; the retained ones keep only their Google or Apple sign-ins
     * with the proven address. Accounts on the login's other clients are not touched.
     *
     * @param array<int,int> $retainedUserIds the accounts that keep the client
     * @return array{sessions: int, restoreKeys: int, unbound: int, signInMethods: int} what was removed
     */
    public function closeAppAccounts(int $loginId, int $clientId, array $retainedUserIds, string $provenAddress, ?int $keepSessionId): array
    {
        $removed = ['sessions' => 0, 'restoreKeys' => 0, 'unbound' => 0, 'signInMethods' => 0];
        $userIds = array_map('intval', Capsule::table('mod_vpnhood_iap_identities')
            ->where('provider', 'whmcs')->where('provider_subject', (string) $loginId)->pluck('user_id')->all());
        if ($clientId > 0) {
            $userIds = array_merge($userIds, array_map('intval', Capsule::table('mod_vpnhood_iap_users')
                ->where('client_id', $clientId)->pluck('id')->all()));
        }
        $userIds = array_values(array_unique($userIds));
        if ($userIds === []) {
            return $removed;
        }
        $retained = array_values(array_intersect($userIds, array_map('intval', $retainedUserIds)));

        $sessions = Capsule::table('mod_vpnhood_iap_sessions')->whereIn('user_id', $userIds);
        if ($keepSessionId !== null && $this->sessionOpenedByProof($keepSessionId, $retainedUserIds, $provenAddress)) {
            $sessions->where('id', '!=', $keepSessionId);
        }
        $removed['sessions'] = $sessions->delete();
        $removed['restoreKeys'] = Capsule::table('mod_vpnhood_iap_restore_credentials')->whereIn('user_id', $userIds)->delete();
        Capsule::table('mod_vpnhood_iap_restore_challenges')->whereIn('user_id', $userIds)->delete();

        $others = array_values(array_diff($userIds, $retained));
        if ($others !== []) {
            $removed['unbound'] = Capsule::table('mod_vpnhood_iap_users')->whereIn('id', $others)->whereNotNull('client_id')
                ->update(['client_id' => null, 'updated_at' => date('Y-m-d H:i:s')]);
            $removed['signInMethods'] += Capsule::table('mod_vpnhood_iap_identities')->whereIn('user_id', $others)
                ->where('provider', 'whmcs')->where('provider_subject', (string) $loginId)->delete();
        }
        foreach ($retained as $userId) {
            $foreign = Capsule::table('mod_vpnhood_iap_identities')->where('user_id', $userId)->get(['id', 'provider', 'email'])
                ->filter(fn ($identity) => $identity->provider === 'whmcs' || !self::sameAddress((string) $identity->email, $provenAddress))
                ->pluck('id')->all();
            if ($foreign !== []) {
                $removed['signInMethods'] += Capsule::table('mod_vpnhood_iap_identities')->whereIn('id', $foreign)->delete();
            }
        }

        return $removed;
    }

    /** Whether a Google or Apple sign-in with the proven address, of one of these accounts, opened the session. */
    private function sessionOpenedByProof(int $sessionId, array $userIds, string $provenAddress): bool
    {
        if (!self::sessionsRecordIdentity()) {
            return false;
        }
        $identity = Capsule::table('mod_vpnhood_iap_sessions as s')
            ->join('mod_vpnhood_iap_identities as i', function ($join) {
                $join->on('i.id', '=', 's.identity_id')->on('i.user_id', '=', 's.user_id');
            })
            ->where('s.id', $sessionId)
            ->first(['i.user_id', 'i.provider', 'i.email']);

        return $identity !== null && $identity->provider !== 'whmcs'
            && in_array((int) $identity->user_id, array_map('intval', $userIds), true)
            && self::sameAddress((string) $identity->email, $provenAddress);
    }

    /**
     * Whether app sessions record the sign-in that opened them (mod_vpnhood_iap_sessions.identity_id,
     * added by hand to installs activated before 1.8.27: README, Upgrading). Without it, no session
     * counts as opened by a Google or Apple sign-in.
     */
    public static function sessionsRecordIdentity(): bool
    {
        static $has = null;

        return $has ??= Capsule::schema()->hasColumn('mod_vpnhood_iap_sessions', 'identity_id');
    }

    /** The sign-in method an app session is opened with, as the session records it: null when none (a restore key). */
    public function identityId(string $provider, string $subject): ?int
    {
        $id = Capsule::table('mod_vpnhood_iap_identities')->where('provider', $provider)->where('provider_subject', $subject)->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * The sign-in method that authenticated a request, while it still belongs to the account: null once
     * securing the account's owner took it off (a retained account keeps only its Google or Apple sign-ins
     * with the proven address), and no session may then be opened with it.
     */
    public function identityStillOn(string $provider, string $subject, int $userId): ?int
    {
        $id = Capsule::table('mod_vpnhood_iap_identities')->where('provider', $provider)->where('provider_subject', $subject)
            ->where('user_id', $userId)->value('id');

        return $id !== null ? (int) $id : null;
    }

    /** The app's pending password challenges (second factor) of a WHMCS login, ended when it is secured. */
    public function deleteLoginChallenges(int $loginId): int
    {
        return Capsule::table('mod_vpnhood_iap_login_challenges')->where('whmcs_user_id', $loginId)->delete();
    }

    /** An app account taken off its client. */
    public function unbindUser(int $userId): void
    {
        Capsule::table('mod_vpnhood_iap_users')->where('id', $userId)
            ->update(['client_id' => null, 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /** Whether the account carries this WHMCS login's password sign-in. */
    public function carriesPasswordSignIn(int $userId, int $loginId): bool
    {
        return Capsule::table('mod_vpnhood_iap_identities')->where('user_id', $userId)
            ->where('provider', 'whmcs')->where('provider_subject', (string) $loginId)->exists();
    }

    /** The app accounts on the client with a Google or Apple sign-in reporting this address. */
    public function accountsVouchingFor(int $clientId, string $address): array
    {
        $rows = Capsule::table('mod_vpnhood_iap_users as u')
            ->join('mod_vpnhood_iap_identities as i', 'i.user_id', '=', 'u.id')
            ->where('u.client_id', $clientId)
            ->where('i.provider', '!=', 'whmcs')
            ->get(['u.id', 'i.email']);

        return array_values(array_unique(array_map('intval', $rows
            ->filter(fn ($row) => self::sameAddress((string) $row->email, $address))->pluck('id')->all())));
    }

    /**
     * The person who answers for the client: the account's owner user
     * (tblusers_clients.owner), never the account's contact address, which Account
     * Details can change and which proves nothing. Null when the client has no owner row
     * (none should exist): the callers secure nothing then, and say so.
     */
    public function clientOwnerUser(int $clientId): ?\WHMCS\User\User
    {
        if ($clientId <= 0) {
            return null;
        }

        $userId = (int) Capsule::table('tblusers_clients')
            ->where('client_id', $clientId)
            ->where('owner', 1)
            ->value('auth_user_id');

        return $userId > 0 ? \WHMCS\User\User::find($userId) : null;
    }

    // -- monitors -----------------------------------------------------------

    public function recentPurchases(int $limit): array
    {
        return Capsule::table('mod_vpnhood_iap_purchases')->orderByDesc('id')->limit($limit)
            ->get()->map(fn ($row) => (array) $row)->all();
    }

    public function recentEvents(int $limit): array
    {
        return Capsule::table('mod_vpnhood_iap_events')->orderByDesc('id')->limit($limit)
            ->get()->map(fn ($row) => (array) $row)->all();
    }

    public function recentLog(int $limit): array
    {
        return Capsule::table('mod_vpnhood_iap_log')->orderByDesc('id')->limit($limit)
            ->get()->map(fn ($row) => (array) $row)->all();
    }

    // -- audit log + rate limiting ------------------------------------------

    /**
     * Append to the request log. Trims oversized bodies; never throws (logging must not
     * take the request down with it).
     */
    public function log(?int $userId, string $action, string $remoteIp, int $httpStatus, $request, $response): void
    {
        try {
            Capsule::table('mod_vpnhood_iap_log')->insert([
                'user_id'     => $userId,
                'action'      => substr($action, 0, 64),
                'remote_ip'   => substr($remoteIp, 0, 64),
                'http_status' => $httpStatus,
                'request'     => substr(is_string($request) ? $request : json_encode($request), 0, 65000),
                'response'    => substr(is_string($response) ? $response : json_encode($response), 0, 65000),
                'created_at'  => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // swallow: the log table must never break the API path
        }
    }

    /**
     * The daily cleanup of the request log, which is the rate limiter's window (seconds) and the
     * audit trail. HTTP traffic rows (route actions, and the empty action of a refused verb) carry
     * the caller's IP, so they go by RequestLogRetentionDays, the days the install's privacy policy
     * promises (30 while unset), not the payloads' retention: a day early, as a daily run keeps a
     * row up to a day past its cutoff. Bounded batches, until none is left; the module's own
     * audit rows (alerts, handovers, renewals…) stay — LegacyStoreHandover's removal condition
     * counts them.
     *
     * @return int the rows deleted
     */
    public function pruneRequestLog(): int
    {
        $days = max(1, (int) ($this->setting('RequestLogRetentionDays') ?: 30));
        $cutoff = date('Y-m-d H:i:s', time() - ($days - 1) * 86400);
        $total = 0;
        do {
            $deleted = Capsule::table('mod_vpnhood_iap_log')
                ->where('created_at', '<', $cutoff)
                ->where(function ($query) {
                    $query->where('action', 'like', '% /v1/%')->orWhere('action', '')->orWhereNull('action');
                })
                ->limit(50000)->delete();
            $total += $deleted;
        } while ($deleted === 50000);
        return $total;
    }

    /** Sliding-window request count for one IP + action, for rate limiting. */
    public function requestCount(string $remoteIp, string $action, int $windowSeconds): int
    {
        return (int) Capsule::table('mod_vpnhood_iap_log')
            ->where('remote_ip', $remoteIp)
            ->where('action', $action)
            ->where('created_at', '>=', date('Y-m-d H:i:s', time() - $windowSeconds))
            ->count();
    }

    /** Sliding-window request count for one authenticated account + action. */
    public function requestCountForUser(int $userId, string $action, int $windowSeconds): int
    {
        return (int) Capsule::table('mod_vpnhood_iap_log')
            ->where('user_id', $userId)
            ->where('action', $action)
            ->where('created_at', '>=', date('Y-m-d H:i:s', time() - $windowSeconds))
            ->count();
    }
}
