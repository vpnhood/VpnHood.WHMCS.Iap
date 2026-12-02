# In-App Purchases — Microsoft Store setup

How to connect **your** Microsoft Store app to the `vpnhoodiap` addon so subscriptions bought inside your branded
Windows app become orders in your WHMCS. Part of the
[White-Label Guide](https://github.com/vpnhood/VpnHood.WHMCS.Partner/blob/main/docs/WHITE-LABEL.md); the general
concepts (money flow, catalog, what the addon does) are described there, and [Google Play's setup](IAP-GOOGLE-PLAY.md)
is the same pipeline with another store.

Everything below happens in accounts **you** own: Microsoft pays the app's publisher, so VpnHood cannot do any of
these steps for you.

## How the Microsoft Store differs

- **No receipt.** Before a purchase the app asks the addon for a *service ticket*
  (`POST /v1/billing/service-tickets`); after it, the app makes a **purchase Store ID key** with that ticket and the
  signed-in account's id, and sends the key with the add-on's Store ID. That key is the proof: the addon reads the
  buyer's subscriptions from Microsoft with it, and the key names the account it was made for. The first account
  a subscription is redeemed into holds it: a key made later for another account, from a Microsoft account two
  people share, is refused, as another store's purchase bound to one account is.
- **No notifications.** Microsoft sends none for subscriptions. The addon keeps the holder's key and renews it in
  the second half of its 30 days, as Microsoft renews a key only while it lasts; its daily cron reads the open
  subscriptions again, the least recently read first, so renewals, lapses and cancellations arrive at the next
  read. A key Microsoft will not renew is replaced when the holder next restores in the app; until then the
  admin alert digest counts it (the **Log** tab's `microsoft.key` entries).
- **No refund amounts.** A subscription Microsoft cancels before its paid time ends (with or without a refund, in
  Microsoft's words) ends the service; the addon records no money back, as Microsoft does not say whether any went
  back.

## Prerequisites

- Your branded Windows app in the Microsoft Store, its billing through the Microsoft Store (as VpnHood's CONNECT
  Store head, `Connect.Windows.Microsoft`, with `VpnHood.AppLogic.Stores.MicrosoftStore.Billing`). Partner Center takes add-ons for an app
  that exists; they go through certification as the app does.
- A **Microsoft Entra ID tenant** where you are a **Global administrator**: Microsoft lets only such an account
  register the app that reads purchases.
- The connector installed and working (see the White-Label Guide), and the **VpnHood! In-App Purchase** addon
  activated in your WHMCS.

## 1. Entra ID: the app that reads purchases

In the [Entra admin center](https://entra.microsoft.com), **App registrations → New registration**: any name (for
example `YourBrand-MsStore-Purchases`), *Accounts in this organizational directory only*, no redirect URI. Then, in
the new app's **Certificates & secrets**, add a **client secret** and copy its value at once (Entra shows it once).
Note the **Application (client) ID** and the **Directory (tenant) ID** from its overview. It needs no API
permissions and no other setting.

## 2. Partner Center: let the app read your products

In **Apps and games → your app → Services → Product collections and purchases**, enter the client ID of step 1 as
**Client ID 1**, then **Save**. Microsoft says the change can take up to 16 hours to take effect: purchases checked
before that are refused.

## 3. WHMCS: register the app

In **Addons → VpnHood! In-App Purchase → Apps**, add an app:

| Field | Value |
| --- | --- |
| Store | `microsoft` |
| Package / bundle name | your Windows app's id, as the app reports it (e.g. `com.yourbrand.vpn.windows`) |
| Credentials | `{"tenantId": "…", "clientId": "…", "clientSecret": "…"}`, the three values of step 1 — stored encrypted, write-only |

The addon makes no webhook URL for this store: Microsoft calls nobody.

## 4. Partner Center: the subscriptions

In **Apps and games → your app → Add-ons → Create a new add-on**, choose **Subscription** for each plan you sell,
with a product ID of your own (the same as your Google Play subscriptions use keeps them easy to tell apart). Give
each its subscription period, price, markets and listing, and submit it. Once it is published, its **Store ID**
(twelve characters, starting with `9`) is what the app buys and what Microsoft reports: map that Store ID on the
addon's **Catalog** tab, with your connector product and its billing cycle.

## 5. Test a purchase

Microsoft has no sandbox. Install your app from the Store (a submission visible only by its direct link keeps it
from customers, see the Microsoft Store guide), buy with a Microsoft account of your own, and check that the order
appears in WHMCS and the app turns premium. The **Log** tab's `POST /v1/billing/purchases` entries say how far a
purchase got: `purchase_invalid` with Microsoft's `AuthenticationTokenInvalid` usually means step 2 has not taken
effect yet.
