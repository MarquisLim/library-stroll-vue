<?php

namespace App\Http\Controllers;

use App\Models\Artwork;
use App\Models\Collection;
use App\Models\Models\Complaint\ComplaintType;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

class ProfileController extends Controller
{
    /* --- Профиль пользователя --- */
    public function show(User $user)
    {
        $userId = Auth::id();
        $isOwner = $userId === $user->id;

        $artworks = Artwork::where('user_id', $user->id)
            ->when(!$isOwner, function ($query) {
                $query->where('is_published', '!=', 0)
                    ->where('is_private', false);
            })
            ->withCardData()
            ->get();

        $collections = Collection::where('user_id', $user->id)
            ->when(!$isOwner, function ($query) {
                $query->where('is_private', false);
            })
            ->withCount(['artworks' => fn ($q) => $q->visibleToViewer()])
            ->with(['artworks' => fn ($q) => $q->visibleToViewer()->withCardData()->limit(3)])
            ->get();

        $userCollections = Collection::choices();
        $complaintTypes = ComplaintType::select('slug', 'name')->get();


        return inertia('Profile/ProfileShow', [
            'profileUser' => $user->only('id', 'name', 'profile_photo_url', 'created_at', 'description'),
            'artworks' => $artworks,
            'collections' => $collections,
            'isOwner' => $isOwner,
            'userCollections' => $userCollections,
            'complaintTypes' => $complaintTypes,
        ]);
    }

    /* --- Список лайков --- */
    public function likes(User $user)
    {
        $likedArtworks = Artwork::publiclyVisible()->whereHas('likes', function($q) use ($user) {
            $q->where('user_id', $user->id);
        })
            ->withCardData()
            ->get();

        return response()->json($likedArtworks);
    }

}
