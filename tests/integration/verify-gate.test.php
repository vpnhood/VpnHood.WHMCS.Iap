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
 *      held account in.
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
} catch (Throwable $e) {
    bad('exception: ' . $e->getMessage());
} finally {
    foreach ($made as $id) {
        $del = localAPI('DeleteClient', ['clientid' => $id, 'deleteusers' => true]);
        ($del['result'] ?? '') === 'success' ? ok("throwaway client $id deleted") : bad('cleanup failed: ' . json_encode($del));
    }
}

finish();
