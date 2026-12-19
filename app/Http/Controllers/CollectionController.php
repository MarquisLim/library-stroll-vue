<?php

namespace App\Http\Controllers;

use App\Models\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CollectionController extends Controller
{
    public function show(Collection $collection)
    {
        $userId  = Auth::id();
        $isOwner = $userId === $collection->user_id;

        if ($collection->is_private && ! $isOwner) {
            abort(403, 'У вас нет доступа к этой коллекции');
        }

        $collection->load([
            'user',
            // Owning a collection does not grant access to other authors' hidden works.
            'artworks' => fn ($query) => $query->visibleToViewer()->withCardData(),
        ]);

        $userCollections = Collection::choices();

        return inertia('Collections/Show', [
            'collection' => [
                'id'              => $collection->id,
                'name'            => $collection->name,
                'description'     => $collection->description,
                'tags'            => $collection->tags ?? [],
                'created_at'      => $collection->created_at,
                'artworks_count'  => $collection->artworks->count(),
            ],
            'author'          => $collection->user->only('id','name','profile_photo_url'),
            'artworks'        => $collection->artworks,
            'userCollections' => $userCollections,
        ]);
    }

    public function getCollectionsWithMedia(Request $request)
    {
        $collections = Collection::where('user_id', $request->user()->id)
            ->with(['artworks' => fn ($q) => $q->publiclyVisible()->with('media')->limit(1)])
            ->get()
            ->map(fn ($collection) => [
                ...$collection->only('id', 'name', 'is_private'),
                'image' => $collection->artworks->first()?->thumb_url,
            ]);

        return response()->json($collections);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'is_private' => 'boolean'
        ]);

        $data['user_id'] = Auth::id();
        $collection = Collection::create($data);

        $collection->setRelation('artworks', collect([]));
        $collection->artworks_count = 0;

        return response()->json(['collection' => $collection]);
    }

    public function update(Request $request, $id)
    {
        $collection = Collection::findOrFail($id);

        if ($collection->user_id !== Auth::id()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'is_private' => 'boolean',
        ]);

        $collection->update($data);

        $collection->load(['artworks' => function($q) {
            $q->publiclyVisible()->with('media');
        }]);

        return response()->json([
            'message' => 'Коллекция обновлена',
            'collection' => $collection,
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $collection = Collection::findOrFail($id);

        if ($collection->user_id !== Auth::id()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $collection->delete();

        return response()->json(['message' => 'Коллекция удалена']);
    }


}
