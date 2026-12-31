<?php

namespace App\Console\Commands;

use App\Models\AiProcessingRun;
use App\Services\AiService\ArtworkIndexVisibility;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AiReplayCleanupsCommand extends Command
{
    protected $signature = 'ai:replay-cleanups {--limit=25 : Maximum records to inspect (1..100)}
        {--apply : Reserve and enqueue due publication cleanups}';

    protected $description = 'Preview or retry overdue index removals from the publication journal';

    public function handle(ArtworkIndexVisibility $visibility): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if (! $limit) {
            $this->error('Limit must be between 1 and 100.');

            return self::INVALID;
        }
        $apply = $this->option('apply');
        if ($apply && ! config('ai.enabled')) {
            $this->error('AI service is disabled.');

            return self::FAILURE;
        }

        $batch = AiProcessingRun::dueCleanups()->oldest('updated_at')->oldest('id')->limit($limit)->get();
        $queued = $errors = 0;
        foreach ($batch as $run) {
            $id = $run->parameters['deleted_artwork_id'] ?? null;
            $valid = is_int($id) && $id > 0 && ($run->artwork_id === null || $run->artwork_id === $id);
            $this->line("Intent #{$run->id}, {$run->status}, artwork ".($valid ? "#{$id}" : 'invalid'));
            if (! $apply) {
                continue;
            }

            // Commit the reservation before pushing. A crash leaves a bounded, retryable record.
            $reserved = DB::transaction(function () use ($run, $valid) {
                $current = AiProcessingRun::dueCleanups()->lockForUpdate()->find($run->id);
                if (! $current || $current->parameters !== $run->parameters || $current->artwork_id !== $run->artwork_id) {
                    return false;
                }
                $current->update(['parameters' => [
                    ...$current->parameters,
                    'replays' => $valid ? ($current->parameters['replays'] ?? 0) + 1 : AiProcessingRun::CLEANUP_REPLAY_LIMIT,
                ]]);

                return true;
            }, attempts: 3);
            if (! $reserved) {
                continue;
            }
            if (! $valid) {
                $errors++;
                continue;
            }
            try {
                $visibility->enqueueRemoval($id, $run->id);
                $queued++;
            } catch (Throwable $error) {
                $errors++;
                Log::warning('Publication cleanup replay failed.', ['intent_id' => $run->id, 'exception_type' => $error::class]);
                $this->warn("Could not queue intent #{$run->id}.");
            }
        }
        $this->info(($apply ? 'Replay' : 'Preview').": {$batch->count()} candidates, {$queued} queued, {$errors} errors.");

        return $errors ? self::FAILURE : self::SUCCESS;
    }
}
