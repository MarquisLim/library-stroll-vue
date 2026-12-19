<?php

namespace App\Http\Controllers;

use App\Models\Collection;
use App\Models\Artwork;
use App\Models\Tag;
use App\Models\User;
use App\Services\Search\HybridSearchService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SearchController extends Controller
{
    /* --- ajax для модального окна --- */
    public function suggestions(Request $request)
    {
        $q    = trim($request->input('q',''));
        $type = $request->input('type','all');

        if ($q === '') {
            return response()->json(['suggestions' => []]);
        }

        $out = collect();

        /* --- Теги --- */
        if (in_array($type,['all','tag'])) {
            Tag::where('name','like',"%{$q}%")
                ->whereHas('artworks', fn ($works) => $works->publiclyVisible())
                ->take(6)
                ->get()
                ->each(fn($t) => $out->push([
                    'id'   => $t->id,
                    'name' => $t->name,
                    'type' => 'tag',
                ]));
        }

        /* --- Авторы --- */
        if (in_array($type,['all','author'])) {
            User::where('name','like',"%{$q}%")
                ->take(6)
                ->get(['id','name','profile_photo_path'])
                ->each(fn($u) => $out->push([
                    'id'     => $u->id,
                    'name'   => $u->name,
                    'avatar' => $u->profile_photo_url,
                    'type'   => 'author',
                ]));
        }

        /* --- Артворки --- */
        if (in_array($type,['all','artwork'])) {
            Artwork::publiclyVisible()
                ->where('title','like',"%{$q}%")
                ->with('media')
                ->take(6)
                ->get()
                ->each(fn($a) => $out->push([
                    'id'    => $a->id,
                    'name'  => $a->title ?: 'Без названия',
                    'thumb' => $a->thumb_url,
                    'type'  => 'artwork',
                ]));
        }

        return response()->json(['suggestions' => $out->values()]);
    }

    /* --- Поиск ---  */
    public function index(Request $request, HybridSearchService $hybridSearch)
    {
        $q = trim((string) $request->string('q'));
        // Old overlay links used type for both a search tab and a media filter.
        $type = $request->query('type');
        $tab = match ($request->query('tab', $type)) {
            'tag', 'tags' => 'tags',
            'author', 'authors' => 'authors',
            'artwork', 'artworks' => 'artworks',
            default => null,
        };
        $filters = array_filter([
            'type' => in_array($type, ['image', 'video'], true) ? $type : null,
            'tag' => $request->query('tag'),
        ], fn ($value) => is_string($value) && $value !== '');
        $artworks = $q !== ''
            ? $hybridSearch->search($q, $filters, page: max(1, $request->integer('page', 1)), perPage: 60)['artworks']
            : collect();

        /* --- Авторы --- */
        $authors = User::query()
            ->when($q !== '', fn($qB)=>$qB->where('name','like',"%$q%"))
            ->take(60)
            ->get(['id','name','profile_photo_path']);

        /* --- Теги --- */
        $tags = Tag::query()
            ->when($q !== '', fn($qb) => $qb->where('name','like',"%$q%"))
            ->whereHas('artworks', fn ($works) => $works->publiclyVisible())
            ->with(['artworks' => fn ($works) => $works->publiclyVisible()->withCardData()->limit(6)])
            ->withCount(['artworks' => fn ($works) => $works->publiclyVisible()])
            ->orderByDesc('artworks_count')
            ->take(60)
            ->get();

        $recommended = $q === ''
            ? Artwork::publiclyVisible()->withCardData()->inRandomOrder()->take(30)->get()
            : collect();
        $collections = Collection::choices();

        return Inertia::render('Search/Index', compact(
            'q', 'tab', 'artworks', 'authors', 'tags', 'recommended', 'collections'
        ));
    }
}
