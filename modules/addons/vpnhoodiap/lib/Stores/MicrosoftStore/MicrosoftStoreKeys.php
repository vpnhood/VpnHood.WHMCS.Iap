<?php

namespace WHMCS\Module\Addon\VpnHoodIap\Stores\MicrosoftStore;

use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\VpnHoodIap\IapRepository;

if (!defined('WHMCS') && !defined('VPNHOODIAP_TEST')) {
    die('This file cannot be accessed directly');
}

/**
 * The purchase Store ID key each Microsoft Store subscription was proven with, kept so the cron can ask about the
 * subscription again: Microsoft answers only for a person's key, never by the subscription's id, and a key lasts
 * 30 days, so the adapter renews it and saves the new one here. Encrypted as the store credentials are: a key reads
 * that person's purchases. Only the holder's key is kept. An account's deletion keeps it, as it keeps the other
 * stores' purchase tokens: the subscription runs until the store ends it, and once a Restore Purchases from a new
 * account takes it over, that account's key is kept. Also who holds a subscription, which the key alone does not say.
 */
class MicrosoftStoreKeys
{
    public const TABLE = 'mod_vpnhood_iap_store_keys';

    public function __construct(private readonly IapRepository $repo)
    {
    }

    /**
     * The account holding the subscription on the purchases ledger: null while none does; otherwise its uid, null
     * when that account was deleted.
     *
     * @return array{uid:?string}|null
     */
    public function holder(string $store, string $purchaseKey): ?array
    {
        $userId = Capsule::table('mod_vpnhood_iap_purchases')
            ->where('store', $store)->where('purchase_key', $purchaseKey)->value('user_id');
        if ($userId === null) {
            return null;
        }
        $user = $this->repo->getUser((int) $userId);
        return ['uid' => $user !== null ? (string) $user['external_uid'] : null];
    }

    /** Whether an account has this uid. */
    public function hasAccount(string $uid): bool
    {
        return $this->repo->getUserByExternalUid($uid) !== null;
    }

    /** Runs $work holding the subscription's purchase lock, the one its redemptions and renewals hold. */
    public function locked(string $store, string $purchaseKey, callable $work): mixed
    {
        return IapRepository::withPurchaseLock($store, $purchaseKey, $work);
    }

    /** @return array{key:string, expiresAt:int}|null */
    public function find(string $store, string $purchaseKey): ?array
    {
        $row = Capsule::table(self::TABLE)->where('store', $store)->where('purchase_key', $purchaseKey)->first();
        if ($row === null) {
            return null;
        }
        return ['key' => $this->repo->decryptSecret((string) $row->store_key), 'expiresAt' => (int) $row->expires_at];
    }

    public function save(int $appId, string $store, string $purchaseKey, string $key, int $expiresAt): void
    {
        Capsule::table(self::TABLE)->updateOrInsert(
            ['store' => $store, 'purchase_key' => $purchaseKey],
            [
                'app_id'     => $appId,
                'store_key'  => $this->repo->encryptSecret($key),
                'expires_at' => $expiresAt,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]
        );
    }
}
