<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiProcessingRun extends Model
{
    public const CLEANUP_REPLAY_LIMIT = 3;

    public const CLEANUP_GRACE_MINUTES = 30;

    protected $fillable = [
        'artwork_id',
        'operation',
        'status',
        'request_id',
        'model',
        'parameters',
        'latency_ms',
        'error',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'latency_ms' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function artwork(): BelongsTo
    {
        return $this->belongsTo(Artwork::class);
    }

    public static function publicationCleanups(): Builder
    {
        return self::where('operation', 'delete_index')
            ->where('parameters->stage', 'publication_cleanup');
    }

    public static function outstandingCleanups(): Builder
    {
        return self::publicationCleanups()->whereIn('status', ['pending', 'failed']);
    }

    public static function dueCleanups(): Builder
    {
        return self::outstandingCleanups()
            ->where('updated_at', '<=', now()->subMinutes(self::CLEANUP_GRACE_MINUTES))
            ->where(fn ($query) => $query->whereNull('parameters->replays')
                ->orWhere('parameters->replays', '<', self::CLEANUP_REPLAY_LIMIT));
    }

    public static function latestPublicationCleanup(int $artworkId): ?self
    {
        return self::publicationCleanups()
            ->where('parameters->deleted_artwork_id', $artworkId)
            ->latest('id')->first();
    }
}
