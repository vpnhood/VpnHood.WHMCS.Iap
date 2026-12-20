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
    /** How every securing's activity log line starts, before its login id: the upgrade finds earlier ones by it. */
    public const SECURED_LINE = 'VpnHood! IAP: an app identity proved the address of login #';

    /** What a line says once a login's account was closed to others (1.8.26 wrote the second). */
    private const CLOSED_MARKS = ['closed to others', 'closed to its other users'];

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
     * (IapRepository::withAddressLock), so a purchase and a sign-in decide one at a time.
     *
     * A binding is used only while it is backed: its client is open (not closed, not
     * anonymized), has an owner login, and that owner's address is reported by one of the
     * account's Google or Apple sign-ins, or the account carries that owner's own password
     * sign-in. A disputed binding (the owner signs in with an address none of the account's
     * sign-ins vouches for) or one on a closed client is dropped, and the account goes on as one
     * bound to none. An account bound to none is attached to the open client owned by the login
     * whose sign-in address IS the account's address; a client whose contact address matches
     * while its owner login has another address is never attached (that login proved nothing
     * about this mailbox). Where a Google or Apple sign-in of the account reports the owner's
     * address, the owner login is secured (secureLogin) before the account goes on. A WHMCS
     * password proves the login, not the mailbox, so it secures nothing, and it attaches nothing
     * to a login that never confirmed the address.
     *
     * @param array $user the mod_vpnhood_iap_users row
     * @param string $email the address the account signed in with
     * @param ?int $keepSessionId the session of the request attaching: it stays open when a Google or Apple
     *                            sign-in with the proven address opened it
     * @return ?int the client, or null when the account has none and no login with the address owns
     *              one it may be attached to
     * @throws \RuntimeException when the login with the address owns several open clients and the
     *         address picks none of them, or securing could not finish: the caller parks or refuses
     */
    public function attachIdentity(IapRepository $repo, array $user, string $email, ?int $keepSessionId = null): ?int
    {
        // read again under the address's lock: another request may have attached it meanwhile
        $user = $repo->getUser((int) $user['id']) ?? $user;
        if ($user['client_id'] !== null) {
            $clientId = (int) $user['client_id'];
            $owner = $repo->clientOwnerUser($clientId);
            if ($owner === null && self::isOpenClient($clientId)) {
                $repo->alert("vpnhoodiap: client #$clientId of app account #{$user['id']} has no owner login: the binding is used"
                    . ' as it is and nothing is secured.');

                return $clientId;
            }
            if ($owner !== null && self::isOpenClient($clientId) && $this->bindingBacked($repo, $user, $owner)) {
                if ($repo->providerReportsAddress((int) $user['id'], (string) $owner->email)) {
                    $this->secureLogin($repo, $owner, $clientId, $repo->accountsVouchingFor($clientId, (string) $owner->email),
                        (string) $owner->email, $keepSessionId);
                }

                return $clientId;
            }
            $repo->unbindUser((int) $user['id']);
            $repo->alert("vpnhoodiap: app account #{$user['id']} was taken off client #$clientId, which is closed or gone, or whose owner"
                . ' login signs in with an address none of the account\'s sign-ins vouches for; it is settled again as an account bound to none.');
        }

        $vouched = $repo->providerReportsAddress((int) $user['id'], $email);
        $login = $this->loginFor($email);
        $clientId = $login !== null ? $this->ownedClientOf($login, $email) : null;
        if ($clientId === null || (!$vouched && !(bool) $login->emailVerified())) {
            return null;
        }

        $retained = array_values(array_unique(array_merge([(int) $user['id']], $repo->accountsVouchingFor($clientId, $email))));
        $this->secureLogin($repo, $login, $clientId, $retained, $email, $keepSessionId);
        $repo->linkUserClient((int) $user['id'], $clientId);

        return $clientId;
    }

    /** Whether the client is open: not closed, and not anonymized by an account deletion. */
    public static function isOpenClient(int $clientId): bool
    {
        $client = Capsule::table('tblclients')->where('id', $clientId)->first(['status', 'email']);

        return $client !== null && $client->status !== 'Closed'
            && !AccountDeletionService::isPlaceholderAddress((string) $client->email);
    }

    /** Whether a binding is backed: the owner's address is vouched for by one of the account's Google or Apple sign-ins, or the account carries the owner's own password sign-in. */
    private function bindingBacked(IapRepository $repo, array $user, User $owner): bool
    {
        return $repo->providerReportsAddress((int) $user['id'], (string) $owner->email)
            || $repo->carriesPasswordSignIn((int) $user['id'], (int) $owner->id);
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
        $this->secureLogin($repo, $login, 0, [(int) $user['id']], $email);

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
     * The open client the login owns (never a closed or anonymized one): the only one, or of
     * several the one whose contact address is this address.
     *
     * @throws \RuntimeException when it owns several open clients and the address picks none, or more than one
     */
    private function ownedClientOf(User $login, string $email): ?int
    {
        $clientIds = array_values(array_filter($this->ownedClientIds($login), fn (int $id) => self::isOpenClient($id)));
        if (count($clientIds) <= 1) {
            return $clientIds[0] ?? null;
        }

        $proven = Capsule::table('tblclients')->whereIn('id', $clientIds)->get(['id', 'email'])
            ->filter(fn ($client) => IapRepository::sameAddress((string) $client->email, $email))->values();
        if (count($proven) !== 1) {
            throw new \RuntimeException("WHMCS login #{$login->id} owns " . count($clientIds) . ' open clients and the proven address'
                . ' is the contact address of ' . (count($proven) === 0 ? 'none' : 'more than one') . ' of them: which one the app'
                . ' account joins is for an administrator to settle.');
        }

        return (int) $proven[0]->id;
    }

    /**
     * The identity provider's proof of the address stands for the login's confirmation. A login
     * that has not confirmed its address may have been registered by someone who does not own
     * the mailbox, so before an app identity is attached to its client, everything that person
     * may hold is taken back. Under the address's lock, the login is read again and must still
     * have the proven address and own the client, or nothing is changed. Then:
     *  - the login's password becomes a random one nobody knows; its WHMCS sessions and
     *    remember-me cookies end with it (WHMCS signs both with the password); its second factor
     *    and security question go;
     *  - its account is closed to others (closeToOthers);
     *  - WHMCS mails its own password-reset link to the proven address, telling the owner, who
     *    sets a password with it (unless $mailOwner is false: the upgrade waits for that word);
     *  - last, the address is marked confirmed, so a step that failed leaves it unconfirmed and
     *    the next attach runs them all again.
     * A login that has confirmed its address is left as it is.
     *
     * @param int $clientId the client being attached; 0 while the account has none yet
     * @param array<int,int> $retainedUserIds the app accounts that keep the client: the one being attached
     * @param string $provenAddress the address a Google or Apple sign-in vouched for
     * @param ?int $keepSessionId the session of the request attaching: it stays open when a Google or Apple
     *                            sign-in with the proven address opened it
     * @return bool whether the login was secured (it had not confirmed its address)
     * @throws \RuntimeException when the login no longer has the address or owns the client, or a step failed
     */
    public function secureLogin(IapRepository $repo, User $login, int $clientId, array $retainedUserIds, string $provenAddress,
        ?int $keepSessionId = null, bool $mailOwner = true): bool
    {
        return IapRepository::withAddressLock($provenAddress, function () use ($repo, $login, $clientId, $retainedUserIds,
            $provenAddress, $keepSessionId, $mailOwner) {
            $login = $this->recheck($login, $clientId, $provenAddress);
            if ((bool) $login->emailVerified()) {
                return false;
            }
            $loginId = (int) $login->id;

            $login->updatePassword(bin2hex(random_bytes(32)));
            $login->clearRememberToken();
            $login->disableTwoFactorAuthentication();
            $login->disableSecurityQuestion();
            $login->save();
            $removed = $this->closeToOthers($repo, $login, $clientId, $retainedUserIds, $provenAddress, $keepSessionId);
            if ($mailOwner) {
                $this->mailPasswordReset($login);
            }

            $login->setEmailVerificationCompleted();
            logActivity(self::SECURED_LINE . $loginId . '; its unconfirmed password, sessions, second factor and security'
                . ' question were replaced, ' . self::describe($removed) . ', the account closed to others, '
                . ($mailOwner ? 'a password-reset link mailed' : 'no mail sent') . ', and the address marked confirmed', $clientId);

            return true;
        });
    }

    /**
     * The login as it is now, under the lock: it must still have the proven address and own the client.
     *
     * @throws \RuntimeException when it does not: nothing may be changed
     */
    private function recheck(User $login, int $clientId, string $provenAddress): User
    {
        $current = User::find((int) $login->id);
        if ($current === null || !IapRepository::sameAddress((string) $current->email, $provenAddress)) {
            throw new \RuntimeException("WHMCS login #{$login->id} no longer has the address its app identity proved: nothing was changed.");
        }
        if ($clientId > 0 && !in_array($clientId, $this->ownedClientIds($current), true)) {
            throw new \RuntimeException("WHMCS login #{$login->id} no longer owns client #$clientId: nothing was changed.");
        }

        return $current;
    }

    /**
     * The login's account closed to everyone but its owner, apart from its password and
     * confirmation (secureLogin's own steps):
     *  - its sign-in links (Sign in with Google and the like), the client's too, go, but a link
     *    of the login whose provider account has the proven address (removeOthersSignInLinks);
     *    the app's pending password challenges go;
     *  - the app accounts on the client being attached, and any carrying the login's password
     *    sign-in, lose their sessions (but the attaching request's, when a Google or Apple sign-in
     *    with the proven address opened it), restore keys and their challenges; those but the
     *    retained ones lose their client and that password sign-in; the retained ones keep only
     *    their Google or Apple sign-ins with the proven address (IapRepository::closeAppAccounts);
     *  - the client loses its other users, its contacts and its pending invitations, and takes
     *    the proven address as its contact address (closeClientToOthers).
     *
     * @return array<string,int|string> what was removed
     * @throws \RuntimeException when WHMCS refuses a step, the contact address included
     */
    private function closeToOthers(IapRepository $repo, User $login, int $clientId, array $retainedUserIds,
        string $provenAddress, ?int $keepSessionId): array
    {
        $loginId = (int) $login->id;
        $removed = ['signInLinks' => $this->removeOthersSignInLinks($loginId, $clientId, $provenAddress),
            'passwordChallenges' => $repo->deleteLoginChallenges($loginId)];
        $removed += $repo->closeAppAccounts($loginId, $clientId, $retainedUserIds, $provenAddress, $keepSessionId);
        if ($clientId > 0) {
            $removed += $this->closeClientToOthers($clientId, $loginId, $provenAddress);
        }

        return $removed;
    }

    /**
     * Removes the login's sign-in links, and the client's: a link left behind would still sign
     * its provider account in (erased as an account deletion erases them). A link of the login
     * stays when its provider account has the proven address, verified by the provider: only the
     * mailbox's owner could have made it, and without it the owner's own sign-in on the website
     * would stop working.
     *
     * @return int the links removed
     */
    private function removeOthersSignInLinks(int $loginId, int $clientId, string $provenAddress): int
    {
        $links = Capsule::table('tblauthn_account_links')->where('user_id', $loginId);
        if ($clientId > 0) {
            $links->orWhere('client_id', $clientId);
        }
        $others = [];
        foreach ($links->get(['id', 'user_id', 'metadata']) as $link) {
            if ((int) $link->user_id !== $loginId || !self::linkHasAddress((string) $link->metadata, $provenAddress)) {
                $others[] = (int) $link->id;
            }
        }

        return $others === [] ? 0 : Capsule::table('tblauthn_account_links')->whereIn('id', $others)->delete();
    }

    /**
     * Whether a sign-in link's provider account has this address, verified by the provider. The
     * link's metadata holds the provider's claims as JSON, or as JSON inside a JSON string where
     * a claims string was saved through WHMCS's model.
     */
    private static function linkHasAddress(string $metadata, string $address): bool
    {
        $claims = json_decode($metadata, true);
        if (is_string($claims)) {
            $claims = json_decode($claims, true);
        }

        return is_array($claims) && is_string($claims['email'] ?? null)
            && in_array($claims['email_verified'] ?? null, [true, 'true'], true)
            && IapRepository::sameAddress($claims['email'], $address);
    }

    /**
     * The client being attached, closed to everyone but its owner login: its other users removed
     * and its contacts dropped (both through WHMCS's API), its pending invitations cancelled, and
     * its contact address set to the proven one, so its mail, a later order's code included,
     * reaches the owner.
     *
     * @return array<string,int|string> what was removed, and whether the contact address changed
     * @throws \RuntimeException when WHMCS refuses a step: the contact address too, as another client may
     *         use it (WHMCS keeps a contact address to one client), and mail must not go to the old one
     */
    private function closeClientToOthers(int $clientId, int $loginId, string $address): array
    {
        $users = Capsule::table('tblusers_clients')->where('client_id', $clientId)
            ->where('auth_user_id', '!=', $loginId)->pluck('auth_user_id')->all();
        foreach ($users as $userId) {
            self::requireSuccess(localAPI('DeleteUserClient', ['user_id' => (int) $userId, 'client_id' => $clientId]),
                "removing user #$userId from client #$clientId");
        }
        $contacts = Capsule::table('tblcontacts')->where('userid', $clientId)->pluck('id')->all();
        foreach ($contacts as $contactId) {
            self::requireSuccess(localAPI('DeleteContact', ['contactid' => (int) $contactId]),
                "removing contact #$contactId of client #$clientId");
        }
        $invitations = UserInvite::ofAccount($clientId)->pending()->get();
        foreach ($invitations as $invite) {
            $invite->cancel();
        }

        $contactAddress = 'kept';
        if (!IapRepository::sameAddress((string) Capsule::table('tblclients')->where('id', $clientId)->value('email'), $address)) {
            self::requireSuccess(localAPI('UpdateClient', ['clientid' => $clientId, 'email' => $address, 'skipvalidation' => true]),
                "setting client #$clientId's contact address to the address its owner login #$loginId proved (another client may use it:"
                . ' an administrator settles which client keeps it)');
            $contactAddress = 'set';
        }

        return ['otherUsers' => count($users), 'contacts' => count($contacts), 'invitations' => count($invitations),
            'contactAddress' => $contactAddress];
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

    /** What a closing removed, for the activity log: the counts that are not zero. */
    private static function describe(array $removed): string
    {
        $parts = [];
        foreach ($removed as $what => $count) {
            if ($what === 'contactAddress') {
                $parts[] = "contact address $count";
            } elseif ($count > 0) {
                $parts[] = "$what $count";
            }
        }

        return 'removed: ' . ($parts === [] ? 'nothing' : implode(', ', $parts));
    }

    /**
     * What earlier versions left, brought to the state attaching makes now (run once by hand after
     * an upgrade from 1.8.26 or older; README, Upgrading). Each step holds the address's lock and
     * checks the owner's own address first:
     *  1. accounts 1.8.23 and older held behind their email gate (requires_email_verification):
     *     the owner login is secured when one of the account's Google or Apple sign-ins reports the
     *     owner's own address; the flag is cleared either way;
     *  2. accounts a Google or Apple sign-in of the owner's address joined before 1.8.24 while the
     *     owner had not confirmed it: the owner login is secured;
     *  3. logins 1.8.24 and 1.8.25 secured without closing their accounts to others (found by the
     *     activity log line each securing left): their accounts are closed to others now, their
     *     password and confirmation left as they are.
     * WHMCS's password-reset link goes to the owners only when $mailOwners says so.
     *
     * @return array{secured: int, closed: array<int, array<string,int|string>>} the logins secured, and per
     *         login of step 3 what was removed
     */
    public function secureAccountsFromEarlierVersions(IapRepository $repo, bool $mailOwners = false): array
    {
        $secured = 0;
        $flagged = Capsule::table('mod_vpnhood_iap_users')
            ->where('requires_email_verification', 1)
            ->get(['id', 'client_id']);
        foreach ($flagged as $row) {
            $owner = $row->client_id !== null ? $repo->clientOwnerUser((int) $row->client_id) : null;
            if ($row->client_id !== null && $owner === null) {
                $repo->alert("vpnhoodiap: held app account #{$row->id}'s client #{$row->client_id} has no owner login: nothing secured.");
            } elseif ($owner !== null && $repo->providerReportsAddress((int) $row->id, (string) $owner->email)
                && $this->secureLogin($repo, $owner, (int) $row->client_id,
                    $repo->accountsVouchingFor((int) $row->client_id, (string) $owner->email), (string) $owner->email, null, $mailOwners)) {
                $secured++;
            }
            Capsule::table('mod_vpnhood_iap_users')->where('id', (int) $row->id)
                ->update(['requires_email_verification' => 0, 'updated_at' => date('Y-m-d H:i:s')]);
        }

        foreach ($repo->clientsVouchedForUnconfirmedOwners() as $row) {
            $owner = User::find($row['login_id']);
            if ($owner !== null && $this->secureLogin($repo, $owner, $row['client_id'], $row['user_ids'], (string) $owner->email,
                null, $mailOwners)) {
                $secured++;
            }
        }

        return ['secured' => $secured, 'closed' => $this->closeEarlierSecuredAccounts($repo, $mailOwners)];
    }

    /**
     * Step 3 of the upgrade: the logins 1.8.24 and 1.8.25 secured, whose accounts a securing now
     * closes to others but theirs were not. Their password and confirmation stay as they are; the
     * app accounts on the client that a Google or Apple sign-in with the login's address vouches for
     * are the ones kept. A login whose contact address WHMCS refuses (another client uses it) has the
     * rest done, and an administrator is told.
     *
     * @return array<int, array<string,int|string>> per login, what was removed
     */
    private function closeEarlierSecuredAccounts(IapRepository $repo, bool $mailOwners): array
    {
        $clients = [];
        $lines = Capsule::table('tblactivitylog')->where('description', 'like', self::SECURED_LINE . '%')
            ->orderBy('id')->get(['description', 'userid']);
        foreach ($lines as $line) {
            if (preg_match('/#(\d+);/', (string) $line->description, $m)) {
                $clients[(int) $m[1]] = (int) $line->userid;
            }
        }

        $report = [];
        foreach ($clients as $loginId => $clientId) {
            if ($this->closedAlready($loginId)) {
                continue;
            }
            $login = User::find($loginId);
            if ($login === null) {
                continue;
            }
            $address = (string) $login->email;
            $report[$loginId] = IapRepository::withAddressLock($address, function () use ($repo, $login, $loginId, $clientId,
                $address, $mailOwners) {
                $clientId = $clientId > 0 && in_array($clientId, $this->ownedClientIds($login), true) ? $clientId : 0;
                $retained = $clientId > 0 ? $repo->accountsVouchingFor($clientId, $address) : [];
                if ($clientId > 0 && $retained === [] && Capsule::table('mod_vpnhood_iap_users')->where('client_id', $clientId)->exists()) {
                    $repo->alert("vpnhoodiap: no app account on client #$clientId vouches for login #$loginId's address any more:"
                        . ' its account was not closed to others, for an administrator to look at.');

                    return ['stopped' => 'no app account on the client vouches for the login\'s address'];
                }
                try {
                    $removed = $this->closeToOthers($repo, $login, $clientId, $retained, $address, null);
                } catch (\RuntimeException $e) {
                    $repo->alert("vpnhoodiap: closing login #$loginId's account to others stopped: " . $e->getMessage());

                    return ['stopped' => $e->getMessage()];
                }
                if ($mailOwners) {
                    $this->mailPasswordReset($login);
                }
                logActivity("VpnHood! IAP: login #$loginId; its account closed to others after an earlier securing, "
                    . self::describe($removed) . ($mailOwners ? ', a password-reset link mailed' : ', no mail sent'), $clientId);

                return $removed;
            });
        }

        return $report;
    }

    /** Whether a securing or an earlier closing already closed the login's account to others. */
    private function closedAlready(int $loginId): bool
    {
        return Capsule::table('tblactivitylog')->where('description', 'like', "%login #$loginId;%")
            ->where(function ($query) {
                foreach (self::CLOSED_MARKS as $mark) {
                    $query->orWhere('description', 'like', "%$mark%");
                }
            })->exists();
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
