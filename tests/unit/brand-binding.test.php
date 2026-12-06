<?php
/**
 * Check the same app-to-product brand policy used at mapping, catalog and fulfillment time.
 */

require_once IAP_LIB . '/IapRepository.php';
require_once IAP_LIB . '/Provisioning/EntitlementService.php';
require_once IAP_LIB . '/Stores/Dto/PurchaseRecord.php';

use WHMCS\Module\Addon\VpnHoodIap\IapRepository;
use WHMCS\Module\Addon\VpnHoodIap\Provisioning\EntitlementService;
use WHMCS\Module\Addon\VpnHoodIap\Stores\Dto\PurchaseRecord;

test('legacy apps continue to use their existing default and third-party products', function () {
    assertSame(true, IapRepository::matchesProductBrand(null, ['servertype' => 'vpnhoodpartner', 'configoption2' => '']));
    assertSame(true, IapRepository::matchesProductBrand(null, ['servertype' => 'vpnhoodstore']));
    assertSame(true, IapRepository::matchesProductBrand(null, ['servertype' => 'another-module', 'configoption2' => '7']));
    assertSame(false, IapRepository::matchesProductBrand(null, ['servertype' => 'vpnhoodpartner', 'configoption2' => '7']));
    assertSame(false, IapRepository::matchesProductBrand(null, ['servertype' => 'vpnhoodstore', 'configoption6' => '7']));
});

test('a branded app requires the exact VpnHood product brand', function () {
    assertSame(true, IapRepository::matchesProductBrand('7', ['servertype' => 'vpnhoodpartner', 'configoption2' => '7']));
    assertSame(false, IapRepository::matchesProductBrand('7', ['servertype' => 'vpnhoodpartner', 'configoption2' => '8']));
    assertSame(false, IapRepository::matchesProductBrand('7', ['servertype' => 'vpnhoodpartner', 'configoption2' => '']));
    assertSame(false, IapRepository::matchesProductBrand('7', ['servertype' => 'another-module', 'configoption2' => '7']));
});

test('the direct VpnHood store carries its brand in configoption6', function () {
    assertSame(true, IapRepository::matchesProductBrand('7', ['servertype' => 'vpnhoodstore', 'configoption6' => '7']));
    assertSame(false, IapRepository::matchesProductBrand('7', ['servertype' => 'vpnhoodstore', 'configoption2' => '7']));
});

function fulfillmentMapping(array $app, array $purchase, int $mappedProduct, array $products): array
{
    $repo = new class($app, $mappedProduct, $products) extends IapRepository {
        public function __construct(private readonly array $app, private readonly int $mappedProduct,
            private readonly array $products) {}

        public function getApp(int $id): ?array { return $id === $this->app['id'] ? $this->app : null; }

        public function findMapping(int $appId, string $storeProductId, string $basePlanId): ?array
        {
            return ['whmcs_product_id' => $this->mappedProduct, 'billing_cycle_months' => 1];
        }

        public function productBrandError(?string $appBrand, int $productId): ?string
        {
            $product = $this->products[$productId] ?? null;
            return $product !== null && self::matchesProductBrand($appBrand, $product) ? null : 'brand mismatch';
        }
    };
    $record = new PurchaseRecord('appstore', 'purchase-key', null, 'sku', '', null,
        PurchaseRecord::STATE_ACTIVE, null, true, false, null, false, null, null, []);
    return (new ReflectionMethod(EntitlementService::class, 'catalogMappingForPurchase'))
        ->invoke(new EntitlementService($repo), $purchase, $app, $record);
}

test('a pending pre-upgrade purchase keeps using the original app’s default product mapping', function () {
    $product = ['servertype' => 'vpnhoodpartner', 'configoption2' => ''];
    [$mapping, $error] = fulfillmentMapping(['id' => 3], ['app_id' => 3], 17, [17 => $product]);
    assertSame(17, $mapping['whmcs_product_id']);
    assertSame(null, $error);
    [, $error] = fulfillmentMapping(['id' => 3, 'brand_id' => 'brand-7'], ['app_id' => 3], 17, [17 => $product]);
    assertSame(true, $error !== null);
});

test('a recorded pending purchase keeps its product and cycle across catalog remapping', function () {
    $purchase = ['app_id' => 3, 'brand_binding' => '{"brandId":"brand-7","productId":17,"billingCycleMonths":12}'];
    $app = ['id' => 3, 'brand_id' => 'brand-7'];
    $original = ['servertype' => 'vpnhoodpartner', 'configoption2' => 'brand-7'];
    [$mapping, $error] = fulfillmentMapping($app, $purchase, 19, [17 => $original]);
    assertSame(['whmcs_product_id' => 17, 'billing_cycle_months' => 12], $mapping);
    assertSame(null, $error);
    $original['configoption2'] = 'brand-8';
    [, $error] = fulfillmentMapping($app, $purchase, 19, [17 => $original]);
    assertSame('brand mismatch', $error);
});
