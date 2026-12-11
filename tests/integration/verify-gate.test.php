<?php
/**
 * verify-gate.test.php — the client-area gate for an account a store purchase attached
 * to a client that already existed (includes/hooks/vpnhoodiap-verify-gate.php):
 *
 *   1. the pages a held account may still reach: the gate page (index.php?m=vpnhoodiap
 *      with no action or verify-email), logout, a password reset and WHMCS's
 *      /user/verify route in its three URL styles, and nothing that only carries those
 *      words in its URL. The codes and deletion pages wait for the owner to confirm;
 *   2. who is confirmed is the account's owner user, not the account's contact address:
 *      changing it in Account Details neither shuts a confirmed owner out nor lets a
 *      held account in;
 *   3. the gate before the page runs (vpnhoodiap_loadTimeHoldUrl): a held account's
 *      client area (the store's product page prints a code for an XMLHttpRequest before
 *      any hook), dl.php's invoices and this addon's own forms are turned away before
 *      their code runs; the confirmation page, logout and scripts outside the root folder
 *      are not; the client-area dispatcher checks the hold again before any action;
 *   4. the confirmation page's resend: one link every five minutes, five a day.
 *
 * The hook redirects and exits, which this process cannot survive, so the decisions it
 * is made of are exercised here, in-process, with the request dressed up as WHMCS would
 * see it. Runs ON the dev server. Creates two throwaway clients and deletes them again.
 */

require __DIR__ . '/lib/common.php';

requireIapLib('IapRepository.php');

use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\VpnHoodIap\IapRepository;

if (!function_exists('vpnhoodiap_gateAllowsCurrentPage')) {
    require_once WEBROOT . '/includes/hooks/vpnhoodiap-verify-gate.php';
}

/** Whether the gate lets a request through, posing as the given page name, script and URL (POST body too). */
function gateAllows(string $filename, string $script, string $uri, array $post = []): bool
{
    $saved = [$_SERVER['SCRIPT_NAME'] ?? null, $_SERVER['REQUEST_URI'] ?? null, $_GET, $_POST, $_REQUEST];
    $_SERVER['SCRIPT_NAME'] = $script;
    $_SERVER['REQUEST_URI'] = $uri;
    $_GET = [];
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);
    $_POST = $post;
    $_REQUEST = array_merge($_GET, $_POST);
    try {
        return vpnhoodiap_gateAllowsCurrentPage($filename);
    } finally {
        [$_SERVER['SCRIPT_NAME'], $_SERVER['REQUEST_URI'], $_GET, $_POST, $_REQUEST] = $saved;
    }
}

/** The gate before the page runs, posing as the given method and URL of a root script (or another file), signed in. */
function loadTimeHold(string $method, string $uri, int $clientId, string $file = '', array $headers = []): string
{
    $path = (string) parse_url($uri, PHP_URL_PATH);
    $script = preg_match('~^/([a-z]+\.php)~', $path, $m) ? '/' . $m[1] : '/index.php';
    $saved = [$_SERVER, $_GET, $_POST, $_REQUEST, $_SESSION['uid'] ?? null];
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['SCRIPT_NAME'] = $file !== '' ? '/' . $file : $script;
    $_SERVER['SCRIPT_FILENAME'] = rtrim(ROOTDIR, '/') . ($file !== '' ? '/' . $file : $script);
    $_SERVER['REQUEST_URI'] = $uri;
    foreach ($headers as $name => $value) {
        $_SERVER[$name] = $value;
    }
    $_GET = [];
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);
    $_POST = [];
    $_REQUEST = $_GET;
    $_SESSION['uid'] = $clientId;
    try {
        return vpnhoodiap_loadTimeHoldUrl();
    } finally {
        [$_SERVER, $_GET, $_POST, $_REQUEST] = array_slice($saved, 0, 4);
        if ($saved[4] === null) {
            unset($_SESSION['uid']);
        } else {
            $_SESSION['uid'] = $saved[4];
        }
    }
}

// -- 1. the pages a held account may reach ----------------------------------------------------
$open = [
    ['index', '/index.php', '/index.php?m=vpnhoodiap', 'the gate page'],
    ['index', '/index.php', '/index.php?m=vpnhoodiap&action=verify-email', 'the gate page, by its action'],
    ['index', '/index.php', '/?m=vpnhoodiap', 'the gate page at the site root'],
    ['index', '/index.php', '/index.php?rp=/user/verify/abc123', 'the verification link, basic URL'],
    ['index', '/index.php', '/index.php/user/verify/abc123', 'the verification link, friendly index.php URL'],
    ['index', '/index.php', '/user/verify/abc123', 'the verification link, full friendly URL'],
    ['logout', '/logout.php', '/logout.php', 'logout'],
    ['password-reset', '/index.php', '/index.php?rp=/password/reset', 'a password reset'],
];
foreach ($open as [$filename, $script, $uri, $what]) {
    gateAllows($filename, $script, $uri) ? ok("open while held: $what") : bad("held, but must stay open: $what ($uri)");
}
$shut = [
    ['index', '/index.php', '/index.php?m=vpnhoodiap&action=codes', 'the codes page'],
    ['index', '/index.php', '/index.php?m=vpnhoodiap&action=delete-account', 'the deletion page'],
    ['index', '/index.php', '/index.php?m=vpnhoodiap', 'the codes page by a posted action', ['action' => 'codes']],
    ['viewinvoice', '/viewinvoice.php', '/viewinvoice.php?id=12&m=vpnhoodiap', 'an invoice carrying m=vpnhoodiap'],
    ['clientarea', '/clientarea.php', '/clientarea.php?action=products&m=vpnhoodiap', 'the client area carrying m=vpnhoodiap'],
    ['viewinvoice', '/viewinvoice.php', '/viewinvoice.php?id=12&x=/user/verify/abc', 'an invoice carrying /user/verify in its query'],
    ['viewinvoice', '/viewinvoice.php', '/viewinvoice.php?id=12&verifyemail=1', 'an invoice carrying verifyemail in its query'],
    ['viewinvoice', '/viewinvoice.php', '/viewinvoice.php/user/verify/abc?id=12', 'an invoice with /user/verify as its path info'],
    ['index', '/index.php', '/index.php?rp=/account/paymentmethods&m=vpnhoodiap', 'a route carrying m=vpnhoodiap'],
    ['index', '/index.php', '/store/vpnhood-connect?m=vpnhoodiap', 'a friendly route carrying m=vpnhoodiap'],
    ['index', '/index.php', '/store/x?rp=/user/verify/abc', 'a route in the path and another in rp'],
    ['index', '/index.php', '/index.php?m[]=vpnhoodiap', 'a malformed m'],
    ['index', '/index.php', '/index.php?m=vpnhoodiap&action[]=verify-email', 'a malformed action'],
    ['index', '/index.php', '/index.php?rp=/&m=vpnhoodiap', 'the root route named in rp, carrying m=vpnhoodiap'],
    ['index', '/index.php', '/index.php?rp=/user/verify/abc/def', 'the verification route with more after its token'],
];
foreach ($shut as $case) {
    [$filename, $script, $uri, $what] = $case;
    gateAllows($filename, $script, $uri, $case[4] ?? []) ? bad("open while held, but must be held: $what ($uri)") : ok("held: $what");
}

// -- 2. whose confirmation counts ---------------------------------------------------------------
$repo = new IapRepository();
$made = [];
$newClient = function (string $label) use (&$made): array {
    $email = 'iap-gate-' . $label . '-' . bin2hex(random_bytes(4)) . '@vpnhood.test';
    $add = localAPI('AddClient', [
        'firstname' => 'Gate', 'lastname' => ucfirst($label), 'email' => $email,
        'password2' => bin2hex(random_bytes(12)), 'country' => 'US', 'skipvalidation' => true, 'noemail' => true,
    ]);
    if (($add['result'] ?? '') !== 'success') {
        throw new RuntimeException('AddClient failed: ' . json_encode($add));
    }
    $made[] = (int) $add['clientid'];
    return [(int) $add['clientid'], $email];
};

try {
    [$heldId, $heldEmail] = $newClient('held');
    [$okId, $okEmail] = $newClient('confirmed');
    \WHMCS\User\User::where('email', $okEmail)->first()->setEmailVerificationCompleted();

    $repo->isClientOwnerVerified($heldId) ? bad('a fresh client reads as confirmed') : ok('a fresh client is unconfirmed');
    $repo->isClientOwnerVerified($okId) ? ok('a confirmed owner reads as confirmed') : bad('a confirmed owner reads as unconfirmed');

    // the held account's Account Details point at the confirmed address (written raw: WHMCS refuses an address
    // another client holds): still held
    Capsule::table('tblclients')->where('id', $heldId)->update(['email' => $okEmail]);
    $repo->isClientOwnerVerified($heldId) ? bad('pointing Account Details at a confirmed address opened the gate') : ok('Account Details pointed at a confirmed address: still held');
    Capsule::table('tblclients')->where('id', $heldId)->update(['email' => $heldEmail]);

    // a confirmed owner who changes the account's contact address stays confirmed
    localAPI('UpdateClient', ['clientid' => $okId, 'email' => 'iap-gate-moved-' . bin2hex(random_bytes(4)) . '@vpnhood.test', 'skipvalidation' => true]);
    $repo->isClientOwnerVerified($okId) ? ok('a confirmed owner who changed Account Details stays confirmed') : bad('a confirmed owner was shut out by an Account Details edit');
    $owner = $repo->clientOwnerUser($okId);
    $owner !== null && strtolower((string) $owner->email) === strtolower($okEmail)
        ? ok('the gate page names the owner\'s sign-in address') : bad('the owner user is not the sign-in address');

    // -- 3. the gate before the page runs, for an account a purchase attached to ---------------
    if (!function_exists('vpnhoodiap_clientarea')) {
        require_once WEBROOT . '/modules/addons/vpnhoodiap/vpnhoodiap.php';
    }
    Capsule::table('mod_vpnhood_iap_users')->insert(['provider' => 'google', 'provider_subject' => 'gate-test-' . bin2hex(random_bytes(6)),
        'email' => $heldEmail, 'requires_email_verification' => 1, 'client_id' => $heldId,
        'external_uid' => sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xffffffff), random_int(0, 0xffffffffffff)),
        'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
    $gate = vpnhoodiap_gateUrl();
    $held = [
        ['GET', '/clientarea.php?action=productdetails&id=1', [], 'the client area'],
        ['GET', '/clientarea.php?action=productdetails&id=1', ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], 'the store\'s code, fetched by XMLHttpRequest'],
        ['GET', '/dl.php?type=i&id=1', [], 'an invoice PDF'],
        ['POST', '/index.php?m=vpnhoodiap&action=codes', [], 'this addon\'s codes form'],
        ['POST', '/index.php?m=vpnhoodiap&action=delete-account', [], 'this addon\'s deletion form'],
        ['GET', '/viewinvoice.php?id=1', [], 'an invoice'],
        ['GET', '/index.php?rp=/account/paymentmethods', [], 'a route'],
    ];
    foreach ($held as [$method, $uri, $headers, $what]) {
        $got = loadTimeHold($method, $uri, $heldId, '', $headers);
        $got === $gate ? ok("held before the page: $what") : bad("not held before the page: $what ($method $uri gave \"$got\")");
    }
    $open = [
        ['GET', '/index.php?m=vpnhoodiap', 'the confirmation page'],
        ['POST', '/index.php?m=vpnhoodiap', 'the confirmation page\'s resend'],
        ['GET', '/logout.php', 'logout'],
        ['GET', '/index.php?rp=/user/verify/abc123', 'the verification link'],
    ];
    foreach ($open as [$method, $uri, $what]) {
        loadTimeHold($method, $uri, $heldId) === '' ? ok("open before the page: $what") : bad("held before the page, but must stay open: $what");
    }
    loadTimeHold('POST', '/modules/addons/vpnhoodiap/api.php', $heldId, 'modules/addons/vpnhoodiap/api.php') === ''
        ? ok('this addon\'s API (not a root script) is never held') : bad('this addon\'s API was held');
    loadTimeHold('GET', '/clientarea.php', $okId) === '' ? ok('an account nobody holds passes') : bad('an account nobody holds was held');

    // WHMCS's banner button is hidden for the held account (the footer hook, fired as WHMCS fires it)
    $saved = $_SESSION['uid'] ?? null;
    $_SESSION['uid'] = $heldId;
    $footer = implode('', array_filter((array) run_hook('ClientAreaFooterOutput', ['showEmailVerificationBanner' => true]), 'is_string'));
    str_contains($footer, '.verification-banner #btnResendVerificationEmail') ? ok('the banner\'s Resend is hidden for a held account') : bad('the banner\'s Resend is not hidden for a held account');
    $_SESSION['uid'] = $okId;
    $footer = implode('', array_filter((array) run_hook('ClientAreaFooterOutput', ['showEmailVerificationBanner' => true]), 'is_string'));
    str_contains($footer, '.verification-banner #btnResendVerificationEmail') ? bad('the banner\'s Resend is hidden for an account nobody holds') : ok('the banner\'s Resend stays for an account nobody holds');
    $_SESSION['uid'] = $saved;

    // the client-area dispatcher checks the hold before any action
    $saved = [$_REQUEST, $_SESSION['uid'] ?? null, $_SERVER['REQUEST_METHOD'] ?? null];
    $_REQUEST = ['action' => 'codes'];
    $_SESSION['uid'] = $heldId;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $page = vpnhoodiap_clientarea([]);
    ($page['templatefile'] ?? '') === 'verify-email' ? ok('the dispatcher answers a held account\'s codes with the confirmation page') : bad('the dispatcher served a held account: ' . ($page['templatefile'] ?? '?'));
    [$_REQUEST, $_SESSION['uid'], $_SERVER['REQUEST_METHOD']] = $saved;

    // -- 4. the resend: one link every five minutes, five a day ----------------------------------
    $activity = fn () => Capsule::table('tblactivitylog')->where('userid', $heldId)->where('description', vpnhoodiap_resendLogLine());
    try {
        vpnhoodiap_resendRefusal($heldId) === '' ? ok('a first link may go') : bad('a first link was refused');
        logActivity(vpnhoodiap_resendLogLine(), $heldId);
        vpnhoodiap_resendRefusal($heldId) === 'recent' ? ok('a second link within five minutes is refused') : bad('a second link within five minutes was not refused');
        $activity()->update(['date' => date('Y-m-d H:i:s', time() - 600)]);
        vpnhoodiap_resendRefusal($heldId) === '' ? ok('after five minutes another may go') : bad('refused after five minutes');
        for ($i = 0; $i < 4; $i++) {
            logActivity(vpnhoodiap_resendLogLine(), $heldId);
        }
        $activity()->update(['date' => date('Y-m-d H:i:s', time() - 900)]);
        vpnhoodiap_resendRefusal($heldId) === 'daily' ? ok('a sixth link in a day is refused') : bad('a sixth link in a day was not refused');
    } finally {
        $activity()->delete();
    }
} catch (Throwable $e) {
    bad('exception: ' . $e->getMessage());
} finally {
    Capsule::table('mod_vpnhood_iap_users')->whereIn('client_id', $made)->delete();
    foreach ($made as $id) {
        $del = localAPI('DeleteClient', ['clientid' => $id, 'deleteusers' => true]);
        ($del['result'] ?? '') === 'success' ? ok("throwaway client $id deleted") : bad('cleanup failed: ' . json_encode($del));
    }
}

finish();
