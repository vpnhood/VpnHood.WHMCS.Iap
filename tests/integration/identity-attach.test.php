<?php
/**
 * identity-attach.test.php — an app identity joining a WHMCS account that already exists
 * (AccountService::attachIdentity, one rule for the purchase and the Google/Apple sign-in):
 *
 *   1. an owner login that never confirmed its address, signed in on the website, with a
 *      second factor, a security question, a user it invited and an invitation still pending: a
 *      store purchase with that address, in other letter case, joins its account and secures the
 *      login first. The old password no longer verifies, the website session is over, the
 *      remember-me token, second factor, security question and pending invitation are gone, the
 *      invited user stays, the address reads confirmed, and nothing is mailed; the purchase
 *      delivers its code all the same;
 *   2. the mailbox's owner then enters by "forgot password": the link WHMCS mails that address
 *      sets a new password, which signs in, and the codes page shows the purchase's code;
 *   3. an owner login that never confirmed its address signs in to the app with its password, over
 *      the API, into its own account; a purchase on that session delivers its code and secures
 *      nothing (a WHMCS password proves the login, not the mailbox), and the app reads the code.
 *      A Google sign-in with the address then joins the account and secures the login: the
 *      password's app session is over, and the old password fails in the app too;
 *   4. an owner login that confirmed its address: joined, and nothing about the login changes;
 *   5. an account whose contact address matches while its owner login has another address: not
 *      joined. The purchase's new account goes under a new login with the address, without a
 *      contact address of its own (WHMCS refuses one another account uses), and the other
 *      account is untouched;
 *   6. a login with the address that owns no account: not joined; it is secured, and the new
 *      account is made under it, but never for an app account no Google or Apple sign-in
 *      vouches for;
 *   7. the app's password form refuses an account a Google or Apple sign-in already joined while
 *      its owner never confirmed the address, by that owner's password or by another login's way
 *      in (403 no_account), before joining anything;
 *   8. the accounts earlier versions left (requires_email_verification, and accounts a Google
 *      sign-in vouches for while their owner never confirmed) are brought to the same state by
 *      AccountService::secureAccountsFromEarlierVersions.
 *
 * ⚠ Places ONE real order on a vpnhoodstore product, as redeem.test.php does: its access token
 * is terminated and the order deleted in cleanup. Product: env IAP_TEST_PID, else the first
 * vpnhoodstore product. The rest is throwaway clients and logins on @vpnhood.test and one
 * security question, all removed again. The reset mail is read from the box's mail catcher
 * (Mailpit; MAILPIT_URL overrides its default address).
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
    // -- 1. an owner login that never confirmed its address -------------------------------------------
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

    // what a stranger who registered the address could have set up
    $questionId = (int) Capsule::table('tbladminsecurityquestions')->insertGetId([
        'question' => encrypt("identity-attach $marker"), 'created_at' => $now, 'updated_at' => $now,
    ]);
    $held->setSecurityQuestion($questionId, 'blue');
    $held->save();
    $tfa = new \WHMCS\TwoFactorAuthentication();
    $tfa->setUser($held);
    $tfa->activateUser('totp', ['secret' => implode('', array_map(fn () => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[random_int(0, 31)], range(1, 16)))]);
    $held = User::find($held->id);
    $held->hasTwoFactorAuthEnabled() && (int) $held->security_question_id === $questionId
        ? ok('premise: the login has a second factor and a security question')
        : bad('premise broken: the second factor or the security question did not stick');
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
    ($invites[0]['result'] ?? '') === 'success' && ($invites[1]['result'] ?? '') === 'success'
        && Capsule::table('tblusers_clients')->where('client_id', $heldClientId)->where('auth_user_id', $guestId)->where('owner', 0)->exists()
        && UserInvite::ofAccount($heldClientId)->pending()->count() === 1
        ? ok('premise: the account has a user it invited and an invitation still pending')
        : bad('premise broken: the invitations are not as set up: ' . json_encode($invites));

    $buyer = $repo->findOrCreateUser('google', "$marker-held", strtolower($heldEmail), true, 'Held Buyer');
    $buyer['client_id'] === null ? ok('the Google buyer\'s app account starts with no client') : bad('the buyer\'s app account already had a client');
    $record = makeRecord((string) $buyer['external_uid'], "itest-attach-$marker");
    $result = (new EntitlementService($repo))->redeem($app, $record, $buyer, new AttachStoreAdapter($record));
    $orderId = (int) Capsule::table('mod_vpnhood_iap_purchases')->where('purchase_key', $record->purchaseKey)->value('whmcs_order_id');
    if ($orderId > 0) {
        $createdOrderIds[] = $orderId;
    }
    $accessCode = (string) ($result['accessCode'] ?? '');
    ($result['state'] ?? '') === 'provisioned' && $accessCode !== ''
        ? ok('the purchase provisioned and delivered its code') : bad('the purchase did not deliver: ' . json_encode($result));
    (int) ($repo->getUser((int) $buyer['id'])['client_id'] ?? 0) === $heldClientId
        ? ok('the purchase joined the account of the login with the address, matched case-blind')
        : bad('the purchase did not join the existing account');

    $held = User::find($held->id);
    !$held->verifyPassword($heldPassword) ? ok('the old password no longer verifies') : bad('the old password still verifies');
    $held->emailVerified() ? ok('the address reads confirmed') : bad('the address still reads unconfirmed');
    (string) Capsule::table('tblusers')->where('id', $held->id)->value('remember_token') === ''
        ? ok('the remember-me token is gone') : bad('the remember-me token is still there');
    !$held->hasTwoFactorAuthEnabled() ? ok('the second factor is gone') : bad('the second factor is still on');
    (int) $held->security_question_id === 0 ? ok('the security question is gone') : bad('the security question is still set');
    UserInvite::ofAccount($heldClientId)->pending()->count() === 0 ? ok('the pending invitation is cancelled') : bad('the pending invitation is still open');
    Capsule::table('tblusers_clients')->where('client_id', $heldClientId)->where('auth_user_id', $guestId)->exists()
        ? ok('the user who already joined the account stays') : bad('the user who already joined the account was removed');
    ($after = $site->codesPage()) === 'signed out' ? ok('the website session is over') : bad("the website session survived: $after");
    Capsule::table('tblactivitylog')->where('userid', $heldClientId)->where('description', 'like', securedLine((int) $held->id))->exists()
        ? ok('the activity log says what happened to the login') : bad('no activity log line for the secured login');
    $subjects = mailedSubjects($heldEmail);
    array_filter($subjects, fn ($subject) => stripos($subject, 'password') !== false) === []
        ? ok('nothing about the password was mailed (the address got: ' . implode('; ', $subjects) . ')')
        : bad('a password mail went out unasked: ' . implode('; ', $subjects));

    // -- 2. the mailbox's owner enters by "forgot password" -----------------------------------------
    $reset = new Browser();
    [, , $page] = $reset->go('GET', 'index.php?rp=/password/reset');
    [$status] = $reset->go('POST', 'index.php?rp=/password/reset',
        ['token' => Browser::formToken($page), 'action' => 'reset', 'email' => strtolower($heldEmail)]);
    $links = [];
    for ($i = 0; $i < 10 && $links === []; $i++) {
        $links = mailedResetLinks($heldEmail);
        if ($links === []) {
            sleep(1);
        }
    }
    count($links) === 1 ? ok("\"forgot password\" mailed the address its link (HTTP $status)") : bad('"forgot password" mailed ' . count($links) . ' links');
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
    $accessCode !== '' && str_contains($codesBody, htmlspecialchars($accessCode, ENT_QUOTES))
        ? ok('the codes page shows the purchase\'s code') : bad('the codes page does not show the purchase\'s code');

    // -- 3. an owner login that never confirmed its address, in the app by its password -------------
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
    $handle = $repo->getUser($handleId);
    $handle !== null && (int) $handle['client_id'] === $appClientId
        ? ok('…into its own account') : bad('the password sign-in did not reach its own account');
    $record = makeRecord((string) ($handle['external_uid'] ?? ''), "itest-password-$marker");
    $result = (new EntitlementService($repo))->redeem($app, $record, $handle ?? [], new AttachStoreAdapter($record));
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
    (int) $joined['id'] === $handleId
        ? ok('premise: a Google sign-in with the address joins the account the password sign-in made')
        : bad('premise broken: the Google sign-in made another account');
    $accounts->attachIdentity($repo, $joined, $appEmail) === $appClientId
        ? ok('the joined account keeps its client') : bad('the joined account lost its client');
    $appLogin = User::find($appLogin->id);
    !$appLogin->verifyPassword($appPassword) && $appLogin->emailVerified()
        ? ok('the Google sign-in secures the login') : bad('the Google sign-in left the login as it was');
    [$status] = apiJson('GET', '/account', null, $appToken);
    $status === 401 ? ok('the password\'s app session is over') : bad("the password's app session still answers $status");
    try {
        $passwords->signInWithPassword($appEmail, $appPassword, 'com.vpnhood.test');
        bad('the old password still signs in to the app');
    } catch (ApiException $e) {
        $e->getHttpStatus() === 401 && $e->getErrorCode() === 'invalid_credentials'
            ? ok('the old password fails in the app too') : bad('old password → ' . $e->getHttpStatus() . ' ' . $e->getErrorCode());
    }

    // -- 4. an owner login that confirmed its address ------------------------------------------------
    $confirmedEmail = "attach-confirmed-$marker@vpnhood.test";
    $confirmedPassword = newPassword('Ac');
    $confirmedClientId = makeClient($confirmedEmail, $confirmedPassword, 'Confirmed', $clientIds);
    $confirmed = loginOf($confirmedEmail);
    $confirmed->setEmailVerificationCompleted();
    $confirmedHash = (string) Capsule::table('tblusers')->where('id', $confirmed->id)->value('password');
    $confirmedUser = $repo->findOrCreateUser('google', "$marker-confirmed", $confirmedEmail, true, 'Confirmed Buyer');
    $accounts->attachIdentity($repo, $confirmedUser, strtoupper($confirmedEmail)) === $confirmedClientId
        ? ok('a confirmed owner\'s account is joined') : bad('a confirmed owner\'s account was not joined');
    (string) Capsule::table('tblusers')->where('id', $confirmed->id)->value('password') === $confirmedHash
        && User::find($confirmed->id)->verifyPassword($confirmedPassword)
        ? ok('a confirmed owner keeps their password') : bad('a confirmed owner\'s password changed');
    !Capsule::table('tblactivitylog')->where('userid', $confirmedClientId)->where('description', 'like', securedLine((int) $confirmed->id))->exists()
        ? ok('nothing is logged for a confirmed owner') : bad('a confirmed owner was logged as secured');

    // -- 5. the contact address matches while the owner login has another ---------------------------
    $ownerEmail = "attach-owner-$marker@vpnhood.test";
    $contactEmail = "attach-contact-$marker@vpnhood.test";
    $ownerPassword = newPassword('Ao');
    $contactClientId = makeClient($ownerEmail, $ownerPassword, 'Contact', $clientIds);
    localAPI('UpdateClient', ['clientid' => $contactClientId, 'email' => $contactEmail, 'skipvalidation' => true]);
    $contactUser = $repo->findOrCreateUser('google', "$marker-contact", $contactEmail, true, 'Contact Buyer');
    $accounts->attachIdentity($repo, $contactUser, $contactEmail) === null
        && $repo->getUser((int) $contactUser['id'])['client_id'] === null
        ? ok('an account whose owner signs in with another address is not joined')
        : bad('an account was joined by its contact address');
    $newClientId = (new ClientProvisioner())->createClient($contactEmail, 'Contact Buyer', null, $accounts->loginFor($contactEmail));
    $clientIds[] = $newClientId;
    $newOwner = $repo->clientOwnerUser($newClientId);
    $newClientId !== $contactClientId && $newOwner !== null && strtolower((string) $newOwner->email) === $contactEmail
        ? ok('the purchase\'s new account is owned by a new login with the address') : bad('the new account\'s owner is not a login with the address');
    $newOwner !== null && $newOwner->emailVerified() ? ok('that login reads confirmed') : bad('that login reads unconfirmed');
    (string) Capsule::table('tblclients')->where('id', $newClientId)->value('email') === ''
        ? ok('the new account has no contact address of its own (another account uses it)')
        : bad('the new account took a contact address');
    User::find(loginOf($ownerEmail)->id)->verifyPassword($ownerPassword)
        && (string) Capsule::table('tblclients')->where('id', $contactClientId)->value('email') === $contactEmail
        ? ok('the other account is untouched') : bad('the other account was changed');

    // -- 6. a login with the address that owns no account --------------------------------------------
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
    try {
        $accounts->loginForNewClient($repo, $repo->getUser($unvouchedId), $loneEmail);
        bad('a new account was offered under that login for an app account nothing vouches for');
    } catch (\RuntimeException) {
        User::find($loneId)->verifyPassword($lonePassword)
            ? ok('an app account no Google or Apple sign-in vouches for gets no account under it, and secures nothing')
            : bad('an unvouched app account secured the login');
    }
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

    // -- 7. the app's password form ------------------------------------------------------------------
    // an account a Google sign-in joined, by an earlier version, while its owner never confirmed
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
    !Capsule::table('mod_vpnhood_iap_identities')->where('provider', 'whmcs')->where('provider_subject', (string) loginOf($formEmail)->id)->exists()
        ? ok('…before joining anything to it') : bad('the refused password sign-in was joined to the account');
    $farEmail = "attach-far-$marker@vpnhood.test";
    $farClientId = makeClient("attach-far-owner-$marker@vpnhood.test", newPassword('Ag'), 'Far', $clientIds);
    $farAccount = $repo->findOrCreateUser('google', "$marker-far", $farEmail, true, 'Far Buyer');
    $repo->linkUserClient((int) $farAccount['id'], $farClientId);
    $farPassword = newPassword('Ah');
    $added = localAPI('AddUser', ['firstname' => 'Attach', 'lastname' => 'Far', 'email' => $farEmail, 'password2' => $farPassword]);
    $loginIds[] = (int) ($added['user_id'] ?? 0);
    User::find((int) ($added['user_id'] ?? 0))?->setEmailVerificationCompleted();
    try {
        $passwords->signInToModuleAccount($passwords->signInWithPassword($farEmail, $farPassword, 'com.vpnhood.test')['whmcsUser']);
        bad('the password form reached an account whose owner never confirmed their address');
    } catch (ApiException $e) {
        $e->getHttpStatus() === 403 && $e->getErrorCode() === 'no_account'
            ? ok('the password form refuses a way into an account whose owner never confirmed (403 no_account)')
            : bad('unconfirmed account owner → ' . $e->getHttpStatus() . ' ' . $e->getErrorCode());
    }

    // -- 8. accounts an older version held ----------------------------------------------------------
    $flaggedEmail = "attach-flagged-$marker@vpnhood.test";
    $flaggedPassword = newPassword('Ai');
    $flaggedClientId = makeClient($flaggedEmail, $flaggedPassword, 'Flagged', $clientIds);
    $flaggedId = (int) Capsule::table('mod_vpnhood_iap_users')->insertGetId([
        'provider' => 'google', 'provider_subject' => "$marker-flagged", 'email' => $flaggedEmail,
        'email_verified_claim' => 1, 'requires_email_verification' => 1, 'client_id' => $flaggedClientId,
        'external_uid' => IapRepository::uuidV4(), 'created_at' => $now, 'updated_at' => $now,
    ]);
    $accounts->secureAccountsFromEarlierVersions($repo) >= 2 ? ok('the accounts earlier versions left are brought over') : bad('the accounts earlier versions left were not brought over');
    (int) Capsule::table('mod_vpnhood_iap_users')->where('id', $flaggedId)->value('requires_email_verification') === 0
        ? ok('its flag is cleared') : bad('its flag is still set');
    $flagged = loginOf($flaggedEmail);
    !$flagged->verifyPassword($flaggedPassword) && $flagged->emailVerified()
        ? ok('its owner login is secured') : bad('its owner login was left as it was');
    $form = loginOf($formEmail);
    !$form->verifyPassword($formPassword) && $form->emailVerified()
        ? ok('the owner a Google sign-in vouched for (section 7) is secured too, so the password form never meets it again')
        : bad('the owner a Google sign-in vouched for was left as it was');
    $accounts->secureAccountsFromEarlierVersions($repo) === 0 ? ok('a second run finds nothing') : bad('a second run found accounts to bring over');
} catch (Throwable $e) {
    bad('exception: ' . get_class($e) . ': ' . $e->getMessage());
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
    if ($moduleUserIds !== []) {
        Capsule::table('mod_vpnhood_iap_sessions')->whereIn('user_id', $moduleUserIds)->delete();
        Capsule::table('mod_vpnhood_iap_identities')->whereIn('user_id', $moduleUserIds)->delete();
        Capsule::table('mod_vpnhood_iap_users')->whereIn('id', $moduleUserIds)->delete();
    }
    Capsule::table('mod_vpnhood_iap_purchases')->where('app_id', $appId)->delete();
    Capsule::table('mod_vpnhood_iap_products')->where('app_id', $appId)->delete();
    Capsule::table('mod_vpnhood_iap_apps')->where('id', $appId)->delete();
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
    ok('fixtures cleaned up (order terminated + deleted, throwaway clients and logins removed)');
}

finish();
