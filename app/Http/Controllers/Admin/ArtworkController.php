<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Artwork;
use App\Models\Collection;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Spatie\Permission\Models\Role;
use Illuminate\Support\Facades\Hash;

class ArtworkController extends Controller
{
    public function index(Request $r)
    {
        $q = Artwork::query();

        $filters = \App\Services\ArtworkList::apply($q, $r, 'updated');

        $artworks = $q->with(['media','tags:id,name','aiMetadata', 'collections' => fn ($q) => $q->where('collections.user_id', $r->user()->id)->select('collections.id', 'name')])
            ->withCount('likes')
            ->withoutGlobalScopes()
            ->paginate(20)
            ->withQueryString()
            ->through(fn($a) => [
                'id'            => $a->id,
                'title'         => $a->title,
                'description'   => $a->description,
                'type'          => $a->type,
                'is_adult'      => (bool)$a->is_adult,
                'has_ai'        => (bool)$a->has_ai,
                'is_published'  => (bool)$a->is_published,
                'is_private'    => (bool)$a->is_private,
                'allow_download'=> (bool)$a->allow_download,
                'allow_comments'=> (bool)$a->allow_comments,
                'views_count'   => $a->views_count,
                'likes_count'   => $a->likes_count,
                'tags'          => $a->tags->map->only(['id','name']),
                'collections'   => $a->collections->map->only(['id','name']),
                'tags_short'    => $a->tags->pluck('name')
                    ->pipe(fn($t) => $t->take(2)->implode(', ')
                        .($t->count()>2 ? ' +' . ($t->count()-2) : '')),
                'thumb_url'     => $a->thumb_url,
                'original_url'  => $a->original_url,
                'ai_status'     => $a->aiMetadata?->status,
                'ai_processed_at' => $a->aiMetadata?->processed_at?->toISOString(),
                'ai_indexed_at' => $a->aiMetadata?->indexed_at?->toISOString(),
                'edit_revision' => \App\Services\ArtworkSuggestions::revision($a),
                'draft_version' => (int) $a->draft_version,
                'can_suggest' => $a->user_id === $r->user()->id,
                'updated_date' => $a->updated_at,
            ]);

        $collections = Collection::where('user_id', $r->user()->id)->orderBy('name')
            ->get(['id','name']);

        return Inertia::render('Studio/Manager', [
            'artworks'    => $artworks,
            'filters'     => $filters,
            'collections' => $collections,
            'isAdminView' => true,
        ]);
    }

    public function reindex(Request $request, int $id)
    {
        $artwork = Artwork::withoutGlobalScopes()->findOrFail($id);

        if (! $artwork->indexingEnabled()) {
            return response()->json(['message' => 'Индексация этой работы отложена.'], 422);
        }

        if (! config('ai.enabled')) {
            return response()->json(['message' => 'AI-сервис выключен.'], 422);
        }

        if (! $artwork->is_published) {
            return response()->json(['message' => 'Сначала опубликуйте работу.'], 422);
        }
        if (in_array(config('queue.connections.'.config('queue.default').'.driver'), ['sync', 'null'], true)) {
            return response()->json(['message' => 'Для индексации через панель настройте фоновую очередь Redis или database.'], 422);
        }
        $metadata = $artwork->aiMetadata;
        if ($metadata && in_array($metadata->status, ['pending', 'processing'], true) && $metadata->updated_at->gt(now()->subSeconds(900))) {
            return response()->json(['message' => 'Обработка уже выполняется или ожидает воркер.'], 409);
        }
        if (! app(\App\Services\AiService\ArtworkIndexingService::class)->dispatch($artwork, force: true)) {
            return response()->json(['message' => 'Запрос уже в очереди или работа больше недоступна для индексации.'], 409);
        }

        return response()->json(['message' => 'Запрос на индексацию поставлен в очередь.'], 202);
    }
}
