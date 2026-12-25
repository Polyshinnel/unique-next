<?php

namespace App\Domain\Feed\Services;

use App\Domain\Catalog\Changes\CatalogChangeLog;
use App\Domain\Feed\Contracts\ChecksummedFeedGenerator;
use App\Domain\Feed\Models\Feed;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class MaxFullFeedGenerator implements ChecksummedFeedGenerator
{
    public const FORMAT = 'max_full';

    private const HEADER = "{\"schema_version\":\"3.0\",\"feed_type\":\"max_full\",\n";

    public function __construct(
        private readonly MaxFullProduct $product,
    ) {}

    public function generate(Feed $feed, string $path): int
    {
        $stream = fopen($path, 'wb');
        if ($stream === false) {
            throw new RuntimeException('Unable to open Max Full Feed.');
        }

        try {
            return DB::transaction(function () use ($stream): int {
                $site = parse_url((string) config('app.url'));
                $schemes = app()->isProduction() ? ['https'] : ['http', 'https'];
                if (empty($site['host']) || ! in_array($site['scheme'] ?? null, $schemes, true)
                    || isset($site['user']) || isset($site['pass']) || isset($site['query']) || isset($site['fragment'])) {
                    throw new RuntimeException('Invalid public APP_URL for Max Full Feed.');
                }

                $lastEventId = CatalogChangeLog::stateQuery()->value('last_event_id');
                $this->write($stream, self::HEADER);
                $this->write($stream, '"generated_at":"'.now()->toIso8601String().'",'."\n");
                $this->write($stream, '"last_event_id":'.json_encode($lastEventId === null ? null : (int) $lastEventId).",\n");
                $this->write($stream, "\"products\":[\n");
                $count = 0;
                $this->product->query()->chunkById(250, function (Collection $batch) use ($stream, &$count): void {
                    foreach ($this->product->records($batch) as $record) {
                        $json = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                        $this->write($stream, ($count === 0 ? '' : ',').$json."\n");
                        $count++;
                    }
                }, 'products.id', 'id');

                $this->write($stream, '],"total":'.$count."}\n");
                if (! fflush($stream)) {
                    throw new RuntimeException('Unable to flush Max Full Feed.');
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

    /** Validate the streamed document and hash all bytes except the generated_at line. */
    public function contentChecksum(string $path): string
    {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Unable to read Max Full Feed.');
        }

        try {
            $hash = hash_init('sha256');
            $header = fgets($stream);
            $timestamp = fgets($stream);
            $cursor = fgets($stream);
            $products = fgets($stream);
            if ($header !== self::HEADER || ! is_string($timestamp)
                || ! preg_match('/\A"generated_at":"[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}[+-][0-9]{2}:[0-9]{2}",\n\z/', $timestamp)
                || ! is_string($cursor) || ! preg_match('/\A"last_event_id":(?:null|[1-9][0-9]*),\n\z/', $cursor)
                || $products !== "\"products\":[\n") {
                throw new RuntimeException('Invalid Max Full Feed header.');
            }
            hash_update($hash, $header.$cursor.$products);
            $count = 0;
            $lastId = 0;
            while (($line = fgets($stream)) !== false) {
                hash_update($hash, $line);
                if ($line === '],"total":'.$count."}\n" && fgets($stream) === false && feof($stream)) {
                    return hash_final($hash);
                }

                $prefix = $count === 0 ? '{' : ',{';
                if (! str_starts_with($line, $prefix)) {
                    break;
                }
                $row = json_decode($count === 0 ? $line : substr($line, 1), true, flags: JSON_THROW_ON_ERROR);
                if (! is_int($row['id'] ?? null) || $row['id'] <= $lastId) {
                    break;
                }
                $lastId = $row['id'];
                $count++;
            }

            throw new RuntimeException('Invalid Max Full Feed products or total.');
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
            throw new RuntimeException('Unable to write Max Full Feed.');
        }
    }
}
