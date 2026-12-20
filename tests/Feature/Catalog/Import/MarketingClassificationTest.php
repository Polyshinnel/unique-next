<?php

namespace Tests\Feature\Catalog\Import;

use App\Domain\Catalog\Import\Services\ExistingProductUpdater;
use App\Domain\Catalog\Import\Services\ProductFeedImporter;
use App\Domain\Catalog\Import\Services\RevisionProductUpdater;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class MarketingClassificationTest extends TestCase
{
    use RefreshDatabase;

    private string $xml = '';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn () => Http::response($this->xml));
    }

    private function feed(string $fields): void
    {
        $this->xml = '<advertisements_export><advertisements><advertisement id="101"><title>Machine</title><sku>machine</sku>'.$fields.'</advertisement></advertisements></advertisements_export>';
    }

    public function test_all_levels_and_old_empty_invalid_and_repeated_values(): void
    {
        $importer = app(ProductFeedImporter::class);
        $updater = app(ExistingProductUpdater::class);
        $this->feed('<partnership_level>P3</partnership_level><margin_level>M5</margin_level><liquidity_level>L2</liquidity_level>');
        self::assertSame(1, $importer->import('https://example.com/feed.xml')->created);
        $product = Product::query()->firstOrFail();
        self::assertSame(['P3', 'M5', 'L2'], [$product->partnership_level, $product->margin_level, $product->liquidity_level]);

        for ($i = 1; $i <= 5; $i++) {
            $this->feed("<partnership_level>P$i</partnership_level><margin_level>M$i</margin_level><liquidity_level>L$i</liquidity_level>");
            self::assertSame(1, $updater->update('https://example.com/feed.xml')->updated);
            $product->refresh();
            self::assertSame(["P$i", "M$i", "L$i"], [$product->partnership_level, $product->margin_level, $product->liquidity_level]);
            self::assertSame(1, $updater->update('https://example.com/feed.xml')->skipped);
        }

        $this->feed('');
        $updater->update('https://example.com/feed.xml');
        self::assertSame('P5', $product->refresh()->partnership_level);
        self::assertSame('L5', $product->liquidity_level);

        $this->feed('<partnership_level/><liquidity_level></liquidity_level>');
        self::assertSame(1, $importer->import('https://example.com/feed.xml')->skipped);
        $product->refresh();
        self::assertNull($product->partnership_level);
        self::assertSame('M5', $product->margin_level);
        self::assertNull($product->liquidity_level);

        $this->feed('<partnership_level>P2</partnership_level><margin_level>M6</margin_level>');
        self::assertSame(1, $updater->update('https://example.com/feed.xml')->failed);
        self::assertNull($product->refresh()->partnership_level);
        self::assertSame('M5', $product->margin_level);

        $this->feed('<partnership_level>P1</partnership_level>');
        self::assertSame(1, app(RevisionProductUpdater::class)->update('https://example.com/feed.xml')->updated);
        self::assertSame('P1', $product->refresh()->partnership_level);
    }

    public function test_values_are_read_only_in_filament_and_absent_from_public_serialization(): void
    {
        $status = ProductStatus::query()->create(['external_id' => 4, 'name' => 'В продаже']);
        $product = Product::query()->create(['name' => 'Machine', 'sku' => 'machine', 'title' => 'Machine', 'product_status_id' => $status->id, 'published_at' => now(), 'partnership_level' => 'P3', 'margin_level' => 'M5', 'liquidity_level' => 'L2']);
        foreach (['partnership_level', 'margin_level', 'liquidity_level'] as $field) {
            self::assertArrayNotHasKey($field, $product->toArray());
        }
        $response = $this->getJson('/api/catalog/products/'.$product->id)->assertOk();
        foreach (['partnership_level', 'margin_level', 'liquidity_level', 'P3', 'M5', 'L2'] as $value) {
            $response->assertDontSee($value);
        }
        $listing = $this->getJson('/api/catalog/page')->assertOk();
        foreach (['partnership_level', 'margin_level', 'liquidity_level', 'P3', 'M5', 'L2'] as $value) {
            $listing->assertDontSee($value);
        }
        $this->actingAs(User::factory()->create())
            ->get('/admin/products/'.$product->id.'/edit')
            ->assertOk()->assertSee('Маркетинговая классификация P/M/L')->assertSee('P3')->assertSee('M5')->assertSee('L2')
            ->assertDontSee('wire:model="data.partnership_level"', false);
    }
}
