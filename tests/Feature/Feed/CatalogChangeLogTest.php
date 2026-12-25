<?php

namespace Tests\Feature\Feed;

use App\Domain\Catalog\Changes\CatalogChangeLog;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductStatus;
use App\Domain\Feed\Contracts\ChecksummedFeedGenerator;
use App\Domain\Feed\Jobs\GenerateFeedJob;
use App\Domain\Feed\Models\Feed;
use App\Domain\Feed\Services\CatalogChangeLogGenerator;
use App\Domain\Feed\Services\FeedDispatcher;
use App\Domain\Feed\Services\FeedStorage;
use App\Filament\Resources\Feeds\Pages\CreateFeed;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

final class CatalogChangeLogTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/catalog-log-test-'.bin2hex(random_bytes(8));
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

    public function test_lifecycle_and_compact_changes_follow_the_export(): void
    {
        $category = Category::create(['name' => 'Шлифовальные', 'slug' => 'grinders']);
        $status = ProductStatus::create(['name' => 'В продаже']);
        $product = $this->machine(['sku' => 'TEST-2D450', 'price' => 999777, 'price_comment' => 'hidden-comment', 'partnership_level' => 'P4']);
        $product->update([
            'published_at' => now(), 'product_status_id' => $status->id, 'category_id' => $category->id,
            'price' => 780000, 'show_price' => true, 'margin_level' => 'M2', 'liquidity_level' => 'L3',
            'description' => '<p>Заменена подача</p>',
        ]);
        $product->update(['price' => 720000, 'margin_level' => 'M3', 'liquidity_level' => 'L2']);
        $product->update(['price' => 999888, 'show_price' => false]);
        $product->update(['price' => 999999, 'price_comment' => 'internal']);
        $status->update(['name' => 'Ревизия']);
        $product->update(['panel_equipment_status' => 'Ревизия']);
        $product->delete();
        $product->forceDelete();

        $feed = $this->feed();
        $document = $this->generate($feed);
        $this->assertSame('1.0', $document->schema_version);
        $this->assertSame('catalog_change_log', $document->feed_type);
        $this->assertSame(90, $document->retention_days);
        $this->assertSame(7, $document->total);
        $this->assertSame($document->events[0]->id, $document->first_event_id);
        $this->assertSame($document->events[6]->id, $document->last_event_id);
        $this->assertSame(['created', 'published', 'updated', 'updated', 'hidden', 'updated', 'deleted'], array_column($document->events, 'type'));
        $this->assertSame([$product->id], array_unique(array_column($document->events, 'product_id')));
        $this->assertSame(780000, $document->events[1]->changes->price->new->amount);
        $this->assertSame($category->id, $document->events[1]->changes->category->new->id);
        $this->assertContains('description', $document->events[1]->changed_fields);
        $this->assertObjectNotHasProperty('description', $document->events[1]->changes);
        $this->assertSame(720000, $document->events[2]->changes->price->new->amount);
        $this->assertSame('P4', $document->events[0]->changes->p_class->new);
        $this->assertSame('M3', $document->events[2]->changes->m_class->new);
        $this->assertSame('L2', $document->events[2]->changes->l_class->new);
        $this->assertSame(720000, $document->events[3]->changes->price->old->amount);
        $this->assertNull($document->events[3]->changes->price->new->amount);
        $this->assertTrue($document->events[3]->changes->price->new->on_request);
        $this->assertSame('Ревизия', $document->events[4]->changes->listing_status->new);
        $this->assertFalse($document->events[4]->changes->is_in_public_catalog->new);
        $this->assertSame('Ревизия', $document->events[5]->changes->equipment_status->new);
        $this->assertMatchesRegularExpression('/\.\d{6}\+00:00$/', $document->events[6]->occurred_at);
        $this->assertDatabaseMissing('products', ['id' => $product->id]);
        foreach (['999777', '999888', '999999', 'hidden-comment', 'internal', 'Заменена подача'] as $private) {
            $this->assertStringNotContainsString($private, $this->contents($feed));
        }
    }

    public function test_legacy_class_names_are_normalized_in_existing_events(): void
    {
        $this->machine();
        $event = DB::table('catalog_change_events')->first();
        DB::table('catalog_change_events')->where('id', $event->id)->update([
            'changes' => json_encode(['margin_class' => ['old' => null, 'new' => 'M2'], 'liquidity_class' => ['old' => null, 'new' => 'L3']]),
            'changed_fields' => json_encode(['margin_class', 'liquidity_class']),
        ]);
        $document = $this->generate($this->feed());
        $this->assertSame('M2', $document->events[0]->changes->m_class->new);
        $this->assertSame('L3', $document->events[0]->changes->l_class->new);
        $this->assertSame(['m_class', 'l_class'], $document->events[0]->changed_fields);
    }

    public function test_bulk_relation_changes_are_atomic_and_technical_touches_are_ignored(): void
    {
        $product = $this->machine();
        $log = app(CatalogChangeLog::class);
        $changeMedia = function (bool $reverse, int $mainIndex = 0) use ($log, $product): void {
            $log->transaction(function () use ($log, $product, $reverse, $mainIndex): void {
                $log->captureProduct($product->id);
                foreach (['a', 'b'] as $index => $key) {
                    $position = $reverse ? 1 - $index : $index;
                    $product->images()->updateOrCreate(['file_name' => "$key.jpg"], [
                        'file_path' => "catalog/$key.jpg", 'is_main' => $index === $mainIndex, 'sort_order' => $position,
                    ]);
                }
                $product->mainInfo()->updateOrCreate([], ['content' => '<p>Тестовый блок</p>']);
            });
        };
        $changeMedia(false);
        $changeMedia(false);
        $product->forceFill(['updated_at' => now()->addMinute()])->save();
        $changeMedia(true);
        $changeMedia(true, 1);
        $changeMedia(false);

        DB::beginTransaction();
        try {
            $product->update(['title' => 'Откатить']);
            $this->assertDatabaseCount('catalog_change_events', 6);
        } finally {
            DB::rollBack();
        }

        $document = $this->generate($this->feed());
        $this->assertSame(5, $document->total);
        $this->assertSame(['content_blocks', 'photos', 'cover_image_url'], $document->events[1]->changed_fields);
        $this->assertSame(['photos'], $document->events[2]->changed_fields);
        $this->assertSame(['photos', 'cover_image_url'], $document->events[3]->changed_fields);
        $this->assertSame(['photos', 'cover_image_url'], $document->events[4]->changed_fields);
        foreach (array_slice($document->events, 2) as $event) {
            $this->assertSame('{}', json_encode($event->changes));
        }
    }

    public function test_empty_baseline_retention_and_cursor_survive_cleanup(): void
    {
        DB::table('products')->insert(['name' => 'Оборудование до начала наблюдения', 'title' => 'Оборудование до начала наблюдения']);
        $feed = $this->feed();
        $empty = $this->generate($feed);
        $this->assertSame([], $empty->events);
        $this->assertSame(0, $empty->total);
        $this->assertNull($empty->first_event_id);
        $this->assertNull($empty->last_event_id);

        $this->machine()->delete();
        $live = $this->generate($feed);
        $this->travel(91)->days();
        $this->assertSame(0, $this->generate($this->feed(['identifier' => 'fresh-log']))->total);
        $this->assertDatabaseCount('catalog_change_events', 2);
        $this->artisan('catalog:clean-change-log')->assertSuccessful();
        $this->assertDatabaseCount('catalog_change_events', 0);
        $this->artisan('feeds:schedule')->assertSuccessful();
        $this->assertNotNull($feed->refresh()->run_id);
        app()->call([new GenerateFeedJob($feed->id, $feed->run_id), 'handle']);
        $this->assertSame(0, json_decode($this->contents($feed->refresh()))->total);

        $max = $this->generate($this->feed(['identifier' => 'max', 'format' => 'max_full']));
        $this->assertSame($live->last_event_id, $max->last_event_id);
        $this->assertSame(1, $max->total);
        $this->machine();
        $this->assertGreaterThan($live->last_event_id, $this->generate($feed)->last_event_id);
    }

    public function test_publication_checksum_error_and_link_lifecycle(): void
    {
        $this->machine();
        $feed = $this->feed();
        $document = $this->generate($feed);
        $file = $feed->file_path;
        $checksum = $feed->checksum;
        $this->travel(5)->minutes();
        $this->assertSame($document->generated_at, $this->generate($feed)->generated_at);
        $this->assertSame($file, $feed->file_path);
        $this->assertSame($checksum, $feed->checksum);

        $generator = $this->mock(ChecksummedFeedGenerator::class);
        $generator->shouldReceive('generate')->once()->andThrow(new RuntimeException('test error'));
        app()->instance($generator::class, $generator);
        config(['feeds.formats.catalog_change_log' => $generator::class]);
        app(FeedDispatcher::class)->dispatch($feed->id);
        $job = new GenerateFeedJob($feed->id, $feed->refresh()->run_id);
        try {
            app()->call([$job, 'handle']);
            $this->fail('Expected file generation to fail.');
        } catch (RuntimeException $error) {
            $this->assertSame('test error', $error->getMessage());
            $job->failed($error);
        }
        config(['feeds.formats.catalog_change_log' => CatalogChangeLogGenerator::class]);
        $this->assertSame($file, $feed->refresh()->file_path);
        $this->assertSame('failed', $feed->status);
        $this->assertSame('test error', $feed->last_error);

        $old = '/feeds/'.$feed->token;
        $etag = $this->get($old)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->headers->get('ETag');
        $this->get($old, ['If-None-Match' => $etag])->assertStatus(304);
        $this->get('/feeds/'.$file)->assertNotFound();
        app()->instance('env', 'production');
        $this->get('http://catalog.example'.$old)->assertNotFound();
        $this->get('https://catalog.example'.$old)->assertOk();
        app()->instance('env', 'testing');
        $feed->rotateToken();
        $this->get($old)->assertNotFound();
        $this->get('/feeds/'.$feed->token)->assertOk();
        $feed->update(['is_active' => false]);
        $this->get('/feeds/'.$feed->token)->assertNotFound();
    }

    public function test_filament_can_create_the_fixed_feed(): void
    {
        $this->actingAs(User::factory()->create());
        Livewire::test(CreateFeed::class)->fillForm([
            'name' => 'Catalog Change Log', 'identifier' => 'diff', 'format' => CatalogChangeLogGenerator::FORMAT,
            'interval_minutes' => 15, 'is_active' => true,
        ])->call('create')->assertHasNoFormErrors();

        $this->assertDatabaseHas('feeds', [
            'identifier' => 'diff', 'format' => CatalogChangeLogGenerator::FORMAT,
            'settings' => null, 'filters' => null, 'mapping' => null,
        ]);
    }

    private function machine(array $attributes = []): Product
    {
        return Product::create($attributes + [
            'name' => 'Координатно-расточной станок 2Д450, 630 х 1120 мм.',
            'title' => 'Координатно-расточной станок 2Д450, 630 х 1120 мм.',
        ]);
    }

    private function feed(array $attributes = []): Feed
    {
        return Feed::create($attributes + [
            'name' => 'Catalog Change Log', 'identifier' => 'diff', 'format' => CatalogChangeLogGenerator::FORMAT,
        ]);
    }

    private function generate(Feed $feed): object
    {
        $this->assertTrue(app(FeedDispatcher::class)->dispatch($feed->id));
        app()->call([new GenerateFeedJob($feed->id, $feed->refresh()->run_id), 'handle']);

        return json_decode($this->contents($feed->refresh()), flags: JSON_THROW_ON_ERROR);
    }

    private function contents(Feed $feed): string
    {
        return file_get_contents(app(FeedStorage::class)->path($feed->file_path));
    }
}
