<?php

namespace Tests\Feature\Feed;

use App\Domain\Catalog\Changes\CatalogChangeLog;
use App\Domain\Catalog\Models\Product;
use App\Domain\Feed\Models\Feed;
use App\Domain\Feed\Services\MaxFullFeedGenerator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CatalogChangeConcurrencyTest extends TestCase
{
    public function test_writers_serialize_and_cursor_and_products_share_the_same_snapshot(): void
    {
        // Real commits must be visible to separate MySQL sessions.
        RefreshDatabaseState::$migrated = false;
        $this->artisan('migrate:fresh')->assertSuccessful();

        $primary = DB::getDefaultConnection();
        $connection = config("database.connections.$primary");
        config([
            'app.url' => 'https://catalog.example',
            'database.connections.catalog_writer' => $connection,
            'database.connections.catalog_reader' => $connection,
        ]);
        DB::connection('catalog_writer')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        $first = DB::table('products')->insertGetId(['name' => 'A', 'title' => 'A']);
        $second = DB::table('products')->insertGetId(['name' => 'X', 'title' => 'X']);
        $this->artisan('migrate')->assertSuccessful();
        $this->assertDatabaseCount('catalog_change_events', 0);
        $this->assertNull(CatalogChangeLog::stateQuery()->value('last_event_id'));

        DB::connection($primary)->beginTransaction();
        try {
            Product::findOrFail($first)->update(['title' => 'B']);

            DB::setDefaultConnection('catalog_writer');
            try {
                Product::findOrFail($second)->update(['title' => 'Y']);
                $this->fail('A second catalog writer passed the uncommitted writer.');
            } catch (QueryException $error) {
                $this->assertSame(1205, $error->errorInfo[1]);
            }

            DB::setDefaultConnection('catalog_reader');
            $old = $this->snapshot();
            $this->assertSame(null, $old->last_event_id);
            $this->assertSame(['A', 'X'], array_column($old->products, 'name'));
        } finally {
            DB::setDefaultConnection($primary);
            DB::connection($primary)->commit();
        }

        $committedCursor = (int) CatalogChangeLog::stateQuery()->value('last_event_id');
        $wroteDuringRead = false;
        DB::listen(function (QueryExecuted $query) use ($second, &$wroteDuringRead): void {
            if ($wroteDuringRead || $query->connectionName !== 'catalog_reader' || ! str_contains($query->sql, 'catalog_change_log_state')) {
                return;
            }

            $wroteDuringRead = true;
            DB::setDefaultConnection('catalog_writer');
            try {
                Product::findOrFail($second)->update(['title' => 'Y']);
            } finally {
                DB::setDefaultConnection('catalog_reader');
            }
        });

        DB::setDefaultConnection('catalog_reader');
        try {
            $during = $this->snapshot();
            $this->assertTrue($wroteDuringRead);
            $this->assertSame($committedCursor, $during->last_event_id);
            $this->assertSame(['B', 'X'], array_column($during->products, 'name'));

            $current = $this->snapshot();
            $this->assertGreaterThan($committedCursor, $current->last_event_id);
            $this->assertSame(['B', 'Y'], array_column($current->products, 'name'));
            $this->assertSame([$first, $second], DB::table('catalog_change_events')
                ->orderBy('id')->pluck('product_id')->all());
        } finally {
            DB::setDefaultConnection($primary);
            DB::purge('catalog_writer');
            DB::purge('catalog_reader');
        }
    }

    private function snapshot(): object
    {
        $file = tempnam(sys_get_temp_dir(), 'catalog-snapshot-');
        try {
            app(MaxFullFeedGenerator::class)->generate(new Feed, $file);

            return json_decode(file_get_contents($file), flags: JSON_THROW_ON_ERROR);
        } finally {
            unlink($file);
        }
    }
}
