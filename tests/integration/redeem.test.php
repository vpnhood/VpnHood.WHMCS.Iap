<?php
/**
 * redeem.test.php — the whole redemption pipeline inside the real dev WHMCS,
 * with a FAKE store adapter (no Google): binding guard, catalog gate,
 * legacy-purchase adoption (temporary migration), an unconfirmed owner login
 * secured by the purchase that joins its account, happy-path provisioning through a real
 * vpnhoodstore product (AddOrder → AddInvoicePayment → AcceptOrder →
 * DeliveryReader), idempotent replay, finalize-after-success, and a Play
 * subscription-center resubscription attributed through the lapsed purchase.
 *
 * ⚠ Places ONE real order on a vpnhoodstore product for the test buyer —
 * a real access token is created on the access manager, then terminated and
 * the order deleted in cleanup (same footprint as the hub repo's
 * purchase-order test). Product selection: env IAP_TEST_PID overrides;
 * default = the first vpnhoodstore product.
 */

require __DIR__ . '/lib/common.php';

requireIapLib(
    'ApiException.php',
    'IapRepository.php',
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
use WHMCS\Module\Addon\VpnHoodIap\IapRepository;
use WHMCS\Module\Addon\VpnHoodIap\Provisioning\EntitlementService;
use WHMCS\Module\Addon\VpnHoodIap\Provisioning\OrderProvisioner;
use WHMCS\Module\Addon\VpnHoodIap\Provisioning\RenewalService;
use WHMCS\Module\Addon\VpnHoodIap\Stores\Dto\PurchaseRecord;
use WHMCS\Module\Addon\VpnHoodIap\Stores\Dto\StoreNotification;
use WHMCS\Module\Addon\VpnHoodIap\Stores\StoreAdapterInterface;

/** A scripted store: returns the given record; counts finalize calls. */
class FakeStoreAdapter implements StoreAdapterInterface
{
    public int $finalizeCalls = 0;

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
        $this->finalizeCalls++;
    }

    public function listVoidedPurchases(array $app, int $sinceUnix): array
    {
        return [];
    }

    public function stopRenewals(array $app, string $purchaseKey): bool
    {
        $this->renewalsStopped++;
        return true;
    }

    public int $renewalsStopped = 0;
}

function makeRecord(array $overrides = []): PurchaseRecord
{
    static $defaults = null;
    $defaults ??= [
        'store'             => 'googleplay',
        'purchaseKey'       => 'itest-tok-' . bin2hex(random_bytes(6)),
        'storeOrderId'      => 'ITEST.' . strtoupper(bin2hex(random_bytes(5))),
        'storeProductId'    => 'vh_itest',
        'basePlanId'        => 'monthly',
        'obfuscatedUid'     => null, // filled per test
        'state'             => PurchaseRecord::STATE_ACTIVE,
        'expiryTimeUnix'    => time() + 30 * 86400,
        'autoRenewing'      => true,
        'acknowledged'      => false,
        'linkedPurchaseKey' => null,
        'isTest'            => true,
        'amount'            => null,
        'currency'          => null,
        'raw'               => ['fixture' => true],
    ];
    $merged = array_merge($defaults, $overrides);
    return new PurchaseRecord(...$merged);
}

if (!iapModuleActive($db)) {
    bad('addon not active — run the activation test first');
    finish();
}
$buyer = clientByEmail($db, BUYER_EMAIL);
if (!$buyer) {
    bad('fixture missing: ' . BUYER_EMAIL);
    finish();
}

// The buyer starts from a clean slate: the hub repo's lifecycle suite shares
// this client and deliberately leaves its last purchase Active (renew acts on
// what purchase-order leaves behind), which would make this test's assertions
// about what the account holds depend on another suite's leftovers. Wipe the
// buyer's services first, exactly like default-key.test.php does; the hub chain
// re-creates its own state (purchase-order runs first there).
$staleServices = Capsule::table('tblhosting')->where('userid', (int) $buyer['id'])
    ->whereIn('domainstatus', ['Active', 'Suspended'])->pluck('id')->all();
foreach ($staleServices as $staleServiceId) {
    localAPI('ModuleTerminate', ['serviceid' => (int) $staleServiceId]);
    Capsule::table('tblhosting')->where('id', (int) $staleServiceId)
        ->update(['domainstatus' => 'Terminated']);
}

// -- pick a provisionable product -------------------------------------------
$pid = (int) (getenv('IAP_TEST_PID') ?: 0);
if ($pid === 0) {
    $product = one($db, "SELECT id, name FROM tblproducts WHERE servertype='vpnhoodstore' ORDER BY id LIMIT 1");
    if (!$product) {
        bad('no vpnhoodstore product exists on this install');
        finish();
    }
    $pid = (int) $product['id'];
    ok("using vpnhoodstore product #$pid ({$product['name']}) — override with IAP_TEST_PID");
}

// -- module-table fixtures ---------------------------------------------------
$marker = 'itest-' . bin2hex(random_bytes(4));
$now = date('Y-m-d H:i:s');
$repo = new IapRepository();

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
$linkedUid = IapRepository::uuidV4();
$linkedUserId = (int) Capsule::table('mod_vpnhood_iap_users')->insertGetId([
    'provider'             => 'google',
    'provider_subject'     => "$marker-linked",
    'email'                => BUYER_EMAIL,
    'email_verified_claim' => 1,
    'client_id'            => (int) $buyer['id'], // pre-linked: happy path
    'external_uid'         => $linkedUid,
    'created_at'           => $now,
    'updated_at'           => $now,
]);
// its Google sign-in, which vouches for the address (section 3 rests on it)
Capsule::table('mod_vpnhood_iap_identities')->insert([
    'user_id'          => $linkedUserId,
    'provider'         => 'google',
    'provider_subject' => "$marker-linked",
    'email'            => BUYER_EMAIL,
    'created_at'       => $now,
    'updated_at'       => $now,
]);
ok("fixtures created (app #$appId, mapping vh_itest/monthly → pid $pid, user #$linkedUserId)");

// -- sellable vs redeemable: a retired SKU keeps mapping, stops being offered --
Capsule::table('mod_vpnhood_iap_products')->insert([
    'app_id'               => $appId,
    'store_product_id'     => 'vh_itest_retired',
    'store_base_plan_id'   => 'legacy-plan',
    'whmcs_product_id'     => $pid,
    'billing_cycle_months' => 1,
    'enabled'              => 1,
    'sellable'             => 0,
]);
$offered = $repo->sellableProductIds($appId);
($offered === ['vh_itest'])
    ? ok('products listing offers only the sellable SKU (retired one hidden)')
    : bad('sellable listing wrong: ' . json_encode($offered));
($repo->findMapping($appId, 'vh_itest_retired', 'legacy-plan') !== null)
    ? ok('the redemption path still maps the retired SKU (sellable=0 is listing-only)')
    : bad('retired SKU lost its redemption mapping');

$app = $repo->getApp($appId);
$service = new EntitlementService($repo);
$createdOrderIds = [];
$erasedUserIds = [];

try {
    // ---- 1. binding guard: a purchase carrying a LIVE account's uid, replayed
    // by another session → 403, nothing placed. (A uid matching NO account is
    // the temporary legacy-adoption path — section 10.)
    $victimUid = IapRepository::uuidV4();
    Capsule::table('mod_vpnhood_iap_users')->insert([
        'provider' => 'google', 'provider_subject' => "$marker-victim",
        'email' => "victim-$marker@vpnhood.itest", 'email_verified_claim' => 1,
        'client_id' => null, 'external_uid' => $victimUid,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $foreign = makeRecord(['obfuscatedUid' => $victimUid, 'purchaseKey' => "itest-foreign-$marker"]);
    try {
        $service->redeem($app, $foreign, $repo->getUser($linkedUserId), new FakeStoreAdapter($foreign));
        bad('cross-user purchase was accepted');
    } catch (ApiException $e) {
        $e->getHttpStatus() === 403
            ? ok('cross-user purchase rejected with 403')
            : bad('cross-user purchase rejected with wrong status ' . $e->getHttpStatus());
    }

    // ---- 2. unmapped SKU parks with 422, no order
    $unmapped = makeRecord(['obfuscatedUid' => $linkedUid, 'storeProductId' => 'vh_not_mapped', 'purchaseKey' => "itest-unmapped-$marker"]);
    try {
        $service->redeem($app, $unmapped, $repo->getUser($linkedUserId), new FakeStoreAdapter($unmapped));
        bad('unmapped SKU was provisioned');
    } catch (ApiException $e) {
        $e->getHttpStatus() === 422
            ? ok('unmapped SKU rejected with 422')
            : bad('unmapped SKU rejected with wrong status ' . $e->getHttpStatus());
    }
    $parked = one($db, "SELECT status, last_error FROM mod_vpnhood_iap_purchases WHERE purchase_key=?", ["itest-unmapped-$marker"]);
    ($parked && $parked['status'] === 'pending' && str_contains((string) $parked['last_error'], 'mapping'))
        ? ok('unmapped purchase parked with a loud error')
        : bad('unmapped purchase not parked correctly: ' . json_encode($parked));

    // ---- 3. an existing address whose owner login never confirmed it provisions anyway,
    // and that login is secured. The address IS the account, so this cannot be a second
    // user row for the same email any more: it is this user with its client link detached,
    // which is exactly the state a first purchase starts from when that address already
    // exists in WHMCS. The purchase must NOT wait on WHMCS-side verification — the store
    // already proved the buyer, and that proof stands for the login's confirmation
    // (identity-attach.test.php covers the securing itself).
    Capsule::table('mod_vpnhood_iap_users')->where('id', $linkedUserId)->update(['client_id' => null]);
    // the buyer fixture's WHMCS login is confirmed (that is scenario B); force the unconfirmed
    // state this section is about, and put the login back as it was afterwards (finally, too)
    $buyerLogin = (array) Capsule::table('tblusers')->where('email', BUYER_EMAIL)
        ->first(['id', 'password', 'remember_token', 'email_verified_at']);
    Capsule::table('tblusers')->where('id', $buyerLogin['id'])->update(['email_verified_at' => null]);
    $unverifiedUser = $repo->getUser($linkedUserId);
    $gateRecord = makeRecord(['obfuscatedUid' => $unverifiedUser['external_uid'], 'purchaseKey' => "itest-gate-$marker"]);
    $gateResult = $service->redeem($app, $gateRecord, $unverifiedUser, new FakeStoreAdapter($gateRecord));
    $gateResult['state'] === 'provisioned'
        ? ok('existing-but-unverified email still provisions')
        : bad('unexpected result for unverified existing email: ' . json_encode($gateResult));
    (is_string($gateResult['accessCode']) && $gateResult['accessCode'] !== '')
        ? ok('access code delivered despite the unconfirmed address')
        : bad('no access code for unverified existing email: ' . json_encode($gateResult));
    ((int) $repo->getUser($linkedUserId)['client_id'] === (int) $buyer['id'])
        ? ok('the purchase joined the existing account')
        : bad('the purchase did not join the existing account');
    $securedLogin = (array) Capsule::table('tblusers')->where('id', $buyerLogin['id'])->first(['password', 'email_verified_at']);
    ($securedLogin['email_verified_at'] !== null && $securedLogin['password'] !== $buyerLogin['password'])
        ? ok('the unconfirmed owner login was secured: a new password, the address confirmed')
        : bad('the unconfirmed owner login was left as it was');
    $gateOrderId = (int) Capsule::table('mod_vpnhood_iap_purchases')
        ->where('purchase_key', "itest-gate-$marker")->value('whmcs_order_id');
    if ($gateOrderId > 0) {
        $createdOrderIds[] = $gateOrderId;
    }

    // ---- 3b. a SECOND live key is ACCEPTED, not refused (lifecycle §8). Prevention
    // happens in the app before the store's payment sheet; refusing after the money
    // moved only ever worked on the one store that auto-refunds an unacknowledged
    // purchase, so here the account simply ends up holding two — visibly.
    $secondRecord = makeRecord(['obfuscatedUid' => $unverifiedUser['external_uid'], 'purchaseKey' => "itest-second-$marker"]);
    $noticeCountSql = "SELECT COUNT(*) c FROM tblemails WHERE userid=? AND subject LIKE '%two active subscriptions%'";
    $noticesBefore = (int) one($db, $noticeCountSql, [(int) $buyer['id']])['c'];
    try {
        $secondResult = $service->redeem($app, $secondRecord, $repo->getUser($linkedUserId), new FakeStoreAdapter($secondRecord));
        ($secondResult['state'] === 'provisioned'
            && is_string($secondResult['accessCode']) && $secondResult['accessCode'] !== '')
            ? ok('a second concurrent subscription is provisioned, never refused after payment')
            : bad('second subscription accepted but delivered nothing: ' . json_encode($secondResult));
    } catch (ApiException $e) {
        bad('a paid second subscription was REFUSED: ' . $e->getHttpStatus() . ' / ' . $e->getErrorCode());
    }
    $second = one($db, "SELECT status FROM mod_vpnhood_iap_purchases WHERE purchase_key=?", ["itest-second-$marker"]);
    ($second && $second['status'] === 'provisioned')
        ? ok('…and the ledger shows both, so a double subscription is surfaced rather than hidden')
        : bad('second purchase not recorded as provisioned: ' . json_encode($second));
    // "one message says so plainly" (lifecycle §8): the owner is emailed that the account
    // now holds two, each cancelling at the store that sold it
    $noticesAfterSecond = (int) one($db, $noticeCountSql, [(int) $buyer['id']])['c'];
    $noticesAfterSecond === $noticesBefore + 1
        ? ok('the double-subscription notice email was sent, exactly once')
        : bad('double-subscription notices: ' . ($noticesAfterSecond - $noticesBefore) . ', expected 1');
    $secondOrderId = (int) Capsule::table('mod_vpnhood_iap_purchases')
        ->where('purchase_key', "itest-second-$marker")->value('whmcs_order_id');
    if ($secondOrderId > 0) {
        $createdOrderIds[] = $secondOrderId;
    }

    // an upgrade/resubscribe REPLACES the live key rather than adding to it — allowed
    $upgrade = makeRecord([
        'obfuscatedUid'     => $unverifiedUser['external_uid'],
        'purchaseKey'       => "itest-upgrade-$marker",
        'linkedPurchaseKey' => "itest-gate-$marker",
    ]);
    $upgradeResult = $service->redeem($app, $upgrade, $repo->getUser($linkedUserId), new FakeStoreAdapter($upgrade));
    $upgradeResult['state'] === 'provisioned'
        ? ok('upgrade/resubscribe supersedes the live key instead of being blocked')
        : bad('upgrade was blocked: ' . json_encode($upgradeResult));
    // superseding is not a double: replacing a live key must not alarm the owner
    ((int) one($db, $noticeCountSql, [(int) $buyer['id']])['c'] === $noticesAfterSecond)
        ? ok('an upgrade/resubscribe sends no double-subscription notice')
        : bad('the upgrade sent a double-subscription notice');
    $upgradeOrderId = (int) Capsule::table('mod_vpnhood_iap_purchases')
        ->where('purchase_key', "itest-upgrade-$marker")->value('whmcs_order_id');
    if ($upgradeOrderId > 0) {
        $createdOrderIds[] = $upgradeOrderId;
    }

    // retire both live keys so the happy path below is this account's only
    // subscription — INCLUDING their services: an ended subscription means a
    // terminated service in the real lifecycle, and the default-key gate (F2)
    // correctly counts a still-Active default service as "already served"
    $retiredServiceIds = Capsule::table('mod_vpnhood_iap_purchases')
        ->whereIn('purchase_key', ["itest-gate-$marker", "itest-upgrade-$marker"])
        ->whereNotNull('service_id')->pluck('service_id')->all();
    Capsule::table('mod_vpnhood_iap_purchases')
        ->whereIn('purchase_key', ["itest-gate-$marker", "itest-upgrade-$marker"])
        ->update(['status' => 'canceled']);
    foreach ($retiredServiceIds as $retiredServiceId) {
        localAPI('ModuleTerminate', ['serviceid' => (int) $retiredServiceId]);
    }
    // re-link, and restore the fixture's login for the happy path below (and later suites)
    restoreLogin($buyerLogin);
    Capsule::table('mod_vpnhood_iap_users')->where('id', $linkedUserId)->update(['client_id' => (int) $buyer['id']]);

    // ---- 4. happy path: pre-linked user, mapped SKU → real provisioning
    // carries the store's real charge — must land on the row + the invoice text
    $happy = makeRecord(['obfuscatedUid' => $linkedUid, 'amount' => '46.99', 'currency' => 'USD']);
    $adapter = new FakeStoreAdapter($happy);
    $result = $service->redeem($app, $happy, $repo->getUser($linkedUserId), $adapter);

    $result['state'] === 'provisioned' ? ok('redeem returned provisioned') : bad('redeem state: ' . json_encode($result));
    (is_string($result['accessCode']) && $result['accessCode'] !== '')
        ? ok('access code delivered synchronously (' . substr($result['accessCode'], 0, 12) . '…)')
        : bad('no access code returned: ' . json_encode($result));
    assertRowChecks($db, $happy, $buyer, $createdOrderIds);
    $adapter->finalizeCalls === 1
        ? ok('store finalize (acknowledge) called exactly once, after provisioning')
        : bad("finalize called {$adapter->finalizeCalls} times");

    // ---- 5. idempotent replay: same token again → same service, ONE order
    $replay = $service->redeem($app, $happy, $repo->getUser($linkedUserId), $adapter);
    $replay['state'] === 'provisioned' && $replay['accessCode'] === $result['accessCode']
        ? ok('replay returns the same entitlement')
        : bad('replay diverged: ' . json_encode($replay));
    $orderCount = (int) one($db, "SELECT COUNT(*) c FROM mod_vpnhood_iap_purchases WHERE purchase_key=?", [$happy->purchaseKey])['c'];
    $orderCount === 1 ? ok('exactly one purchase row') : bad("$orderCount purchase rows");
    $adapter->finalizeCalls === 1
        ? ok('replay does not re-acknowledge')
        : bad("finalize called {$adapter->finalizeCalls} times after replay");

    // ---- 6. captured store charge: on the row and in the invoice text --------
    $purchaseRow = one($db, 'SELECT * FROM mod_vpnhood_iap_purchases WHERE purchase_key=?', [$happy->purchaseKey]);
    ($purchaseRow['store_amount'] !== null && (float) $purchaseRow['store_amount'] === 46.99 && $purchaseRow['store_currency'] === 'USD')
        ? ok('real store charge captured on the purchase row (46.99 USD)')
        : bad('store charge not captured: ' . json_encode([$purchaseRow['store_amount'], $purchaseRow['store_currency']]));

    $firstServiceId = (int) $purchaseRow['service_id'];
    $invoiceItem = one(
        $db,
        "SELECT it.description FROM tblorders o JOIN tblinvoiceitems it ON it.invoiceid = o.invoiceid WHERE o.id=? LIMIT 1",
        [(int) $purchaseRow['whmcs_order_id']]
    );
    (str_contains((string) $invoiceItem['description'], 'Billed via Google Play')
        && str_contains((string) $invoiceItem['description'], '46.99 USD'))
        ? ok('invoice line explains the store billing and the real charge')
        : bad('invoice line not annotated: ' . json_encode($invoiceItem));

    // currency matched (USD client) → the PAID invoice and its transaction now
    // carry the store's value instead of the book price
    $moneyRow = one(
        $db,
        "SELECT i.status, i.total, a.amountin FROM tblorders o
         JOIN tblinvoices i ON i.id = o.invoiceid
         LEFT JOIN tblaccounts a ON a.invoiceid = i.id
         WHERE o.id=?",
        [(int) $purchaseRow['whmcs_order_id']]
    );
    ($moneyRow['status'] === 'Paid' && (float) $moneyRow['total'] === 46.99 && (float) $moneyRow['amountin'] === 46.99)
        ? ok('matched currency: invoice + transaction rewritten to the real 46.99, still Paid')
        : bad('store-value rewrite (matched): ' . json_encode($moneyRow) . ' | order=' . (int) $purchaseRow['whmcs_order_id']
            . ' payments=' . json_encode($db->query(
                'SELECT a.id, a.transid, a.amountin FROM tblorders o
                 JOIN tblinvoices i ON i.id = o.invoiceid
                 JOIN tblaccounts a ON a.invoiceid = i.id
                 WHERE o.id = ' . (int) $purchaseRow['whmcs_order_id'])->fetchAll(PDO::FETCH_ASSOC)));

    // ---- 7. terminate leaves an unpaid renewal invoice → cleanup cancels it --
    $draft = localAPI('CreateInvoice', [
        'userid' => (int) $buyer['id'], 'status' => 'Unpaid', 'sendinvoice' => '0',
        'paymentmethod' => 'vpnhoodiappay',
        'itemdescription1' => "renewal fixture $marker", 'itemamount1' => '7.90', 'itemtaxed1' => '0',
    ]);
    $renewalInvoiceId = (int) ($draft['invoiceid'] ?? 0);
    // shape the line the way GenInvoices does, so the cleanup query matches it
    Capsule::table('tblinvoiceitems')->where('invoiceid', $renewalInvoiceId)
        ->update(['type' => 'Hosting', 'relid' => $firstServiceId]);

    localAPI('ModuleTerminate', ['serviceid' => $firstServiceId]);
    (new OrderProvisioner($repo))->cancelUnpaidRenewalInvoices($firstServiceId);
    $renewalInvoiceStatus = (string) one($db, 'SELECT status FROM tblinvoices WHERE id=?', [$renewalInvoiceId])['status'];
    $renewalInvoiceStatus === 'Cancelled'
        ? ok('terminate cleanup cancelled the leftover unpaid renewal invoice')
        : bad("leftover renewal invoice is $renewalInvoiceStatus, expected Cancelled");

    // ---- 8. late renewal on the terminated service → fresh provisioning ------
    // charged in TRY: the currency-mismatch case — books must show 0.00, flag
    // that the money lives at the store, and stay Paid
    $creditBefore = (float) one($db, 'SELECT credit FROM tblclients WHERE id=?', [(int) $buyer['id']])['credit'];
    $renewal = makeRecord([
        'obfuscatedUid' => $linkedUid,
        'storeOrderId'  => 'ITEST.RENEW-' . strtoupper(bin2hex(random_bytes(4))),
        'acknowledged'  => true, // the original purchase was acknowledged long ago
        'amount'        => '259.99',
        'currency'      => 'TRY',
    ]);
    $renewResult = (new RenewalService($repo))->renew($app, $renewal->purchaseKey, new FakeStoreAdapter($renewal));
    $renewResult === 'reprovisioned'
        ? ok('late renewal on a terminated service provisions anew')
        : bad("late renewal returned '$renewResult', expected reprovisioned");

    $rowAfter = one($db, 'SELECT * FROM mod_vpnhood_iap_purchases WHERE purchase_key=?', [$renewal->purchaseKey]);
    $newServiceId = (int) $rowAfter['service_id'];
    $createdOrderIds[] = (int) $rowAfter['whmcs_order_id'];
    ($rowAfter['status'] === 'provisioned' && $newServiceId > 0 && $newServiceId !== $firstServiceId)
        ? ok("purchase re-linked to a fresh service (#$firstServiceId → #$newServiceId)")
        : bad('purchase row after late renewal: ' . json_encode([$rowAfter['status'], $rowAfter['service_id']]));

    $newService = one($db, 'SELECT domainstatus, userid FROM tblhosting WHERE id=?', [$newServiceId]);
    ($newService && $newService['domainstatus'] === 'Active' && (int) $newService['userid'] === (int) $buyer['id'])
        ? ok('fresh service is Active and belongs to the buyer')
        : bad('fresh service wrong: ' . json_encode($newService));

    $renewTx = one($db, 'SELECT transid, amountin, invoiceid FROM tblaccounts WHERE transid=?', [$renewal->storeOrderId]);
    $renewTx !== null
        ? ok('fresh order paid with the renewal\'s own store order id')
        : bad('no payment recorded for the re-provisioned order');

    $mismatchInvoice = one($db, 'SELECT status, total FROM tblinvoices WHERE id=?', [(int) ($renewTx['invoiceid'] ?? 0)]);
    ((float) ($renewTx['amountin'] ?? -1) === 0.00
        && $mismatchInvoice && $mismatchInvoice['status'] === 'Paid' && (float) $mismatchInvoice['total'] === 0.00)
        ? ok('mismatched currency (TRY): invoice + transaction zeroed, still Paid')
        : bad('store-value rewrite (mismatch): ' . json_encode([$renewTx, $mismatchInvoice]));

    $creditAfter = (float) one($db, 'SELECT credit FROM tblclients WHERE id=?', [(int) $buyer['id']])['credit'];
    $creditAfter === $creditBefore
        ? ok('client credit balance untouched by the rewrites')
        : bad("client credit changed: $creditBefore -> $creditAfter");

    // ---- 9. delete the account, then Restore Purchases ----------------------
    // The record's uid names an ERASED account, so the binding guard would 403 —
    // unless the erased-owner carve-out re-links the ledger row to the new
    // account and the idempotent replay re-delivers the SAME service and code.
    // Never a new order: deletion must be useless as a code mint.
    $erasedUid = IapRepository::uuidV4();
    $erasedUserId = (int) Capsule::table('mod_vpnhood_iap_users')->insertGetId([
        'provider' => 'google', 'provider_subject' => "$marker-erased",
        'email' => "erased-$marker@vpnhood.itest", 'email_verified_claim' => 1,
        'client_id' => null, 'external_uid' => $erasedUid,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $erasedUserIds[] = $erasedUserId;
    // the live renewal purchase from section 8 becomes the erased user's
    Capsule::table('mod_vpnhood_iap_purchases')
        ->where('purchase_key', $renewal->purchaseKey)->update(['user_id' => $erasedUserId]);
    // the REAL deletion path (module rows + journal), not a hand-crafted state
    (new \WHMCS\Module\Addon\VpnHoodIap\Provisioning\AccountDeletionService())
        ->deleteUser($repo->getUser($erasedUserId));
    Capsule::table('mod_vpnhood_iap_users')->where('id', $erasedUserId)->exists()
        ? bad('erased fixture user still exists')
        : ok('owner erased through the real deletion path (journalled)');

    $restoredUserId = (int) Capsule::table('mod_vpnhood_iap_users')->insertGetId([
        'provider' => 'google', 'provider_subject' => "$marker-restored",
        'email' => "restored-$marker@vpnhood.itest", 'email_verified_claim' => 1,
        'client_id' => null, 'external_uid' => IapRepository::uuidV4(),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $restoreRecord = makeRecord([
        'obfuscatedUid' => $erasedUid, // the store still reports the OLD uid
        'purchaseKey'   => $renewal->purchaseKey,
        'storeOrderId'  => $renewal->storeOrderId,
        'acknowledged'  => true,
    ]);
    $restoreAdapter = new FakeStoreAdapter($restoreRecord);
    $restored = $service->redeem($app, $restoreRecord, $repo->getUser($restoredUserId), $restoreAdapter);
    ($restored['state'] === 'provisioned' && is_string($restored['accessCode']) && $restored['accessCode'] !== '')
        ? ok('restore after deletion re-delivers the entitlement')
        : bad('restore after deletion failed: ' . json_encode($restored));
    $relinkedRow = one($db, 'SELECT user_id, whmcs_order_id, service_id FROM mod_vpnhood_iap_purchases WHERE purchase_key=?',
        [$renewal->purchaseKey]);
    ((int) $relinkedRow['user_id'] === $restoredUserId)
        ? ok('ledger row handed to the new account')
        : bad('row not re-linked: ' . json_encode($relinkedRow));
    ((int) $relinkedRow['whmcs_order_id'] === (int) $rowAfter['whmcs_order_id']
        && (int) $relinkedRow['service_id'] === $newServiceId)
        ? ok('SAME order and service re-delivered — no new code was minted')
        : bad('restore minted new provisioning: ' . json_encode([$relinkedRow, $rowAfter['whmcs_order_id'], $newServiceId]));
    $restoreAdapter->finalizeCalls === 0
        ? ok('replay path: no re-acknowledge on restore')
        : bad("restore called finalize {$restoreAdapter->finalizeCalls} times");

    // repeat restore (new device again) rides the row-already-mine branch
    $again = $service->redeem($app, $restoreRecord, $repo->getUser($restoredUserId), $restoreAdapter);
    ($again['state'] === 'provisioned' && $again['accessCode'] === $restored['accessCode'])
        ? ok('repeat restore returns the same entitlement again')
        : bad('repeat restore diverged: ' . json_encode($again));

    // abuse fence: an account that already holds a live subscription may NOT
    // take over an erased owner's purchase (re-deliver only, never stack)
    $abuserUserId = (int) Capsule::table('mod_vpnhood_iap_users')->insertGetId([
        'provider' => 'google', 'provider_subject' => "$marker-abuser",
        'email' => "abuser-$marker@vpnhood.itest", 'email_verified_claim' => 1,
        'client_id' => null, 'external_uid' => IapRepository::uuidV4(),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    Capsule::table('mod_vpnhood_iap_purchases')->insert([
        'app_id' => $appId, 'store' => 'googleplay', 'purchase_key' => "itest-abuserlive-$marker",
        'user_id' => $abuserUserId, 'status' => 'provisioned',
        'expiry_time' => date('Y-m-d H:i:s', time() + 86400),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    // make the row takeable again: pretend its owner was erased once more
    Capsule::table('mod_vpnhood_iap_purchases')
        ->where('purchase_key', $renewal->purchaseKey)->update(['user_id' => $erasedUserId]);
    try {
        $service->redeem($app, $restoreRecord, $repo->getUser($abuserUserId), $restoreAdapter);
        bad('an account with a live subscription took over an erased purchase');
    } catch (ApiException $e) {
        $e->getHttpStatus() === 403
            ? ok('take-over refused (403) for an account that already holds a live subscription')
            : bad('take-over refused with wrong status ' . $e->getHttpStatus());
    }
    ((int) one($db, 'SELECT user_id FROM mod_vpnhood_iap_purchases WHERE purchase_key=?',
        [$renewal->purchaseKey])['user_id'] === $erasedUserId)
        ? ok('refused take-over left the ledger row untouched')
        : bad('refused take-over still moved the row');

    // ---- 9b. a store whose attribution names whichever account the app chose (the Microsoft Store's key, made
    // for the session): the ledger's holder decides, under the purchase's lock
    $sharerUid = IapRepository::uuidV4();
    $sharerUserId = (int) Capsule::table('mod_vpnhood_iap_users')->insertGetId([
        'provider' => 'google', 'provider_subject' => "$marker-sharer",
        'email' => "sharer-$marker@vpnhood.itest", 'email_verified_claim' => 1,
        'client_id' => null, 'external_uid' => $sharerUid,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $sharerRecord = $restoreRecord->with(obfuscatedUid: $sharerUid);
    Capsule::table('mod_vpnhood_iap_purchases')
        ->where('purchase_key', $renewal->purchaseKey)->update(['user_id' => $restoredUserId]);
    try {
        $service->redeem($app, $sharerRecord, $repo->getUser($sharerUserId), $restoreAdapter);
        bad('a purchase a live account holds went to another account its attribution named');
    } catch (ApiException $e) {
        ($e->getHttpStatus() === 403 && $e->getErrorCode() === 'purchase_account_mismatch')
            ? ok('a live holder keeps its purchase from an attribution naming another account (403)')
            : bad('holder guard refused with ' . $e->getHttpStatus() . ' ' . $e->getErrorCode());
    }
    ((int) one($db, 'SELECT user_id FROM mod_vpnhood_iap_purchases WHERE purchase_key=?',
        [$renewal->purchaseKey])['user_id'] === $restoredUserId)
        ? ok('the live holder\'s ledger row untouched')
        : bad('the holder guard moved the row');

    Capsule::table('mod_vpnhood_iap_purchases')
        ->where('purchase_key', $renewal->purchaseKey)->update(['user_id' => $erasedUserId]);
    $shared = $service->redeem($app, $sharerRecord, $repo->getUser($sharerUserId), $restoreAdapter);
    ($shared['state'] === 'provisioned' && $shared['accessCode'] === $restored['accessCode'])
        ? ok('an erased holder\'s purchase goes over to the account the attribution names: the same code')
        : bad('erased holder\'s purchase not handed over: ' . json_encode($shared));
    ((int) one($db, 'SELECT user_id FROM mod_vpnhood_iap_purchases WHERE purchase_key=?',
        [$renewal->purchaseKey])['user_id'] === $sharerUserId)
        ? ok('ledger row handed to that account under the lock')
        : bad('ledger row not handed over');

    // ---- 10. TEMPORARY legacy-store migration: a purchase sold before this
    // backend existed (unknown to the ledger, uid matching no module account)
    // is ADOPTED by the signed-in account and provisions a fresh code. Remove
    // this section together with EntitlementService::adoptLegacyPurchase once
    // the legacy store is drained.
    $adopterUserId = (int) Capsule::table('mod_vpnhood_iap_users')->insertGetId([
        'provider' => 'google', 'provider_subject' => "$marker-adopter",
        'email' => BUYER_EMAIL, 'email_verified_claim' => 1,
        'client_id' => (int) $buyer['id'], 'external_uid' => IapRepository::uuidV4(),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $legacy = makeRecord([
        'obfuscatedUid' => IapRepository::uuidV4(), // the retired backend's uid — matches nobody
        'purchaseKey'   => "itest-legacy-$marker",
        'storeOrderId'  => 'ITEST.LEGACY-' . strtoupper(bin2hex(random_bytes(4))),
        'acknowledged'  => true, // bought long ago
    ]);
    $legacyAdapter = new FakeStoreAdapter($legacy);
    $adopted = $service->redeem($app, $legacy, $repo->getUser($adopterUserId), $legacyAdapter);
    ($adopted['state'] === 'provisioned' && is_string($adopted['accessCode']) && $adopted['accessCode'] !== '')
        ? ok('legacy purchase adopted: provisioned with a fresh access code')
        : bad('legacy adoption failed: ' . json_encode($adopted));
    $legacyRow = one($db, 'SELECT user_id, whmcs_order_id FROM mod_vpnhood_iap_purchases WHERE purchase_key=?',
        ["itest-legacy-$marker"]);
    ((int) $legacyRow['user_id'] === $adopterUserId)
        ? ok('ledger row attributed to the adopting account')
        : bad('legacy row not attributed: ' . json_encode($legacyRow));
    if ((int) $legacyRow['whmcs_order_id'] > 0) {
        $createdOrderIds[] = (int) $legacyRow['whmcs_order_id'];
    }
    (one($db, "SELECT id FROM mod_vpnhood_iap_log WHERE action='purchase.legacy-adopted' AND request LIKE ?",
        ["%itest-legacy-$marker%"]) !== null)
        ? ok('adoption left its purchase.legacy-adopted audit row (the drain metric)')
        : bad('no purchase.legacy-adopted log row');

    // repeat restore rides the row-already-mine branch — same entitlement again
    $adoptedAgain = $service->redeem($app, $legacy, $repo->getUser($adopterUserId), $legacyAdapter);
    ($adoptedAgain['state'] === 'provisioned' && $adoptedAgain['accessCode'] === $adopted['accessCode'])
        ? ok('repeat redeem of the adopted purchase returns the same entitlement')
        : bad('adopted replay diverged: ' . json_encode($adoptedAgain));

    // first adopter wins: any OTHER account replaying the same legacy token is refused
    $rivalUserId = (int) Capsule::table('mod_vpnhood_iap_users')->insertGetId([
        'provider' => 'google', 'provider_subject' => "$marker-rival",
        'email' => "rival-$marker@vpnhood.itest", 'email_verified_claim' => 1,
        'client_id' => null, 'external_uid' => IapRepository::uuidV4(),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    try {
        $service->redeem($app, $legacy, $repo->getUser($rivalUserId), $legacyAdapter);
        bad('a second account took over an already-adopted legacy purchase');
    } catch (ApiException $e) {
        $e->getHttpStatus() === 403
            ? ok('an already-adopted legacy purchase stays with its first adopter (403)')
            : bad('rival adoption refused with wrong status ' . $e->getHttpStatus());
    }

    // no stacking: an account already holding a live subscription may not adopt
    // (the linked user still holds the live "second" purchase from 3b)
    $stack = makeRecord([
        'obfuscatedUid' => null, // legacy purchases may carry no uid at all
        'purchaseKey'   => "itest-legacystack-$marker",
        'acknowledged'  => true,
    ]);
    try {
        $service->redeem($app, $stack, $repo->getUser($linkedUserId), new FakeStoreAdapter($stack));
        bad('an account with a live subscription adopted a legacy purchase');
    } catch (ApiException $e) {
        $e->getHttpStatus() === 403
            ? ok('adoption refused (403) for an account that already holds a live subscription')
            : bad('stacking adoption refused with wrong status ' . $e->getHttpStatus());
    }

    // a uid-less legacy purchase clears the guard for a fresh account — parked
    // at the catalog gate here: the unmapped SKU proves the 403 did NOT fire,
    // without placing another real order
    $uidless = makeRecord([
        'obfuscatedUid'  => null,
        'purchaseKey'    => "itest-legacynulluid-$marker",
        'storeProductId' => 'vh_not_mapped',
        'acknowledged'   => true,
    ]);
    try {
        $service->redeem($app, $uidless, $repo->getUser($rivalUserId), new FakeStoreAdapter($uidless));
        bad('unmapped legacy SKU was provisioned');
    } catch (ApiException $e) {
        $e->getHttpStatus() === 422
            ? ok('a uid-less legacy purchase clears the binding guard (parks at the catalog gate, not 403)')
            : bad('uid-less legacy purchase hit status ' . $e->getHttpStatus() . ', expected 422');
    }

    // ---- 11. a resubscription made in Google Play's subscription center after a lapse carries
    // no uid, only the lapsed purchase, whose owner on the ledger owns it: the webhook provisions
    // it for that owner, another account is refused, and after acknowledgement (when Google drops
    // the lapsed purchase too) the owner's restore still finds it
    $lapsedOwnerId = (int) Capsule::table('mod_vpnhood_iap_users')->insertGetId([
        'provider' => 'google', 'provider_subject' => "$marker-lapsed",
        'email' => BUYER_EMAIL, 'email_verified_claim' => 1,
        'client_id' => (int) $buyer['id'], 'external_uid' => IapRepository::uuidV4(),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $strangerUserId = (int) Capsule::table('mod_vpnhood_iap_users')->insertGetId([
        'provider' => 'google', 'provider_subject' => "$marker-stranger",
        'email' => "stranger-$marker@vpnhood.itest", 'email_verified_claim' => 1,
        'client_id' => null, 'external_uid' => IapRepository::uuidV4(),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    Capsule::table('mod_vpnhood_iap_purchases')->insert([
        'app_id' => $appId, 'store' => 'googleplay', 'purchase_key' => "itest-lapsed-$marker",
        'user_id' => $lapsedOwnerId, 'status' => 'expired',
        'expiry_time' => date('Y-m-d H:i:s', time() - 3600),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $resubscribed = makeRecord([
        'purchaseKey'        => "itest-resubscribed-$marker",
        'storeOrderId'       => 'ITEST.RESUB-' . strtoupper(bin2hex(random_bytes(4))),
        'expiredPurchaseKey' => "itest-lapsed-$marker",
    ]);
    $resubscribedAdapter = new FakeStoreAdapter($resubscribed);
    try {
        $service->redeem($app, $resubscribed, $repo->getUser($strangerUserId), $resubscribedAdapter);
        bad('another account took a resubscription that belongs to the lapsed purchase\'s owner');
    } catch (ApiException $e) {
        $e->getHttpStatus() === 403
            ? ok('another account presenting the resubscription is refused (403)')
            : bad('foreign resubscription refused with wrong status ' . $e->getHttpStatus());
    }
    $resubscribedResult = $service->redeem($app, $resubscribed, null, $resubscribedAdapter);
    ($resubscribedResult['state'] === 'provisioned' && is_string($resubscribedResult['accessCode'])
        && $resubscribedResult['accessCode'] !== '')
        ? ok('the webhook provisions the resubscription')
        : bad('resubscription not provisioned: ' . json_encode($resubscribedResult));
    $resubscribedRow = one($db, 'SELECT user_id, whmcs_order_id FROM mod_vpnhood_iap_purchases WHERE purchase_key=?',
        ["itest-resubscribed-$marker"]);
    if ((int) ($resubscribedRow['whmcs_order_id'] ?? 0) > 0) {
        $createdOrderIds[] = (int) $resubscribedRow['whmcs_order_id'];
    }
    ((int) ($resubscribedRow['user_id'] ?? 0) === $lapsedOwnerId)
        ? ok('…for the lapsed purchase\'s owner')
        : bad('resubscription attributed wrong: ' . json_encode($resubscribedRow));
    $resubscribedAdapter->finalizeCalls === 1
        ? ok('…and acknowledged, so the store does not refund it')
        : bad("resubscription finalize called {$resubscribedAdapter->finalizeCalls} times");

    $acknowledged = $resubscribed->with(expiredPurchaseKey: null, acknowledged: true);
    $ownerRestore = $service->redeem($app, $acknowledged, $repo->getUser($lapsedOwnerId), new FakeStoreAdapter($acknowledged));
    ($ownerRestore['state'] === 'provisioned' && $ownerRestore['accessCode'] === $resubscribedResult['accessCode'])
        ? ok('after acknowledgement the owner\'s restore returns the same entitlement')
        : bad('owner restore after acknowledgement diverged: ' . json_encode($ownerRestore));
    try {
        $service->redeem($app, $acknowledged, $repo->getUser($strangerUserId), new FakeStoreAdapter($acknowledged));
        bad('another account took the acknowledged resubscription');
    } catch (ApiException $e) {
        $e->getHttpStatus() === 403
            ? ok('…while another account is still refused (403)')
            : bad('foreign restore refused with wrong status ' . $e->getHttpStatus());
    }
} finally {
    // -- cleanup -------------------------------------------------------------
    if (isset($buyerLogin)) {
        restoreLogin($buyerLogin);
    }
    foreach ($createdOrderIds as $orderId) {
        $serviceId = (int) (one($db, 'SELECT id FROM tblhosting WHERE orderid=?', [$orderId])['id'] ?? 0);
        if ($serviceId > 0) {
            localAPI('ModuleTerminate', ['serviceid' => $serviceId]);
        }
        localAPI('CancelOrder', ['orderid' => $orderId, 'cancelsub' => false]);
        localAPI('DeleteOrder', ['orderid' => $orderId]);
    }
    Capsule::table('mod_vpnhood_iap_purchases')->where('purchase_key', 'like', "itest-%$marker%")->delete();
    Capsule::table('mod_vpnhood_iap_purchases')->where('app_id', $appId)->delete();
    Capsule::table('mod_vpnhood_iap_identities')->where('provider_subject', 'like', "$marker%")->delete();
    Capsule::table('mod_vpnhood_iap_users')->where('provider_subject', 'like', "$marker%")->delete();
    if ($erasedUserIds !== []) {
        Capsule::table('mod_vpnhood_iap_deletions')->whereIn('user_id', $erasedUserIds)->delete();
    }
    Capsule::table('mod_vpnhood_iap_products')->where('app_id', $appId)->delete();
    Capsule::table('mod_vpnhood_iap_apps')->where('id', $appId)->delete();
    // the double-subscription notice mailed to the shared buyer (kept out of later runs' deltas)
    Capsule::table('tblemails')->where('userid', (int) $buyer['id'])
        ->where('subject', 'like', '%two active subscriptions%')->delete();
    // the hand-made renewal-invoice fixture (deleting an order does not touch it)
    foreach (Capsule::table('tblinvoiceitems')->where('description', 'like', "renewal fixture $marker%")->pluck('invoiceid')->all() as $fixtureInvoiceId) {
        Capsule::table('tblinvoiceitems')->where('invoiceid', (int) $fixtureInvoiceId)->delete();
        Capsule::table('tblinvoices')->where('id', (int) $fixtureInvoiceId)->delete();
    }
    ok('fixtures cleaned up (order terminated + deleted)');
}

finish();

/** A fixture login back as it was: its password, remember-me token and confirmation. */
function restoreLogin(array $login): void
{
    Capsule::table('tblusers')->where('id', $login['id'])->update([
        'password'          => $login['password'],
        'remember_token'    => $login['remember_token'],
        'email_verified_at' => $login['email_verified_at'],
    ]);
}

/** WHMCS-side assertions for the happy path; collects the order id for cleanup. */
function assertRowChecks(PDO $db, PurchaseRecord $happy, array $buyer, array &$createdOrderIds): void
{
    $purchaseRow = one($db, 'SELECT * FROM mod_vpnhood_iap_purchases WHERE purchase_key=?', [$happy->purchaseKey]);
    if (!$purchaseRow) {
        bad('no purchase row recorded');
        return;
    }
    $purchaseRow['status'] === 'provisioned' ? ok('purchase row is provisioned') : bad('purchase row status: ' . $purchaseRow['status']);

    $orderId = (int) $purchaseRow['whmcs_order_id'];
    $createdOrderIds[] = $orderId;
    $serviceId = (int) $purchaseRow['service_id'];

    $invoice = one(
        $db,
        "SELECT i.id, i.status, a.transid FROM tblorders o
         JOIN tblinvoices i ON i.id = o.invoiceid
         LEFT JOIN tblaccounts a ON a.invoiceid = i.id
         WHERE o.id = ?",
        [$orderId]
    );
    ($invoice && $invoice['status'] === 'Paid')
        ? ok("order #$orderId invoice #{$invoice['id']} is Paid")
        : bad('order invoice not Paid: ' . json_encode($invoice));
    ($invoice && $invoice['transid'] === $happy->storeOrderId)
        ? ok('payment transid is the store order id (' . $happy->storeOrderId . ')')
        : bad('wrong transid: ' . json_encode($invoice['transid'] ?? null));

    $serviceRow = one($db, 'SELECT userid, domainstatus FROM tblhosting WHERE id=?', [$serviceId]);
    ($serviceRow && (int) $serviceRow['userid'] === (int) $buyer['id'])
        ? ok("service #$serviceId belongs to the buyer (status {$serviceRow['domainstatus']})")
        : bad('service row wrong: ' . json_encode($serviceRow));
}
