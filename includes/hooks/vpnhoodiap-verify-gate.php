<?php

/**
 * VpnHood! IAP — per-account client-area gate for unconfirmed email addresses.
 *
 * A store purchase proves the BUYER owns the address (the identity provider says so,
 * and api.php refuses to sign anyone in otherwise). It proves nothing about a WHMCS
 * client record that already held that address before the purchase arrived — anyone
 * can register any address in the client area. So when a purchase attaches itself to
 * a pre-existing client, EntitlementService flags the account and this hook keeps the
 * client area shut for it until WHMCS confirms the address.
 *
 * What it deliberately does NOT do is hold up the purchase: the order is placed, the
 * access code ships, and the app works throughout. Only the WHMCS portal waits.
 *
 * Per account, never global: WHMCS's own EnableEmailVerification switch would demand
 * this of every client on the install, which is not what is wanted — so the state is
 * our own flag AND WHMCS's per-user tblusers.email_verified_at, and the global switch
 * is left alone. Confirming the address opens the portal even if the flag is stale,
 * because the flag alone never decides.
 *
 * The gate has to stay open just wide enough to escape itself: WHMCS's verification
 * link lives 60 minutes and its own advice for an expired one is "login to our client
 * area to request a new link". A hook that bounced every page would make that
 * impossible, so logout and this module's own resend page are always reachable.
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\VpnHoodIap\IapRepository;

require_once __DIR__ . '/../../modules/addons/vpnhoodiap/lib/IapRepository.php';

/**
 * Pages a gated client may still reach: logout, a password reset, the gate page
 * itself (which offers the resend), and WHMCS's own verification handler that the
 * mailed link lands on. Everything else redirects to the gate: this module's codes
 * page and its deletion page too, as the person signed in may not be the buyer
 * (confirming the address, one click away for the real owner, opens both).
 *
 * Both exceptions are read from what WHMCS serves, never from text anywhere in the
 * URL: the gate page is index.php?m=vpnhoodiap itself, with no action or its
 * verify-email action, and the link is the /user/verify/<token> route in any of
 * WHMCS's URL styles. Another page that merely carries m=vpnhoodiap or
 * "/user/verify" in its query string is that page, and stays gated.
 */
function vpnhoodiap_gateAllowsCurrentPage(string $filename): bool
{
    if (in_array($filename, ['logout', 'verifyemail', 'password-reset', 'pwreset'], true)) {
        return true;
    }

    $route = vpnhoodiap_gateRoute();
    if ($route === null) {
        return false;
    }

    // with a route, index.php serves that route, not the addon m= names
    $module = $_GET['m'] ?? '';
    $action = $_REQUEST['action'] ?? '';
    if ($route === '' && $module === 'vpnhoodiap' && is_string($action) && in_array($action, ['', 'verify-email'], true)) {
        return true;
    }

    // WHMCS's own verification link: /user/verify/<token>, one token and nothing after it
    return preg_match('~^/user/verify/[A-Za-z0-9_-]+$~', $route) === 1;
}

/**
 * Whether the gate holds this client now: a purchase attached its account to a client that
 * already existed, and the account's owner has not confirmed the address. Looked up once a request.
 */
function vpnhoodiap_gateHolds(int $clientId): bool
{
    static $held = [];
    if ($clientId <= 0) {
        return false;
    }

    if (!array_key_exists($clientId, $held)) {
        $repo = new IapRepository();
        $held[$clientId] = $repo->clientRequiresEmailVerification($clientId) && !$repo->isClientOwnerVerified($clientId);
    }

    return $held[$clientId];
}

/** The gate page, absolute: the confirmation page of this module. */
function vpnhoodiap_gateUrl(): string
{
    $systemUrl = (string) Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');

    return rtrim($systemUrl, '/') . '/index.php?m=vpnhoodiap&action=verify-email';
}

/**
 * The gate before the page runs: where a held account's request goes instead, or '' to let it
 * through. WHMCS's own scripts act before ClientAreaPage fires: the store's product page prints an
 * access code (or a reseller's CSV) for an XMLHttpRequest and exits, dl.php serves invoices, this
 * addon's forms act. So a held account asking for one of WHMCS's scripts in its root folder is sent
 * to the gate page as WHMCS loads this file, unless the page is one the gate leaves open. Scripts
 * outside the root folder (callbacks, the module's own API, single sign-on) are never held.
 */
function vpnhoodiap_loadTimeHoldUrl(): string
{
    if (defined('ADMINAREA') || empty($_SERVER['REQUEST_METHOD']) || !vpnhoodiap_isRootScript()) {
        return '';
    }

    $clientId = (int) ($_SESSION['uid'] ?? 0);
    if ($clientId <= 0 || !IapRepository::isModuleActive()) {
        return '';
    }

    if (vpnhoodiap_gateAllowsCurrentPage(basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '.php'))) {
        return '';
    }

    return vpnhoodiap_gateHolds($clientId) ? vpnhoodiap_gateUrl() : '';
}

/** Whether the request runs one of WHMCS's own scripts in its root folder (the pages a client browses). */
function vpnhoodiap_isRootScript(): bool
{
    $script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
    if ($script === '' || !defined('ROOTDIR')) {
        return false;
    }

    $folder = realpath(dirname($script));

    return $folder !== false && $folder === realpath((string) ROOTDIR);
}

try {
    $vpnhoodiapHold = vpnhoodiap_loadTimeHoldUrl();
    if ($vpnhoodiapHold !== '') {
        header('Location: ' . $vpnhoodiapHold);
        exit;
    }
} catch (\Throwable $e) {
    // a gate that cannot read its own state must not lock anyone out; the hook below stands behind it
    if (function_exists('logModuleCall')) {
        logModuleCall('vpnhoodiap', 'hook.verifyGateLoad', (string) ($_SESSION['uid'] ?? ''), $e->getMessage(), '');
    }
}
unset($vpnhoodiapHold);

/**
 * The route WHMCS's front controller serves for this request: '' for index.php
 * itself, '/user/verify/<token>' for each of WHMCS's three URL styles
 * (index.php?rp=/route, index.php/route, /route), or null when another script
 * serves the request whatever its URL says, or when the request names one route in
 * its path and another in rp (which one WHMCS serves is not ours to guess).
 */
function vpnhoodiap_gateRoute(): ?string
{
    if (basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) !== 'index.php') {
        return null;
    }

    $rp = $_GET['rp'] ?? '';
    if (!is_string($rp)) {
        return null;
    }
    // rp=/ names the root route: a route all the same, never "no route"
    $rp = $rp === '' ? '' : (rtrim($rp, '/') ?: '/');

    // the path alone, without the site's own folder and the script's name
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $systemUrl = (string) Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');
    $folder = rtrim((string) parse_url($systemUrl, PHP_URL_PATH), '/');
    if ($folder !== '' && str_starts_with($path, $folder . '/')) {
        $path = substr($path, strlen($folder));
    }
    if (str_starts_with($path, '/index.php')) {
        $path = substr($path, strlen('/index.php'));
    }
    $path = rtrim($path, '/');

    if ($rp !== '' && $path !== '' && $rp !== $path) {
        return null;
    }

    return $rp !== '' ? $rp : $path;
}

add_hook('ClientAreaPage', 1, function (array $vars) {
    $clientId = (int) ($_SESSION['uid'] ?? 0);
    if ($clientId <= 0) {
        return [];
    }

    try {
        if (vpnhoodiap_gateAllowsCurrentPage((string) ($vars['filename'] ?? ''))) {
            return [];
        }

        // WHMCS's own per-user state of the account's owner is the authority on whether
        // the address is confirmed; the flag only says this account is subject to the gate.
        if (!vpnhoodiap_gateHolds($clientId)) {
            return [];
        }

        header('Location: ' . rtrim((string) ($vars['systemurl'] ?? ''), '/')
            . '/index.php?m=vpnhoodiap&action=verify-email');
        exit;
    } catch (\Throwable $e) {
        // a gate that cannot read its own state must not lock anyone out of the
        // portal — fail open and leave a trail for the admin
        logModuleCall('vpnhoodiap', 'hook.verifyGate', (string) $clientId, $e->getMessage(), '');
        return [];
    }
});

/**
 * WHMCS's verification banner carries its own Resend button, which posts to a WHMCS route the gate
 * holds: for a held account it is hidden, and the gate page's own resend (with its limits) is the one.
 */
add_hook('ClientAreaFooterOutput', 1, function (array $vars) {
    try {
        // with the addon off its confirmation page is gone, so WHMCS's own button must stay, whatever flag survives
        if (empty($vars['showEmailVerificationBanner']) || !IapRepository::isModuleActive()
            || !vpnhoodiap_gateHolds((int) ($_SESSION['uid'] ?? 0))) {
            return '';
        }

        return '<script>(function(){var r=document.querySelectorAll('
            . '".verification-banner #btnResendVerificationEmail,.verification-banner .btn-resend-verify-email");'
            . 'for(var i=0;i<r.length;i++){r[i].style.display="none";}})();</script>';
    } catch (\Throwable $e) {
        return '';
    }
});
