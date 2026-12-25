<?php

namespace Tests\Feature\Catalog\Import;

use App\Domain\Catalog\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PanelLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_panel_feed_updates_public_visibility_and_price(): void
    {
        $product = Product::query()->create([
            'external_id' => 101,
            'name' => 'Проверочный станок',
            'title' => 'Проверочный станок',
        ]);

        $feed = '';
        Http::fake(function () use (&$feed) {
            return Http::response($feed);
        });
        $import = function (string $status, string $equipmentStatus, int $activated) use (&$feed): void {
            $feed = <<<XML
                <advertisements_export export_date="2026-12-21 09:00:00">
                  <advertisement_statuses><status id="4"><name>{$status}</name></status></advertisement_statuses>
                  <advertisements><advertisement id="101">
                    <title>Проверочный станок</title>
                    <status id="4">{$status}</status>
                    <product_status id="9">{$equipmentStatus}</product_status>
                    <manually_activated>{$activated}</manually_activated>
                    <price><adv_price>180000.00</adv_price><show_price>1</show_price></price>
                    <dates><published_at>2026-12-21 08:00:00</published_at></dates>
                  </advertisement></advertisements>
                </advertisements_export>
                XML;
            $this->artisan('catalog:update-existing-products', ['--sync' => true, '--url' => 'https://example.com/feed.xml'])
                ->assertSuccessful();
        };

        $address = '/api/catalog/products/'.$product->id;
        $import('В продаже', 'В продаже', 0);
        $this->getJson('/api/catalog/page')->assertOk()->assertJsonPath('products.0.id', $product->id);
        $this->assertNotNull($product->refresh()->published_at);
        $product->forceFill(['panel_manually_activated' => false])->save();
        $this->getJson('/api/catalog/page?search='.urlencode('Проверочный станок'))
            ->assertOk()->assertJsonPath('products.0.id', $product->id);
        $import('Резерв', 'Резерв', 0);
        $this->getJson('/api/catalog/page')->assertOk()->assertJsonPath('products.0.id', $product->id);
        $import('В продаже', 'В продаже', 1);
        $this->getJson('/api/catalog/page')->assertOk()->assertJsonPath('products.0.price.label', '180 000 ₽');

        $import('Актуализация', 'Актуализация', 1);
        $this->getJson('/api/catalog/page')->assertOk()
            ->assertJsonPath('products.0.price.label', 'По запросу')
            ->assertJsonPath('products.0.price.amount', null);
        $this->getJson('/api/catalog/page?price_from=100')->assertOk()->assertJsonCount(0, 'products');
        $this->getJson($address)->assertOk()->assertJsonPath('price.label', 'По запросу');

        $import('Актуализация', 'Актуализация', 0);
        $this->getJson('/api/catalog/page')->assertOk()->assertJsonPath('products.0.id', $product->id);
        $this->getJson('/api/catalog/page?search='.urlencode('Проверочный станок'))
            ->assertOk()->assertJsonPath('products.0.id', $product->id);

        $product->refresh()->forceFill(['panel_manually_activated' => null])->save();
        $this->getJson('/api/catalog/page')->assertOk()->assertJsonPath('products.0.id', $product->id);
        $this->getJson('/api/catalog/page?search='.urlencode('Проверочный станок'))
            ->assertOk()->assertJsonPath('products.0.id', $product->id);

        $import('Ревизия', 'Ревизия', 0);
        $this->getJson('/api/catalog/page')->assertOk()->assertJsonCount(0, 'products');
        $this->getJson($address)->assertOk()->assertJsonPath('price.label', 'По запросу');

        $import('В продаже', 'Отказ', 1);
        $this->getJson('/api/catalog/page')->assertOk()->assertJsonCount(0, 'products');
        $this->getJson($address)->assertNotFound();
    }
}
