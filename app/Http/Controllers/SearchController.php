<?php

namespace App\Http\Controllers;

use App\Models\Artwork;
use App\Models\Collection;
use App\Models\Tag;
use App\Models\User;
use App\Services\Search\HybridSearchService;
use App\Services\Search\LiteralPattern;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SearchController extends Controller
{
    private const PAGE_SIZE = 24;

    public function suggestions(Request $request)
    {
        $input = $request->validate([
            'q' => 'nullable|string|max:255',
            'type' => 'nullable|string|in:all,tag,author,artwork',
        ]);
        $q = trim($input['q'] ?? '');
        $type = $input['type'] ?? 'all';

        if ($q === '') {
            return response()->json(['suggestions' => []]);
        }

        $out = collect();
        $term = LiteralPattern::contains($q);

        /* --- Теги --- */
        if (in_array($type,['all','tag'])) {
            Tag::whereRaw("name LIKE ? ESCAPE '!'", [$term])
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
            User::whereRaw("name LIKE ? ESCAPE '!'", [$term])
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
                ->whereRaw("title LIKE ? ESCAPE '!'", [$term])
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
        $input = $request->validate([
            'q' => 'nullable|string|max:255',
            'tag' => 'nullable|string|max:255',
            'page' => 'nullable|integer|min:1|max:10000',
        ]);
        $q = trim($input['q'] ?? '');
        $page = (int) ($input['page'] ?? 1);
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
        // Inertia can request just the selected tab. Share one ranking per full request.
        $results = static function () use ($hybridSearch, $q, $filters, $page) {
            static $result;

            return $result ??= $q === ''
                ? ['artworks' => collect(), 'total' => 0]
                : $hybridSearch->search($q, $filters, page: $page, perPage: self::PAGE_SIZE);
        };
        $term = LiteralPattern::contains($q);

        return Inertia::render('Search/Index', [
            'q' => $q,
            'tab' => $tab,
            'artworks' => fn () => $results()['artworks'],
            'pagination' => fn () => [
                'page' => $page,
                'perPage' => self::PAGE_SIZE,
                'total' => $results()['total'] ?? count($results()['artworks']),
            ],
            'authors' => fn () => User::query()
                ->when($q !== '', fn ($users) => $users->whereRaw("name LIKE ? ESCAPE '!'", [$term]))
                ->orderBy('name')->orderBy('id')->take(60)
                ->get(['id', 'name', 'profile_photo_path']),
            'tags' => fn () => Tag::query()
                ->when($q !== '', fn ($tags) => $tags->whereRaw("name LIKE ? ESCAPE '!'", [$term]))
                ->whereHas('artworks', fn ($works) => $works->publiclyVisible())
                ->with(['artworks' => fn ($works) => $works->publiclyVisible()->withCardData()->orderByDesc('artworks.id')->limit(6)])
                ->withCount(['artworks' => fn ($works) => $works->publiclyVisible()])
                ->orderByDesc('artworks_count')->orderBy('id')->take(60)->get(),
            'recommended' => fn () => $q === ''
                ? Artwork::publiclyVisible()->withCardData()->inRandomOrder()->take(30)->get()
                : collect(),
            'collections' => fn () => Collection::choices(),
        ]);
    }
}
