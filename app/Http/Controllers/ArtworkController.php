<?php

namespace App\Http\Controllers;

use App\Contracts\AiServiceClient;
use App\Http\Requests\AddArtworkToCollectionsRequest;
use App\Models\Artwork;
use App\Models\ArtworkAiMetadata;
use App\Models\Collection;
use App\Models\Models\Complaint\ComplaintType;
use App\Notifications\ArtworkLiked;
use App\Services\Search\ArtworkEvidence;
use App\Services\Search\LiteralPattern;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class ArtworkController extends Controller
{
    public function show($id)
    {
        $artwork = Artwork::withCardData()->with(['tags', 'provenance'])
            ->where('is_published', true)
            ->withCount('comments')
            ->findOrFail($id);

        $this->authorize('view', $artwork);

        if (Auth::check()) {
            $myChats = Auth::user()
                ->conversations()
                ->with('users')
                ->get()
                ->map(function ($c) {
                    $partner = $c->type === 'dialog'
                        ? $c->users->firstWhere('id', '!=', Auth::id())
                        : null;

                    return [
                        'id'         => $c->id,
                        'title'      => $c->type === 'dialog'
                            ? ($partner->name ?? '—')
                            : ($c->title ?: 'Группа'),
                        'avatar_url' => $c->type === 'dialog'
                            ? ($partner->profile_photo_url ?? '/images/default-avatar.png')
                            : ($c->users->first()?->profile_photo_url ?? '/images/default-avatar.png'),
                        'type'       => $c->type,
                    ];
                });
        } else {
            $myChats = collect();
        }

        $artwork->increment('views_count');
        $author = $artwork->user;
        $collections = Collection::choices();
        $complaintTypes = ComplaintType::select('slug', 'name')->get();
        return Inertia::render('Artworks/ArtworksShow', [
            'artwork' => $artwork,
            'author' => $author,
            'collections' => $collections,
            'myChats' => $myChats,
            'complaintTypes' => $complaintTypes,
        ]);
    }

    public function similar($id, Request $request, ArtworkEvidence $evidence)
    {
        $request->validate(['method' => 'nullable|in:vector,tag,title,popularity',
            'seen' => 'sometimes|array|max:250', 'seen.*' => 'integer|min:1']);
        $method = $request->input('method');
        $seen = array_map('intval', $request->input('seen', []));
        $perPage = max(1, min(50, (int) $request->get('per_page', 12)));
        $page = $seen ? 1 : max(1, (int) $request->get('page', 1));
        $relations = ['tags' => fn ($q) => $q->orderBy('name'), 'aiMetadata', 'media', 'provenance'];
        $art = Artwork::with($relations)->findOrFail($id);
        $this->authorize('view', $art);

        $ids = [];
        if ((! $method || $method === 'vector') && config('ai.enabled') && $evidence->currentVector($art)) {
            try {
                $ids = app(AiServiceClient::class)->similar($art->id, limit: 100)->artworkIds();
            } catch (\Throwable $error) {
                Log::warning('Similarity service unavailable', ['artwork_id' => $art->id]);
            }
            // The source can become private or change while waiting for the service.
            $fresh = Artwork::with($relations)->findOrFail($id);
            $this->authorize('view', $fresh);
            if ($art->aiMetadata->content_hash !== $fresh->aiMetadata?->content_hash || ! $evidence->currentVector($fresh)) {
                $ids = [];
            }
            $art = $fresh;
        }
        abort_if($method === 'vector' && ! $ids, 503);
        $query = Artwork::publiclyVisible()->whereKeyNot($art->id)->whereNotIn('id', $seen)
            ->withCardData()->with($relations);
        if ($ids) {
            $method = 'vector';
            $ranks = array_flip(array_unique($ids));
            $results = $query->whereKey($ids)->where('ai_indexing_enabled', true)->get()
                ->filter(fn ($work) => ! $work->aiMetadata || $evidence->currentVector($work))
                ->sortBy(fn ($work) => $ranks[$work->id])->values()
                ->slice(($page - 1) * $perPage, $perPage + 1);
        } else {
            $tags = $art->tags->modelKeys();
            $fallback = $tags ? 'tag' : (trim($art->title ?? '') !== '' ? 'title' : 'popularity');
            abort_if($method && $method !== $fallback, 409);
            $method = $fallback;
            if ($tags) {
                $query->whereHas('tags', fn ($q) => $q->whereIn('tags.id', $tags));
            } elseif ($method === 'title') {
                $query->whereRaw("LOWER(title) LIKE LOWER(?) ESCAPE '!'", [
                    LiteralPattern::contains($art->title),
                ]);
            }
            $results = $query->orderByDesc('likes_count')->orderBy('id')
                ->skip(($page - 1) * $perPage)->take($perPage + 1)->get();
        }

        $cards = $results->take($perPage)->values()->map(function ($work) use ($art, $evidence, $method) {
            $work->setAttribute('recommendation', $evidence->recommendation($art, $work, $method));

            return $work->unsetRelation('aiMetadata')->unsetRelation('provenance')->unsetRelation('tags');
        });

        return response()->json(['artworks' => $cards, 'hasMore' => $results->count() > $perPage,
            'removed' => $seen ? array_values(array_diff($seen, Artwork::publiclyVisible()->whereKey($seen)->pluck('id')->all())) : []]);
    }

    public function like(Request $request, $id)
    {
        $user = Auth::user();
        $artwork = Artwork::findOrFail($id);
        $this->authorize('view', $artwork);

        $liked = $artwork->likes()->where('user_id', $user->id)->exists();

        if ($liked) {
            $artwork->likes()->where('user_id', $user->id)->delete();
        } else {
            $artwork->likes()->create(['user_id' => $user->id]);
            $artwork->user->notify(new ArtworkLiked($artwork, $user));
        }

        $likesCount = $artwork->likes()->count();

        $likedByUser = $artwork->likes()->where('user_id', $user->id)->exists();

        return response()->json([
            'likes_count' => $likesCount,
            'liked' => $likedByUser
        ]);
    }

    public function collectionSelection(Artwork $artwork)
    {
        $this->authorize('view', $artwork);

        return response()->json([
            'collections' => Collection::choices(),
            'in_collections' => $artwork->in_collections,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function addToCollection(AddArtworkToCollectionsRequest $request, $id)
    {
        $selectedIds = array_map('intval', $request->validated('collections'));
        $artwork = DB::transaction(function () use ($id, $selectedIds, $request) {
            $artwork = Artwork::lockForUpdate()->findOrFail($id);
            $this->authorize('view', $artwork);

            \App\Services\CollectionMembership::sync($artwork, $request->user(), $selectedIds);

            return $artwork;
        });

        return response()->json([
            'message' => 'Added to collection',
            'in_collections' => $artwork->collections()
                ->where('user_id', $request->user()->id)
                ->pluck('collections.id'),
        ]);
    }

    public function authorWorks(Request $request, $id)
    {
        $page = $request->page ?? 1;
        $perPage = $request->per_page ?? 12;
        $excludeArtworkId = $request->exclude_artwork_id;

        $query = Artwork::publiclyVisible()->where('user_id', $id);

        if ($excludeArtworkId) {
            $query->where('id', '!=', $excludeArtworkId);
        }

        $artworks = $query
            ->withCardData()
            ->orderBy('created_at', 'desc')
            ->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->get();

        return response()->json(['artworks' => $artworks]);
    }
}
