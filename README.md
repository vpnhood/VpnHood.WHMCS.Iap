# VpnHood.WHMCS.Iap

**WHMCS addon module (`vpnhoodiap`) that turns app-store purchases into real WHMCS
orders — and delivers VpnHood access codes through the install's own provisioning
module.**

Supported stores: **Google Play** and **Apple App Store**. The store remains the merchant
of record; WHMCS becomes the single system of record for customers, orders, invoices,
renewals and refunds.

## How it works

```mermaid
sequenceDiagram
    participant App as VpnHood app
    participant Store as App store
    participant Iap as vpnhoodiap (this module)
    participant WHMCS as WHMCS core
    participant Prov as Provisioning module

    App->>Iap: POST /auth/sessions (Google/Apple id token, or email + password)
    App->>Store: buy subscription
    App->>Iap: POST /billing/purchases {store, proof}
    Iap->>Store: re-validate against the store API
    Iap->>WHMCS: AddOrder → AcceptOrder(autosetup)
    WHMCS->>Prov: provision (vpnhoodstore / vpnhoodpartner)
    Iap->>WHMCS: AddInvoicePayment (the store's payment)
    Iap-->>App: provisioned (or pending) — one call, no polling
    App->>Iap: GET /v1/account
    Iap-->>App: the access code
    Store-->>Iap: webhooks: renew / cancel / refund / expire
```

1. **Sign-in** — the app posts a Google/Apple id token — or the WHMCS client-area
   email + password, with WHMCS two-factor auth honoured — to `POST /auth/sessions`, and
   gets an opaque session token (verified emails only). Signing in creates no WHMCS
   client: the first purchase creates one, or joins the account of the WHMCS login that
   already has the address ([below](#accounts-that-already-exist-in-whmcs)).
2. **Purchase** — the app buys in the store and posts its proof (`POST /billing/purchases`); the
   module re-validates against the store API, then uses **only WHMCS-native machinery**:
   `AddOrder` on the mapped product → `AcceptOrder(autosetup)` → `AddInvoicePayment`
   (transid = store order id). WHMCS itself runs whatever provisioning module the product
   uses; the store's payment is recorded once the code exists, so a failed provisioning
   leaves no paid order behind. The call answers once the code exists, and the app reads
   the code from `GET /v1/account`.
3. **Lifecycle** — store webhooks (`webhook.php`) drive renewals, cancellations and
   refunds through the same WHMCS-native paths (pay renewal invoice / `ModuleSuspend` /
   `ModuleTerminate`).
4. **Client area** — a codes page in the WHMCS client area lets signed-in customers
   view and manage the access codes their account holds, and add one: a code from a
   reseller, a gift or another email's purchase, which then reaches every device signed in
   to the account. The Services menu and the home page's products panel link it.

## Accounts & access codes

An account **holds** codes rather than owning one: a store subscription's code, codes
bought on the portal's own website, and the one code the person typed and uploaded all
live in a keyring. The app is always told a single code — `GET /v1/account` recomputes
the best candidate on every read (a paid-now store subscription first, then live web
billing, then the uploaded code, then the rest) — while the full list lives in the
client-area codes page, with reversible *keep for later* / *allow again* controls. A
device whose code the access server refuses reports one bit back and is served the next
candidate; the system never deletes a code.

Account deletion (`DELETE /v1/account`, the client-area page so it works without the
app installed, linked as **Delete my account** from the account menu and the account
settings' sidebar, or the addon's **Accounts** tab for a person who asks by email) anonymizes the customer, cancels web billing at the end of its paid
period, and **never touches a store subscription** — Restore Purchases from a new
account re-attaches it. The full contract and reasoning live in
[docs/PORTAL-API.md](docs/PORTAL-API.md).

## Accounts that already exist in WHMCS

Google and Apple prove that the person owns the address they sign in with, and the addon
takes that proof as WHMCS's own email confirmation. When the app joins a WHMCS account
that already exists (at the first purchase, or at a Google or Apple sign-in), it joins the
open account owned by the WHMCS login whose sign-in address is that address. Addresses are
compared whatever their letter case, but otherwise exactly: a plus-tag or an accent makes
another address. An account whose contact address matches while its owner signs in with
another address is never joined: a purchase makes a new account, owned by a login with the
buyer's address. When another account already uses that address as its contact address,
WHMCS keeps it there (it allows one account per contact address), so the new account has
none, WHMCS mails it nothing, and an administrator is alerted to settle which account keeps
the address. When the login owns several open accounts and the address is the contact
address of none of them, or of more than one, the purchase is parked for an administrator.

An app account stays on its WHMCS account only while the binding is backed: the account is
open (not closed, not deleted), and its owner's address is the address of one of the app
account's Google or Apple sign-ins, or the app account carries the owner's own password
sign-in. Any other binding is dropped at the next sign-in or purchase, and the app account
is settled again as a new one.

A login that never confirmed its address may have been registered by someone who does not
own the mailbox. So before the app joins its account, or the next time an account the app
joined earlier signs in or buys with a Google or Apple sign-in of that address, the login is
read again (it must still have that address and own the account) and everything that
person may hold is taken back:

- the login gets a new random password nobody knows; its website sessions and remember-me
  cookies end, and its two-factor authentication, security question and sign-in links
  (Sign in with Google and the like) are removed, but a link whose Google account has that
  address, verified by Google, stays: only the mailbox's owner could have made it;
- the app accounts on that account, and any signed in with the login's password, are signed
  out, but for the device buying or signing in now when its Google or Apple sign-in with
  that address opened its session; they lose their restore keys; all but the ones that
  sign-in vouches for are taken off the account, and those keep only their Google or Apple
  sign-ins with that address (a sign-in with another address that was signing in just then
  opens no session: the person signs in with one the account still has);
- the account loses its other users, its contacts and its pending invitations, and takes the
  proven address as its contact address, so its mail, a later order's code included, reaches
  the owner. If WHMCS refuses that address (another account uses it), the purchase is parked
  and nothing is mailed until an administrator settles it.

WHMCS then mails its own password-reset link to that address, so the owner learns of it and
sets a password, and only then does the address read confirmed: a step that fails is tried
again at the next sign-in or purchase. A login that confirmed its address is left as it is.
A WHMCS password proves the login, not the mailbox, so the app's password form never does
this. A purchase whose account cannot be settled is parked with a note and answers
`provisioning_failed`, safe to retry.

The app's email-and-password form signs a login in to its own account whether or not the
login confirmed its address. Of the accounts a Google or Apple sign-in joined, it refuses
(`no_account`) a disputed one, and one whose owner has not confirmed the address, which it
secures as that sign-in would (its reset mail is the owner's way in). A password sign-in
counts for its address only while its login still has that address and owns the account:
a login that moved to another address no longer joins a Google or Apple sign-in to the
account.

**Upgrading from 1.8.26 or older.** App sessions now record the sign-in that opened them.
Back up the database and add the field once, before the update's files:

```sql
ALTER TABLE mod_vpnhood_iap_sessions ADD COLUMN identity_id INT UNSIGNED NULL;
```

Until it exists, no session counts as opened by a Google or Apple sign-in, so securing signs
out the device buying too. Then run this once in the WHMCS folder. It secures the logins
earlier versions left unconfirmed under an account a Google or Apple sign-in of the owner's
own address joined (1.8.23 and older closed those accounts until the owner confirmed;
nothing is closed now), and closes to others the accounts of logins 1.8.24 and 1.8.25
secured without doing so, leaving their password and confirmation as they are. It prints
what it did, per login. It mails nobody; pass `true` as its second argument to have WHMCS
mail those owners its password-reset link.

```bash
php -r 'require "init.php"; require "modules/addons/vpnhoodiap/vpnhoodiap.php";
require "modules/addons/vpnhoodiap/lib/Provisioning/AccountService.php";
echo json_encode((new WHMCS\Module\Addon\VpnHoodIap\Provisioning\AccountService())
    ->secureAccountsFromEarlierVersions(new WHMCS\Module\Addon\VpnHoodIap\IapRepository()), JSON_PRETTY_PRINT), "\n";'
```

The update leaves `includes/hooks/vpnhoodiap-verify-gate.php` empty; deleting it is fine.

## Provisioning-agnostic by design

The same module runs, **verbatim**, on two kinds of install:

| Install | Mapped products use | Delivery |
| --- | --- | --- |
| **Hub** ([VpnHood.WHMCS]) — VpnHood's own WHMCS, whose package bundles the module | `vpnhoodstore` | access code fetched live from the access manager |
| **Partner** ([VpnHood.WHMCS.Partner]) — a white-label partner's WHMCS, which installs it from this repo's own release beside the connector (the connector's package does not bundle it) | `vpnhoodpartner` | access code relayed from the hub, stored on the service |

The module never talks to the VpnHood access server or the hub API, and has no code
dependency on `vpnhoodstore` or `vpnhoodpartner` — but a mapped product backed by one of
them must exist, or orders would provision nothing.

Because the same code runs on every install, the repo carries its **own version stream**
(`./VERSION`): WHMCS decides whether to run `_upgrade()` by comparing the version in
`vpnhoodiap_config()`, so the same code must carry the same number everywhere. Consuming
packages copy the module verbatim and never restamp it.

## Security posture

- **Fail closed** — `api.php` and `webhook.php` answer 404 while the addon is inactive.
- **Two-layer webhook auth** — a secret path token *and* the store-native proof
  (Google Pub/Sub OIDC JWT / Apple JWS); notification bodies are treated as pointers
  only — entitlement always comes from re-fetching the purchase from the store API.
- **Never acknowledge before provisioning succeeds** — Google auto-refunds
  unacknowledged purchases, which is the customer's fail-safe.
- **Store credentials** are stored encrypted (WHMCS `EncryptPassword`) and are
  write-only in the admin UI. Purchase tokens are never returned to clients.
- The module writes to its own `mod_vpnhood_iap_*` tables and changes WHMCS clients,
  orders, invoices and services through `localAPI`, except for the few writes no localAPI
  command makes: its bookkeeping gateway's rows, its own addon settings, the gateway stamped
  on a store order, and an account deletion's erasures.

## Layout

```text
modules/addons/vpnhoodiap/          the addon: admin UI, tables, api.php, webhook.php
modules/addons/vpnhoodiap/lib/      Auth (Google/Apple id tokens), Stores (GooglePlay /
                                    AppStore adapters), Provisioning (orders, accounts,
                                    keyring, deletion), Controllers (webhook notifications)
modules/addons/vpnhoodiap/openapi.json  the Portal API contract, served at /openapi.json
docs/PORTAL-API.md                  the Portal API, explained
docs/IAP-GOOGLE-PLAY.md             store setup: Google Play (app owner's own accounts)
docs/IAP-APPLE-APP-STORE.md         store setup: Apple App Store
docs/IAP-MONEY.md                   how store sales appear in WHMCS billing
modules/gateways/vpnhoodiappay.php     bookkeeping gateway (store is the merchant of record)
includes/hooks/                     WHMCS-level hooks: cron, gateway hiding, product
                                    actions, mail suppression (store invoices + deleted
                                    clients)
scripts/set-version.sh              propagate ./VERSION into the module
scripts/test-dev.sh                 run the test suites against the dev WHMCS
scripts/watch-dev.sh                live tail of the module pipeline on the dev WHMCS
tests/unit/                         dependency-free unit tests (pure PHP, no WHMCS)
tests/integration/                  *.test.php run inside the dev WHMCS over SSH
```

Everything extracts at the WHMCS root.

## Requirements

- WHMCS 8.x / 9.x, PHP 8.1+.
- On WHMCS 9.1 and later, **Invoice Immutability** (General Settings → Invoices) set to
  *Immutability disabled (billing notes still enabled)*. The module writes the store's real
  charge onto a paid invoice and cancels leftover renewal invoices; 9.1's default (*Full
  compliance*) refuses both, so store renewals and account deletions fail.
- The addon activated (until then the public endpoints answer 404).
- No email-verification setting is required: Google's and Apple's proof of the address
  stands for it. With WHMCS's **Email Verification** (General Settings) on, website
  customers confirm their address and keep their password when they later sign in to the
  app with Google or Apple ([Accounts that already exist in WHMCS](#accounts-that-already-exist-in-whmcs)).
- The bookkeeping gateway `vpnhoodiappay` (*In-App Purchase*): the addon registers it
  itself and keeps it off the order form, so there is nothing to activate.
- Products for each sellable plan, using `vpnhoodstore` (hub) or `vpnhoodpartner`
  (partner), mapped in the addon's **Catalog** tab.
- **Every app package must be registered** in the addon's **Apps** tab, or sign-in answers
  `unknown_app` — including builds that sell nothing. A direct-download build (own
  website, sideloaded APK) is registered under store `web`: no credentials, no adapter,
  no webhook; it only lets the package sign in.
- Per store app, in the addon's **Apps** tab: the package/bundle id, the OAuth client
  ids sign-in tokens may be issued to (for Google, the **Web** client ID the app's Google
  sign-in asks its tokens for, never the Android one), and the store credentials —
  **Google Play**: the Play service-account JSON, plus the Pub/Sub push service account
  whose OIDC token authenticates RTDN webhooks;
  **App Store**: the App Store Server API key as `{issuerId, keyId, privateKey}` (the
  In-App Purchase `.p8`) — ASSN V2 notifications authenticate themselves through their
  JWS x5c chain, pinned to Apple Root CA-G3.
- **Store webhooks wired up** (see below) — without them, renewals, cancellations and
  refunds never reach WHMCS, so entitlements drift after the first purchase.

## Wiring the store webhooks

Each app row on the **Apps** tab shows its own **Webhook URL**
(`webhook.php?store=…&t=<secret>`). The token in it is the first auth layer; the second
is store-native proof, so a leaked URL alone buys nothing — but treat it as a secret
anyway. The admin has no way to change it: deleting and re-adding the app row gives a new
URL, but it also removes the row's catalog mappings, and the nightly check no longer visits
the purchases made under the old row.

**Google Play (RTDN via Pub/Sub).** Play cannot call a URL directly; it publishes to a
Pub/Sub topic and a push subscription delivers to you:

1. In Google Cloud (the same project as the Play service account), create a topic, e.g.
   `play-rtdn`, and grant `google-play-developer-notifications@system.gserviceaccount.com`
   the **Pub/Sub Publisher** role on it — without it Play cannot publish there.
2. In **Play Console → your app → Monetize → Monetization setup → Real-time developer
   notifications**, set that topic.
3. Create a **push subscription** on the topic with the app row's Webhook URL as the
   endpoint, and **enable authentication (OIDC)** with a service account of your choice.
4. Enter that service account's email in the app row's **Pub/Sub Push Service Account**
   field — the module verifies each push's OIDC token against it.
5. Send a test notification from Play Console; it must appear in the addon's **Events**
   tab.

**App Store (App Store Server Notifications V2).** Apple calls the URL directly:

1. In **App Store Connect → your app → General → App Information → App Store Server
   Notifications**, paste the app row's Webhook URL as the **Production Server URL**.
   Current App Store Connect configures **Version 2** notifications — there is no version
   choice any more (V1 is deprecated); if an older UI still offers one, pick Version 2.
2. Set the **Sandbox Server URL** to the install that takes your sandbox and TestFlight
   purchases — normally the same webhook URL, as the module checks a purchase that Apple's
   production server does not know with Apple's sandbox. Notifications sent anywhere else
   never reach the install that holds those purchases.
3. No extra auth field: ASSN payloads are signed JWS whose x5c chain the module pins to
   Apple Root CA-G3.

## Branded app catalog

Update the VpnHood provisioning module and its upstream Hub before enabling explicit app brands.
In the addon's **Apps** tab, set the app's **Brand ID** to the ID your provider issued. Select
that same brand on each mapped WHMCS product's **Module Settings** tab. The catalog checks the
match when you add a mapping and before each new fulfillment. An existing app with a blank
brand can continue to use products with the default brand setting and other provisioning modules.
Existing delivered orders are renewed and restored through their saved services.

Fresh installations include both brand fields. On an existing installation, back up the
database and have the administrator add the fields before configuring the first branded app:

```sql
ALTER TABLE mod_vpnhood_iap_apps ADD COLUMN brand_id VARCHAR(64) NULL;
ALTER TABLE mod_vpnhood_iap_purchases ADD COLUMN brand_binding TEXT NULL;
```

Give any existing purchases awaiting delivery time to finish before changing their app's brand.
An existing app that uses the provider's default can stay blank. To use an explicit default
brand ID on the app, also select that named brand on each of its WHMCS products.

## Development & testing

The dev WHMCS and its deploy tooling live in the sibling [VpnHood.WHMCS] repo:

```bash
# from the VpnHood.WHMCS repo — deploys THIS repo's working tree to the dev WHMCS
scripts/deploy-dev.sh iap

# from THIS repo — run unit + integration suites on the dev WHMCS
scripts/test-dev.sh all
```

(`IAP_REPO` overrides the default sibling path.) Unit tests are pure PHP with no WHMCS
or Composer dependency; integration tests are uploaded over SSH and run inside the real
dev install, asserting through `localAPI` reads.

## Related repositories

| Repo | Role |
| --- | --- |
| [VpnHood] | The VPN client/server and app libraries (the "Portal API" client lives here) |
| [VpnHood.WHMCS] | Hub WHMCS modules: `vpnhoodstore` provisioning, partner hub |
| [VpnHood.WHMCS.Partner] | Partner connector module (`vpnhoodpartner`) |

## License

[LGPL-2.1](LICENSE) — same license as the main [VpnHood] project.

[VpnHood]: https://github.com/vpnhood/VpnHood
[VpnHood.WHMCS]: https://github.com/vpnhood/VpnHood.WHMCS
[VpnHood.WHMCS.Partner]: https://github.com/vpnhood/VpnHood.WHMCS.Partner
