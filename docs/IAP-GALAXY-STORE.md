# In-App Purchases — Galaxy Store setup

How to connect **your** Galaxy Store app to the `vpnhoodiap` addon so subscriptions bought inside your branded
Android app with Samsung In-App Purchase become orders in your WHMCS. Part of the
[White-Label Guide](https://github.com/vpnhood/VpnHood.WHMCS.Partner/blob/main/docs/WHITE-LABEL.md); the general
concepts (money flow, catalog, what the addon does) are described there, and [Google Play's setup](IAP-GOOGLE-PLAY.md)
is the same pipeline with another store.

Everything below happens in accounts **you** own: Samsung pays the app's seller, so VpnHood cannot do any of these
steps for you.

## Prerequisites

- **Commercial seller status** in Samsung's Seller Portal: Samsung lets no seller charge without it.
- Your branded Android app on Galaxy Store, built with Samsung IAP (the VpnHood app template's Galaxy Store head
  uses `VpnHood.AppLogic.Stores.GalaxyStore.Billing`). Samsung takes in-app products only after a binary with Samsung IAP in
  it is registered.
- The connector installed and working (see the White-Label Guide), and the **VpnHood! In-App Purchase** addon
  activated in your WHMCS.

## 1. Seller Portal: the service account and the IAP key

In **Seller Portal → Assistance → API Service**:

1. Accept the **API Terms and Conditions** the page shows the first time.
2. **Create Service Account** with **Publishing & ITEM** only. Samsung shows the private key **once**: download it
   and keep it like a password. Copy the **Service Account ID** from the table.
3. **Create an IAP Key**, then press its **Confirm** to see the public key. Only one IAP key exists: creating
   another voids the first, and the webhook then refuses Samsung's notifications until the new one is stored.

The addon checks every purchase with Samsung's receipt API, reads each subscription's status and acknowledges it
with the service account (the Galaxy Store Developer API), and verifies Samsung's notifications with the IAP key.

## 2. WHMCS: register the app

In **Addons → VpnHood! In-App Purchase → Apps**, add an app:

| Field | Value |
| --- | --- |
| Store | `galaxystore` |
| Package / bundle name | your Galaxy Store app's package name (e.g. `com.yourbrand.vpn.samsung`) |
| OAuth client ids | as for Google Play, when the app offers Google sign-in |
| Credentials | `{"serviceAccountId": "…", "privateKey": "…", "iapPublicKey": "…"}`, the three values of step 1, the keys with or without their `-----BEGIN` lines — stored encrypted, write-only |

Save the row, then copy the generated **webhook URL**:

```text
https://your-whmcs.example.com/modules/addons/vpnhoodiap/webhook.php?store=galaxystore&t=<secret>
```

Samsung posts only to the standard ports, 443 or 80: a WHMCS on another port cannot take its notifications.

## 3. Seller Portal: the subscriptions and their notifications

In **Apps → your app → In App Purchase**, add a subscription for each plan you sell, with the same product IDs as the
Catalog tab maps (and as your Google Play subscriptions use, so one mapping per store serves both). Then, for each
item: its more menu (the three dots) → **Instant Server Notification Url (ISN)** → the webhook URL from step 2 →
**Save**.

Samsung's notifications (Instant Server Notifications) are JWTs, signed by Samsung with the IAP key: purchases,
renewals, cancellations, grace periods and refunds. Each is only a pointer: the addon reads the subscription from
Samsung's API before it changes anything, so a repeat, or one out of order, changes nothing. Samsung has no list of
refunds to read: a refund is booked against the order its notification names, and the service ends only when
Samsung's subscription status says it no longer runs. The nightly refresh of every live purchase finds a subscription
that ended, and a refunded first order; a renewal refunded without its notification is not found.

## 4. Send a test notification — and verify it arrived

On the same **Instant Server Notification Url (ISN)** window, press **Test**. Then open **WHMCS Admin → Addons →
VpnHood! In-App Purchase → Events**: a new row must appear, store `galaxystore`, type `test`, status `processed`.

If none appears, the **Log** tab's latest `webhook` entry says how far the request got: **401** means the secret
`t=` token does not match an app row (re-copy the URL), or the notification's signature did not verify with the
stored IAP public key (store the current one: a new IAP key voids the old).

## 5. Test a purchase

Add your testers under **Seller Portal → Profile → License Test**. While the app is **Registering** or
**Updating**, a build in Samsung's test mode lets them buy without being charged (the VpnHood template's Debug build
uses it; a release build never does). Such a purchase reaches WHMCS as a test purchase (`is_test`), as Google Play's
license testers' do.
