<?php

namespace App\Actions\Artwork;

use App\Models\Artwork;
use App\Services\CollectionMembership;
use App\Models\Tag;
use App\Models\User;
use App\Services\AiService\ArtworkIndexVisibility;
use Illuminate\Support\Facades\DB;

class UpdateArtwork
{
    public function handle(Artwork $artwork, User $actor, array $data): Artwork
    {
        return DB::transaction(function () use ($artwork, $actor, $data) {
            $artwork = Artwork::withoutGlobalScopes()->lockForUpdate()->findOrFail($artwork->id);
            if (isset($data['edit_revision'])) {
                abort_unless(\App\Services\ArtworkSuggestions::revision($artwork) === $data['edit_revision'],
                    409, 'Текст или файл изменились. Скопируйте свои правки перед обновлением страницы.');
            }
            if (($data['draft_only'] ?? false) || isset($data['draft_version'])) {
                $artwork->checkDraftVersion($data['draft_version'] ?? null);
            }
            if (! $artwork->is_published) {
                $artwork->draft_version++;
            }
            $fields = [
                'title',
                'description',
                'is_adult',
                'has_ai',
                'is_private',
                'allow_download',
                'allow_comments',
            ];

            $artwork->fill(collect($data)->only($fields)->all());
            $reindex = $artwork->isDirty(['title', 'description', 'has_ai']);
            $artwork->save();

            if (array_key_exists('tags', $data)) {
                $tagIds = collect($data['tags'])
                    ->map(fn ($name) => trim($name))
                    ->filter()
                    ->unique(fn ($name) => mb_strtolower($name))
                    ->map(fn ($name) => Tag::firstOrCreate(['name' => $name])->id)
                    ->all();

                $changes = $artwork->tags()->sync($tagIds);
                $reindex = $reindex || $changes['attached'] || $changes['detached'];
            }

            if (array_key_exists('collections', $data)) {
                CollectionMembership::sync($artwork, $actor, $data['collections']);
            }

            $artwork->load(['media', 'tags', 'collections' => fn ($q) => $q->where('collections.user_id', $actor->id)]);

            if ($reindex && $artwork->is_published && config('ai.enabled') && config('ai.auto_reindex_on_update')
                && ! $artwork->wasChanged('is_private')) {
                app(ArtworkIndexVisibility::class)->indexAfterCommit($artwork);
            }
            if (isset($data['edit_revision'])) {
                $artwork->setAttribute('edit_revision', \App\Services\ArtworkSuggestions::revision($artwork));
            }

            return $artwork;
        });
    }
}
