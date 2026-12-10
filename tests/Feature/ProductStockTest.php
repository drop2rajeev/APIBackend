<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Stock;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\WorksInBusiness;
use Tests\TestCase;

/** Products and stock of a business: catalogue rules, money hidden without money access, the stock ledger and weighted-average cost. */
final class ProductStockTest extends TestCase
{
    use RefreshDatabase, WorksInBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusiness();
    }

    public function test_products_follow_the_catalogue_rules_and_hide_money_without_money_access(): void
    {
        $token = $this->signIn($this->owner);
        $categoryId = $this->asToken($token)->postJson($this->url('/categories'), ['name' => 'Medicines'])->json('data.0.category_id');

        $created = $this->asToken($token)->postJson($this->url('/products'), $this->productForm([
            'category_id' => $categoryId,
            'sku' => 'PCM-500',
            'barcode' => '8901234567890',
        ]))->assertCreated();
        $created->assertJsonPath('data.category_name', 'Medicines')
            ->assertJsonPath('data.cost_price', '0.00')
            ->assertJsonCount(1, 'data.stocks');
        $productId = $created->json('data.product_id');

        $this->asToken($token)->postJson($this->url('/products'), $this->productForm(['sku' => 'pcm-500']))->assertJsonValidationErrors('sku');
        $this->asToken($token)->postJson($this->url('/products'), $this->productForm(['sale_price' => 60, 'mrp' => 50]))->assertJsonValidationErrors('mrp');
        $this->asToken($token)->postJson($this->url('/products'), $this->productForm(['tax_rate' => 7]))->assertJsonValidationErrors('tax_rate');

        // A scanner finds it by barcode or SKU.
        $this->asToken($token)->getJson($this->url('/products/lookup?code=8901234567890'))->assertOk()->assertJsonPath('data.product_id', $productId);
        $this->asToken($token)->getJson($this->url('/products/lookup?code=PCM-500'))->assertOk()->assertJsonPath('data.product_id', $productId);
        $this->asToken($token)->getJson($this->url('/products/lookup?code=nothing'))->assertNotFound();

        // Without money access: no cost, margin or value, and no changes.
        $nehaToken = $this->signIn($this->neha);
        $row = $this->asToken($nehaToken)->getJson($this->url('/products'))->assertOk()->json('data.0');
        $this->assertArrayNotHasKey('cost_price', $row);
        $this->assertArrayNotHasKey('margin_percent', $row);
        $this->asToken($nehaToken)->postJson($this->url('/products'), $this->productForm())->assertForbidden();

        // A category holding a product stays; deleting the product frees its SKU, barcode and category.
        $this->asToken($token)->deleteJson($this->url("/categories/{$categoryId}"))->assertConflict();
        $this->addOpening($token, $productId, 5, 40);
        $this->asToken($token)->deleteJson($this->url("/products/{$productId}"))->assertConflict();
        $this->asToken($token)->postJson($this->url('/stock/adjustments'), [
            'product_id' => $productId, 'warehouse_id' => $this->warehouseId, 'quantity' => -5, 'reason' => 'expiry',
        ])->assertCreated();
        $this->asToken($token)->deleteJson($this->url("/products/{$productId}"))->assertOk();
        $this->asToken($token)->postJson($this->url('/products'), $this->productForm(['sku' => 'PCM-500', 'barcode' => '8901234567890']))->assertCreated();
        $this->asToken($token)->deleteJson($this->url("/categories/{$categoryId}"))->assertOk();
    }

    public function test_a_generated_barcode_is_an_in_store_ean_13_and_never_replaces_a_makers(): void
    {
        $this->assertSame('2000000000015', Product::storeBarcode(1));

        $token = $this->signIn($this->owner);
        $productId = $this->asToken($token)->postJson($this->url('/products'), $this->productForm())->json('data.product_id');

        $this->asToken($token)->postJson($this->url("/products/{$productId}/barcode"))
            ->assertOk()
            ->assertJsonPath('data.barcode', Product::storeBarcode($productId));
        $this->asToken($token)->postJson($this->url("/products/{$productId}/barcode"))->assertConflict();

        $this->asToken($token)->getJson($this->url("/products/{$productId}/history"))
            ->assertOk()
            ->assertJsonPath('data.0.action', 'barcode_generated')
            ->assertJsonPath('data.1.action', 'created');
    }

    public function test_every_stock_change_writes_the_ledger_and_moves_the_weighted_average_cost(): void
    {
        $token = $this->signIn($this->owner);
        $productId = $this->asToken($token)->postJson($this->url('/products'), $this->productForm())->json('data.product_id');

        $this->addOpening($token, $productId, 10, 50)->assertJsonPath('data.balance_quantity', '10.000');
        $this->asToken($token)->postJson($this->url('/stock/opening'), [
            'product_id' => $productId, 'warehouse_id' => $this->warehouseId, 'quantity' => 1, 'unit_cost' => 1,
        ])->assertConflict();

        $this->asToken($token)->postJson($this->url('/stock/adjustments'), [
            'product_id' => $productId, 'warehouse_id' => $this->warehouseId, 'quantity' => -3, 'reason' => 'damage', 'remarks' => 'Box torn',
        ])->assertCreated()->assertJsonPath('data.balance_quantity', '7.000')->assertJsonPath('data.remarks', 'Damaged: Box torn');
        $this->asToken($token)->postJson($this->url('/stock/adjustments'), [
            'product_id' => $productId, 'warehouse_id' => $this->warehouseId, 'quantity' => -20, 'reason' => 'count',
        ])->assertJsonValidationErrors('quantity');

        // A second warehouse: 7 × 50 on hand + 10 × 80 in = 67.65 average.
        $godownId = Warehouse::query()->create([
            'client_id' => Warehouse::query()->value('client_id'), 'business_id' => $this->businessId, 'name' => 'Godown',
        ])->warehouse_id;
        Stock::query()->insert([
            'client_id' => Warehouse::query()->value('client_id'), 'business_id' => $this->businessId,
            'warehouse_id' => $godownId, 'product_id' => $productId, 'created_by' => 1, 'updated_by' => 1,
        ]);
        $this->asToken($token)->postJson($this->url('/stock/opening'), [
            'product_id' => $productId, 'warehouse_id' => $godownId, 'quantity' => 10, 'unit_cost' => 80,
        ])->assertCreated();

        $product = $this->asToken($token)->getJson($this->url("/products/{$productId}"))->assertOk();
        $product->assertJsonPath('data.cost_price', '67.65')->assertJsonPath('data.total_stock_quantity', '17.000');

        // Low stock: 7 left against a warning level of 8.
        $stockId = $product->json('data.stocks.0.stock_id');
        $this->asToken($token)->patchJson($this->url("/stock/{$stockId}"), ['low_stock_quantity' => 8])
            ->assertOk()
            ->assertJsonPath('data.is_low_stock', true);
        $this->asToken($token)->getJson($this->url('/stock?state=low'))->assertOk()->assertJsonCount(1, 'data');
        $this->asToken($token)->getJson($this->url('/products?stock=low'))->assertOk()->assertJsonCount(1, 'data');

        // The ledger, newest first; without money access no unit cost, and no adjusting.
        $this->asToken($token)->getJson($this->url("/stock/movements?product_id={$productId}"))
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.movement_type', 'opening')
            ->assertJsonPath('data.0.unit_cost', '80.00');
        $nehaToken = $this->signIn($this->neha);
        $this->assertArrayNotHasKey('unit_cost', $this->asToken($nehaToken)->getJson($this->url('/stock/movements'))->assertOk()->json('data.0'));
        $this->asToken($nehaToken)->postJson($this->url('/stock/adjustments'), [
            'product_id' => $productId, 'warehouse_id' => $this->warehouseId, 'quantity' => -1, 'reason' => 'damage',
        ])->assertForbidden();
    }

    public function test_a_batch_tracked_product_names_its_batch_on_every_movement(): void
    {
        $token = $this->signIn($this->owner);
        $productId = $this->asToken($token)->postJson($this->url('/products'), $this->productForm(['track_batch' => true]))->json('data.product_id');

        $this->addOpening($token, $productId, 10, 20)->assertJsonValidationErrors('batch_number');
        $this->asToken($token)->postJson($this->url('/stock/opening'), [
            'product_id' => $productId, 'warehouse_id' => $this->warehouseId, 'quantity' => 10, 'unit_cost' => 20,
            'batch_number' => 'B-101', 'expiry_date' => '2027-06-30', 'mrp' => 30,
        ])->assertCreated();

        $batch = $this->asToken($token)->getJson($this->url("/products/{$productId}"))->assertOk()->json('data.batches.0');
        $this->assertSame('B-101', $batch['batch_number']);
        $this->assertSame('2027-06-30', $batch['expiry_date']);

        $adjust = ['product_id' => $productId, 'warehouse_id' => $this->warehouseId, 'quantity' => -2, 'reason' => 'damage'];
        $this->asToken($token)->postJson($this->url('/stock/adjustments'), $adjust)->assertJsonValidationErrors('product_batch_id');
        $this->asToken($token)->postJson($this->url('/stock/adjustments'), [...$adjust, 'product_batch_id' => $batch['product_batch_id']])
            ->assertCreated()
            ->assertJsonPath('data.unit_cost', '20.00');

        // Batch tracking cannot be switched off while stock is held.
        $this->asToken($token)->putJson($this->url("/products/{$productId}"), $this->productForm(['track_batch' => false]))->assertJsonValidationErrors('track_batch');
    }

    public function test_product_stock_and_ledger_lists_cost_the_same_queries_whatever_their_length(): void
    {
        $token = $this->signIn($this->owner);
        $countQueries = fn (string $path): int => $this->queriesOf($token, $path);
        $addProduct = function (string $name) use ($token): void {
            $productId = $this->asToken($token)->postJson($this->url('/products'), $this->productForm(['name' => $name]))->json('data.product_id');
            $this->addOpening($token, $productId, 5, 10);
        };

        $addProduct('Paracetamol');
        $before = [$countQueries('/products'), $countQueries('/stock'), $countQueries('/stock/movements')];
        $addProduct('Crocin');
        $addProduct('Dolo');

        // Token + user, then: products + categories · stock + warehouses · movements + products + batches + people + warehouses.
        $this->assertSame($before, [$countQueries('/products'), $countQueries('/stock'), $countQueries('/stock/movements')]);
        $this->assertSame([4, 4, 7], $before);
    }

    private function productForm(array $overrides = []): array
    {
        return [
            'name' => 'Paracetamol 500',
            'unit' => 'strip',
            'hsn_code' => '3004',
            'sale_price' => 30,
            'mrp' => 32,
            'tax_rate' => 12,
            ...$overrides,
        ];
    }

    private function addOpening(string $token, int $productId, float $quantity, float $unitCost): TestResponse
    {
        return $this->asToken($token)->postJson($this->url('/stock/opening'), [
            'product_id' => $productId,
            'warehouse_id' => $this->warehouseId,
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
        ]);
    }
}
