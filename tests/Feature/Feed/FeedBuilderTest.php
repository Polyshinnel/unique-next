<?php

namespace Tests\Feature\Feed;

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\EquipmentState;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductStatus;
use App\Domain\Feed\Jobs\GenerateFeedJob;
use App\Domain\Feed\Models\Feed;
use App\Domain\Feed\Services\FeedAssortment;
use App\Domain\Feed\Services\FeedConfiguration;
use App\Domain\Feed\Services\FeedDispatcher;
use App\Domain\Feed\Services\FeedFormats;
use App\Domain\Feed\Services\FeedStorage;
use App\Domain\Feed\Services\XmlFeedGenerator;
use App\Filament\Resources\Feeds\Pages\CreateFeed;
use App\Filament\Resources\Feeds\Pages\EditFeed;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

final class FeedBuilderTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private ProductStatus $sale;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/feeds-builder-'.bin2hex(random_bytes(8));
        config(['feeds.path' => $this->directory, 'app.url' => 'https://catalog.example']);
        $this->sale = ProductStatus::create(['name' => 'В продаже']);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_matrix_matches_all_25_exact_pairs_independently_of_partnership(): void
    {
        $items = [];
        foreach (FeedConfiguration::matrix() as $pair) {
            [$margin, $liquidity] = explode(':', $pair);
            $items[$pair] = $this->product(['partnership_level' => 'P1', 'margin_level' => $margin, 'liquidity_level' => $liquidity]);
        }

        $secondPartner = $this->product(['partnership_level' => 'P2', 'margin_level' => 'M1', 'liquidity_level' => 'L1']);
        $unclassified = $this->product();
        $this->assertCount(27, $this->ids([]));
        foreach ($items as $pair => $item) {
            $this->assertSame([$item->id], $this->ids(['matrix' => [$pair], 'partnership' => ['P1']]));
        }
        $this->assertSame([$items['M1:L1']->id, $secondPartner->id], $this->ids(['matrix' => ['M1:L1']]));
        $this->assertSame([$items['M1:L1']->id, $items['M5:L5']->id], $this->ids(['matrix' => ['M1:L1', 'M5:L5'], 'partnership' => ['P1']]));
        $this->assertSame([$secondPartner->id], $this->ids(['partnership' => ['P2']]));
        $this->assertNotContains($unclassified->id, $this->ids(['matrix' => FeedConfiguration::matrix()]));
    }

    public function test_status_activation_category_overrides_public_guard_and_order_limit(): void
    {
        $category = Category::create(['name' => 'Родитель', 'slug' => 'parent']);
        $child = Category::create(['name' => 'Подкатегория', 'slug' => 'child', 'parent_id' => $category->id]);
        $reserve = ProductStatus::create(['name' => 'Резерв']);
        $archived = ProductStatus::create(['name' => 'Архив']);
        $state = EquipmentState::create(['name' => 'Б/У']);
        $first = $this->product(['category_id' => $child->id, 'equipment_state_id' => $state->id, 'panel_equipment_status' => 'На складе']);
        $first->forceFill(['panel_manually_activated' => true])->save();
        $second = $this->product(['category_id' => $category->id, 'equipment_state_id' => $state->id, 'panel_equipment_status' => 'На складе']);
        $second->forceFill(['panel_manually_activated' => false])->save();
        $other = $this->product(['product_status_id' => $reserve->id]);
        $draft = $this->product(['published_at' => null]);
        $hidden = $this->product(['product_status_id' => $archived->id]);
        $sold = $this->product(['panel_equipment_status' => 'Продано']);
        $deleted = $this->product();
        $deleted->delete();

        $this->assertSame([$second->id], $this->ids(['categories' => [$category->id]]));
        $filters = [
            'categories' => [$category->id],
            'category_descendants' => true,
            'states' => [$state->id],
            'product_statuses' => [$this->sale->id],
        ];
        $this->assertSame([$first->id, $second->id], $this->ids($filters));
        $this->assertSame([$first->id, $second->id], $this->ids($filters + ['equipment_statuses' => ['Продано']]));
        $this->assertSame([$first->id], $this->ids($filters + ['activation' => 'yes']));
        $this->assertSame([$second->id], $this->ids($filters + ['activation' => 'no']));
        $this->assertSame([$other->id], $this->ids(['activation' => 'unset']));
        $this->assertSame([$first->id, $other->id], $this->ids($filters + [
            'activation' => 'yes',
            'include' => [$second->id, $other->id, $draft->id, $hidden->id, $sold->id, $deleted->id],
            'exclude' => [$second->id],
        ]));
        $this->assertSame([$first->id], $this->ids($filters + ['include' => [$other->id], 'limit' => 1]));
        $this->assertSame([$first->id, $second->id, $other->id], $this->ids(['include' => [$other->id]]));
    }

    public function test_picker_searches_id_title_and_sku_with_server_pagination(): void
    {
        $products = [];
        for ($index = 1; $index <= 24; $index++) {
            $products[] = $this->product(['sku' => 'SKU-'.$index, 'external_id' => 500 + $index, 'name' => 'Токарный станок '.$index]);
        }
        $this->product(['name' => 'Токарный станок вне каталога', 'published_at' => null]);

        $search = app(FeedAssortment::class);
        $first = $search->search('Токарный', 1);
        $second = $search->search('Токарный', 2);
        $this->assertCount(20, $first['items']);
        $this->assertTrue($first['more']);
        $this->assertSame('Токарный станок 1', $first['items'][0]['title']);
        $this->assertSame('#'.$products[0]->id.' · SKU-1 · Panel #501', $first['items'][0]['details']);
        $this->assertCount(4, $second['items']);
        $this->assertFalse($second['more']);
        $this->assertSame($products[22]->id, $search->search('SKU-23', 1)['items'][0]['id']);
        $this->assertSame($products[22]->id, $search->search('523', 1)['items'][0]['id']);
        $this->assertSame($products[22]->id, $search->search((string) $products[22]->id, 1)['items'][0]['id']);
        $this->assertSame([], $search->search('%', 1)['items']);
    }

    public function test_platform_structures_can_be_saved_through_filament_and_rendered(): void
    {
        $this->freezeTime(function (): void {
            $this->actingAs(User::factory()->create());
            $category = Category::create(['name' => 'Насосы & комплектующие', 'slug' => 'pumps']);
            $product = $this->product([
                'name' => 'Насос <N1> & инструмент',
                'sku' => 'sku-123',
                'category_id' => $category->id,
                'description' => '<p>Описание &amp; текст</p><iframe src="https://rutube.ru/video/example/"></iframe>',
                'show_price' => true,
                'price' => '50000.10',
                'price_comment' => 'Внутреннее примечание',
                'margin_level' => 'M5',
            ]);
            $product->mainCharacteristics()->create(['content' => '<table><tr><td>Производитель</td><td>Bosch</td></tr><tr><td>Страна производства</td><td>Германия</td></tr></table>']);
            $product->technicalCharacteristics()->create(['content' => '<ul><li>Мощность: 2 кВт</li><li>Модель: N1</li></ul>']);
            $product->images()->create(['file_name' => 'second.jpg', 'file_path' => 'products/second.jpg', 'sort_order' => 2]);
            $product->images()->create(['file_name' => 'first.jpg', 'file_path' => 'products/first.jpg', 'sort_order' => 1, 'is_main' => true]);
            $this->product(['name' => 'Другое объявление', 'price' => '998877', 'show_price' => false]);

            foreach (['prostanki', 'tradedir', 'regtorg'] as $platform) {
                $pro = $platform === 'prostanki';
                $identifier = 'example-'.$platform;
                $root = $this->platformRoot($pro);
                $form = Livewire::test(CreateFeed::class)->fillForm([
                    'name' => $platform,
                    'identifier' => $identifier,
                    'format' => 'yml',
                    'filters' => ['include' => [$product->id], 'limit' => 1],
                    'settings' => [
                        'declaration' => true,
                        'doctype' => ['mode' => $pro ? 'none' : 'system', 'system' => $pro ? null : 'shops.dtd'],
                    ],
                    'mapping' => ['tables' => [
                        ['key' => 'countries', 'entries' => [['from' => 'Германия', 'to' => 'DE']], 'unmatched' => 'keep'],
                        ['key' => 'available', 'entries' => [['from' => 'В продаже', 'to' => 'true']], 'unmatched' => 'empty'],
                        ['key' => 'categories', 'entries' => [['from' => (string) $category->id, 'to' => '741']], 'unmatched' => 'keep'],
                    ]],
                ])->set('data.settings.root', $root)->call('previewFeed');
                $this->assertSame([], $form->get('feedPreview.errors'));
                $form->assertSet('feedPreview.matching', 2)->assertSet('feedPreview.selected', 1);
                $form->call('create')->assertHasNoFormErrors();
                $feed = Feed::query()->where('identifier', $identifier)->firstOrFail();
                $this->assertNull($feed->file_path);

                $this->publish($feed);
                $feed->refresh();
                $this->assertSame(1, (int) $feed->item_count);
                $this->assertStringEndsWith('.yml', $feed->file_path);
                $path = app(FeedStorage::class)->path($feed->file_path);
                $xml = file_get_contents($path);
                $this->assertSame($form->get('feedPreview.xml'), $xml);
                $this->assertStringContainsString('Насос &lt;N1&gt; &amp; инструмент', $xml);
                $this->assertStringNotContainsString('Внутреннее примечание', $xml);
                $this->assertStringNotContainsString('M5', $xml);
                $this->assertStringNotContainsString('998877', $xml);
                $this->assertStringContainsString($pro ? 'date="'.now()->format('Y-m-d\TH:i').'"' : '<!DOCTYPE yml_catalog SYSTEM "shops.dtd">', $xml);

                $document = simplexml_load_string($xml, options: LIBXML_NONET);
                $this->assertSame('741', (string) $document->shop->categories->category['id']);
                $this->assertSame($pro ? '0' : '', (string) $document->shop->categories->category['parentId']);
                $offer = $document->shop->offers->offer;
                $this->assertSame($pro ? 'sku-123' : (string) $product->id, (string) $offer['id']);
                $this->assertSame('true', (string) $offer['available']);
                $this->assertSame('50000.10', (string) $offer->price);
                $this->assertSame('741', (string) $offer->categoryId);
                $this->assertSame('Bosch', (string) $offer->vendor);
                $this->assertSame('https://catalog.example/storage/products/first.jpg', (string) $offer->picture[0]);
                $this->assertCount($pro ? 1 : 2, $offer->picture);
                $this->assertSame($pro ? 'DE' : '', (string) $offer->country_of_origin);
                if (! $pro) {
                    $this->assertSame('https://rutube.ru/video/example/', (string) $offer->video);
                    $this->assertSame('Мощность', (string) $offer->param[2]['name']);
                    $this->assertSame('2 кВт', (string) $offer->param[2]);
                    $this->assertSame('3', (string) $offer->prices->price->quantity);
                    $this->assertSame('<p>Описание &amp; текст</p><iframe src="https://rutube.ru/video/example/"></iframe>', (string) $offer->description);
                }
                $this->get('/feeds/'.$feed->token)->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
                Livewire::test(EditFeed::class, ['record' => $feed->getRouteKey()])
                    ->fillForm(['preview_product' => $product->id])->call('previewFeed')->assertSet('feedPreview.xml', $xml);
                $this->publish($feed);
                $this->assertSame($feed->file_path, $feed->fresh()->file_path);
            }

            $this->assertSame(3, Feed::query()->where('identifier', 'like', 'example-%')->count());
            $this->assertNull(Feed::where('identifier', 'example-prostanki')->firstOrFail()->settings['doctype']['system'] ?? null);
            $this->assertSame('shops.dtd', Feed::where('identifier', 'example-tradedir')->firstOrFail()->settings['doctype']['system']);
            $this->assertStringContainsString('Германия', $product->fresh()->mainCharacteristics->content);
        });
    }

    public function test_marketplace_migration_provisions_portable_profiles_and_preserves_existing_changes(): void
    {
        $migration = require database_path('migrations/2026_12_25_000000_provision_marketplace_feeds.php');
        $prostanki = Feed::query()->where('identifier', 'ProStanki')->sole();
        $tradeDir = Feed::query()->where('identifier', 'tradedir')->sole();
        $regTorg = Feed::query()->where('identifier', 'regtorg')->sole();

        foreach ([$prostanki, $tradeDir, $regTorg] as $feed) {
            $this->assertSame('yml', $feed->format);
            $this->assertSame(['name:В продаже'], $feed->filters['product_statuses']);
            $this->assertSame(10, $feed->filters['limit']);
            app(FeedConfiguration::class)->validate($feed->toArray());
        }

        $category = Category::create(['name' => 'Станки', 'slug' => 'machines']);
        $product = $this->product(['category_id' => $category->id, 'sku' => 'СТ-42', 'show_price' => true, 'price' => '1000']);
        $product->mainCharacteristics()->create(['content' => '<p>Рабочий ход: 500 мм</p>']);
        $reserve = ProductStatus::create(['name' => 'Резерв']);
        $reserved = $this->product(['product_status_id' => $reserve->id, 'category_id' => $category->id]);
        $this->assertSame([$product->id, $reserved->id], $this->ids(['product_statuses' => ['name:В продаже', $reserve->id]]));

        foreach ([$prostanki, $tradeDir, $regTorg] as $feed) {
            $sample = app(XmlFeedGenerator::class)->preview($feed);
            $this->assertSame([], $sample['errors']);
            $this->assertSame(1, $sample['selected']);
            $xml = simplexml_load_string($sample['xml'], options: LIBXML_NONET);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', (string) $xml['date']);
            $this->assertSame([], $xml->xpath('//param | //category[@parentId="0"]'));
            $this->assertSame((string) $product->id, (string) $xml->shop->offers->offer['id']);
        }

        $this->actingAs(User::factory()->create());
        Livewire::test(EditFeed::class, ['record' => $tradeDir->getRouteKey()])
            ->assertSet('data.filters.product_statuses', ['name:В продаже'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(['name:В продаже'], $tradeDir->fresh()->filters['product_statuses']);

        $tradeDir->update(['filters' => ['limit' => 3]]);
        $regTorg->update(['format' => 'xml', 'settings' => null, 'filters' => null, 'mapping' => null, 'is_active' => false]);
        $migration->up();
        $this->assertSame(['limit' => 3], $tradeDir->fresh()->filters);
        $this->assertSame('yml', $regTorg->fresh()->format);
        $this->assertFalse($regTorg->fresh()->is_active);
        $this->assertSame($regTorg->token, $regTorg->fresh()->token);
    }

    public function test_preview_reports_missing_fields_and_invalid_configuration_without_overwriting_file(): void
    {
        $product = $this->product(['price' => '123.45', 'show_price' => false]);
        $feed = Feed::create(['name' => 'Проверка', 'identifier' => 'check', 'format' => 'xml', 'is_active' => true]);
        $this->publish($feed);
        $feed->refresh();
        $file = $feed->file_path;
        $checksum = $feed->checksum;

        $root = FeedConfiguration::legacyRoot();
        $root['children'][0]['children'][] = ['name' => 'price', 'value' => ['source' => 'product.price', 'required' => true]];
        $feed->update(['settings' => ['root' => $root]]);
        $result = app(XmlFeedGenerator::class)->preview($feed, productId: $product->id);
        $this->assertStringContainsString('/products/product/price (объявление #'.$product->id.')', $result['errors'][0]);
        $this->assertStringNotContainsString('123.45', $result['xml']);

        try {
            $this->publish($feed);
            $this->fail('Expected missing field error');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Обязательное значение отсутствует', $exception->getMessage());
        }

        $this->assertSame($file, $feed->fresh()->file_path);
        $this->assertSame($checksum, $feed->fresh()->checksum);
        $root['children'][0]['children'][2]['value']['source'] = 'product.margin_level';
        $feed->update(['settings' => ['root' => $root]]);

        $this->expectException(ValidationException::class);
        app(XmlFeedGenerator::class)->preview($feed);
    }

    public function test_filament_rejects_an_invalid_structure_before_save(): void
    {
        $this->actingAs(User::factory()->create());
        $form = Livewire::test(CreateFeed::class)->fillForm([
            'name' => 'Неверная структура', 'identifier' => 'invalid', 'format' => 'xml',
        ])->set('data.settings.root.name', 'invalid name');

        $form->call('previewFeed');
        $this->assertStringContainsString('settings.root.name', $form->get('feedPreview.errors')[0]);
        $form->call('create')->assertHasErrors(['data.settings.root.name']);
        $this->assertDatabaseMissing('feeds', ['identifier' => 'invalid']);
    }

    public function test_product_limit_is_respected_across_streaming_batches(): void
    {
        Product::query()->insert(array_fill(0, 260, [
            'name' => 'Объявление', 'title' => 'Объявление', 'product_status_id' => $this->sale->id, 'published_at' => now(),
        ]));
        $feed = Feed::create([
            'name' => 'Лимит', 'identifier' => 'batch-limit', 'format' => 'xml', 'is_active' => true,
            'filters' => ['limit' => 251],
        ]);

        $this->publish($feed);
        $feed->refresh();
        $xml = simplexml_load_file(app(FeedStorage::class)->path($feed->file_path), options: LIBXML_NONET);
        $this->assertSame(251, (int) $feed->item_count);
        $this->assertCount(251, $xml->product);
        $this->assertSame($this->ids(['limit' => 251]), array_map(fn ($node) => (int) $node->id, $xml->xpath('/products/product')));
    }

    public function test_value_behaviors_escaping_and_independent_feed_filters(): void
    {
        $first = $this->product(['name' => 'Первый', 'partnership_level' => 'P1']);
        $first->mainCharacteristics()->create(['content' => '<p>Рабочий ход: 500 мм</p>']);
        $this->product(['name' => 'Второй', 'partnership_level' => 'P2']);
        $root = FeedConfiguration::legacyRoot();
        $root['children'][0]['attributes'] = [
            ['name' => 'available', 'value' => ['source' => 'product.status', 'map' => 'availability']],
            ['name' => 'default', 'value' => ['source' => 'product.vendor', 'missing' => 'default', 'default' => '"A&B"']],
        ];
        $root['children'][0]['children'][] = ['name' => 'cdata', 'value' => ['source' => 'constant', 'constant' => '<x>]]> &', 'html' => 'cdata']];
        $root['children'][0]['children'][] = ['name' => 'isPublic', 'value' => ['source' => 'product.price_visible', 'format' => 'boolean', 'false_value' => '0']];
        $root['children'][0]['children'][] = ['name' => 'strip', 'value' => ['source' => 'constant', 'constant' => '<p>Как &amp; где</p>', 'html' => 'strip', 'max_length' => 5]];
        $root['children'][0]['children'][] = ['name' => 'description', 'value' => ['source' => 'product.main_characteristics', 'html' => 'strip']];
        $firstFeed = Feed::create([
            'name' => 'Первый', 'identifier' => 'first', 'format' => 'xml',
            'filters' => ['partnership' => ['P1']], 'settings' => ['root' => $root, 'declaration' => false],
            'mapping' => ['tables' => [['key' => 'availability', 'unmatched' => 'empty']]],
        ]);
        $secondFeed = Feed::create([
            'name' => 'Второй', 'identifier' => 'second', 'format' => 'xml', 'filters' => ['partnership' => ['P2']],
        ]);
        $generator = app(XmlFeedGenerator::class);
        $result = $generator->preview($firstFeed);
        $this->assertStringStartsWith('<products>', $result['xml']);
        $this->assertStringContainsString('available=""', $result['xml']);
        $this->assertStringContainsString('&quot;A&amp;B&quot;', $result['xml']);
        $xml = simplexml_load_string($result['xml']);
        $this->assertSame((string) $first->id, (string) $xml->product->id);
        $this->assertSame('<x>]]> &', (string) $xml->product->cdata);
        $this->assertSame('0', (string) $xml->product->isPublic);
        $this->assertSame('Как &', (string) $xml->product->strip);
        $this->assertSame('Рабочий ход: 500 мм', (string) $xml->product->description);
        $this->assertStringContainsString('Второй', $generator->preview($secondFeed)['xml']);
        $this->assertStringNotContainsString('Второй', $result['xml']);
    }

    private function platformRoot(bool $pro): array
    {
        $attribute = fn (string $name, string $source, array $settings = []) => ['name' => $name, 'value' => ['source' => $source, ...$settings]];
        $element = fn (string $name, string $source, array $settings = []) => ['name' => $name, 'value' => ['source' => $source, ...$settings]];

        return [
            'name' => 'yml_catalog',
            'attributes' => [$attribute('date', 'system.date', ['format' => 'date', 'date_format' => $pro ? 'Y-m-d\\TH:i' : 'Y-m-d H:i'])],
            'children' => [[
                'name' => 'shop',
                'children' => [
                    ...($pro ? [] : [
                        $element('name', 'constant', ['constant' => 'Уника']),
                        $element('company', 'constant', ['constant' => 'Уника']),
                        $element('url', 'system.url'),
                        ['name' => 'currencies', 'children' => [['name' => 'currency', 'attributes' => [
                            $attribute('id', 'constant', ['constant' => 'RUB']), $attribute('rate', 'constant', ['constant' => '1']),
                        ]]]],
                    ]),
                    ['name' => 'categories', 'children' => [[
                        ...$element('category', 'category.name'), 'repeat' => 'categories',
                        'attributes' => [
                            $attribute('id', 'category.id', ['map' => 'categories']),
                            $attribute('parentId', 'category.parent_id', ['map' => 'categories', 'missing' => $pro ? 'default' : 'omit', 'default' => '0']),
                        ],
                    ]]],
                    ['name' => 'offers', 'children' => [[
                        'name' => 'offer', 'repeat' => 'products',
                        'attributes' => [$attribute('id', $pro ? 'product.sku' : 'product.id'), $attribute('available', 'product.status', ['map' => 'available'])],
                        'children' => [
                            $element('name', 'product.name', ['required' => true, 'max_length' => 120]),
                            $element('categoryId', 'category.id', ['map' => 'categories']),
                            $element('price', 'product.price', ['format' => 'number', 'decimals' => 2]),
                            $element('currencyId', 'constant', ['constant' => 'RUB']),
                            $element('vendor', 'product.vendor'),
                            ...($pro ? [$element('country_of_origin', 'product.country', ['map' => 'countries'])] : []),
                            [...$element('picture', 'photo.url'), 'repeat' => 'photos', 'limit' => $pro ? 1 : 10],
                            $element('description', 'product.description', ['html' => $pro ? 'strip' : 'cdata']),
                            ...($pro ? [] : [
                                $element('url', 'product.url', ['max_length' => 512]),
                                $element('vendorCode', 'product.sku', ['max_length' => 25]),
                                $element('model', 'product.model'),
                                [...$element('video', 'video.url'), 'repeat' => 'videos'],
                                [...$element('param', 'characteristic.value'), 'repeat' => 'characteristics', 'attributes' => [$attribute('name', 'characteristic.name')]],
                                ['name' => 'prices', 'children' => [['name' => 'price', 'children' => [
                                    $element('value', 'constant', ['constant' => '48000']),
                                    $element('quantity', 'constant', ['constant' => '3']),
                                ]]]],
                            ]),
                        ],
                    ]]],
                ],
            ]],
        ];
    }

    private function product(array $attributes = []): Product
    {
        return Product::create($attributes + [
            'name' => 'Объявление', 'title' => $attributes['name'] ?? 'Объявление', 'product_status_id' => $this->sale->id, 'published_at' => now(),
        ]);
    }

    private function ids(array $filters): array
    {
        return app(FeedAssortment::class)->selected($filters)->pluck('products.id')->all();
    }

    private function publish(Feed $feed): void
    {
        $this->assertTrue(app(FeedDispatcher::class)->dispatch($feed->id));
        $job = new GenerateFeedJob($feed->id, $feed->fresh()->run_id);
        $job->handle(app(FeedFormats::class), app(FeedStorage::class));
    }
}
