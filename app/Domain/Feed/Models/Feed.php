<?php

namespace App\Domain\Feed\Models;

use App\Domain\Feed\Services\FeedFormats;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

final class Feed extends Model
{
    protected $fillable = ['name', 'identifier', 'format', 'is_active', 'settings', 'filters', 'mapping', 'interval_minutes'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'settings' => 'array', 'filters' => 'array', 'mapping' => 'array', 'next_run_at' => 'datetime', 'run_expires_at' => 'datetime', 'last_attempt_at' => 'datetime', 'last_success_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        self::creating(function (self $feed): void {
            $feed->token = bin2hex(random_bytes(32));
        });
        self::updating(function (self $feed): void {
            $previousFormat = $feed->getRawOriginal('format');
            if ($previousFormat !== null && $feed->isDirty('format') && (FeedFormats::isFixed($feed->format) || FeedFormats::isFixed($previousFormat))) {
                throw new LogicException('Create a separate feed for a fixed JSON format.');
            }
            if ($feed->isDirty(['identifier', 'format', 'is_active', 'settings', 'filters', 'mapping'])) {
                $feed->config_version = DB::raw('config_version + 1');
            }
            if ($feed->isDirty('is_active') && ! $feed->is_active && $feed->run_id) {
                $feed->run_id = null;
                $feed->run_expires_at = null;
                $feed->status = $feed->file_path ? 'ready' : 'never_generated';
            }
            if ($feed->isDirty('interval_minutes')) {
                $feed->next_run_at = $feed->interval_minutes ? now() : null;
            }
        });
        self::created(function (self $feed): void {
            if ($feed->interval_minutes) {
                $feed->forceFill(['next_run_at' => now()])->save();
            }
        });
    }

    public function rotateToken(): void
    {
        $this->forceFill(['token' => bin2hex(random_bytes(32))])->save();
    }

    public function getPublicUrlAttribute(): ?string
    {
        return $this->is_active && $this->file_path ? rtrim((string) config('app.url'), '/').'/feeds/'.$this->token : null;
    }
}
