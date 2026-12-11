<?php

namespace WHMCS\Module\Addon\VpnHoodIap\Provisioning;

use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\VpnHoodIap\IapRepository;
use WHMCS\User\User;
use WHMCS\User\User\UserInvite;

if (!defined('WHMCS') && !defined('VPNHOODIAP_TEST')) {
    die('This file cannot be accessed directly');
}

/**
 * App account → WHMCS client.
 *
 * Google and Apple are the proof of mailbox ownership: their sign-in is refused
 * unless the provider itself reports the address as verified. An existing WHMCS
 * account is attached by its LOGIN: the client owned by the login whose sign-in
 * address is that address. The provider's proof also stands for the login's own
 * confirmation (secureLogin), so whoever registered the address in WHMCS without
 * owning the mailbox is out, and nothing has to wait on a second confirmation. A
 * WHMCS password proves the login, never the mailbox.
 *
 * Client creation for brand-new emails happens at first purchase (redeem),
 * not at sign-in — signing in alone must not create WHMCS accounts.
 */
class AccountService
{
    /** The WHMCS login whose sign-in address is this address, case-blind; null when none has it. */
    public function loginFor(string $email): ?User
    {
        $email = strtolower(trim($email));

        return $email === '' ? null : User::whereRaw('LOWER(email) = ?', [$email])->first();
    }

    /**
     * The WHMCS client an app account belongs to, with the proof of its address applied, at
     * purchase and at the provider sign-in alike. An account bound to none is attached to
     * the client owned by the login whose sign-in address IS that address, matched
     * case-blind; a client whose contact address matches while its owner login has another
     * address is never attached (that login proved nothing about this mailbox). Where one of
     * the account's Google or Apple sign-ins reports the address, a client's owner login with
     * that address is secured (secureLogin) before the account goes on, bound already or
     * not: an account also joins a new sign-in method by the address its other methods
     * report, so the login behind it may be one that never proved the address. A WHMCS
     * password proves the login, not the mailbox, so it secures nothing, and it attaches
     * nothing to a login that never confirmed the address.
     *
     * @param array $user the mod_vpnhood_iap_users row
     * @param string $email the address the account signed in with
     * @return ?int the client, or null when the account has none and no login with the address owns
     *              one it may be attached to
     */
    public function attachIdentity(IapRepository $repo, array $user, string $email): ?int
    {
        $vouched = $repo->providerReportsAddress((int) $user['id'], $email);
        if ($user['client_id'] !== null) {
            $clientId = (int) $user['client_id'];
            $owner = $vouched ? $repo->clientOwnerUser($clientId) : null;
            if ($owner !== null && self::sameAddress((string) $owner->email, $email)) {
                $this->secureLogin($repo, $owner, $clientId);
            }

            return $clientId;
        }

        $login = $this->loginFor($email);
        $clientId = $login !== null ? $this->ownedClientOf($login, $email) : null;
        if ($clientId === null || (!$vouched && !(bool) $login->emailVerified())) {
            return null;
        }

        $this->secureLogin($repo, $login, $clientId);
        $repo->linkUserClient((int) $user['id'], $clientId);

        return $clientId;
    }

    /**
     * The login a new client for this account is made under: the login with the address when
     * one exists (it owns no client, or attachIdentity would have joined it), secured first;
     * null when none has the address, for ClientProvisioner to make one.
     *
     * @throws \RuntimeException when that login never confirmed the address and none of the
     *         account's Google or Apple sign-ins reports it: nothing proves the account owns it
     */
    public function loginForNewClient(IapRepository $repo, array $user, string $email): ?User
    {
        $login = $this->loginFor($email);
        if ($login === null || (bool) $login->emailVerified()) {
            return $login;
        }
        if (!$repo->providerReportsAddress((int) $user['id'], $email)) {
            throw new \RuntimeException("App account #{$user['id']} has no Google or Apple sign-in with the address of"
                . " WHMCS login #{$login->id}, which never confirmed it: no client is made under that login.");
        }
        $this->secureLogin($repo, $login);

        return $login;
    }

    private static function sameAddress(string $a, string $b): bool
    {
        return strtolower(trim($a)) === strtolower(trim($b));
    }

    /** The clients the login owns, oldest first. */
    private function ownedClientIds(User $login): array
    {
        return array_map('intval', Capsule::table('tblusers_clients')
            ->where('auth_user_id', (int) $login->id)
            ->where('owner', 1)
            ->orderBy('client_id')
            ->pluck('client_id')->all());
    }

    /** The client the login owns: of several, the one whose contact address is this address too, else the oldest. */
    private function ownedClientOf(User $login, string $email): ?int
    {
        $clientIds = $this->ownedClientIds($login);
        if ($clientIds === []) {
            return null;
        }

        if (count($clientIds) > 1) {
            $sameAddress = Capsule::table('tblclients')
                ->whereIn('id', $clientIds)
                ->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])
                ->orderBy('id')
                ->value('id');
            if ($sameAddress !== null) {
                return (int) $sameAddress;
            }
        }

        return $clientIds[0];
    }

    /**
     * The identity provider's proof of the address stands for the login's confirmation.
     * A login that has not confirmed its address may have been registered by someone who
     * does not own the mailbox, so before an app identity is attached to its client it
     * gets a new random password nobody knows; its WHMCS sessions and remember-me cookies
     * end with it (WHMCS signs both with the password), so do its app sessions, and its
     * address reads confirmed. Its second factor and security question go too: whoever
     * set them would otherwise stand between the mailbox's owner and WHMCS's "forgot
     * password", which mails that address and is how that owner enters the web portal.
     * The pending invitations to the clients it owns are cancelled, as they may be that
     * person's way back in; users who already joined those clients stay. A login that has
     * confirmed its address is left as it is. Mails nothing.
     *
     * @return bool whether the login was secured (it had not confirmed its address)
     */
    public function secureLogin(IapRepository $repo, User $login, int $clientId = 0): bool
    {
        if ((bool) $login->emailVerified()) {
            return false;
        }

        $login->updatePassword(bin2hex(random_bytes(32)));
        $login->clearRememberToken();
        $login->disableTwoFactorAuthentication();
        $login->disableSecurityQuestion();
        $login->save();
        $login->setEmailVerificationCompleted();
        $repo->endAppSessionsOfWhmcsLogin((int) $login->id);
        $cancelled = $this->cancelPendingInvites($login);
        logActivity('VpnHood! IAP: an app identity proved the address of login #' . (int) $login->id
            . '; its unconfirmed password, sessions, second factor and security question were replaced'
            . ($cancelled > 0 ? ", $cancelled pending invitation(s) to its account cancelled" : '')
            . ' and the address marked confirmed', $clientId);

        return true;
    }

    /** Cancel the pending invitations to the clients this login owns, as WHMCS's own Cancel does. */
    private function cancelPendingInvites(User $login): int
    {
        $cancelled = 0;
        foreach ($this->ownedClientIds($login) as $clientId) {
            foreach (UserInvite::ofAccount($clientId)->pending()->get() as $invite) {
                $invite->cancel();
                $cancelled++;
            }
        }

        return $cancelled;
    }

    /**
     * The accounts earlier versions left with an owner login that never confirmed its address,
     * brought to the state attaching makes now, so the password form never meets one: the ones
     * 1.8.23 and older held behind their email gate (requires_email_verification, the flag
     * cleared), and the ones a Google or Apple sign-in of the account vouches for while its
     * client's owner login has not confirmed that address (joined before 1.8.24, which secures
     * at that sign-in). Each owner login is secured (secureLogin). Run once by hand after an
     * upgrade from 1.8.24 or older (README, Upgrading); a second run finds nothing.
     *
     * @return int the accounts brought over
     */
    public function secureAccountsFromEarlierVersions(IapRepository $repo): int
    {
        $brought = 0;
        $flagged = Capsule::table('mod_vpnhood_iap_users')
            ->where('requires_email_verification', 1)
            ->get(['id', 'client_id']);
        foreach ($flagged as $row) {
            $owner = $row->client_id !== null ? $repo->clientOwnerUser((int) $row->client_id) : null;
            if ($owner !== null) {
                $this->secureLogin($repo, $owner, (int) $row->client_id);
            }
            Capsule::table('mod_vpnhood_iap_users')->where('id', (int) $row->id)
                ->update(['requires_email_verification' => 0, 'updated_at' => date('Y-m-d H:i:s')]);
            $brought++;
        }

        foreach ($repo->clientsVouchedForUnconfirmedOwners() as $row) {
            $owner = User::find($row['login_id']);
            if ($owner !== null && $this->secureLogin($repo, $owner, $row['client_id'])) {
                $brought++;
            }
        }

        return $brought;
    }

    /**
     * Whether WHMCS itself has seen this address confirmed, read per user from
     * tblusers.email_verified_at. Deliberately independent of the global
     * EnableEmailVerification switch: that setting decides whether WHMCS mails a
     * link, not whether an address is confirmed.
     */
    public function isEmailVerified(string $email): bool
    {
        $user = $this->loginFor($email);

        return $user !== null && (bool) $user->emailVerified();
    }

    /**
     * Ask WHMCS to issue its own verification mail for the address. Works with
     * the global switch off (WHMCS still mints the token). Best-effort: a mail
     * that cannot be sent must never break a caller.
     */
    public function sendVerificationEmail(string $email): bool
    {
        $user = $this->loginFor($email);
        if ($user === null) {
            return false;
        }
        try {
            return (bool) $user->sendEmailVerification();
        } catch (\Throwable $e) {
            return false;
        }
    }
}
