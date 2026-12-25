<?php

namespace App\Domain\Feed\Services;

use App\Domain\Catalog\Changes\CatalogChangeLog;
use App\Domain\Catalog\Changes\CatalogChangeType;
use App\Domain\Feed\Contracts\ChecksummedFeedGenerator;
use App\Domain\Feed\Models\Feed;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class CatalogChangeLogGenerator implements ChecksummedFeedGenerator
{
    public const FORMAT = 'catalog_change_log';

    private const HEADER = "{\"schema_version\":\"1.0\",\"feed_type\":\"catalog_change_log\",\n";

    public function generate(Feed $feed, string $path): int
    {
        $stream = fopen($path, 'wb');
        if ($stream === false) {
            throw new RuntimeException('Unable to open Catalog Change Log.');
        }

        try {
            return DB::transaction(function () use ($stream): int {
                $now = CarbonImmutable::now('UTC');
                $state = CatalogChangeLog::stateQuery()->first();
                if ($state === null) {
                    throw new RuntimeException('Catalog change log state is missing.');
                }

                $started = CarbonImmutable::parse($state->history_started_at, 'UTC');
                $from = $now->subDays(CatalogChangeLog::RETENTION_DAYS)->max($started);
                $events = DB::table('catalog_change_events')
                    ->whereBetween('created_at', [$from->format('Y-m-d H:i:s.u'), $now->format('Y-m-d H:i:s.u')]);
                $range = (clone $events)->selectRaw('MIN(id) AS first_id, MAX(id) AS last_id, COUNT(*) AS total')->first();
                $total = (int) $range->total;

                $this->write($stream, self::HEADER);
                $this->write($stream, substr(CatalogChangeLog::json([
                    'generated_at' => self::iso($now),
                    'period_from' => self::iso($from),
                    'period_to' => self::iso($now),
                ]), 1, -1).",\n");
                $this->write($stream, substr(CatalogChangeLog::json([
                    'history_started_at' => self::iso($started),
                    'retention_days' => CatalogChangeLog::RETENTION_DAYS,
                    'first_event_id' => $total === 0 ? null : (int) $range->first_id,
                    'last_event_id' => $total === 0 ? null : (int) $range->last_id,
                    'total' => $total,
                ]), 1, -1).",\n");
                $this->write($stream, "\"events\":[\n");
                $count = 0;
                foreach ($events->lazyById(1000) as $event) {
                    $changes = json_decode($event->changes, true, flags: JSON_THROW_ON_ERROR);
                    $fields = json_decode($event->changed_fields, true, flags: JSON_THROW_ON_ERROR);
                    foreach (['margin_class' => 'm_class', 'liquidity_class' => 'l_class'] as $old => $new) {
                        if (array_key_exists($old, $changes)) {
                            $changes[$new] = $changes[$old];
                            unset($changes[$old]);
                        }
                        $fields = array_map(fn (string $field): string => $field === $old ? $new : $field, $fields);
                    }
                    $this->write($stream, ($count === 0 ? '' : ',').CatalogChangeLog::json([
                        'id' => (int) $event->id,
                        'product_id' => (int) $event->product_id,
                        'sku' => $event->sku,
                        'type' => CatalogChangeType::from($event->event_type)->label(),
                        'occurred_at' => self::iso(CarbonImmutable::parse($event->created_at, 'UTC')),
                        'changes' => (object) $changes,
                        'changed_fields' => $fields,
                    ])."\n");
                    $count++;
                }

                $this->write($stream, "]}\n");
                if ($count !== $total || ! fflush($stream)) {
                    throw new RuntimeException('Unable to finish Catalog Change Log.');
                }

                return $count;
            });
        } finally {
            fclose($stream);
        }
    }

    public function validate(string $path): void
    {
        $this->contentChecksum($path);
    }

    public function contentChecksum(string $path): string
    {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Unable to read Catalog Change Log.');
        }

        try {
            $header = fgets($stream);
            $period = fgets($stream);
            $metadata = fgets($stream);
            $opening = fgets($stream);
            if ($header !== self::HEADER || ! is_string($period) || ! is_string($metadata) || $opening !== "\"events\":[\n") {
                throw new RuntimeException('Invalid Catalog Change Log header.');
            }
            $window = json_decode('{'.substr($period, 0, -2).'}', true, flags: JSON_THROW_ON_ERROR);
            $range = json_decode('{'.substr($metadata, 0, -2).'}', true, flags: JSON_THROW_ON_ERROR);
            foreach ([$window['generated_at'], $window['period_from'], $window['period_to'], $range['history_started_at']] as $date) {
                if (! is_string($date) || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}\+00:00\z/', $date)) {
                    throw new RuntimeException('Invalid Catalog Change Log date.');
                }
            }

            $hash = hash_init('sha256');
            hash_update($hash, $header.$metadata.$opening);
            $count = 0;
            $first = $last = null;
            while (($line = fgets($stream)) !== false) {
                hash_update($hash, $line);
                if ($line === "]}\n" && fgets($stream) === false && feof($stream)
                    && $count === $range['total'] && $first === $range['first_event_id'] && $last === $range['last_event_id']) {
                    return hash_final($hash);
                }

                if (! str_starts_with($line, $count === 0 ? '{' : ',{')) {
                    break;
                }
                $event = json_decode($count === 0 ? $line : substr($line, 1), flags: JSON_THROW_ON_ERROR);
                if (! is_int($event->id ?? null) || $event->id <= ($last ?? 0)
                    || ! is_int($event->product_id ?? null) || ! is_object($event->changes ?? null)
                    || ! is_array($event->changed_fields ?? null)) {
                    break;
                }
                $first ??= $event->id;
                $last = $event->id;
                $count++;
            }

            throw new RuntimeException('Invalid Catalog Change Log events or total.');
        } finally {
            fclose($stream);
        }
    }

    public function contentType(): string
    {
        return 'application/json; charset=UTF-8';
    }

    private function write($stream, string $data): void
    {
        if (fwrite($stream, $data) !== strlen($data)) {
            throw new RuntimeException('Unable to write Catalog Change Log.');
        }
    }

    private static function iso(CarbonImmutable $date): string
    {
        return $date->format('Y-m-d\TH:i:s.uP');
    }
}
