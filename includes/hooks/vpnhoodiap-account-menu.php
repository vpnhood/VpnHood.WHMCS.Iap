<?php

/**
 * VpnHood! IAP — the client area's ways to the module's two pages: "Delete my account" in the
 * account menus, and "Your premium codes" in the Services menu and the home page's products panel.
 *
 * The deletion page (index.php?m=vpnhoodiap&action=delete-account) is an addon page,
 * and WHMCS links an addon page from nowhere by itself: a customer who signed up on
 * the website looked through the account settings for it and found nothing
 * (2026-11-27). So it goes where they look: the account dropdown, last among the
 * account's own items (above Your Profile and Logout), and the account settings
 * pages' sidebar ("Account" in lagom2, "My Account" in WHMCS's own themes).
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

/**
 * Adds the deletion link right after Email History, or last; a missing menu is left alone.
 * Only for a signed-in client: some themes keep a signed-out "Account" menu (Login, Register).
 */
function vpnhoodiap_addDeleteAccountItem($menu): void
{
    if ($menu === null || \Menu::context('client') === null || $menu->getChild('Delete my account') !== null) {
        return;
    }

    // the theme numbers the items; one past Email History keeps it in the account's group
    $emailHistory = $menu->getChild('Email History');
    $menu->addChild('Delete my account', [
        'label' => 'Delete my account',
        'uri' => 'index.php?m=vpnhoodiap&action=delete-account',
        'icon' => 'fa-trash-alt',
        'extras' => ['lagomIcon' => 'ls ls-trash'],
        'order' => $emailHistory !== null ? $emailHistory->getOrder() + 1 : 1000,
    ]);
}

add_hook('ClientAreaSecondaryNavbar', 200, function ($secondaryNavbar) {
    try {
        vpnhoodiap_addDeleteAccountItem($secondaryNavbar->getChild('Account'));
    } catch (\Throwable $e) {
        // a menu that cannot be extended must not take the page down with it
        logModuleCall('vpnhoodiap', 'hook.accountMenu', '', $e->getMessage(), '');
    }
});

add_hook('ClientAreaPrimarySidebar', 200, function ($primarySidebar) {
    try {
        vpnhoodiap_addDeleteAccountItem($primarySidebar->getChild('Account') ?? $primarySidebar->getChild('My Account'));
    } catch (\Throwable $e) {
        logModuleCall('vpnhoodiap', 'hook.accountSidebar', '', $e->getMessage(), '');
    }
});

/*
 * "Your premium codes" (index.php?m=vpnhoodiap&action=codes), where a code from a reseller, a gift or
 * another email's purchase is added to the account, and so reaches the devices signed in to it, an
 * iPhone too, which takes no typed code. A customer who signed up on the website to add one found
 * no way to the page (2026-12-22), so it goes where codes are looked for: the Services menu, after
 * My Services, and the foot of the home page's products panel, where a reseller's buyer, who has
 * ordered nothing from us, reads that there is nothing yet.
 */
add_hook('ClientAreaPrimaryNavbar', 200, function ($primaryNavbar) {
    try {
        $services = $primaryNavbar->getChild('Services');
        if ($services === null || \Menu::context('client') === null || $services->getChild('Your premium codes') !== null) {
            return;
        }
        $myServices = $services->getChild('My Services');
        $services->addChild('Your premium codes', [
            'label' => 'Your premium codes',
            'uri' => 'index.php?m=vpnhoodiap&action=codes',
            'order' => $myServices !== null ? $myServices->getOrder() + 1 : 15,
        ]);
    } catch (\Throwable $e) {
        logModuleCall('vpnhoodiap', 'hook.servicesMenu', '', $e->getMessage(), '');
    }
});

add_hook('ClientAreaHomepagePanels', 200, function ($homePagePanels) {
    try {
        $panel = $homePagePanels->getChild('Active Products/Services');
        if ($panel === null) {
            return;
        }
        $panel->setFooterHtml(trim((string) $panel->getFooterHtml() . ' '
            . '<a href="index.php?m=vpnhoodiap&action=codes">Have a premium code? Add it to your account</a>'));
    } catch (\Throwable $e) {
        logModuleCall('vpnhoodiap', 'hook.productsPanel', '', $e->getMessage(), '');
    }
});
