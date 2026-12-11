<?php

namespace WHMCS\Module\Addon\VpnHoodIap\Provisioning;

use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\VpnHoodIap\IapRepository;
use WHMCS\User\User;
use WHMCS\User\User\UserInvite;

if (!defined('WHMCS') && !defined('VPNHOODIAP_TEST')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/AccountDeletionService.php';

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
    /** The activity log line each confirmation link the password form mails leaves: one every 15 minutes per login. */
    private const CONFIRMATION_LOG_LINE = 'VpnHood! IAP: a confirmation link was mailed to login #';

    /**
     * The WHMCS login whose sign-in address is this address (IapRepository::sameAddress); null
     * when none has it, or more than one.
     */
    public function loginFor(string $email): ?User
    {
        if (trim($email) === '') {
            return null;
        }
        // the database narrows (its collation may also fold accents); sameAddress decides
        $logins = User::whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email), 'UTF-8')])->get()
            ->filter(fn (User $login) => IapRepository::sameAddress((string) $login->email, $email))->values();

        return count($logins) === 1 ? $logins[0] : null;
    }

    /**
     * The WHMCS client an app account belongs to, with the proof of its address applied, at
     * purchase and at the provider sign-in alike; the caller holds the address's lock
     * (IapRepository::withAddressLock), so a purchase and a sign-in decide one at a time. An
     * account bound to none is attached to the client owned by the login whose sign-in address
     * IS that address; a client whose contact address matches while its owner login has another
     * address is never attached (that login proved nothing about this mailbox). Where one of the
     * account's Google or Apple sign-ins reports the address, a client's owner login with that
     * address is secured (secureLogin) before the account goes on, bound already or not: an
     * account also joins a new sign-in method by the address its other methods report, so the
     * login behind it may be one that never proved the address. A WHMCS password proves the
     * login, not the mailbox, so it secures nothing, and it attaches nothing to a login that
     * never confirmed the address.
     *
     * @param array $user the mod_vpnhood_iap_users row
     * @param string $email the address the account signed in with
     * @param ?int $keepSessionId the session of the request attaching (a purchase): it stays open
     * @return ?int the client, or null when the account has none and no login with the address owns
     *              one it may be attached to
     */
    public function attachIdentity(IapRepository $repo, array $user, string $email, ?int $keepSessionId = null): ?int
    {
        // read again under the address's lock: another request may have attached it meanwhile
        $user = $repo->getUser((int) $user['id']) ?? $user;
        $vouched = $repo->providerReportsAddress((int) $user['id'], $email);
        if ($user['client_id'] !== null) {
            $clientId = (int) $user['client_id'];
            $owner = $vouched ? $repo->clientOwnerUser($clientId) : null;
            if ($owner !== null && IapRepository::sameAddress((string) $owner->email, $email)) {
                $this->secureLogin($repo, $owner, $clientId, (int) $user['id'], $keepSessionId);
            }

            return $clientId;
        }

        $login = $this->loginFor($email);
        $clientId = $login !== null ? $this->ownedClientOf($login, $email) : null;
        if ($clientId === null || (!$vouched && !(bool) $login->emailVerified())) {
            return null;
        }

        $this->secureLogin($repo, $login, $clientId, (int) $user['id'], $keepSessionId);
        $repo->linkUserClient((int) $user['id'], $clientId);

        return $clientId;
    }

    /**
     * The login a new client for this account is made under: the login with the address when
     * one exists (it owns no open client, or attachIdentity would have joined it), secured
     * first; null when none has the address, for ClientProvisioner to make one.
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
        $this->secureLogin($repo, $login, 0, (int) $user['id']);

        return $login;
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

    /**
     * The open client the login owns (never a closed or anonymized one): of several, the one
     * whose contact address is this address too when exactly one is, else the oldest.
     */
    private function ownedClientOf(User $login, string $email): ?int
    {
        $clients = Capsule::table('tblclients')
            ->whereIn('id', $this->ownedClientIds($login) ?: [0])
            ->where('status', '!=', 'Closed')
            ->orderBy('id')
            ->get(['id', 'email'])
            ->reject(fn ($client) => AccountDeletionService::isPlaceholderAddress((string) $client->email))
            ->values();
        if (count($clients) === 0) {
            return null;
        }

        $proven = $clients->filter(fn ($client) => IapRepository::sameAddress((string) $client->email, $email))->values();

        return (int) (count($proven) === 1 ? $proven[0]->id : $clients[0]->id);
    }

    /**
     * The identity provider's proof of the address stands for the login's confirmation. A login
     * that has not confirmed its address may have been registered by someone who does not own
     * the mailbox, so before an app identity is attached to its client, everything that person
     * may hold is taken back:
     *  - the login's password becomes a random one nobody knows; its WHMCS sessions and
     *    remember-me cookies end with it (WHMCS signs both with the password); its second factor,
     *    security question, sign-in links and the app's pending password challenges go;
     *  - every app account bound to one of its clients or carrying its password sign-in loses
     *    its sessions (but the one of the request attaching), its restore keys and their
     *    challenges, and every one but the account being attached loses its client and that
     *    password sign-in;
     *  - the client being attached loses its other users, its contacts and its pending
     *    invitations, and takes the proven address as its contact address, so its mail (a later
     *    order's code included) reaches the mailbox's owner.
     * WHMCS then mails its own password-reset link to the proven address, telling the owner, who
     * sets a password with it. The address is marked confirmed last, so a step that failed leaves
     * it unconfirmed and the next attach runs them all again. A login that has confirmed its
     * address is left as it is.
     *
     * @param int $clientId the client being attached; 0 while the account has none yet
     * @param ?int $attachingUserId the app account being attached: it keeps its client
     * @param ?int $keepSessionId the session of the request attaching: it stays open
     * @return bool whether the login was secured (it had not confirmed its address)
     */
    public function secureLogin(IapRepository $repo, User $login, int $clientId, ?int $attachingUserId,
        ?int $keepSessionId = null): bool
    {
        $login = User::find((int) $login->id) ?? $login;
        if ((bool) $login->emailVerified()) {
            return false;
        }
        $loginId = (int) $login->id;

        $login->updatePassword(bin2hex(random_bytes(32)));
        $login->clearRememberToken();
        $login->disableTwoFactorAuthentication();
        $login->disableSecurityQuestion();
        $login->save();
        $repo->deleteLoginChallenges($loginId);
        // a link left behind would still sign a provider account in (erased as an account deletion erases them)
        $links = Capsule::table('tblauthn_account_links')->where('user_id', $loginId);
        if ($clientId > 0) {
            $links->orWhere('client_id', $clientId);
        }
        $links->delete();

        $repo->closeAppAccountsOfLogin($loginId, $this->ownedClientIds($login), $attachingUserId, $keepSessionId);
        if ($clientId > 0) {
            $this->closeClientToOthers($repo, $clientId, $loginId, (string) $login->email);
        }

        $this->mailPasswordReset($login);
        $login->setEmailVerificationCompleted();
        logActivity('VpnHood! IAP: an app identity proved the address of login #' . $loginId
            . '; its unconfirmed password, sessions, sign-in links, second factor and security question were'
            . ' replaced, the account closed to its other users, a password-reset link mailed, and the address'
            . ' marked confirmed', $clientId);

        return true;
    }

    /**
     * The client being attached, closed to everyone but its owner login: its other users removed
     * and its contacts dropped (both through WHMCS's API), its pending invitations cancelled, and
     * its contact address set to the proven one. WHMCS keeps a contact address to one client: when
     * another client uses the proven one, this client keeps its own and an administrator is told.
     */
    private function closeClientToOthers(IapRepository $repo, int $clientId, int $loginId, string $address): void
    {
        $otherUsers = Capsule::table('tblusers_clients')->where('client_id', $clientId)
            ->where('auth_user_id', '!=', $loginId)->pluck('auth_user_id')->all();
        foreach ($otherUsers as $userId) {
            self::requireSuccess(localAPI('DeleteUserClient', ['user_id' => (int) $userId, 'client_id' => $clientId]),
                "removing user #$userId from client #$clientId");
        }
        foreach (Capsule::table('tblcontacts')->where('userid', $clientId)->pluck('id')->all() as $contactId) {
            self::requireSuccess(localAPI('DeleteContact', ['contactid' => (int) $contactId]),
                "removing contact #$contactId of client #$clientId");
        }
        foreach (UserInvite::ofAccount($clientId)->pending()->get() as $invite) {
            $invite->cancel();
        }

        $contact = (string) Capsule::table('tblclients')->where('id', $clientId)->value('email');
        if (!IapRepository::sameAddress($contact, $address)) {
            $result = localAPI('UpdateClient', ['clientid' => $clientId, 'email' => $address, 'skipvalidation' => true]);
            if (($result['result'] ?? '') !== 'success') {
                $repo->alert("vpnhoodiap: client #$clientId's contact address could not take the address its owner login"
                    . " #$loginId proved (" . ($result['message'] ?? 'no answer') . '): another client uses it. Its mail'
                    . ' still goes to its old contact address until an administrator settles which client keeps it.');
            }
        }
    }

    /** WHMCS mails its own password-reset link to the login's address, from its own template. */
    protected function mailPasswordReset(User $login): void
    {
        if (!$login->sendPasswordResetEmail()) {
            throw new \RuntimeException("WHMCS did not mail login #{$login->id} its password-reset link.");
        }
    }

    private static function requireSuccess(array $result, string $what): void
    {
        if (($result['result'] ?? '') !== 'success') {
            throw new \RuntimeException("WHMCS refused $what: " . ($result['message'] ?? 'no answer'));
        }
    }

    /**
     * WHMCS's own confirmation link, mailed to a login the password form refused because it never
     * confirmed its address and nothing could secure it: the way out for whoever owns the mailbox.
     * At most one every 15 minutes per login, counted from the activity log line each one leaves.
     *
     * @return bool whether a link went out now
     */
    public function mailConfirmationLink(User $login, int $clientId): bool
    {
        $line = self::CONFIRMATION_LOG_LINE . (int) $login->id;
        $recent = Capsule::table('tblactivitylog')->where('description', $line)
            ->where('date', '>=', date('Y-m-d H:i:s', time() - 900))->exists();
        if ($recent || (bool) $login->emailVerified()) {
            return false;
        }
        $sent = (bool) $login->sendEmailVerification();
        if ($sent) {
            logActivity($line, $clientId);
        }

        return $sent;
    }

    /**
     * The accounts earlier versions left with an owner login that never confirmed its address,
     * brought to the state attaching makes now, so the password form never meets one: the ones
     * 1.8.23 and older held behind their email gate (requires_email_verification), and the ones
     * a Google or Apple sign-in vouches for while their client's owner login has not confirmed
     * that address (joined before 1.8.24, which secures at that sign-in). A login is secured only
     * when one of the account's Google or Apple sign-ins reports the owner's own address
     * (IapRepository::sameAddress): a held account whose owner signs in with another address
     * keeps its login as it is, its flag cleared, as nothing proves that address. Run once by
     * hand after an upgrade from 1.8.25 or older (README, Upgrading); a second run finds nothing.
     *
     * @return int the logins secured
     */
    public function secureAccountsFromEarlierVersions(IapRepository $repo): int
    {
        $secured = 0;
        $flagged = Capsule::table('mod_vpnhood_iap_users')
            ->where('requires_email_verification', 1)
            ->get(['id', 'client_id']);
        foreach ($flagged as $row) {
            $owner = $row->client_id !== null ? $repo->clientOwnerUser((int) $row->client_id) : null;
            if ($owner !== null && $repo->providerReportsAddress((int) $row->id, (string) $owner->email)
                && $this->secureLogin($repo, $owner, (int) $row->client_id, (int) $row->id)) {
                $secured++;
            }
            Capsule::table('mod_vpnhood_iap_users')->where('id', (int) $row->id)
                ->update(['requires_email_verification' => 0, 'updated_at' => date('Y-m-d H:i:s')]);
        }

        foreach ($repo->clientsVouchedForUnconfirmedOwners() as $row) {
            $owner = User::find($row['login_id']);
            if ($owner !== null && $this->secureLogin($repo, $owner, $row['client_id'], $row['user_id'])) {
                $secured++;
            }
        }

        return $secured;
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
