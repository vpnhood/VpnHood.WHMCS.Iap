<?php

/**
 * VpnHood! IAP — retired: the client area no longer has an email gate of its own.
 *
 * An app identity attaches to a WHMCS client only through the login whose sign-in
 * address the identity provider proved, and a login that had not confirmed that
 * address is secured as it is attached (a new random password, its sessions ended,
 * the address marked confirmed: AccountService::secureLogin). Nothing is left for a
 * gate to hold. This file stays, empty, so an update extracted over an older install
 * replaces the gate it once held.
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}
