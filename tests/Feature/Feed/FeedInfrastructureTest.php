<?php

namespace Tests\Feature\Feed;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductStatus;
use App\Domain\Feed\Contracts\FeedGenerator;
use App\Domain\Feed\Jobs\GenerateFeedJob;
use App\Domain\Feed\Models\Feed;
use App\Domain\Feed\Services\FeedDispatcher;
use App\Domain\Feed\Services\FeedFormats;
use App\Domain\Feed\Services\FeedStorage;
use App\Filament\Resources\Feeds\Pages\CreateFeed;
use App\Filament\Resources\Feeds\Pages\EditFeed;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

final class FeedInfrastructureTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/feeds-test-'.bin2hex(random_bytes(8));
        config(['feeds.path' => $this->directory]);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_generation_publication_deduplication_and_data_allowlist(): void
    {
        $status = ProductStatus::create(['name' => 'В продаже']);
        $product = Product::create(['name' => 'Станок & инструмент', 'title' => 'Публичный заголовок', 'product_status_id' => $status->id, 'published_at' => now(), 'price' => 12345, 'price_comment' => 'internal secret', 'margin_level' => 'M5']);
        Product::create(['name' => 'Черновик', 'title' => 'Черновик', 'product_status_id' => $status->id]);
        $feed = $this->feed();
        $this->assertTrue(app(FeedDispatcher::class)->dispatch($feed->id));
        $this->assertFalse(app(FeedDispatcher::class)->dispatch($feed->id));
        Queue::assertPushed(GenerateFeedJob::class, 1);
        $this->execute($feed);
        $feed->refresh();
        $this->assertSame('ready', $feed->status);
        $this->assertSame(1, (int) $feed->item_count);
        $path = app(FeedStorage::class)->path($feed->file_path);
        $xml = file_get_contents($path);
        $this->assertStringContainsString('Станок &amp; инструмент', $xml);
        $this->assertStringNotContainsString('internal secret', $xml);
        $this->assertStringNotContainsString('12345', $xml);
        $this->assertStringNotContainsString('M5', $xml);
        $this->assertStringNotContainsString('Черновик', $xml);
        $this->get('/feeds/'.$feed->token)->assertOk()->assertHeader('X-Robots-Tag', 'noindex')->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $this->get('/feeds/tmp-file')->assertNotFound();
        $first = $feed->file_path;
        app(FeedDispatcher::class)->dispatch($feed->id);
        $this->execute($feed);
        $this->assertSame($first, $feed->fresh()->file_path);
        $product->update(['name' => 'Другое название']);
        app(FeedDispatcher::class)->dispatch($feed->id);
        $this->execute($feed);
        $this->assertNotSame($first, $feed->fresh()->file_path);
        $this->assertFileExists($path);
        $feed->refresh()->update(['is_active' => false]);
        $this->get('/feeds/'.$feed->token)->assertNotFound();
        $feed->update(['is_active' => true]);
        $feed->delete();
        $this->get('/feeds/'.$feed->token)->assertNotFound();
    }

    public function test_failure_and_configuration_change_keep_previous_file(): void
    {
        $feed = $this->feed();
        app(FeedDispatcher::class)->dispatch($feed->id);
        $this->execute($feed);
        $old = $feed->fresh()->file_path;
        app(FeedDispatcher::class)->dispatch($feed->id);
        $job = new GenerateFeedJob($feed->id, $feed->fresh()->run_id);
        config(['feeds.formats.xml' => FailingGenerator::class]);
        try {
            $job->handle(app(FeedFormats::class), app(FeedStorage::class));
            $this->fail('Expected failure');
        } catch (RuntimeException $exception) {
            $job->failed($exception);
        }
        $this->assertSame('failed', $feed->fresh()->status);
        $this->assertSame($old, $feed->fresh()->file_path);
        $this->get('/feeds/'.$feed->token)->assertOk();
        config(['feeds.formats.xml' => ChangingGenerator::class]);
        app(FeedDispatcher::class)->dispatch($feed->id);
        $this->execute($feed);
        $this->assertSame('failed', $feed->fresh()->status);
        $this->assertSame($old, $feed->fresh()->file_path);
    }

    public function test_schedule_is_independent_and_respects_disabled_feeds(): void
    {
        $one = $this->feed('one', 5);
        $two = $this->feed('two', 10);
        $off = $this->feed('off', 5);
        $off->update(['is_active' => false]);
        $this->artisan('feeds:schedule')->assertSuccessful();
        $this->artisan('feeds:schedule')->assertSuccessful();
        $this->assertCount(2, Queue::pushed(GenerateFeedJob::class, fn (GenerateFeedJob $job) => in_array($job->feedId, [$one->id, $two->id, $off->id], true)));
        $this->assertSame('queued', $one->fresh()->status);
        $this->assertSame('queued', $two->fresh()->status);
        $this->assertSame('never_generated', $off->fresh()->status);
    }

    public function test_console_and_panel_authentication(): void
    {
        $feed = $this->feed();
        $this->artisan('feeds:generate', ['feed' => $feed->identifier])->assertSuccessful();
        $this->get('/admin/feeds')->assertRedirect();
        $this->actingAs(User::factory()->create())->get('/admin/feeds')->assertOk();
        $feed->update(['name' => 'Изменён']);
        $this->assertSame('Изменён', $feed->fresh()->name);
    }

    public function test_filament_creates_and_edits_configuration(): void
    {
        $this->actingAs(User::factory()->create());
        Livewire::test(CreateFeed::class)->fillForm([
            'name' => 'Первый', 'identifier' => 'first', 'format' => 'xml', 'is_active' => true, 'interval_minutes' => 60,
        ])->call('create')->assertHasNoFormErrors();
        $feed = Feed::query()->where('identifier', 'first')->firstOrFail();
        Livewire::test(EditFeed::class, ['record' => $feed->getRouteKey()])->fillForm([
            'name' => 'Изменён', 'identifier' => 'first', 'format' => 'xml', 'is_active' => false, 'interval_minutes' => 30,
        ])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Изменён', $feed->fresh()->name);
        $this->assertFalse($feed->fresh()->is_active);
    }

    public function test_expired_job_cannot_publish_after_a_new_run(): void
    {
        $feed = $this->feed();
        app(FeedDispatcher::class)->dispatch($feed->id);
        $old = new GenerateFeedJob($feed->id, $feed->fresh()->run_id);
        $feed->fresh()->forceFill(['run_expires_at' => now()->subSecond()])->save();
        app(FeedDispatcher::class)->dispatch($feed->id);
        $newRun = $feed->fresh()->run_id;
        $old->handle(app(FeedFormats::class), app(FeedStorage::class));
        $this->assertSame($newRun, $feed->fresh()->run_id);
        $this->assertNull($feed->fresh()->file_path);
        $this->execute($feed);
        $this->assertSame('ready', $feed->fresh()->status);
    }

    public function test_concurrent_edits_each_advance_configuration_version(): void
    {
        $feed = $this->feed();
        $first = $feed->fresh();
        $second = $feed->fresh();
        $first->update(['settings' => ['a' => 1]]);
        $second->update(['filters' => ['b' => 2]]);
        $this->assertSame(3, (int) $feed->fresh()->config_version);
    }

    public function test_redis_lock_excludes_the_same_feed_but_not_another(): void
    {
        config(['cache.default' => 'redis']);
        $id = random_int(100000000, 999999999);
        $job = new GenerateFeedJob($id, 'test');
        $middleware = $job->middleware()[0];
        $lock = Cache::lock($middleware->getLockKey($job), 30);
        $this->assertTrue($lock->get());
        try {
            $ran = false;
            $middleware->handle($job, function () use (&$ran): void {
                $ran = true;
            });
            $this->assertFalse($ran);
            $other = new GenerateFeedJob($id + 1, 'test');
            $other->middleware()[0]->handle($other, function () use (&$ran): void {
                $ran = true;
            });
            $this->assertTrue($ran);
        } finally {
            $lock->release();
            config(['cache.default' => 'array']);
        }
    }

    private function feed(string $identifier = 'test', ?int $interval = null): Feed
    {
        return Feed::create(['name' => 'Тест', 'identifier' => $identifier, 'format' => 'xml', 'is_active' => true, 'interval_minutes' => $interval]);
    }

    private function execute(Feed $feed): void
    {
        $job = new GenerateFeedJob($feed->id, $feed->fresh()->run_id);
        $job->handle(app(FeedFormats::class), app(FeedStorage::class));
    }
}

final class FailingGenerator implements FeedGenerator
{
    public function generate(Feed $feed, string $path): int
    {
        throw new RuntimeException('failure');
    }

    public function validate(string $path): void {}

    public function contentType(): string
    {
        return 'application/xml';
    }
}

final class ChangingGenerator implements FeedGenerator
{
    public function generate(Feed $feed, string $path): int
    {
        $feed->fresh()->update(['settings' => ['changed' => true]]);
        file_put_contents($path, '<products/>');

        return 0;
    }

    public function validate(string $path): void {}

    public function contentType(): string
    {
        return 'application/xml';
    }
}
