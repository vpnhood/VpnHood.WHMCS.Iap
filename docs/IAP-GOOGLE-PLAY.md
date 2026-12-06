# In-App Purchases — Google Play setup

How to connect **your** Google Play app to the `vpnhoodiap` addon so
subscriptions bought inside your branded Android app become orders in your
WHMCS. Part of the [White-Label Guide](https://github.com/vpnhood/VpnHood.WHMCS.Partner/blob/main/docs/WHITE-LABEL.md); the general concepts
(money flow, catalog, what the addon does) are described there.

Everything below happens in accounts **you** own — Google pays the app's
publisher, so VpnHood cannot do any of these steps for you.

## Prerequisites

- Your branded Android app published in **your** Play Console (an internal
  testing track is enough to start).
- The connector installed and working (see the White-Label Guide), and
  the **VpnHood! In-App Purchase** addon activated in your WHMCS (it registers its
  **vpnhoodiappay** gateway itself).

## 1. Google Cloud: service account + API

1. In [Google Cloud Console](https://console.cloud.google.com/), pick (or
   create) a project and enable the **Google Play Android Developer API**.
2. Create a **service account** (e.g. `whmcs-iap@<project>.iam.gserviceaccount.com`)
   and download a **JSON key** for it. This key is what the addon uses to verify
   purchases — treat it like a password.

## 2. Play Console: grant the service account access

In **Play Console → Users and permissions**, invite the service account's email
with access to your app and these permissions:

- *View app information (read-only)*
- *View financial data*
- *Manage orders and subscriptions*

## 3. WHMCS: register the app

In **Addons → VpnHood! In-App Purchase → Apps**, add an app:

| Field | Value |
| --- | --- |
| Store | `googleplay` |
| Package / bundle name | your app's package name (e.g. `com.yourbrand.vpn`) |
| OAuth client ids | the **Web** client ID your app's Google sign-in asks its tokens for (the server client ID; `GoogleSignInClientId` in the VpnHood app template), never the Android client ID — comma separated if there are several |
| Credentials | paste the **service-account JSON key** — stored encrypted, write-only |

Save the row, then copy the generated **webhook URL** — you need it in the next
step. It looks like:

```text
https://your-whmcs.example.com/modules/addons/vpnhoodiap/webhook.php?store=googleplay&t=<secret>
```

## 4. Pub/Sub: real-time developer notifications (RTDN)

Renewals, cancellations and refunds arrive through Google Pub/Sub:

1. In your Cloud project, create a **Pub/Sub topic** (any name).
2. On the topic, grant the Google Play publisher identity
   `google-play-developer-notifications@system.gserviceaccount.com` the
   **Pub/Sub Publisher** role.
3. Create a **subscription** on the topic with these settings:

   | Setting | Value |
   | --- | --- |
   | Subscription ID | your choice — e.g. `Whmcs.Push`, or `Whmcs.Push.Test` for a test install (bookkeeping only; nothing reads it) |
   | Delivery type | **Push** |
   | Endpoint URL | the webhook URL from step 3 |
   | Enable authentication | **ON** (OIDC token) — the webhook rejects unauthenticated pushes |
   | Service account | the push identity; can be the same service account from step 1 |
   | Audience | leave **empty** — it defaults to the endpoint URL, which is what the webhook verifies |
   | Expiration period | **Never expire** — the 31-day-inactivity default silently *deletes the subscription*, and notifications are lost from then on |
   | Message retention | default (7 days) — if your WHMCS is down, fixed later, every missed event redelivers itself; late/duplicate deliveries are safe (the addon dedups and re-fetches truth from the store) |
   | Acknowledgement deadline | **60 seconds** — the webhook processes synchronously before answering, and a renewal does real work (store API + invoicing); the 10 s default risks spurious redeliveries |
   | Retry policy | **Exponential backoff**, min 10 s / max 600 s — an unacked message means the site is down; retrying immediately just hammers it |
   | Payload unwrapping | **OFF** (default) — the webhook reads the standard Pub/Sub envelope, including `messageId` for dedup; unwrapping breaks both |
   | Message ordering | off (default) — the addon skips events staler than the purchase's current state, so ordering is handled without it |

   If the console warns that the Pub/Sub service agent needs the *Service
   Account Token Creator* role to mint tokens for the chosen account, accept
   the grant — it is Google's own signing plumbing.
4. Back in the WHMCS **Apps** tab, put that push service account's email into
   **Pub/Sub Push Service Account** — the webhook rejects pushes signed by anyone
   else.

## 5. Play Console: point RTDN at the topic

In **Play Console → Monetize → Monetization setup**, set the topic name
(`projects/<project>/topics/<name>`).

**Notification content**: choose the option that includes *all one-time
products* (the widest one). Every notification type is handled, and voided
purchases in particular name the exact order Google refunded, which is what the
refund is booked against — leaving them out delays refunds until the nightly
check reads Google's list of voided orders.

## 6. Send a test notification — and verify it arrived

This is the check that proves the whole delivery chain — Play → topic →
subscription → your WHMCS — before any real money is involved. Do it now, and
again any time you change the topic, the endpoint or the credentials.

On the same **Monetization setup** page, click **Send test notification**. Play
reports whether it could publish the message.

Then open **WHMCS Admin → Addons → VpnHood! In-App Purchase → Events**. Within a few
seconds a new row must appear:

| Store | Type | Status | Error | Received |
| --- | --- | --- | --- | --- |
| `googleplay` | `test` | `processed` | *(empty)* | just now |

That row is the proof. It means the push reached your server, passed **both**
authentication layers (the secret URL token and Google's signed OIDC token),
was parsed, recorded and acknowledged with HTTP 200.

Press the button again and you get a **second** row with a new message id —
that is correct. If Google *redelivers the same message* (it sometimes does),
it is recognised as a duplicate and answered 200 without a second row.

### If no row appears

The **Log** tab tells you how far the request got. Find the most recent
`webhook` entry and match its status:

| What the Log tab shows | What it means | Fix |
| --- | --- | --- |
| No `webhook` entry at all | Nothing reached your WHMCS | The subscription is on a different topic than the one in Monetization setup, or its endpoint URL is wrong. Check the subscription's delivery metrics in Cloud Console — errors there mean it is trying and failing; zero attempts mean no message was ever published to that topic. |
| `webhook` with status **404** | The `store=` part of the URL is wrong | Re-copy the whole webhook URL from the Apps tab |
| `webhook` with status **401** | The secret `t=` token does not match any app row | Re-copy the URL; it changes if the app row was deleted and re-added |
| `webhook` with status **401** right after enabling push | The push carried no OIDC token | **Enable authentication** on the subscription |
| `webhook` with status **401** although authentication is on | The signed identity is not the one the app expects, or the audience does not match | The subscription's service account must equal the **Pub/Sub Push Service Account** on the Apps tab, and the endpoint URL must be exactly the one the audience is derived from |

If instead an Events row appears, delivery and authentication are fine:

- Status **`skipped`** with *payload package does not match this app*: the
  notification is for another package than the one in this app row — the topic
  also serves another app, or the URL was copied from the wrong row.
- Status **`failed`**: the payload was rejected later, and the error text says why.

## 7. Products and catalog mapping

1. In **Play Console → Monetize → Subscriptions**, create your subscriptions
   with base plans (and offers, if you use them).
2. In **Addons → VpnHood! In-App Purchase → Catalog**, map each `(product id, base plan id)`
   pair to a WHMCS product with the same brand ID as the app and select its billing cycle.
   [Branded app catalog](../README.md#branded-app-catalog)

Only mapped products are ever provisioned. A purchase of an unmapped product is
refused, never guessed at: it stays **`pending`** on the Purchases tab with the
error *no catalog mapping*, and a line in WHMCS's Activity Log. The Admin Alert
Email's daily digest does not count it. Because unacknowledged purchases are
auto-refunded by Google after a few days, a mapping mistake costs the customer
nothing.

## 8. Test before going live

Add your Google account as a **license tester** (Play Console → Settings →
License testing) and buy a subscription from the internal-testing build of your
app. Then verify in WHMCS:

- **Purchases** tab: the purchase row is `provisioned`.
- A client exists, the order is **Active**, the invoice is **Paid** with the
  Google order id (`GPA.…`) as its transaction id.
- Your customer-visible service shows the delivered access code.
- No invoice email was sent to the buyer (the store already receipts them).

Test subscriptions renew every few minutes — within a few renewal cycles you
should also see paid renewal invoices appear, then a cancellation running to
its expiry. That exercises the whole lifecycle.

## Lifecycle reference

| Store event | What happens in your WHMCS |
| --- | --- |
| Purchase | Client + order + paid invoice, key provisioned, code delivered |
| Renewal | Renewal invoice paid, expiry advanced, upstream key kept in sync |
| Cancellation | Auto-renew off; service stays active until the paid-for expiry |
| Grace period / on hold | Service kept / suspended accordingly, recovers automatically |
| Refund / revoke | The refunded order's charge reversed; service terminated once Google no longer grants the purchase |

## Troubleshooting

- **Test notification doesn't arrive** — check the push subscription's endpoint
  URL matches the Apps tab exactly (the audience is pinned to it), OIDC
  authentication is enabled, and the push service-account email matches the
  **Pub/Sub Push Service Account** field.
- **A purchase fails with a store error** — the service account lacks
  Play Console permissions (step 2) or the Android Publisher API isn't enabled
  (step 1).
- **Purchase stays `pending` with *no catalog mapping*** — the
  `(product id, base plan id)` pair isn't in the Catalog tab; add the mapping,
  and the purchase goes through when the app sends it again (Restore Purchases).
- Every webhook and API call is recorded in the addon's **Events** and **Log**
  tabs; a failed provisioning also appears in WHMCS's Activity Log.
