<?php

namespace App\Http\Controllers;

use App\Models\Artwork;
use App\Models\Collection;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;

class HomeController extends Controller
{
    /* ---Главная страница--- */
    public function index()
    {
        // Cache only scalar IDs. Reload visibility and personal state on every visit.
        $recentIds = Cache::remember('home:recentArtworkIds:v1', 300, fn () => Artwork::publiclyVisible()
            ->orderByDesc('published_at')
            ->take(20)
            ->pluck('id')
            ->all());

        $recentArtworks = Artwork::publiclyVisible()
            ->whereIn('id', $recentIds)
            ->withCardData()
            ->orderByDesc('published_at')
            ->get();

        $collections = Collection::choices();

        return Inertia::render('Home', [
            'recentArtworks' => $recentArtworks,
            'collections' => $collections,
        ]);
    }
}
