<?php

namespace App\Console\Commands;

use App\Models\ArtworkAiMetadata;
use App\Models\ArtworkImport;
use App\Services\AiService\ArtworkIndexInspectionService;
use App\Services\AiService\ArtworkIndexingService;
use App\Services\DemoContent\ExpandedCorpusManifest;
use App\Services\DemoContent\Manifest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class DemoExpandedIndexCommand extends Command
{
    protected $signature = 'demo:expanded-index {manifest} {--approval-sha256=} {--enqueue} {--retry-errors} {--check-points} {--take=50}';

    protected $description = 'Verify or queue only image IDs recorded by the approved expansion import';

    public function handle(ExpandedCorpusManifest $corpus, Manifest $manifests, ArtworkIndexingService $indexing,
        ArtworkIndexInspectionService $inspection): int
    {
        if (! app()->environment(['local', 'testing'])) {
            return self::FAILURE;
        }
        $take = filter_var($this->option('take'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
        if ($take === false || ($this->option('enqueue') && (! config('ai.enabled') || config('queue.default') !== 'redis'))) {
            $this->error('Expected an enqueue limit of 1–200 and Redis AI queue for enqueueing.');

            return self::INVALID;
        }
        $digest = strtolower((string) $this->option('approval-sha256'));
        try {
            $entries = $corpus->approved($this->argument('manifest'), $digest, ExpandedCorpusManifest::IMAGE);
            $path = $manifests->path(ExpandedCorpusManifest::SEED, ExpandedCorpusManifest::IMAGE);
            $checkpoint = is_file($path) ? json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) : null;
            if (($checkpoint['approved_sha256'] ?? null) !== $digest) {
                throw new InvalidArgumentException('No matching import checkpoint.');
            }
        } catch (InvalidArgumentException|\JsonException|\TypeError $error) {
            $this->error($error->getMessage());

            return self::INVALID;
        }

        $counts = ['not_imported' => 0];
        $queued = 0;
        $attempted = 0;
        $invalid = 0;
        foreach ($entries as $key => $entry) {
            $row = $checkpoint['entries'][$key] ?? null;
            if (($row['status'] ?? null) !== 'imported') {
                $counts['not_imported']++;
                continue;
            }
            $item = $entry['item'];
            $record = ArtworkImport::with(['artwork.media', 'artwork.aiMetadata'])->where('source', $item['source'])
                ->where('external_id', $item['external_id'])->where('artwork_id', $row['artwork_id'])->first();
            $work = $record?->artwork;
            $original = $work?->getFirstMedia('artworks');
            if (! $record || ! $work?->is_demo || $work->type !== 'image' || ! $work->is_published || $work->is_private || $work->is_blocked
                || ! $work->user()->where('is_blocked', false)->exists() || $record->license !== $item['license']
                || ! $record->is_demo || ($record->metadata['dataset_seed'] ?? null) !== ExpandedCorpusManifest::SEED
                || ($record->metadata['dataset_preset'] ?? null) !== ExpandedCorpusManifest::IMAGE
                || ! $original || ! is_file($original->getPath()) || $record->media_sha256 !== $entry['sha256']
                || ! hash_equals($entry['sha256'], hash_file('sha256', $original->getPath()))) {
                $invalid++;
                continue;
            }
            $meta = $work->aiMetadata;
            $revision = $indexing->contentHash($work, useWritePdo: true);
            $status = $meta?->status ?? 'not_queued';
            if ($meta?->isIndexed()) {
                $status = $meta->content_hash !== $revision || $meta->source_media_uuid !== $original->uuid ? 'stale'
                    : ($meta->vision_model ? 'indexed' : 'text_fallback');
                if ($this->option('check-points') && $status !== 'stale') {
                    $point = $inspection->inspect($work->id);
                    if (in_array($point['group'], ['C', 'D'], true)) {
                        $status = 'point_mismatch';
                    } elseif (! in_array($point['group'], ['A', 'B'], true)) {
                        $counts['point_unverified'] = ($counts['point_unverified'] ?? 0) + 1;
                        continue;
                    }
                }
            }
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            $canQueue = $status === 'not_queued' || ($this->option('retry-errors')
                && in_array($status, ['stale', 'point_mismatch', ArtworkAiMetadata::STATUS_FAILED], true));
            if (! $this->option('enqueue') || ! $canQueue || $attempted >= $take) {
                continue;
            }
            $attempted++;
            $ok = DB::transaction(function () use ($work, $indexing, $status, $revision): bool {
                $current = $work->newQuery()->lockForUpdate()->find($work->id);
                if (! $current || ! $current->is_demo || ! $current->is_published || $current->is_private
                    || $current->is_blocked || ! $current->user()->where('is_blocked', false)->exists()
                    || $indexing->contentHash($current, useWritePdo: true) !== $revision) {
                    return false;
                }
                if (! $current->indexingEnabled()) {
                    $current->forceFill(['ai_indexing_enabled' => true])->saveQuietly();
                }

                return $indexing->dispatch($current, force: $status === 'point_mismatch');
            });
            $queued += (int) $ok;
        }
        $this->line(json_encode(['statuses' => $counts, 'invalid_or_changed' => $invalid,
            'enqueue_attempts' => $attempted, 'enqueue_registered' => $queued], JSON_THROW_ON_ERROR));

        return $invalid || isset($counts['point_unverified']) ? self::FAILURE : self::SUCCESS;
    }
}
