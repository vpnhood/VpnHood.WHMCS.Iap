<?php
/**
 * identity-attach.test.php — an app identity joining a WHMCS account that already exists
 * (AccountService::attachIdentity, one rule for the purchase and the Google/Apple sign-in):
 *
 *   1. an owner login that never confirmed its address, signed in on the website, with what a
 *      stranger who registered the address could set up (a second factor, a security question,
 *      a sign-in link, a contact, a user, a pending invitation, their own contact address, a
 *      password session with a restore key and pending challenges, another app account on the
 *      client): a Google sign-in joins the password's app account and its purchase secures the
 *      login. All of that is gone, but the sign-in links of the Google account that has the
 *      proven address; the buying session stays open, the purchase delivers, WHMCS mails one
 *      password-reset link, and the address reads confirmed;
 *   2. that link sets a new password, which signs in, and the codes page shows the code;
 *   3. an unconfirmed owner signs in to the app by its password, gets its account and a code; a
 *      Google sign-in secures the login, and the old password fails in the app; a session issued
 *      while the password changed is revoked; the address lock holds one request at a time;
 *   4. a password sign-in counts for its address only while its login still has it (WHMCS clears
 *      the login's confirmation when the address changes) and owns the account's client;
 *   5. a confirmed owner: joined, nothing changes; of several open clients the one with the proven
 *      contact address, never a closed one;
 *   6. a client whose contact address matches while its owner has another address: not joined; the
 *      purchase's new client gets no contact address (WHMCS refuses the duplicate) and so no WHMCS
 *      mail, which the module reports;
 *   7. a login with the address that owns no account: secured and the new account made under it;
 *      a purchase whose account step fails is parked;
 *   8. the password form's refusal: it secures a login a Google sign-in of the account vouches for,
 *      and otherwise mails WHMCS's confirmation link, at most once every 15 minutes;
 *   9. the upgrade command (AccountService::secureAccountsFromEarlierVersions): the same address
 *      check before it secures;
 *  10. one address comparison (plus-tags and accents distinct), and the address confirmed last, so
 *      a failed step is retried;
 *  11. a binding to a closed client or a disputed one is dropped; securing re-checks the login under
 *      the address lock; a contact address WHMCS refuses, or several clients to choose from, park
 *      the purchase; a client with no owner row has no owner;
 *  12. the upgrade closes to others the accounts of logins 1.8.24 and 1.8.25 secured, leaving their
 *      password and confirmation, mailing nothing, and reporting per login what it removed.
 *
 * ⚠ Places THREE real orders on a vpnhoodstore product, as redeem.test.php does: their access
 * tokens are terminated and the orders deleted in cleanup. Product: env IAP_TEST_PID, else the
 * first vpnhoodstore product. The rest is throwaway clients and logins on @vpnhood.test and one
 * security question, all removed again. Mail is read from the box's mail catcher (Mailpit;
 * MAILPIT_URL overrides its default address).
 */

require __DIR__ . '/lib/common.php';

requireIapLib(
    'ApiException.php',
    'IapRepository.php',
    'Auth/SessionService.php',
    'Auth/PasswordSignInService.php',
    'Stores/Dto/PurchaseRecord.php',
    'Stores/Dto/StoreNotification.php',
    'Stores/StoreAdapterInterface.php',
    'Provisioning/AccountService.php',
    'Provisioning/AccountDeletionService.php',
    'Provisioning/ClientProvisioner.php',
    'Provisioning/OrderProvisioner.php',
    'Provisioning/DeliveryReader.php',
    'Provisioning/EntitlementService.php',
    'Provisioning/RenewalService.php',
    'Provisioning/TermSync.php'
);

use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\VpnHoodIap\ApiException;
use WHMCS\Module\Addon\VpnHoodIap\Auth\PasswordSignInService;
use WHMCS\Module\Addon\VpnHoodIap\Auth\SessionService;
use WHMCS\Module\Addon\VpnHoodIap\IapRepository;
use WHMCS\Module\Addon\VpnHoodIap\Provisioning\AccountService;
use WHMCS\Module\Addon\VpnHoodIap\Provisioning\ClientProvisioner;
use WHMCS\Module\Addon\VpnHoodIap\Provisioning\EntitlementService;
use WHMCS\Module\Addon\VpnHoodIap\Stores\Dto\PurchaseRecord;
use WHMCS\Module\Addon\VpnHoodIap\Stores\Dto\StoreNotification;
use WHMCS\Module\Addon\VpnHoodIap\Stores\StoreAdapterInterface;
use WHMCS\User\User;
use WHMCS\User\User\UserInvite;

/** A scripted store that answers the one purchase it was given. */
class AttachStoreAdapter implements StoreAdapterInterface
{
    public function __construct(private PurchaseRecord $record)
    {
    }

    public function storeId(): string
    {
        return 'googleplay';
    }

    public function verifyPurchase(array $app, array $proof): PurchaseRecord
    {
        return $this->record;
    }

    public function parseNotification(array $app, array $headers, string $rawBody, array $query): StoreNotification
    {
        throw new \RuntimeException('not used in this test');
    }

    public function refresh(array $app, string $purchaseKey, string $storeProductId): PurchaseRecord
    {
        return $this->record;
    }

    public function finalize(array $app, PurchaseRecord $record): void
    {
    }

    public function listVoidedPurchases(array $app, int $sinceUnix): array
    {
        return [];
    }
}

/** The website as one browser sees it: one cookie jar, redirects reported rather than followed. */
final class Browser
{
    private string $jar;

    public function __construct()
    {
        $this->jar = (string) tempnam(sys_get_temp_dir(), 'iap-attach-');
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    /** @return array{0: int, 1: string, 2: string} status, Location, body */
    public function go(string $method, string $pathOrUrl, array $form = []): array
    {
        $url = str_starts_with($pathOrUrl, 'http') ? $pathOrUrl : SITE_URL . '/' . ltrim($pathOrUrl, '/');
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_TIMEOUT        => 30,
        ]);
        if ($method === 'POST') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $raw = (string) curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        curl_close($curl);
        $location = preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $headerSize), $m) ? $m[1] : '';

        return [$status, $location, substr($raw, $headerSize)];
    }

    /** Sign in through WHMCS's own form (a right password only: WHMCS bans an address that keeps failing). */
    public function signIn(string $email, string $password, bool $rememberMe = false): bool
    {
        [, , $page] = $this->go('GET', 'index.php?rp=/login');
        $form = ['token' => self::formToken($page), 'username' => $email, 'password' => $password];
        if ($rememberMe) {
            $form['rememberme'] = 'on';
        }
        [$status, $location] = $this->go('POST', 'index.php?rp=/login', $form);

        return $status === 302 && !str_contains($location, 'login');
    }

    /** What the codes page gives this browser: 'codes', 'held' (VpnHood! Verify's gate), 'signed out', or what came. */
    public function codesPage(?string &$body = null): string
    {
        [$status, $location, $body] = $this->go('GET', 'index.php?m=vpnhoodiap');

        return match (true) {
            $status === 302 && str_contains($location, 'rp=/login') => 'signed out',
            $status === 302 && str_contains($location, 'm=vpnhoodverify') => 'held',
            $status === 200 && str_contains($body, 'vpnhoodiap-import-code') => 'codes',
            default => "$status $location",
        };
    }

    public static function formToken(string $page): string
    {
        return preg_match('~name="token" value="([^"]+)"~', $page, $m) ? $m[1] : '';
    }

    /** The hidden fields a browser would post back with the page's form (WHMCS's token, the reset's answer...). */
    public static function hiddenFields(string $page): array
    {
        $fields = [];
        preg_match_all('~<input[^>]*type="hidden"[^>]*>~i', $page, $inputs);
        foreach ($inputs[0] as $input) {
            if (preg_match('~name="([^"]+)"~', $input, $name) && !isset($fields[$name[1]])) {
                $fields[$name[1]] = preg_match('~value="([^"]*)"~', $input, $value) ? html_entity_decode($value[1]) : '';
            }
        }

        return $fields;
    }
}

/** The box's mail catcher, as JSON. */
function mailpit(string $path): array
{
    $curl = curl_init(rtrim(getenv('MAILPIT_URL') ?: 'http://127.0.0.1:8025', '/') . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $raw = (string) curl_exec($curl);
    curl_close($curl);

    return json_decode($raw, true) ?: [];
}

/** The app's own API over HTTP. @return array{0: int, 1: ?array} status, body */
function apiJson(string $method, string $path, ?array $body, ?string $token = null): array
{
    $curl = curl_init(SITE_URL . '/modules/addons/vpnhoodiap/api.php/v1' . $path);
    $headers = ['Content-Type: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_TIMEOUT        => 30,
    ]);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = (string) curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    return [$status, json_decode($raw, true)];
}

/** The subjects of the mails the address got. */
function mailedSubjects(string $email): array
{
    $found = mailpit('/api/v1/search?query=' . rawurlencode('to:' . strtolower($email)));

    return array_map(fn ($message) => (string) ($message['Subject'] ?? ''), $found['messages'] ?? []);
}

/** The password-reset links WHMCS mailed the address. */
function mailedResetLinks(string $email): array
{
    $links = [];
    $found = mailpit('/api/v1/search?query=' . rawurlencode('to:' . strtolower($email)));
    foreach ($found['messages'] ?? [] as $message) {
        $full = mailpit('/api/v1/message/' . rawurlencode((string) $message['ID']));
        if (preg_match('~https?://[^\s"<>]+/password/reset/redeem/[A-Za-z0-9_-]+~', ($full['Text'] ?? '') . ' ' . ($full['HTML'] ?? ''), $m)) {
            $links[] = html_entity_decode($m[0]);
        }
    }

    return $links;
}

function makeClient(string $email, string $password, string $label, array &$clientIds): int
{
    $result = localAPI('AddClient', [
        'firstname'      => 'Attach',
        'lastname'       => $label,
        'email'          => $email,
        'password2'      => $password,
        'country'        => 'US',
        'skipvalidation' => true,
        'noemail'        => true,
    ]);
    if (($result['result'] ?? '') !== 'success') {
        throw new RuntimeException('AddClient failed: ' . json_encode($result));
    }
    $clientIds[] = (int) $result['clientid'];

    return (int) $result['clientid'];
}

function loginOf(string $email): ?User
{
    return User::whereRaw('LOWER(email) = ?', [strtolower($email)])->first();
}

function newPassword(string $prefix): string
{
    return $prefix . '-' . bin2hex(random_bytes(8)) . '!a9';
}

function securedLine(int $loginId): string
{
    return 'VpnHood! IAP: an app identity proved the address of login #' . $loginId . ';%';
}

function makeRecord(string $externalUid, string $purchaseKey): PurchaseRecord
{
    return new PurchaseRecord(
        store: 'googleplay',
        purchaseKey: $purchaseKey,
        storeOrderId: 'ITEST.' . strtoupper(bin2hex(random_bytes(5))),
        storeProductId: 'vh_itest',
        basePlanId: 'monthly',
        obfuscatedUid: $externalUid,
        state: PurchaseRecord::STATE_ACTIVE,
        expiryTimeUnix: time() + 30 * 86400,
        autoRenewing: true,
        acknowledged: false,
        linkedPurchaseKey: null,
        isTest: true,
        amount: null,
        currency: null,
        raw: ['fixture' => true],
    );
}

if (!iapModuleActive($db)) {
    bad('addon not active — run the activation test first');
    finish();
}
$pid = (int) (getenv('IAP_TEST_PID') ?: 0);
if ($pid === 0) {
    $product = one($db, "SELECT id, name FROM tblproducts WHERE servertype='vpnhoodstore' ORDER BY id LIMIT 1");
    if (!$product) {
        bad('no vpnhoodstore product exists on this install');
        finish();
    }
    $pid = (int) $product['id'];
}

$marker = 'attach-' . bin2hex(random_bytes(4));
$now = date('Y-m-d H:i:s');
$testStart = date('Y-m-d H:i:s');
$repo = new IapRepository();
$accounts = new AccountService();
$passwords = new PasswordSignInService($repo);
$emailHashes = [];
$clientIds = [];
$loginIds = [];
$createdOrderIds = [];
$questionId = 0;

$appId = (int) Capsule::table('mod_vpnhood_iap_apps')->insertGetId([
    'store'         => 'googleplay',
    'package_name'  => "com.vpnhood.$marker",
    'webhook_token' => bin2hex(random_bytes(24)),
    'status'        => 'active',
    'created_at'    => $now,
    'updated_at'    => $now,
]);
Capsule::table('mod_vpnhood_iap_products')->insert([
    'app_id'               => $appId,
    'store_product_id'     => 'vh_itest',
    'store_base_plan_id'   => 'monthly',
    'whmcs_product_id'     => $pid,
    'billing_cycle_months' => 1,
    'enabled'              => 1,
]);
$app = $repo->getApp($appId);

try {
    // -- 1. an owner login that never confirmed its address, and what a stranger set up around it --
    $heldEmail = "Attach-Held-$marker@VpnHood.test";
    $heldPassword = newPassword('Ah');
    $heldClientId = makeClient($heldEmail, $heldPassword, 'Held', $clientIds);
    $held = loginOf($heldEmail);
    $held !== null && !$held->emailVerified()
        ? ok('premise: a fresh client\'s owner login has not confirmed its address')
        : bad('premise broken: the fresh owner login is missing or reads confirmed');

    $site = new Browser();
    $site->signIn($heldEmail, $heldPassword, true) ? ok('the owner signed in on the website (remember me on)') : bad('the owner could not sign in on the website');
    $before = $site->codesPage();
    in_array($before, ['held', 'codes'], true) ? ok("the website session works before the join ($before)") : bad("the website session does not work before the join: $before");
    (string) Capsule::table('tblusers')->where('id', $held->id)->value('remember_token') !== ''
        ? ok('premise: the login holds a remember-me token') : bad('premise broken: no remember-me token after signing in with remember me');

    $questionId = (int) Capsule::table('tbladminsecurityquestions')->insertGetId([
        'question' => encrypt("identity-attach $marker"), 'created_at' => $now, 'updated_at' => $now,
    ]);
    $held->setSecurityQuestion($questionId, 'blue');
    $held->save();
    $tfa = new \WHMCS\TwoFactorAuthentication();
    $tfa->setUser($held);
    $tfa->activateUser('totp', ['secret' => implode('', array_map(fn () => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[random_int(0, 31)], range(1, 16)))]);
    $held = User::find($held->id);
    $strangerAddress = "attach-stranger-$marker@vpnhood.test";
    $admin = (string) Capsule::table('tbladmins')->where('disabled', 0)->orderBy('id')->value('username');
    $guestEmail = "attach-guest-$marker@vpnhood.test";
    $invites = [
        localAPI('CreateClientInvite', ['client_id' => $heldClientId, 'email' => $guestEmail, 'permissions' => 'profile,products'], $admin),
        localAPI('CreateClientInvite', ['client_id' => $heldClientId, 'email' => "attach-pending-$marker@vpnhood.test", 'permissions' => 'profile,products'], $admin),
    ];
    $added = localAPI('AddUser', ['firstname' => 'Attach', 'lastname' => 'Guest', 'email' => $guestEmail, 'password2' => newPassword('Gu')]);
    $guestId = (int) ($added['user_id'] ?? 0);
    $loginIds[] = $guestId;
    UserInvite::ofAccount($heldClientId)->pending()->where('email', $guestEmail)->first()?->accept(User::find($guestId));
    $contact = localAPI('AddContact', ['clientid' => $heldClientId, 'firstname' => 'Stranger', 'lastname' => 'Contact', 'email' => "attach-contact-of-$marker@vpnhood.test"]);
    localAPI('UpdateClient', ['clientid' => $heldClientId, 'email' => $strangerAddress, 'skipvalidation' => true]);
    Capsule::table('tblauthn_account_links')->insert(['provider' => 'Google', 'remote_user_id' => "stranger-$marker",
        'user_id' => (int) $held->id, 'client_id' => null, 'created_at' => $now, 'updated_at' => $now]);
    // links of Google accounts: the owner's own (its claims as JSON, and as WHMCS's model saves a claims string), one of
    // another address, and one whose address Google did not verify
    $ownClaims = json_encode(['sub' => "own-$marker", 'email' => strtolower($heldEmail), 'email_verified' => true]);
    foreach (["own-$marker" => $ownClaims, "own-model-$marker" => json_encode($ownClaims),
        "stranger-google-$marker" => json_encode(['email' => $strangerAddress, 'email_verified' => true]),
        "stranger-unverified-$marker" => json_encode(['email' => $heldEmail, 'email_verified' => false])] as $subject => $metadata) {
        Capsule::table('tblauthn_account_links')->insert(['provider' => 'google_signin', 'remote_user_id' => $subject,
            'user_id' => (int) $held->id, 'client_id' => null, 'metadata' => $metadata, 'created_at' => $now, 'updated_at' => $now]);
    }
    // the stranger's own password sign-in to the app, and another app account on the client
    $handle = $repo->createUserForWhmcsClient((string) $held->id, $heldEmail, false, 'Stranger', $heldClientId);
    $strangerToken = (new SessionService($repo))->issue((int) $handle['id'])['token'];
    $other = $repo->findOrCreateUser('google', "$marker-other", "attach-other-$marker@vpnhood.test", true, 'Other');
    $repo->linkUserClient((int) $other['id'], $heldClientId);
    $otherToken = (new SessionService($repo))->issue((int) $other['id'])['token'];
    foreach ([(int) $handle['id'], (int) $other['id']] as $userId) {
        Capsule::table('mod_vpnhood_iap_restore_credentials')->insert(['user_id' => $userId,
            'credential_id' => "$marker-$userId", 'public_key_pem' => 'fixture', 'origin' => 'fixture', 'created_at' => $now]);
        Capsule::table('mod_vpnhood_iap_restore_challenges')->insert(['purpose' => 'register',
            'challenge_hash' => hash('sha256', "$marker-$userId"), 'user_id' => $userId, 'expires_at' => date('Y-m-d H:i:s', time() + 300), 'created_at' => $now]);
    }
    Capsule::table('mod_vpnhood_iap_login_challenges')->insert(['token_hash' => hash('sha256', "$marker-challenge"),
        'whmcs_user_id' => (int) $held->id, 'package_name' => 'com.vpnhood.test', 'attempts' => 0,
        'expires_at' => date('Y-m-d H:i:s', time() + 300), 'created_at' => $now]);
    $held->hasTwoFactorAuthEnabled() && (int) $held->security_question_id === $questionId
        && ($invites[0]['result'] ?? '') === 'success' && ($invites[1]['result'] ?? '') === 'success'
        && Capsule::table('tblusers_clients')->where('client_id', $heldClientId)->where('auth_user_id', $guestId)->exists()
        && ($contact['result'] ?? '') === 'success'
        && (string) Capsule::table('tblclients')->where('id', $heldClientId)->value('email') === $strangerAddress
        ? ok('premise: the stranger\'s second factor, security question, link, contact, user, invitation, address, password session, restore keys, challenges and other app account are in place')
        : bad('premise broken: the stranger\'s setup is not in place: ' . json_encode([$invites, $contact]));

    $buyer = $repo->findOrCreateUser('google', "$marker-held", strtolower($heldEmail), true, 'Held Buyer');
    (int) $buyer['id'] === (int) $handle['id']
        ? ok('a Google sign-in with the address joins the app account the password sign-in made (that password sign-in still holds)')
        : bad('the Google sign-in made another account');
    $buyerToken = (new SessionService($repo))->issue((int) $buyer['id'], null, $repo->identityId('google', "$marker-held"))['token'];
    $buyerSessionId = (int) Capsule::table('mod_vpnhood_iap_sessions')->where('token_hash', hash('sha256', $buyerToken))->value('id');
    $mailsBefore = count(mailedResetLinks($heldEmail));
    $record = makeRecord((string) $buyer['external_uid'], "itest-attach-$marker");
    $result = (new EntitlementService($repo))->redeem($app, $record, $repo->getUser((int) $buyer['id']) + ['session_id' => $buyerSessionId],
        new AttachStoreAdapter($record));
    $orderId = (int) Capsule::table('mod_vpnhood_iap_purchases')->where('purchase_key', $record->purchaseKey)->value('whmcs_order_id');
    if ($orderId > 0) {
        $createdOrderIds[] = $orderId;
    }
    $accessCode = (string) ($result['accessCode'] ?? '');
    ($result['state'] ?? '') === 'provisioned' && $accessCode !== ''
        ? ok('the purchase provisioned and delivered its code') : bad('the purchase did not deliver: ' . json_encode($result));
    (int) ($repo->getUser((int) $buyer['id'])['client_id'] ?? 0) === $heldClientId
        ? ok('the buyer\'s account stays on the client') : bad('the buyer\'s account lost the client');
    Capsule::table('mod_vpnhood_iap_sessions')->where('id', $buyerSessionId)->exists()
        ? ok('the buying session stays open (the app reads the code it just bought)') : bad('the buying session was ended');
    !Capsule::table('mod_vpnhood_iap_sessions')->where('token_hash', hash('sha256', $strangerToken))->exists()
        ? ok('the password\'s session on that account is ended') : bad('the password\'s session survived');
    $kept = Capsule::table('mod_vpnhood_iap_identities')->where('user_id', (int) $buyer['id'])->get(['provider', 'email']);
    count($kept) === 1 && $kept[0]->provider === 'google' && IapRepository::sameAddress((string) $kept[0]->email, $heldEmail)
        ? ok('the account keeps only its Google sign-in with the proven address: the stranger\'s password sign-in is gone')
        : bad('the account kept other sign-ins: ' . json_encode($kept));

    $held = User::find($held->id);
    !$held->verifyPassword($heldPassword) ? ok('the old password no longer verifies') : bad('the old password still verifies');
    $held->emailVerified() ? ok('the address reads confirmed') : bad('the address still reads unconfirmed');
    (string) Capsule::table('tblusers')->where('id', $held->id)->value('remember_token') === ''
        ? ok('the remember-me token is gone') : bad('the remember-me token is still there');
    !$held->hasTwoFactorAuthEnabled() ? ok('the second factor is gone') : bad('the second factor is still on');
    (int) $held->security_question_id === 0 ? ok('the security question is gone') : bad('the security question is still set');
    $linksLeft = Capsule::table('tblauthn_account_links')->where('user_id', $held->id)->orderBy('id')->pluck('remote_user_id')->all();
    $linksLeft === ["own-$marker", "own-model-$marker"]
        ? ok('the sign-in links are gone, but those of the Google account that has the proven address')
        : bad('the sign-in links left are not the owner\'s own: ' . json_encode($linksLeft));
    !Capsule::table('tblusers_clients')->where('client_id', $heldClientId)->where('auth_user_id', $guestId)->exists()
        ? ok('the user on the account is removed') : bad('the user on the account is still there');
    !Capsule::table('tblcontacts')->where('userid', $heldClientId)->exists() ? ok('the contact is dropped') : bad('the contact is still there');
    UserInvite::ofAccount($heldClientId)->pending()->count() === 0 ? ok('the pending invitation is cancelled') : bad('the pending invitation is still open');
    IapRepository::sameAddress((string) Capsule::table('tblclients')->where('id', $heldClientId)->value('email'), $heldEmail)
        ? ok('the client\'s contact address is the proven one again') : bad('the client\'s contact address is still the stranger\'s');
    $otherRow = $repo->getUser((int) $other['id']);
    $otherRow['client_id'] === null && !Capsule::table('mod_vpnhood_iap_sessions')->where('token_hash', hash('sha256', $otherToken))->exists()
        ? ok('the other app account is taken off the client and signed out') : bad('the other app account kept the client or its session');
    !Capsule::table('mod_vpnhood_iap_restore_credentials')->where('credential_id', 'like', "$marker-%")->exists()
        && !Capsule::table('mod_vpnhood_iap_restore_challenges')->whereIn('user_id', [(int) $handle['id'], (int) $other['id']])->exists()
        ? ok('their restore keys and challenges are gone') : bad('a restore key or challenge survived');
    !Capsule::table('mod_vpnhood_iap_login_challenges')->where('whmcs_user_id', $held->id)->exists()
        ? ok('the pending password challenge is gone') : bad('the pending password challenge survived');
    ($after = $site->codesPage()) === 'signed out' ? ok('the website session is over') : bad("the website session survived: $after");
    Capsule::table('tblactivitylog')->where('userid', $heldClientId)->where('description', 'like', securedLine((int) $held->id))->exists()
        ? ok('the activity log says what happened to the login') : bad('no activity log line for the secured login');
    $links = [];
    for ($i = 0; $i < 10 && count($links) <= $mailsBefore; $i++) {
        $links = mailedResetLinks($heldEmail);
        if (count($links) <= $mailsBefore) {
            sleep(1);
        }
    }
    count($links) === $mailsBefore + 1 ? ok('WHMCS mailed one password-reset link to the proven address') : bad('password-reset mails: ' . (count($links) - $mailsBefore));

    // -- 2. the owner sets a password with that link ------------------------------------------------
    $reset = new Browser();
    $buyerPassword = newPassword('Nb');
    if ($links !== []) {
        [, $next] = $reset->go('GET', $links[0]);
        [$status, , $page] = $reset->go('GET', $next !== '' ? $next : 'index.php?rp=/password/reset/change');
        str_contains($page, 'name="newpw"') ? ok('the mailed link opens the new-password form') : bad("the mailed link did not open the new-password form (HTTP $status)");
        $reset->go('POST', 'index.php?rp=/password/reset/change',
            Browser::hiddenFields($page) + ['newpw' => $buyerPassword, 'confirmpw' => $buyerPassword]);
    }
    User::find($held->id)->verifyPassword($buyerPassword) ? ok('the new password is set') : bad('the new password was not set');
    $owner = new Browser();
    $owner->signIn($heldEmail, $buyerPassword) ? ok('the new password signs in on the website') : bad('the new password does not sign in');
    $codesBody = '';
    ($page = $owner->codesPage($codesBody)) === 'codes' ? ok('the codes page opens') : bad("the codes page did not open: $page");
    // shown as the app shows a code, in groups of four
    $accessCode !== '' && str_contains($codesBody, htmlspecialchars(implode('-', str_split($accessCode, 4)), ENT_QUOTES))
        ? ok('the codes page shows the purchase\'s code') : bad('the codes page does not show the purchase\'s code');

    // -- 3. an unconfirmed owner in the app by its password ---------------------------------------------
    $appEmail = "attach-app-$marker@vpnhood.test";
    $appPassword = newPassword('Ap');
    $appClientId = makeClient($appEmail, $appPassword, 'App', $clientIds);
    $appLogin = loginOf($appEmail);
    $emailHashes[] = hash('sha256', $appEmail);
    [$status, $body] = apiJson('POST', '/auth/sessions', ['email' => $appEmail, 'password' => $appPassword, 'packageName' => "com.vpnhood.$marker"]);
    $appToken = (string) ($body['accessToken'] ?? '');
    $status === 201 && $appToken !== ''
        ? ok('an owner login that never confirmed its address signs in to the app with its password')
        : bad("that password sign-in answered $status: " . json_encode($body));
    $handleId = (int) Capsule::table('mod_vpnhood_iap_identities')->where('provider', 'whmcs')
        ->where('provider_subject', (string) $appLogin->id)->value('user_id');
    $appHandle = $repo->getUser($handleId);
    $appHandle !== null && (int) $appHandle['client_id'] === $appClientId
        ? ok('…into its own account') : bad('the password sign-in did not reach its own account');
    $record = makeRecord((string) ($appHandle['external_uid'] ?? ''), "itest-password-$marker");
    $result = (new EntitlementService($repo))->redeem($app, $record, $appHandle ?? [], new AttachStoreAdapter($record));
    $orderId = (int) Capsule::table('mod_vpnhood_iap_purchases')->where('purchase_key', $record->purchaseKey)->value('whmcs_order_id');
    if ($orderId > 0) {
        $createdOrderIds[] = $orderId;
    }
    $appCode = (string) ($result['accessCode'] ?? '');
    ($result['state'] ?? '') === 'provisioned' && $appCode !== ''
        ? ok('a purchase on that password session delivers its code') : bad('the password session\'s purchase did not deliver: ' . json_encode($result));
    User::find($appLogin->id)->verifyPassword($appPassword)
        ? ok('…and secures nothing: a password proves the login, not the mailbox') : bad('a password session secured its own login');
    [$status, $body] = apiJson('GET', '/account', null, $appToken);
    $status === 200 && ($body['accessCodeInfo']['accessCode'] ?? '') === $appCode
        ? ok('the app reads the account and its code over the password session') : bad("GET /account answered $status without the code");
    $joined = $repo->findOrCreateUser('google', "$marker-app", $appEmail, true, 'App Buyer');
    $appSessionId = (int) Capsule::table('mod_vpnhood_iap_sessions')->where('token_hash', hash('sha256', $appToken))->value('id');
    $accounts->attachIdentity($repo, $joined, $appEmail, $appSessionId) === $appClientId
        ? ok('a Google sign-in with the address joins that account, which keeps its client') : bad('the joined account lost its client');
    $googleToken = (new SessionService($repo))->issue((int) $joined['id'], null, $repo->identityId('google', "$marker-app"))['token'];
    $appLogin = User::find($appLogin->id);
    !$appLogin->verifyPassword($appPassword) && $appLogin->emailVerified()
        ? ok('the Google sign-in secures the login') : bad('the Google sign-in left the login as it was');
    [$status] = apiJson('GET', '/account', null, $appToken);
    $status === 401 ? ok('the password\'s app session is over, though named as the attaching request\'s: a password never keeps one')
        : bad("the password's app session still answers $status");
    [$status] = apiJson('GET', '/account', null, $googleToken);
    $status === 200 ? ok('the Google sign-in\'s own session answers') : bad("the Google sign-in's session answers $status");
    try {
        $passwords->signInWithPassword($appEmail, $appPassword, 'com.vpnhood.test');
        bad('the old password still signs in to the app');
    } catch (ApiException $e) {
        $e->getHttpStatus() === 401 && $e->getErrorCode() === 'invalid_credentials'
            ? ok('the old password fails in the app too') : bad('old password → ' . $e->getHttpStatus() . ' ' . $e->getErrorCode());
    }

    // a session issued while the password changed underneath it is revoked again
    $raceEmail = "attach-race-$marker@vpnhood.test";
    $raceClientId = makeClient($raceEmail, newPassword('Ar'), 'Race', $clientIds);
    $raceLogin = loginOf($raceEmail);
    $raceHandle = $repo->createUserForWhmcsClient((string) $raceLogin->id, $raceEmail, false, 'Race', $raceClientId);
    $raceToken = (new SessionService($repo))->issue((int) $raceHandle['id'])['token'];
    $passwords->revokeIfPasswordChanged(User::find($raceLogin->id), $raceToken);
    Capsule::table('mod_vpnhood_iap_sessions')->where('token_hash', hash('sha256', $raceToken))->exists()
        ? ok('a session whose password did not change stays') : bad('a session was revoked though its password did not change');
    $stale = User::find($raceLogin->id);
    $changed = User::find($raceLogin->id);
    $changed->updatePassword(newPassword('Rr'));
    $changed->save();
    try {
        $passwords->revokeIfPasswordChanged($stale, $raceToken);
        bad('a session issued while its password changed was kept');
    } catch (ApiException $e) {
        $e->getErrorCode() === 'invalid_credentials' && !Capsule::table('mod_vpnhood_iap_sessions')->where('token_hash', hash('sha256', $raceToken))->exists()
            ? ok('a session issued while its password changed is revoked (401 invalid_credentials)') : bad('the raced session was not revoked');
    }

    // one request per address at a time: the lock is held while attachIdentity decides
    $lockName = 'vpnhoodiap.address.' . sha1(mb_strtolower($raceEmail, 'UTF-8'));
    $heldElsewhere = IapRepository::withAddressLock(strtoupper($raceEmail),
        fn () => (int) one($db, 'SELECT GET_LOCK(?, 0) AS l', [$lockName])['l']);
    $heldElsewhere === 0 ? ok('while one request holds an address, another cannot take it') : bad('the address lock let a second request in');
    $freeAfter = (int) one($db, 'SELECT GET_LOCK(?, 0) AS l', [$lockName])['l'];
    one($db, 'SELECT RELEASE_LOCK(?) AS r', [$lockName]);
    $freeAfter === 1 ? ok('…and it is free again afterwards') : bad('the address lock was not released');

    // -- 4. a password sign-in counts only while its login still has the address and owns the account --
    $movedEmail = "attach-moved-$marker@vpnhood.test";
    $movedPassword = newPassword('Am');
    $movedClientId = makeClient($movedEmail, $movedPassword, 'Moved', $clientIds);
    $movedLogin = loginOf($movedEmail);
    $movedLogin->setEmailVerificationCompleted();
    $movedHandle = $repo->createUserForWhmcsClient((string) $movedLogin->id, $movedEmail, true, 'Moved', $movedClientId);
    $profile = new Browser();
    $profile->signIn($movedEmail, $movedPassword);
    [, , $page] = $profile->go('GET', 'index.php?rp=/user/profile');
    $profile->go('POST', 'index.php?rp=/user/profile/email/save',
        ['token' => Browser::formToken($page), 'email' => "attach-moved-to-$marker@vpnhood.test", 'existing_password' => $movedPassword]);
    $movedLogin = User::find($movedLogin->id);
    IapRepository::sameAddress((string) $movedLogin->email, "attach-moved-to-$marker@vpnhood.test") && !$movedLogin->emailVerified()
        ? ok('WHMCS clears a login\'s confirmation when its address changes (the website\'s own form)')
        : bad('the address change did not clear the confirmation, or did not happen');
    (int) $repo->findOrCreateUser('google', "$marker-moved", $movedEmail, true, 'Moved Away')['id'] !== (int) $movedHandle['id']
        ? ok('a Google sign-in with the old address does not join the account of a login that moved away from it')
        : bad('the moved login\'s password sign-in still joined a Google sign-in');
    $offEmail = "attach-off-$marker@vpnhood.test";
    $offClientId = makeClient($offEmail, newPassword('Ao'), 'Off', $clientIds);
    $offHandle = $repo->createUserForWhmcsClient((string) loginOf($offEmail)->id, $offEmail, false, 'Off', $offClientId);
    Capsule::table('mod_vpnhood_iap_users')->where('id', (int) $offHandle['id'])->update(['client_id' => null]);
    (int) $repo->findOrCreateUser('google', "$marker-off", $offEmail, true, 'Off')['id'] !== (int) $offHandle['id']
        ? ok('nor the account of one whose account is no longer on its client') : bad('a password sign-in off its client still joined a Google sign-in');

    // -- 5. an owner login that confirmed its address ------------------------------------------------
    $confirmedEmail = "attach-confirmed-$marker@vpnhood.test";
    $confirmedPassword = newPassword('Ac');
    $confirmedClientId = makeClient($confirmedEmail, $confirmedPassword, 'Confirmed', $clientIds);
    $confirmed = loginOf($confirmedEmail);
    $confirmed->setEmailVerificationCompleted();
    $confirmedHash = (string) Capsule::table('tblusers')->where('id', $confirmed->id)->value('password');
    // of its several clients: the open one whose contact address is the proven one, never a closed one
    localAPI('UpdateClient', ['clientid' => $confirmedClientId, 'email' => "attach-elsewhere-$marker@vpnhood.test", 'skipvalidation' => true]);
    $second = localAPI('AddClient', ['firstname' => 'Attach', 'lastname' => 'Second', 'owner_user_id' => (int) $confirmed->id,
        'email' => $confirmedEmail, 'country' => 'US', 'skipvalidation' => true, 'noemail' => true]);
    $secondClientId = (int) ($second['clientid'] ?? 0);
    $clientIds[] = $secondClientId;
    $confirmedUser = $repo->findOrCreateUser('google', "$marker-confirmed", $confirmedEmail, true, 'Confirmed Buyer');
    $accounts->attachIdentity($repo, $confirmedUser, strtoupper($confirmedEmail)) === $secondClientId
        ? ok('a confirmed owner\'s account is joined: of several clients, the one whose contact address is the proven one')
        : bad('the confirmed owner\'s account was not joined to the client with the proven contact address');
    (string) Capsule::table('tblusers')->where('id', $confirmed->id)->value('password') === $confirmedHash
        && User::find($confirmed->id)->verifyPassword($confirmedPassword)
        ? ok('a confirmed owner keeps their password') : bad('a confirmed owner\'s password changed');
    !Capsule::table('tblactivitylog')->where('description', 'like', securedLine((int) $confirmed->id))->exists()
        ? ok('nothing is logged for a confirmed owner') : bad('a confirmed owner was logged as secured');
    $closedEmail = "attach-closed-$marker@vpnhood.test";
    $closedClientId = makeClient($closedEmail, newPassword('Az'), 'Closed', $clientIds);
    loginOf($closedEmail)->setEmailVerificationCompleted();
    localAPI('CloseClient', ['clientid' => $closedClientId]);
    $closedUser = $repo->findOrCreateUser('google', "$marker-closed", $closedEmail, true, 'Closed Buyer');
    $accounts->attachIdentity($repo, $closedUser, $closedEmail) === null
        ? ok('a closed client is never joined') : bad('a closed client was joined');

    // -- 6. the contact address matches while the owner login has another ---------------------------
    $ownerEmail = "attach-owner-$marker@vpnhood.test";
    $contactEmail = "attach-contact-$marker@vpnhood.test";
    $ownerPassword = newPassword('Ao');
    $contactClientId = makeClient($ownerEmail, $ownerPassword, 'Contact', $clientIds);
    localAPI('UpdateClient', ['clientid' => $contactClientId, 'email' => $contactEmail, 'skipvalidation' => true]);
    $contactUser = $repo->findOrCreateUser('google', "$marker-contact", $contactEmail, true, 'Contact Buyer');
    $alertsBefore = Capsule::table('mod_vpnhood_iap_log')->where('action', 'alert')->where('response', 'like', '%with no contact address%')->count();
    $record = makeRecord((string) $contactUser['external_uid'], "itest-contact-$marker");
    $result = (new EntitlementService($repo))->redeem($app, $record, $repo->getUser((int) $contactUser['id']), new AttachStoreAdapter($record));
    $orderId = (int) Capsule::table('mod_vpnhood_iap_purchases')->where('purchase_key', $record->purchaseKey)->value('whmcs_order_id');
    if ($orderId > 0) {
        $createdOrderIds[] = $orderId;
    }
    $newClientId = (int) ($repo->getUser((int) $contactUser['id'])['client_id'] ?? 0);
    if ($newClientId > 0 && $newClientId !== $contactClientId) {
        $clientIds[] = $newClientId;
    }
    ($result['state'] ?? '') === 'provisioned' && $newClientId > 0 && $newClientId !== $contactClientId
        ? ok('an account whose owner signs in with another address is not joined: the purchase gets a new client')
        : bad('the contact-address purchase went wrong: ' . json_encode([$result['state'] ?? null, $newClientId]));
    $newOwner = $newClientId > 0 ? $repo->clientOwnerUser($newClientId) : null;
    $newOwner !== null && IapRepository::sameAddress((string) $newOwner->email, $contactEmail) && $newOwner->emailVerified()
        ? ok('…under a login with the address, confirmed') : bad('the new client\'s owner is not a confirmed login with the address');
    (string) Capsule::table('tblclients')->where('id', $newClientId)->value('email') === ''
        ? ok('the new client has no contact address') : bad('the new client took a contact address');
    $refused = localAPI('UpdateClient', ['clientid' => $newClientId, 'email' => $contactEmail, 'skipvalidation' => true]);
    ($refused['result'] ?? '') !== 'success'
        ? ok('WHMCS refuses it the proven address while another client uses it (' . ($refused['message'] ?? '') . ')')
        : bad('WHMCS gave the new client a contact address another client uses');
    $mailed = localAPI('SendEmail', ['messagename' => 'Client Signup Email', 'id' => $newClientId]);
    ($mailed['result'] ?? '') !== 'success'
        ? ok('WHMCS mails nothing to a client with no contact address (' . ($mailed['message'] ?? '') . ')')
        : bad('WHMCS mailed a client with no contact address');
    Capsule::table('mod_vpnhood_iap_log')->where('action', 'alert')->where('response', 'like', '%with no contact address%')->count() > $alertsBefore
        ? ok('…and the module alerts an administrator') : bad('no alert for the client with no contact address');
    User::find(loginOf($ownerEmail)->id)->verifyPassword($ownerPassword)
        && (string) Capsule::table('tblclients')->where('id', $contactClientId)->value('email') === $contactEmail
        ? ok('the other client is untouched') : bad('the other client was changed');

    // -- 7. a login with the address that owns no account, and a purchase whose account step fails ---
    $loneEmail = "attach-lone-$marker@vpnhood.test";
    $lonePassword = newPassword('Ax');
    $added = localAPI('AddUser', ['firstname' => 'Attach', 'lastname' => 'Lone', 'email' => $loneEmail, 'password2' => $lonePassword]);
    $loneId = (int) ($added['user_id'] ?? 0);
    $loginIds[] = $loneId;
    $unvouchedId = (int) Capsule::table('mod_vpnhood_iap_users')->insertGetId([
        'provider' => 'whmcs', 'provider_subject' => "$marker-unvouched", 'email' => $loneEmail,
        'email_verified_claim' => 0, 'client_id' => null, 'external_uid' => IapRepository::uuidV4(),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $unvouched = $repo->getUser($unvouchedId);
    $record = makeRecord((string) $unvouched['external_uid'], "itest-parked-$marker");
    try {
        (new EntitlementService($repo))->redeem($app, $record, $unvouched, new AttachStoreAdapter($record));
        bad('a purchase whose account could not be settled went through');
    } catch (ApiException $e) {
        $parked = (array) Capsule::table('mod_vpnhood_iap_purchases')->where('purchase_key', $record->purchaseKey)->first(['status', 'last_error', 'whmcs_order_id']);
        $e->getHttpStatus() === 502 && $e->getErrorCode() === 'provisioning_failed'
            && ($parked['status'] ?? '') === 'pending' && str_starts_with((string) ($parked['last_error'] ?? ''), "the buyer's WHMCS account")
            && empty($parked['whmcs_order_id'])
            ? ok('a purchase whose account step fails is parked with a note, no order, and answers 502 provisioning_failed')
            : bad('the failed account step was not parked: ' . $e->getHttpStatus() . ' ' . $e->getErrorCode() . ' ' . json_encode($parked));
    }
    User::find($loneId)->verifyPassword($lonePassword)
        ? ok('…and an app account no Google or Apple sign-in vouches for secures nothing') : bad('an unvouched app account secured the login');
    $loneUser = $repo->findOrCreateUser('google', "$marker-lone", $loneEmail, true, 'Lone Buyer');
    $accounts->attachIdentity($repo, $loneUser, $loneEmail) === null ? ok('a login that owns no account joins nothing') : bad('a login that owns no account was joined');
    $lone = $accounts->loginForNewClient($repo, $loneUser, $loneEmail);
    $lone !== null && (int) $lone->id === $loneId ? ok('the new account goes under that login') : bad('the new account would not go under that login');
    $loneClientId = (new ClientProvisioner())->createClient($loneEmail, 'Lone Buyer', null, $lone);
    $clientIds[] = $loneClientId;
    (int) ($repo->clientOwnerUser($loneClientId)?->id ?? 0) === $loneId
        && (string) Capsule::table('tblclients')->where('id', $loneClientId)->value('email') === $loneEmail
        ? ok('the new account is made under that login, with the address') : bad('the new account is not under that login');
    !User::find($loneId)->verifyPassword($lonePassword) && User::find($loneId)->emailVerified()
        ? ok('that login\'s old password is gone and its address reads confirmed') : bad('that login was not secured');

    // -- 8. the password form's refusal ------------------------------------------------------------
    // an account a Google sign-in of the owner's own address joined (an earlier version) while the owner never confirmed
    $formEmail = "attach-form-$marker@vpnhood.test";
    $formPassword = newPassword('Af');
    $formClientId = makeClient($formEmail, $formPassword, 'Form', $clientIds);
    $formAccount = $repo->findOrCreateUser('google', "$marker-form", $formEmail, true, 'Form Buyer');
    $repo->linkUserClient((int) $formAccount['id'], $formClientId);
    try {
        $passwords->signInToModuleAccount($passwords->signInWithPassword($formEmail, $formPassword, 'com.vpnhood.test')['whmcsUser']);
        bad('the password form opened an account a Google sign-in joined while its owner never confirmed');
    } catch (ApiException $e) {
        $e->getHttpStatus() === 403 && $e->getErrorCode() === 'no_account'
            ? ok('the password form refuses an account a Google sign-in joined while its owner never confirmed (403 no_account)')
            : bad('unsecured owner → ' . $e->getHttpStatus() . ' ' . $e->getErrorCode());
    }
    $form = loginOf($formEmail);
    !$form->verifyPassword($formPassword) && $form->emailVerified()
        && !Capsule::table('mod_vpnhood_iap_identities')->where('provider', 'whmcs')->where('provider_subject', (string) $form->id)->exists()
        ? ok('…and, as that sign-in vouches for the owner\'s address, secures the login, joining nothing')
        : bad('the refusal left the vouched-for login as it was, or joined the password');
    // an account whose owner login has another address than its Google sign-in: nothing can secure it
    $farEmail = "attach-far-$marker@vpnhood.test";
    $farOwnerEmail = "attach-far-owner-$marker@vpnhood.test";
    $farClientId = makeClient($farOwnerEmail, newPassword('Ag'), 'Far', $clientIds);
    $farAccount = $repo->findOrCreateUser('google', "$marker-far", $farEmail, true, 'Far Buyer');
    $repo->linkUserClient((int) $farAccount['id'], $farClientId);
    $farPassword = newPassword('Ah');
    $added = localAPI('AddUser', ['firstname' => 'Attach', 'lastname' => 'Far', 'email' => $farEmail, 'password2' => $farPassword]);
    $loginIds[] = (int) ($added['user_id'] ?? 0);
    User::find((int) ($added['user_id'] ?? 0))?->setEmailVerificationCompleted();
    $confirmations = fn () => count(array_filter(mailedSubjects($farOwnerEmail), fn ($subject) => stripos($subject, 'verification') !== false));
    $confirmationsBefore = $confirmations();
    try {
        $passwords->signInToModuleAccount($passwords->signInWithPassword($farEmail, $farPassword, 'com.vpnhood.test')['whmcsUser']);
        bad('the password form reached a disputed binding');
    } catch (ApiException $e) {
        $e->getHttpStatus() === 403 && $e->getErrorCode() === 'no_account'
            ? ok('the password form refuses a disputed binding (its owner signs in with another address)')
            : bad('disputed binding → ' . $e->getHttpStatus() . ' ' . $e->getErrorCode());
    }
    loginOf($farOwnerEmail)->setEmailVerificationCompleted();
    $farOwnerPassword = newPassword('Ad');
    $farOwnerLogin = loginOf($farOwnerEmail);
    $farOwnerLogin->updatePassword($farOwnerPassword);
    $farOwnerLogin->save();
    try {
        $passwords->signInToModuleAccount($passwords->signInWithPassword($farOwnerEmail, $farOwnerPassword, 'com.vpnhood.test')['whmcsUser']);
        bad('a confirmed owner of another mailbox reached the buyer\'s account by its password');
    } catch (ApiException $e) {
        $e->getHttpStatus() === 403 && $e->getErrorCode() === 'no_account'
            ? ok('…even when its owner confirmed their own address')
            : bad('disputed binding, confirmed owner → ' . $e->getHttpStatus() . ' ' . $e->getErrorCode());
    }
    sleep(2);
    $confirmations() === $confirmationsBefore ? ok('…and nothing is mailed for it') : bad('a confirmation link was mailed for a disputed binding');
    $accounts->attachIdentity($repo, $repo->getUser((int) $farAccount['id']), $farEmail) === null
        && $repo->getUser((int) $farAccount['id'])['client_id'] === null
        ? ok('the next Google sign-in or purchase takes the account off that client') : bad('a disputed binding was used');

    // -- 9. the upgrade command -----------------------------------------------------------------------
    $flaggedEmail = "attach-flagged-$marker@vpnhood.test";
    $flaggedPassword = newPassword('Ai');
    $flaggedClientId = makeClient($flaggedEmail, $flaggedPassword, 'Flagged', $clientIds);
    $flagged = $repo->findOrCreateUser('google', "$marker-flagged", $flaggedEmail, true, 'Flagged');
    Capsule::table('mod_vpnhood_iap_users')->where('id', (int) $flagged['id'])
        ->update(['client_id' => $flaggedClientId, 'requires_email_verification' => 1]);
    $mismatchEmail = "attach-mismatch-$marker@vpnhood.test";
    $mismatchPassword = newPassword('Aj');
    $mismatchClientId = makeClient($mismatchEmail, $mismatchPassword, 'Mismatch', $clientIds);
    $mismatch = $repo->findOrCreateUser('google', "$marker-mismatch", "attach-mismatch-other-$marker@vpnhood.test", true, 'Mismatch');
    Capsule::table('mod_vpnhood_iap_users')->where('id', (int) $mismatch['id'])
        ->update(['client_id' => $mismatchClientId, 'requires_email_verification' => 1]);
    $vouchedEmail = "attach-vouched-$marker@vpnhood.test";
    $vouchedPassword = newPassword('Ak');
    $vouchedClientId = makeClient($vouchedEmail, $vouchedPassword, 'Vouched', $clientIds);
    $vouched = $repo->findOrCreateUser('google', "$marker-vouched", $vouchedEmail, true, 'Vouched');
    $repo->linkUserClient((int) $vouched['id'], $vouchedClientId);
    $accounts->secureAccountsFromEarlierVersions($repo)['secured'] >= 2 ? ok('the upgrade command secures what earlier versions left') : bad('the upgrade command secured too little');
    !loginOf($flaggedEmail)->verifyPassword($flaggedPassword) && loginOf($flaggedEmail)->emailVerified()
        ? ok('a held account whose Google sign-in reports the owner\'s address: its login is secured') : bad('the held account\'s login was left as it was');
    loginOf($mismatchEmail)->verifyPassword($mismatchPassword) && !loginOf($mismatchEmail)->emailVerified()
        ? ok('a held account whose owner has another address: its login is left as it is') : bad('the command secured a login nothing proves');
    Capsule::table('mod_vpnhood_iap_users')->whereIn('id', [(int) $flagged['id'], (int) $mismatch['id']])->where('requires_email_verification', 1)->count() === 0
        ? ok('both flags are cleared') : bad('a flag is still set');
    !loginOf($vouchedEmail)->verifyPassword($vouchedPassword) && loginOf($vouchedEmail)->emailVerified()
        ? ok('an account a Google sign-in of the owner\'s address joined: its login is secured') : bad('the vouched-for login was left as it was');
    $accounts->secureAccountsFromEarlierVersions($repo)['secured'] === 0 ? ok('a second run finds nothing to secure') : bad('a second run found logins to secure');

    // -- 10. one address comparison; the address confirmed last ---------------------------------------
    IapRepository::sameAddress('A.B@Example.test', 'a.b@example.TEST') && !IapRepository::sameAddress('a+tag@example.test', 'a@example.test')
        && !IapRepository::sameAddress('josé@example.test', 'jose@example.test') && IapRepository::sameAddress('JOSÉ@example.test', 'josé@example.test')
        ? ok('addresses compare case-blind, otherwise exactly (plus-tags and accents distinct)') : bad('the address comparison is not as agreed');
    $accentEmail = "attach-jose-$marker@vpnhood.test";
    makeClient($accentEmail, newPassword('Aq'), 'Accent', $clientIds);
    $accounts->loginFor("attach-josé-$marker@vpnhood.test") === null && $accounts->loginFor("attach-jose+tag-$marker@vpnhood.test") === null
        && $accounts->loginFor(strtoupper($accentEmail)) !== null
        ? ok('a login is found by its own address only, though the database folds accents') : bad('a login was found by another address');
    $failEmail = "attach-fail-$marker@vpnhood.test";
    $failPassword = newPassword('Ay');
    $failClientId = makeClient($failEmail, $failPassword, 'Fail', $clientIds);
    $failing = new class extends AccountService {
        protected function mailPasswordReset(User $login): void
        {
            throw new \RuntimeException('the mail did not go out');
        }
    };
    try {
        $failing->secureLogin($repo, loginOf($failEmail), $failClientId, [], $failEmail);
        bad('securing went through although a step failed');
    } catch (\RuntimeException) {
        !loginOf($failEmail)->verifyPassword($failPassword) && !loginOf($failEmail)->emailVerified()
            ? ok('a step that fails leaves the address unconfirmed (the password already replaced)') : bad('a failed step still marked the address confirmed');
    }
    $accounts->secureLogin($repo, loginOf($failEmail), $failClientId, [], $failEmail) && loginOf($failEmail)->emailVerified()
        ? ok('…so the next attach runs the steps again and confirms it') : bad('the retry did not secure the login');

    // -- 11. bindings, the re-check, the contact refusal, the ambiguous choice, a client with no owner --
    $shutEmail = "attach-shut-$marker@vpnhood.test";
    $shutClientId = makeClient($shutEmail, newPassword('Sa'), 'Shut', $clientIds);
    loginOf($shutEmail)->setEmailVerificationCompleted();
    $shutAccount = $repo->findOrCreateUser('google', "$marker-shut", $shutEmail, true, 'Shut');
    $repo->linkUserClient((int) $shutAccount['id'], $shutClientId);
    localAPI('CloseClient', ['clientid' => $shutClientId]);
    $accounts->attachIdentity($repo, $shutAccount, $shutEmail) === null && $repo->getUser((int) $shutAccount['id'])['client_id'] === null
        ? ok('an account bound to a closed client is taken off it and settled again') : bad('a closed client\'s binding was used');

    $checkEmail = "attach-check-$marker@vpnhood.test";
    $checkPassword = newPassword('Sb');
    $checkClientId = makeClient($checkEmail, $checkPassword, 'Check', $clientIds);
    foreach ([['attach-check-other-' . $marker . '@vpnhood.test', $checkClientId, 'another address'], [$checkEmail, $heldClientId, 'a client it does not own']] as [$address, $client, $what]) {
        try {
            $accounts->secureLogin($repo, loginOf($checkEmail), $client, [], $address);
            bad("securing went ahead with $what");
        } catch (\RuntimeException) {
            loginOf($checkEmail)->verifyPassword($checkPassword) && !loginOf($checkEmail)->emailVerified()
                ? ok("the re-check under the lock stops securing for $what before anything changes") : bad("securing with $what changed the login");
        }
    }

    $dupEmail = "attach-dup-$marker@vpnhood.test";
    $dupPassword = newPassword('Sc');
    $dupClientId = makeClient($dupEmail, $dupPassword, 'Dup', $clientIds);
    localAPI('UpdateClient', ['clientid' => $dupClientId, 'email' => "attach-dup-stranger-$marker@vpnhood.test", 'skipvalidation' => true]);
    $holderClientId = makeClient("attach-dup-holder-$marker@vpnhood.test", newPassword('Sd'), 'Holder', $clientIds);
    localAPI('UpdateClient', ['clientid' => $holderClientId, 'email' => $dupEmail, 'skipvalidation' => true]);
    IapRepository::sameAddress((string) Capsule::table('tblclients')->where('id', $holderClientId)->value('email'), $dupEmail)
        ? ok('premise: another client uses the buyer\'s address as its contact address') : bad('premise broken: the other client did not take the address');
    $dupUser = $repo->findOrCreateUser('google', "$marker-dup", $dupEmail, true, 'Dup Buyer');
    $record = makeRecord((string) $dupUser['external_uid'], "itest-dup-$marker");
    try {
        (new EntitlementService($repo))->redeem($app, $record, $repo->getUser((int) $dupUser['id']), new AttachStoreAdapter($record));
        bad('a purchase went through though its account\'s contact address could not be the proven one');
    } catch (ApiException $e) {
        $parked = (array) Capsule::table('mod_vpnhood_iap_purchases')->where('purchase_key', $record->purchaseKey)->first(['status', 'whmcs_order_id']);
        $e->getErrorCode() === 'provisioning_failed' && ($parked['status'] ?? '') === 'pending' && empty($parked['whmcs_order_id'])
            && !loginOf($dupEmail)->emailVerified()
            ? ok('a contact address WHMCS refuses parks the purchase, places no order (no code mail), and leaves the address unconfirmed for a retry')
            : bad('the refused contact address did not park the purchase: ' . json_encode($parked));
    }

    $manyEmail = "attach-many-$marker@vpnhood.test";
    $manyClientId = makeClient($manyEmail, newPassword('Se'), 'Many', $clientIds);
    loginOf($manyEmail)->setEmailVerificationCompleted();
    localAPI('UpdateClient', ['clientid' => $manyClientId, 'email' => "attach-many-a-$marker@vpnhood.test", 'skipvalidation' => true]);
    $manySecond = localAPI('AddClient', ['firstname' => 'Attach', 'lastname' => 'ManyB', 'owner_user_id' => (int) loginOf($manyEmail)->id,
        'email' => "attach-many-b-$marker@vpnhood.test", 'country' => 'US', 'skipvalidation' => true, 'noemail' => true]);
    $clientIds[] = (int) ($manySecond['clientid'] ?? 0);
    $manyUser = $repo->findOrCreateUser('google', "$marker-many", $manyEmail, true, 'Many Buyer');
    $record = makeRecord((string) $manyUser['external_uid'], "itest-many-$marker");
    try {
        (new EntitlementService($repo))->redeem($app, $record, $repo->getUser((int) $manyUser['id']), new AttachStoreAdapter($record));
        bad('a purchase took one of several clients the address picks none of');
    } catch (ApiException $e) {
        $parked = (array) Capsule::table('mod_vpnhood_iap_purchases')->where('purchase_key', $record->purchaseKey)->first(['status', 'last_error']);
        ($parked['status'] ?? '') === 'pending' && str_contains((string) ($parked['last_error'] ?? ''), 'open clients')
            ? ok('several open clients and none with the proven contact address: the purchase is parked as ambiguous')
            : bad('the ambiguous choice was not parked: ' . json_encode($parked));
    }

    $orphanEmail = "attach-orphan-$marker@vpnhood.test";
    $orphanClientId = makeClient($orphanEmail, newPassword('Sf'), 'Orphan', $clientIds);
    $orphanLoginId = (int) loginOf($orphanEmail)->id;
    $orphanAccount = $repo->findOrCreateUser('google', "$marker-orphan", $orphanEmail, true, 'Orphan');
    $repo->linkUserClient((int) $orphanAccount['id'], $orphanClientId);
    Capsule::table('tblusers_clients')->where('client_id', $orphanClientId)->delete();
    $repo->clientOwnerUser($orphanClientId) === null && $accounts->attachIdentity($repo, $orphanAccount, $orphanEmail) === $orphanClientId
        && !User::find($orphanLoginId)->emailVerified()
        ? ok('a client with no owner row has no owner (no fallback to its contact address): its binding is used as it is, nothing secured')
        : bad('a client with no owner row was treated as owned');
    Capsule::table('tblusers_clients')->insert(['auth_user_id' => $orphanLoginId, 'client_id' => $orphanClientId, 'owner' => 1,
        'created_at' => $now, 'updated_at' => $now]);

    // a client with no owner row that is closed is dropped like any closed client
    $gone = $repo->findOrCreateUser('google', "$marker-gone", "attach-gone-$marker@vpnhood.test", true, 'Gone');
    $repo->linkUserClient((int) $gone['id'], $orphanClientId);
    Capsule::table('tblusers_clients')->where('client_id', $orphanClientId)->delete();
    localAPI('CloseClient', ['clientid' => $orphanClientId]);
    $accounts->attachIdentity($repo, $gone, "attach-gone-$marker@vpnhood.test") === null && $repo->getUser((int) $gone['id'])['client_id'] === null
        ? ok('a closed client with no owner row is dropped, not used') : bad('a closed client with no owner row was used');
    Capsule::table('tblusers_clients')->insert(['auth_user_id' => $orphanLoginId, 'client_id' => $orphanClientId, 'owner' => 1,
        'created_at' => $now, 'updated_at' => $now]);

    // a mixed account: the Google sign-in vouches for the owner; an Apple sign-in with another address signing in just then
    $mixedEmail = "attach-mixed-$marker@vpnhood.test";
    $mixedClientId = makeClient($mixedEmail, newPassword('Sh'), 'Mixed', $clientIds);
    $mixed = $repo->findOrCreateUser('google', "$marker-mixed-google", $mixedEmail, true, 'Mixed');
    $repo->linkUserClient((int) $mixed['id'], $mixedClientId);
    Capsule::table('mod_vpnhood_iap_identities')->insert(['user_id' => (int) $mixed['id'], 'provider' => 'apple',
        'provider_subject' => "$marker-mixed-apple", 'email' => "attach-mixed-relay-$marker@vpnhood.test", 'created_at' => $now, 'updated_at' => $now]);
    $repo->identityStillOn('apple', "$marker-mixed-apple", (int) $mixed['id']) !== null
        ? ok('premise: the Apple sign-in is on the account before') : bad('premise broken: no Apple sign-in on the account');
    $accounts->attachIdentity($repo, $repo->getUser((int) $mixed['id']), "attach-mixed-relay-$marker@vpnhood.test");
    $repo->identityStillOn('apple', "$marker-mixed-apple", (int) $mixed['id']) === null
        && $repo->identityStillOn('google', "$marker-mixed-google", (int) $mixed['id']) !== null
        ? ok('securing takes the Apple sign-in of another address off the account and keeps the Google one, so that sign-in opens no session')
        : bad('the mixed account\'s sign-ins are not as they should be');

    // a session named to be kept, whose recorded sign-in is another account's, is not kept
    $pairEmail = "attach-pair-$marker@vpnhood.test";
    $pairClientId = makeClient($pairEmail, newPassword('Si'), 'Pair', $clientIds);
    $pair = $repo->findOrCreateUser('google', "$marker-pair", $pairEmail, true, 'Pair');
    $repo->linkUserClient((int) $pair['id'], $pairClientId);
    $pairOther = $repo->findOrCreateUser('google', "$marker-pair-other", "attach-pair-other-$marker@vpnhood.test", true, 'Pair Other');
    $repo->linkUserClient((int) $pairOther['id'], $pairClientId);
    $forged = (new SessionService($repo))->issue((int) $pairOther['id'], null, $repo->identityId('google', "$marker-pair"))['token'];
    $forgedId = (int) Capsule::table('mod_vpnhood_iap_sessions')->where('token_hash', hash('sha256', $forged))->value('id');
    $accounts->attachIdentity($repo, $repo->getUser((int) $pair['id']), $pairEmail, $forgedId);
    !Capsule::table('mod_vpnhood_iap_sessions')->where('id', $forgedId)->exists()
        ? ok('a session whose recorded sign-in belongs to another app account is not kept') : bad('a session of another account was kept');

    // -- 12. the accounts 1.8.24 and 1.8.25 secured without closing them to others ---------------------
    $earlyEmail = "attach-early-$marker@vpnhood.test";
    $earlyPassword = newPassword('Sg');
    $earlyClientId = makeClient($earlyEmail, $earlyPassword, 'Early', $clientIds);
    $early = loginOf($earlyEmail);
    $early->setEmailVerificationCompleted();
    $earlyAccount = $repo->findOrCreateUser('google', "$marker-early", $earlyEmail, true, 'Early');
    $repo->linkUserClient((int) $earlyAccount['id'], $earlyClientId);
    Capsule::table('mod_vpnhood_iap_restore_credentials')->insert(['user_id' => (int) $earlyAccount['id'],
        'credential_id' => "$marker-early", 'public_key_pem' => 'fixture', 'origin' => 'fixture', 'created_at' => $now]);
    $earlyOther = $repo->findOrCreateUser('google', "$marker-early-other", "attach-early-other-$marker@vpnhood.test", true, 'Early Other');
    $repo->linkUserClient((int) $earlyOther['id'], $earlyClientId);
    localAPI('AddContact', ['clientid' => $earlyClientId, 'firstname' => 'Early', 'lastname' => 'Contact', 'email' => "attach-early-contact-$marker@vpnhood.test"]);
    localAPI('UpdateClient', ['clientid' => $earlyClientId, 'email' => "attach-early-stranger-$marker@vpnhood.test", 'skipvalidation' => true]);
    Capsule::table('tblauthn_account_links')->insert(['provider' => 'Google', 'remote_user_id' => "stranger-early-$marker",
        'user_id' => (int) $early->id, 'client_id' => null, 'created_at' => $now, 'updated_at' => $now]);
    Capsule::table('tblauthn_account_links')->insert(['provider' => 'google_signin', 'remote_user_id' => "own-early-$marker",
        'user_id' => (int) $early->id, 'client_id' => null, 'metadata' => json_encode(['email' => $earlyEmail, 'email_verified' => true]),
        'created_at' => $now, 'updated_at' => $now]);
    logActivity(AccountService::SECURED_LINE . $early->id . '; its unconfirmed password, sessions, second factor and security question'
        . ' were replaced and the address marked confirmed', $earlyClientId);
    $earlyResetsBefore = count(mailedResetLinks($earlyEmail));
    $upgrade = $accounts->secureAccountsFromEarlierVersions($repo);
    $closed = $upgrade['closed'][(int) $early->id] ?? null;
    is_array($closed) && ($closed['contacts'] ?? 0) === 1 && ($closed['signInLinks'] ?? 0) === 1 && ($closed['restoreKeys'] ?? 0) >= 1
        && ($closed['unbound'] ?? 0) === 1 && ($closed['contactAddress'] ?? '') === 'set'
        ? ok('the upgrade closes the account of a login an earlier version secured, and reports per login what it removed: ' . json_encode($closed))
        : bad('the earlier securing\'s account was not closed as expected: ' . json_encode($closed));
    $repo->getUser((int) $earlyAccount['id'])['client_id'] !== null && $repo->getUser((int) $earlyOther['id'])['client_id'] === null
        ? ok('…keeping the app account its Google sign-in vouches for, taking the other off') : bad('the wrong app account was kept');
    Capsule::table('tblauthn_account_links')->where('remote_user_id', "own-early-$marker")->exists()
        ? ok('…keeping the sign-in link of the Google account that has the login\'s address') : bad('the owner\'s own sign-in link was removed');
    loginOf($earlyEmail)->verifyPassword($earlyPassword) && loginOf($earlyEmail)->emailVerified()
        ? ok('…leaving its password and confirmation as they are') : bad('the earlier securing\'s password or confirmation changed');
    sleep(2);
    count(mailedResetLinks($earlyEmail)) === $earlyResetsBefore ? ok('…and mailing nothing unless asked') : bad('the cleanup mailed a reset link');
    !isset($accounts->secureAccountsFromEarlierVersions($repo)['closed'][(int) $early->id])
        ? ok('a second run leaves that login alone') : bad('a second run closed it again');
} catch (Throwable $e) {
    bad('exception: ' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($createdOrderIds as $orderId) {
        $serviceId = (int) (one($db, 'SELECT id FROM tblhosting WHERE orderid=?', [$orderId])['id'] ?? 0);
        if ($serviceId > 0) {
            localAPI('ModuleTerminate', ['serviceid' => $serviceId]);
        }
        localAPI('CancelOrder', ['orderid' => $orderId, 'cancelsub' => false]);
        localAPI('DeleteOrder', ['orderid' => $orderId]);
    }
    $moduleUserIds = Capsule::table('mod_vpnhood_iap_identities')->where('provider_subject', 'like', "$marker%")->pluck('user_id')->all();
    $moduleUserIds = array_merge($moduleUserIds, Capsule::table('mod_vpnhood_iap_users')
        ->where('provider_subject', 'like', "$marker%")->orWhereIn('client_id', $clientIds ?: [0])->pluck('id')->all());
    $loginSubjects = array_map('strval', Capsule::table('tblusers_clients')->whereIn('client_id', $clientIds ?: [0])->pluck('auth_user_id')->all());
    $moduleUserIds = array_merge($moduleUserIds, Capsule::table('mod_vpnhood_iap_identities')->where('provider', 'whmcs')
        ->whereIn('provider_subject', $loginSubjects ?: ['-'])->pluck('user_id')->all());
    if ($moduleUserIds !== []) {
        Capsule::table('mod_vpnhood_iap_sessions')->whereIn('user_id', $moduleUserIds)->delete();
        Capsule::table('mod_vpnhood_iap_restore_credentials')->whereIn('user_id', $moduleUserIds)->delete();
        Capsule::table('mod_vpnhood_iap_restore_challenges')->whereIn('user_id', $moduleUserIds)->delete();
        Capsule::table('mod_vpnhood_iap_identities')->whereIn('user_id', $moduleUserIds)->delete();
        Capsule::table('mod_vpnhood_iap_users')->whereIn('id', $moduleUserIds)->delete();
    }
    Capsule::table('mod_vpnhood_iap_restore_credentials')->where('credential_id', 'like', "$marker-%")->delete();
    Capsule::table('mod_vpnhood_iap_login_challenges')->where('token_hash', hash('sha256', "$marker-challenge"))->delete();
    Capsule::table('tblauthn_account_links')->where('remote_user_id', 'like', "%-$marker")->delete();
    Capsule::table('mod_vpnhood_iap_purchases')->where('app_id', $appId)->delete();
    Capsule::table('mod_vpnhood_iap_products')->where('app_id', $appId)->delete();
    Capsule::table('mod_vpnhood_iap_apps')->where('id', $appId)->delete();
    Capsule::table('tbluser_invites')->whereIn('client_id', $clientIds ?: [0])->delete();
    foreach ($clientIds as $clientId) {
        $deleted = localAPI('DeleteClient', ['clientid' => $clientId, 'deleteusers' => true]);
        ($deleted['result'] ?? '') === 'success' ? null : bad("cleanup: client $clientId: " . json_encode($deleted));
    }
    foreach (array_filter($loginIds) as $loginId) {
        User::find($loginId)?->delete();
    }
    if ($questionId > 0) {
        Capsule::table('tbladminsecurityquestions')->where('id', $questionId)->delete();
    }
    Capsule::table('mod_vpnhood_iap_login_attempts')->whereIn('email_hash', $emailHashes ?: [''])->delete();
    // our own API calls must not push later suites into the per-address limit
    Capsule::table('mod_vpnhood_iap_log')->whereIn('action', ['POST /auth/sessions', 'GET /account'])
        ->where('created_at', '>=', $testStart)->delete();
    ok('fixtures cleaned up (orders terminated + deleted, throwaway clients and logins removed)');
}

finish();
