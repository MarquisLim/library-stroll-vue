<?php

namespace App\Http\Controllers;

use App\Models\Artwork;
use App\Models\Collection;
use App\Models\Tag;
use App\Services\Search\LiteralPattern;
use Illuminate\Http\Request;

class GalleryController extends Controller
{
    private const PAGE_SIZE = 20;

    public function index(Request $request)
    {
        $filters = $this->filters($request);

        return inertia('Gallery/GalleryIndex', [
            ...$this->cards($filters, 1),
            'filters' => $filters,
            'collections' => fn () => Collection::choices(),
            'topics' => fn () => $filters['tab'] !== 'tags' ? [] : Tag::select('id', 'name')
                ->whereHas('artworks', fn ($works) => $works->publiclyVisible())
                ->withCount(['artworks' => fn ($works) => $works->publiclyVisible()])
                ->orderByDesc('artworks_count')->orderBy('name')->get(),
        ]);
    }

    public function loadMore(Request $request)
    {
        return response()->json($this->cards($this->filters($request), max(1, $request->integer('page', 1))));
    }

    private function filters(Request $request): array
    {
        $input = $request->validate([
            'category' => 'nullable|string', 'type' => 'nullable|string',
            'ai' => 'nullable|in:0,1', 'sort' => 'nullable|string',
            'tag' => 'nullable|string|max:255', 'q' => 'nullable|string|max:255',
            'tab' => 'nullable|string',
        ]);
        $type = $input['type'] ?? '';

        return [
            'category' => match ($input['category'] ?? $type) {
                'image', 'images' => 'images',
                'video', 'videos' => 'videos',
                default => 'all',
            },
            'ai' => (string) ($input['ai'] ?? ''),
            'sort' => in_array($input['sort'] ?? '', ['views', 'latest'], true) ? $input['sort'] : 'popular',
            'tag' => ($input['tag'] ?? '') === 'all' ? '' : ($input['tag'] ?? ''),
            'q' => $input['q'] ?? '',
            'tab' => in_array($input['tab'] ?? $type, ['tags', 'tag'], true) ? 'tags' : 'artworks',
        ];
    }

    private function cards(array $filters, int $page): array
    {
        $query = Artwork::publiclyVisible()->withCardData()->with('tags:id,name');
        if ($filters['category'] !== 'all') {
            $query->where('type', $filters['category'] === 'images' ? 'image' : 'video');
        }
        if ($filters['ai'] !== '') {
            $query->where('has_ai', $filters['ai'] === '1');
        }
        if ($filters['tag'] !== '') {
            $query->whereHas('tags', fn ($tags) => $tags->where('name', $filters['tag']));
        }
        if ($filters['q'] !== '') {
            $term = LiteralPattern::contains($filters['q']);
            $query->where(fn ($works) => $works->whereRaw("title LIKE ? ESCAPE '!'", [$term])
                ->orWhereHas('tags', fn ($tags) => $tags->whereRaw("name LIKE ? ESCAPE '!'", [$term])));
        }

        $order = match ($filters['sort']) {
            'views' => 'views_count',
            'latest' => 'published_at',
            default => 'likes_count',
        };
        // The tie-breaker keeps equally ranked works on stable page boundaries.
        $works = $query->orderByDesc($order)->orderByDesc('id')
            ->offset(($page - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE + 1)->get();

        return [
            'artworks' => $works->take(self::PAGE_SIZE)->values(),
            'hasMore' => $works->count() > self::PAGE_SIZE,
        ];
    }
}
