<?php

namespace App\Console\Commands;

use App\Models\AssistantConversation;
use App\Models\CollectionProposal;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class AiPruneAssistantCommand extends Command
{
    protected $signature = 'ai:prune-assistant {--limit=100 : Maximum rows per enabled category (1..500)}
        {--apply : Delete the selected records according to the configured retention policy}';

    protected $description = 'Preview or apply retention for inactive conversations and expired collection proposals';

    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        if (! $limit) {
            $this->error('Limit must be between 1 and 500.');

            return self::INVALID;
        }
        $days = config('ai.assistant_history.retention_days');
        $this->info($this->option('apply') ? 'Applying retention.' : 'Preview only. No records will be deleted.');
        if ($days > 0) {
            $this->batch(AssistantConversation::where('updated_at', '<', now()->subDays($days)), 'updated_at', $limit, 'conversations');
        } else {
            $this->line('Conversation retention disabled.');
        }
        if (config('ai.prune_expired_proposals')) {
            $this->batch(CollectionProposal::where('expires_at', '<', now()), 'expires_at', $limit, 'expired proposals');
        } else {
            $this->line('Proposal pruning disabled.');
        }

        return self::SUCCESS;
    }

    private function batch(Builder $eligible, string $column, int $limit, string $label): void
    {
        $ids = (clone $eligible)->oldest($column)->oldest('id')->limit($limit)->pluck('id');
        // Recheck the original cutoff in DELETE so a new turn between both queries wins.
        $count = $this->option('apply') ? $eligible->whereKey($ids->all())->delete() : $ids->count();
        $this->line("{$count} {$label}.");
    }
}
