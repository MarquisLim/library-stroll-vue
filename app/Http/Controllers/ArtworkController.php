<?php

namespace App\Http\Controllers;

use App\Contracts\AiServiceClient;
use App\Http\Requests\AddArtworkToCollectionsRequest;
use App\Models\Artwork;
use App\Models\ArtworkAiMetadata;
use App\Models\Collection;
use App\Models\Models\Complaint\ComplaintType;
use App\Notifications\ArtworkLiked;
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

    public function similar($id, Request $request)
    {
        $page = max(1, (int) $request->get('page', 1));
        $perPage = max(1, min(50, (int) $request->get('per_page', 12)));

        $art = Artwork::with('tags')->findOrFail($id);
        $this->authorize('view', $art);

        $similar = $this->semanticSimilar($art, $perPage, $page);

        if ($similar === null) {
            $similar = $this->tagBasedSimilar($art, $perPage, $page);
        }

        return response()->json([
            'artworks' => $similar['artworks'],
            'hasMore' => $similar['hasMore'],
        ]);
    }

    private function semanticSimilar(Artwork $art, int $perPage, int $page): ?array
    {
        if (! config('ai.enabled')) {
            return null;
        }

        $metadata = $art->aiMetadata;
        if (! $metadata || ! $metadata->isIndexed()) {
            return null;
        }

        try {
            $aiClient = app(AiServiceClient::class);
            $result = $aiClient->similar($art->id, limit: 100);
            $candidateIds = $result->artworkIds();

            if (empty($candidateIds)) {
                return null;
            }

            $artworks = Artwork::publiclyVisible()
                ->whereIn('id', $candidateIds)
                ->where('id', '!=', $art->id)
                ->withCardData()
                ->get()
                ->sortBy(function ($artwork) use ($candidateIds) {
                    return array_search($artwork->id, $candidateIds);
                })
                ->values();

            return [
                'artworks' => $artworks->forPage($page, $perPage)->values(),
                'hasMore' => $artworks->count() > $page * $perPage,
            ];
        } catch (\Throwable $e) {
            Log::warning('Semantic similar failed, falling back to tag-based.', [
                'artwork_id' => $art->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function tagBasedSimilar(Artwork $art, int $perPage, int $page): array
    {
        $tagIds = $art->tags->pluck('id');

        $query = Artwork::publiclyVisible()
            ->where('id', '!=', $art->id)
            ->when($tagIds->count(), fn ($q) => $q->whereHas('tags', fn ($t) => $t->whereIn('tags.id', $tagIds)))
            ->when(! $tagIds->count() && $art->title,
                fn ($q) => $q->where('title', 'like', '%' . $art->title . '%'))
            ->withCardData()
            ->orderBy('likes_count', 'desc');

        $total = $query->count();
        $artworks = $query->skip(($page - 1) * $perPage)
            ->take($perPage)->get();

        return [
            'artworks' => $artworks,
            'hasMore' => $page * $perPage < $total,
        ];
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

            // Replace only the viewer's selection. Preserve unchanged pivot rows.
            $owned = Collection::where('user_id', $request->user()->id)->lockForUpdate()->pluck('id');
            abort_if(array_diff($selectedIds, $owned->all()), 422);
            $artwork->collections()->detach($owned->diff($selectedIds));
            $artwork->collections()->syncWithoutDetaching($selectedIds);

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
