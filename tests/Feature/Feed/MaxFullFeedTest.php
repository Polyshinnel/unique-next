<?php

namespace Tests\Feature\Feed;

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\CheckStatus;
use App\Domain\Catalog\Models\DismantleStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductStatus;
use App\Domain\Catalog\Models\ShipmentStatus;
use App\Domain\Feed\Jobs\GenerateFeedJob;
use App\Domain\Feed\Models\Feed;
use App\Domain\Feed\Services\FeedDispatcher;
use App\Domain\Feed\Services\FeedFormats;
use App\Domain\Feed\Services\FeedStorage;
use App\Filament\Resources\Feeds\Pages\CreateFeed;
use App\Filament\Resources\Feeds\Pages\EditFeed;
use App\Filament\Resources\Feeds\Pages\ListFeeds;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

final class MaxFullFeedTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/max-full-test-'.bin2hex(random_bytes(8));
        config(['feeds.path' => $this->directory, 'app.url' => 'https://catalog.example', 'feeds.basic_auth.username' => 'feed-user', 'feeds.basic_auth.password' => 'feed-password']);
        $this->withBasicAuth('feed-user', 'feed-password');
        Queue::fake();
    }

    public function test_download_requires_configured_basic_authentication(): void
    {
        $feed = $this->feed();
        $this->generate($feed);
        $url = '/feeds/'.$feed->fresh()->token;

        $this->flushHeaders();
        $this->get($url)->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Basic realm="Feeds"');
        $this->withBasicAuth('feed-user', 'wrong')->get($url)->assertUnauthorized();
        $this->withBasicAuth('feed-user', 'feed-password')->get($url)->assertOk();
        config(['feeds.basic_auth.password' => '']);
        $this->get($url)->assertForbidden();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_fixed_contract_exports_every_listing_status(): void
    {
        $root = Category::create(['name' => 'Станки', 'slug' => 'machines']);
        $category = Category::create(['name' => 'Токарные', 'slug' => 'lathes', 'parent_id' => $root->id]);
        $product = $this->product([
            'sku' => 'A-7', 'category_id' => $category->id, 'description' => '<p>Точный & "публичный"</p><video src="/videos/demo.mp4"></video>',
            'show_price' => true, 'price' => '123.45', 'margin_level' => 'M5', 'liquidity_level' => 'L2',
            'partnership_level' => 'P4', 'price_comment' => 'internal-comment', 'external_id' => 999001,
            'panel_equipment_status' => 'В продаже',
        ]);
        $main = '<table><tr><th>Производитель</th><td>Завод</td></tr><tr><th>Диаметр</th><td>400 мм</td></tr></table><p>Произвольный: текст</p>';
        $technical = "<ul><li>Модуль, мм\t10</li></ul><p>Заметка: обычный текст</p>";
        $product->mainCharacteristics()->create(['content' => $main]);
        $product->mainInfo()->create(['content' => '<p>Подключён</p>']);
        $product->complectation()->create(['content' => 'Патрон и набор резцов']);
        $product->technicalCharacteristics()->create(['content' => $technical]);
        $product->additionalInfo()->create(['content' => '<p>Доступна доставка</p>']);
        $product->check()->create(['check_status_id' => CheckStatus::create(['name' => 'Под нагрузкой'])->id, 'comment' => 'По договорённости']);
        $product->dismantling()->create(['dismantle_status_id' => DismantleStatus::create(['name' => 'Выполнен'])->id]);
        $product->loading()->create(['shipment_status_id' => ShipmentStatus::create(['name' => 'Доступна'])->id, 'comment' => 'Краном']);

        foreach (range(0, 11) as $i) {
            $product->images()->create(['file_name' => "photo-{$i}.jpg", 'file_path' => "catalog/photo-{$i}.jpg", 'sort_order' => intdiv($i, 2), 'is_main' => $i === 0, 'mime_type' => 'image/jpeg', 'file_size' => 1000 + $i]);
        }
        $hidden = $this->product(['price' => 987654, 'show_price' => false, 'margin_level' => 'X1']);
        $reserved = $this->product(['product_status_id' => $this->listingStatusId('Резерв'), 'price' => 987654, 'show_price' => true]);
        $refreshing = $this->product(['product_status_id' => $this->listingStatusId('Актуализация'), 'price' => 987654, 'show_price' => true]);
        $refused = $this->product(['product_status_id' => $this->listingStatusId('Архив'), 'panel_equipment_status' => 'Отказ']);
        $sold = $this->product(['product_status_id' => $this->listingStatusId('Продано'), 'panel_equipment_status' => 'Продано']);
        $review = $this->product(['product_status_id' => $this->listingStatusId('Ревизия'), 'panel_equipment_status' => 'Ревизия']);
        $hold = $this->product(['product_status_id' => $this->listingStatusId('Холд'), 'panel_equipment_status' => 'Холд']);
        $queued = $this->product(['product_status_id' => $this->listingStatusId('Архив'), 'panel_equipment_status' => 'Вторая очередь']);
        $draft = $this->product(['published_at' => null, 'price' => 987654, 'show_price' => true]);
        $withoutStatus = $this->product(['product_status_id' => null]);
        $this->product()->delete();

        $feed = $this->feed(['filters' => ['limit' => 1, 'matrix' => ['M1:L1'], 'exclude' => [$product->id]], 'settings' => ['root' => []]]);
        $this->generate($feed);
        $contents = $this->contents($feed);
        $data = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('3.0', $data['schema_version']);
        $this->assertSame('max_full', $data['feed_type']);
        $this->assertSame(11, $data['total']);
        $this->assertSame([
            $product->id, $hidden->id, $reserved->id, $refreshing->id, $refused->id, $sold->id,
            $review->id, $hold->id, $queued->id, $draft->id, $withoutStatus->id,
        ], array_column($data['products'], 'id'));
        $this->assertSame(
            ['В продаже', 'В продаже', 'Резерв', 'Актуализация', 'Архив', 'Продано', 'Ревизия', 'Холд', 'Архив', 'В продаже', null],
            array_column($data['products'], 'listing_status'),
        );
        $this->assertSame(
            ['В продаже', null, null, null, 'Отказ', 'Продано', 'Ревизия', 'Холд', 'Вторая очередь', null, null],
            array_column($data['products'], 'equipment_status'),
        );
        $this->assertSame([true, true, true, true, false, false, true, true, true, false, true], array_column($data['products'], 'is_public'));
        $this->assertSame([true, true, true, true, false, false, false, false, false, false, false], array_column($data['products'], 'is_in_public_catalog'));
        foreach ([4, 5, 9] as $privateIndex) {
            $this->assertNull($data['products'][$privateIndex]['url']);
        }
        $this->assertSame('https://catalog.example/catalog/'.$review->id, $data['products'][6]['url']);
        $this->assertNull($data['products'][9]['published_at']);
        $this->assertMatchesRegularExpression('/T.+[+-]\d\d:\d\d$/', $data['generated_at']);

        [$first, $second] = $data['products'];
        $this->assertSame(['id', 'sku', 'name', 'url', 'category', 'price', 'is_public', 'is_in_public_catalog', 'listing_status', 'equipment_status', 'availability', 'condition', 'p_class', 'm_class', 'l_class', 'description', 'locations', 'tags', 'characteristics', 'photos', 'videos', 'created_at', 'published_at', 'updated_at', 'content_blocks', 'service_conditions', 'cover_image_url', 'location_details', 'availability_id', 'condition_id'], array_keys($first));
        $this->assertSame('https://catalog.example/catalog/machines/lathes/a-7', $first['url']);
        $this->assertSame([
            'id' => $category->id, 'name' => 'Токарные', 'path' => ['machines', 'lathes'], 'title' => 'Токарные',
            'url' => 'https://catalog.example/catalog/machines/lathes', 'ancestors' => [['id' => $root->id, 'name' => 'Станки']],
        ], $first['category']);
        $this->assertSame(['amount' => 123.45, 'currency' => 'RUB', 'on_request' => false], $first['price']);
        $this->assertTrue($first['is_public']);
        $this->assertSame('В продаже', $first['equipment_status']);
        $this->assertSame('P4', $first['p_class']);
        $this->assertSame('M5', $first['m_class']);
        $this->assertSame('L2', $first['l_class']);
        $this->assertSame($product->description, $first['description']);
        $this->assertSame([
            ['name' => 'Производитель', 'value' => 'Завод', 'unit' => null],
            ['name' => 'Диаметр', 'value' => '400 мм', 'unit' => null],
            ['name' => 'Модуль, мм', 'value' => '10', 'unit' => 'мм'],
        ], $first['characteristics']);
        $this->assertSame([
            ['type' => 'main_characteristics', 'title' => 'Основные характеристики', 'content_html' => $main],
            ['type' => 'main_info', 'title' => 'Основная информация', 'content_html' => '<p>Подключён</p>'],
            ['type' => 'complectation', 'title' => 'Комплектация', 'content_html' => 'Патрон и набор резцов'],
            ['type' => 'technical_characteristics', 'title' => 'Технические характеристики', 'content_html' => $technical],
            ['type' => 'additional_info', 'title' => 'Дополнительная информация', 'content_html' => '<p>Доступна доставка</p>'],
        ], $first['content_blocks']);
        $this->assertSame([
            'check' => ['status' => 'Под нагрузкой', 'comment' => 'По договорённости'],
            'dismantling' => ['status' => 'Выполнен', 'comment' => null],
            'loading' => ['status' => 'Доступна', 'comment' => 'Краном'],
        ], $first['service_conditions']);
        $this->assertCount(12, $first['photos']);
        $this->assertSame(['url' => 'https://catalog.example/storage/catalog/photo-0.jpg', 'sort_order' => 0, 'is_main' => true, 'mime_type' => 'image/jpeg', 'size_bytes' => 1000], $first['photos'][0]);
        $this->assertSame($first['photos'][0]['url'], $first['cover_image_url']);
        $this->assertSame('https://catalog.example/storage/catalog/photo-1.jpg', $first['photos'][1]['url']);
        $this->assertSame([['url' => 'https://catalog.example/videos/demo.mp4']], $first['videos']);
        $this->assertSame($product->published_at->toIso8601String(), $first['published_at']);

        foreach (array_slice($data['products'], 1) as $withoutPrice) {
            $this->assertSame(['amount' => null, 'currency' => 'RUB', 'on_request' => true], $withoutPrice['price']);
        }
        foreach (['sku', 'category', 'p_class', 'm_class', 'l_class', 'equipment_status', 'description'] as $field) {
            $this->assertNull($second[$field]);
        }
        foreach (['photos', 'videos', 'characteristics', 'locations', 'tags', 'content_blocks', 'location_details'] as $field) {
            $this->assertSame([], $second[$field]);
        }
        $this->assertSame(['check' => null, 'dismantling' => null, 'loading' => null], $second['service_conditions']);
        foreach (['manufacturer', 'model', 'country_of_origin', 'manufacture_year', '987654', 'partnership_level', 'internal-comment', '999001', 'manager', 'supplier'] as $secret) {
            $this->assertStringNotContainsString($secret, $contents);
        }
    }

    public function test_snapshot_reuse_stable_id_and_failure_recovery(): void
    {
        $product = $this->product(['sku' => 'old']);
        $feed = $this->feed();
        $this->freezeSecond();
        $this->generate($feed);
        $original = $this->contents($feed);
        $oldPath = $feed->file_path;
        $checksum = $feed->checksum;

        $this->travel(2)->minutes();
        $this->generate($feed);
        $this->assertSame($oldPath, $feed->file_path);
        $this->assertSame($original, $this->contents($feed));
        $this->assertSame($checksum, $feed->checksum);
        $this->assertSame(now()->timestamp, $feed->last_attempt_at->timestamp);

        $category = Category::create(['name' => 'Категория', 'slug' => 'new']);
        $product->update(['sku' => 'new', 'title' => 'Новое название', 'category_id' => $category->id]);
        $this->generate($feed);
        $this->assertNotSame($oldPath, $feed->file_path);
        $this->assertNotSame($checksum, $feed->checksum);
        $published = $this->contents($feed);
        $snapshot = json_decode($published, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($product->id, $snapshot['products'][0]['id']);
        $this->assertSame('new', $snapshot['products'][0]['sku']);
        $this->assertSame(now()->toIso8601String(), $snapshot['generated_at']);

        $this->travel(2)->minutes();
        $product->complectation()->create(['content' => 'Добавлена оснастка']);
        $this->generate($feed);
        $this->assertNotSame($published, $this->contents($feed));
        $published = $this->contents($feed);
        $this->assertStringContainsString('Добавлена оснастка', $published);

        config(['app.url' => 'invalid']);
        $job = $this->dispatch($feed);
        try {
            $job->handle(app(FeedFormats::class), app(FeedStorage::class));
            $this->fail('Expected failure.');
        } catch (RuntimeException $exception) {
            $job->failed($exception);
        }
        $this->assertSame('failed', $feed->refresh()->status);
        $this->assertSame($published, $this->contents($feed));
    }

    public function test_protected_download_and_conditional_requests(): void
    {
        $feed = $this->feed();
        $this->generate($feed);
        $this->assertSame([], json_decode($this->contents($feed), true, flags: JSON_THROW_ON_ERROR)['products']);
        $old = '/feeds/'.$feed->token;
        $response = $this->get($old)->assertOk()
            ->assertHeader('Content-Type', 'application/json; charset=UTF-8')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Cache-Control', 'no-store, private');
        $headers = ['If-None-Match' => $response->headers->get('ETag')];
        $this->get($old, $headers)->assertStatus(304);
        $this->get('/feeds/')->assertNotFound();
        $this->get('/feeds/'.$feed->file_path)->assertNotFound();
        $this->get('/storage/feeds/'.$feed->file_path)->assertForbidden();
        $this->assertFileDoesNotExist(public_path('storage/feeds/'.$feed->file_path));

        $this->actingAs(User::factory()->create());
        Livewire::test(ListFeeds::class)->callTableAction('rotateToken', $feed);
        $new = '/feeds/'.$feed->refresh()->token;
        $this->assertNotSame($old, $new);
        $this->get($old, $headers)->assertNotFound();
        $this->get($new)->assertOk();
        $feed->update(['is_active' => false]);
        $this->get($new, $headers)->assertNotFound();
    }

    public function test_production_download_requires_https(): void
    {
        $feed = $this->feed();
        $this->generate($feed);
        app()->instance('env', 'production');

        $this->get('http://catalog.example/feeds/'.$feed->token)->assertNotFound();
        $this->get('https://catalog.example/feeds/'.$feed->token)->assertOk();
    }

    public function test_public_storage_root_is_rejected(): void
    {
        config(['feeds.path' => public_path()]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Feed storage must be outside public directories.');
        app(FeedStorage::class)->root();
    }

    public function test_filament_saves_only_fixed_configuration(): void
    {
        $this->actingAs(User::factory()->create());
        Livewire::test(CreateFeed::class)->fillForm([
            'format' => 'max_full', 'name' => 'Max', 'identifier' => 'max', 'interval_minutes' => 60,
        ])->assertFormFieldIsHidden('settings.root')->call('create')->assertHasNoFormErrors();
        $feed = Feed::query()->where('identifier', 'max')->firstOrFail();
        Livewire::test(EditFeed::class, ['record' => $feed->getRouteKey()])
            ->fillForm(['interval_minutes' => 30])->call('save')->assertHasNoFormErrors();
        $this->assertSame(30, $feed->refresh()->interval_minutes);
        $this->assertNull($feed->settings);
        $this->assertNull($feed->filters);
        $this->assertNull($feed->mapping);
    }

    private function product(array $attributes = []): Product
    {
        return Product::create($attributes + [
            'name' => 'Станок', 'title' => 'Станок', 'product_status_id' => $this->listingStatusId('В продаже'), 'published_at' => now(),
        ]);
    }

    private function listingStatusId(string $name): int
    {
        return ProductStatus::firstOrCreate(['name' => $name])->id;
    }

    private function feed(array $attributes = []): Feed
    {
        return Feed::create($attributes + ['name' => 'Max', 'identifier' => 'max', 'format' => 'max_full']);
    }

    private function dispatch(Feed $feed): GenerateFeedJob
    {
        $this->assertTrue(app(FeedDispatcher::class)->dispatch($feed->id));

        return new GenerateFeedJob($feed->id, $feed->refresh()->run_id);
    }

    private function generate(Feed $feed): void
    {
        $this->dispatch($feed)->handle(app(FeedFormats::class), app(FeedStorage::class));
        $feed->refresh();
        $this->assertSame('ready', $feed->status);
    }

    private function contents(Feed $feed): string
    {
        return file_get_contents(app(FeedStorage::class)->path($feed->file_path));
    }
}
