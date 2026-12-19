<?php

namespace App\Services;

use App\Models\Artwork;
use App\Models\Collection;
use App\Models\CollectionProposal;
use App\Models\User;
use App\Services\Search\ProposalService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

final class CollectionConfirmation
{
    public function __construct(private ProposalService $proposals) {}

    public function preview(CollectionProposal $proposal, User $owner, array $input, bool $lock = false): array
    {
        $target = isset($input['target']) ? Collection::where('user_id', $owner->id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($input['target']) : null;
        $links = $target ? DB::table('artwork_collection')->where('collection_id', $target->id)
            ->orderBy('artwork_id')->when($lock, fn ($q) => $q->lockForUpdate())->pluck('position', 'artwork_id')->all() : [];
        $cards = $this->proposals->current($proposal, $owner);
        $groups = ['new' => [], 'existing' => [], 'unavailable' => []];
        foreach ($proposal->selection as $i => $id) {
            if (! isset($cards[$id]) || $cards[$id]['state'] !== 'confirmed') {
                $groups['unavailable'][] = $i + 1;
            } else {
                $groups[array_key_exists($id, $links) ? 'existing' : 'new'][] = Arr::only($cards[$id], ['artwork_id', 'title']);
            }
        }
        $fields = Arr::only($proposal->editor ?? [], ['name', 'description', 'tags']);
        $changes = $target ? Arr::only($fields, $input['fields'] ?? []) : $fields;
        if (! $target || in_array('is_private', $input['fields'] ?? [], true)) {
            $changes['is_private'] = $input['private'];
        }
        // MySQL reorders JSON keys on disk. Keep the preview stable across reloads.
        ksort($changes);
        $current = $target?->only('id', 'name', 'description', 'tags', 'is_private', 'updated_at');
        $token = hash('sha256', json_encode([$proposal->id, $proposal->version, $current, $links, $changes, $groups], JSON_THROW_ON_ERROR));

        return $groups + ['token' => $token, 'current' => $current, 'changes' => $changes, 'version' => $proposal->version];
    }

    public function confirm(User $owner, string $id, array $input): array
    {
        $hash = hash('sha256', json_encode([$id, $input['version'], $input['target'] ?? null,
            $input['private'], $input['fields'] ?? [], $input['token']], JSON_THROW_ON_ERROR));
        $receipt = fn () => DB::table('collection_confirmations')->where('user_id', $owner->id)->where('request_key', $input['key']);
        $replay = static function ($row) use ($hash) {
            abort_unless(hash_equals($row->payload_hash, $hash), 409, 'Confirmation key already used.');

            return ['collection_id' => $row->collection_id];
        };
        if ($row = $receipt()->first()) {
            return $replay($row);
        }
        $draft = CollectionProposal::owned($owner, $id);
        $initial = $this->preview($draft, $owner, $input);

        return DB::transaction(function () use ($owner, $id, $input, $hash, $receipt, $replay, $initial) {
            $draft = CollectionProposal::owned($owner, $id, true);
            $ids = $draft->selection;
            // Take locking reads before the first consistent read on MySQL REPEATABLE READ.
            $authors = Artwork::withoutGlobalScopes()->whereKey($ids)->orderBy('id')->lockForUpdate()->pluck('user_id');
            DB::table('users')->whereIn('id', $authors->push($owner->id))->orderBy('id')->lockForUpdate()->get(['id']);
            if ($row = $receipt()->lockForUpdate()->first()) {
                return $replay($row);
            }
            DB::table('media')->where('model_type', (new Artwork)->getMorphClass())->whereIn('model_id', $ids)
                ->orderBy('id')->lockForUpdate()->get(['id']);
            foreach (['artwork_ai_metadata', 'artwork_imports', 'artwork_tag'] as $table) {
                DB::table($table)->whereIn('artwork_id', $ids)->orderBy('artwork_id')->lockForUpdate()->get(['artwork_id']);
            }
            $preview = $this->preview($draft, $owner, $input, true);
            if (! $ids || isset($draft->editor['saved_id']) || $draft->version !== (int) $input['version']
                || $preview['unavailable'] || $initial['token'] !== $input['token'] || $preview['token'] !== $input['token']) {
                return ['conflict' => true, 'preview' => $preview, 'proposal' => $this->proposals->present($draft, $owner)];
            }
            $changes = $preview['changes'];
            if (! isset($input['target']) || array_key_exists('name', $changes)) {
                abort_if(blank($changes['name'] ?? null), 422, 'A name is required.');
            }
            if (isset($input['target'])) {
                $collection = Collection::where('user_id', $owner->id)->findOrFail($input['target']);
                $collection->update($changes);
            } else {
                $collection = Collection::create(['user_id' => $owner->id, ...$changes]);
            }
            CollectionMembership::append($collection->id, array_column($preview['new'], 'artwork_id'));
            DB::table('collection_confirmations')->insert([
                'user_id' => $owner->id, 'request_key' => $input['key'], 'payload_hash' => $hash,
                'collection_id' => $collection->id, 'created_at' => now(),
            ]);
            $draft->update(['editor' => [...$draft->editor, 'saved_id' => $collection->id], 'version' => $draft->version + 1]);

            return ['collection_id' => $collection->id];
        }, 3);
    }
}
