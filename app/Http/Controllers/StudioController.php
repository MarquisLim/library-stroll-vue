<?php

namespace App\Http\Controllers;

use App\Actions\Artwork\DeleteArtwork;
use App\Actions\Artwork\ReplaceMedia;
use App\Actions\Artwork\UpdateArtwork;
use App\Http\Requests\UploadArtworkRequest;
use App\Http\Requests\UpdateArtworkRequest;
use App\Jobs\AnalyzeAndIndexArtworkJob;
use App\Jobs\ProcessVideoPreviewJob;
use App\Models\Artwork;
use App\Models\ArtworkAiMetadata;
use App\Models\Collection;
use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class StudioController extends Controller
{
    /* --- Данные --- */
    public function initialData()
    {
        $drafts = Artwork::where('user_id',Auth::id())
            ->where('is_published',false)
            ->with(['media', 'tags', 'collections' => fn ($q) => $q->where('collections.user_id', Auth::id())])
            ->orderBy('order_column')
            ->get();

        $collections = Collection::where('user_id', Auth::id())
            ->with(['artworks' => function ($q) {
                $q->publiclyVisible()->withCardData()->limit(1);
            }])
            ->get();

        return ['drafts' => $drafts, 'collections' => $collections];
    }

    /* --- Главная страница Студии --- */
    public function index()
    {
        return inertia('Studio/StudioIndex', $this->initialData());
    }

    /* --- Пустой черновик --- */
    public function createEmptyDraft(Request $request)
    {
        $artwork = new Artwork();
        $artwork->user_id = Auth::id();
        $artwork->is_published = false;
        $artwork->save();

        return response()->json([
            'message'=>'Пустой черновик создан',
            'artwork'=>$artwork->load(['media', 'tags', 'collections' => fn ($q) => $q->where('collections.user_id', Auth::id())])
        ]);
    }

    /* --- Загрузка файла --- */
    public function uploadFile(UploadArtworkRequest $request, ReplaceMedia $replacement)
    {
        $artwork = DB::transaction(function () use ($request, $replacement) {
            if ($request->filled('draftId')) {
                $artwork = Artwork::where('user_id', $request->user()->id)
                    ->lockForUpdate()->findOrFail($request->integer('draftId'));
                $this->authorize('update', $artwork);
                abort_if($artwork->is_published, 422, 'Медиа опубликованной работы нельзя заменить этим маршрутом');
                $artwork->checkDraftVersion($request->validated('draft_version'));
            } else {
                $artwork = Artwork::create([
                    'user_id' => $request->user()->id,
                    'is_published' => false,
                    'allow_comments' => true,
                ]);
            }

            $file = $request->file('file');
            $artwork->type = explode('/', $file->getMimeType())[0];
            $artwork->draft_version = (int) $artwork->draft_version + 1;
            $artwork->save();
            try {
                $media = $replacement->handle($artwork, $file);
            } catch (\Throwable $error) {
                report($error);
                abort(503, 'Не удалось записать файл. Повторите загрузку.');
            }
            if ($artwork->type === 'video') {
                ProcessVideoPreviewJob::dispatch($media)->afterCommit();
            }

            return $artwork;
        });

        return response()->json([
            'message' => 'Файл загружен',
            'artwork' => $artwork->load(['media', 'tags', 'collections' => fn ($q) => $q->where('collections.user_id', Auth::id())]),
        ]);
    }

    /* --- Обновления черновика --- */
    public function updateDraft(
        UpdateArtworkRequest $request,
        $id,
        UpdateArtwork $updateArtwork
    )
    {
        $artwork = $this->findManageableArtwork($id, $request->user());
        $this->authorize('update', $artwork);

        $artwork = $updateArtwork->handle($artwork, $request->user(), $request->validated());

        return response()->json(['message' => 'Работа обновлена', 'artwork' => $artwork]);
    }

    public function suggestions(Request $request, int $artwork, \App\Services\ArtworkSuggestions $suggestions)
    {
        $work = Artwork::where('user_id', $request->user()->id)->with(['media', 'tags', 'aiMetadata'])->findOrFail($artwork);
        $this->authorize('update', $work);
        if (! $work->is_published) {
            $work->checkDraftVersion($request->integer('draft_version', -1));
        }
        if ($request->filled('revision')) {
            abort_unless($request->input('revision') === $suggestions::revision($work), 409, 'Работа изменилась в другой вкладке.');
        }

        return response()->json($suggestions->forAuthor($work))->header('Cache-Control', 'private, no-store');
    }

    public function updateArtwork(
        UpdateArtworkRequest $request,
        $artwork,
        UpdateArtwork $updateArtwork
    ) {
        $artwork = $this->findManageableArtwork($artwork, $request->user());
        $this->authorize('update', $artwork);

        $artwork = $updateArtwork->handle($artwork, $request->user(), $request->validated());

        return response()->json(['message' => 'Работа обновлена', 'artwork' => $artwork]);
    }

    /* --- Публикация --- */
    public function publish(Request $request, $id)
    {
        $user = Auth::user();

        $version = $request->validate(['draft_version' => 'sometimes|integer|min:0'])['draft_version'] ?? null;

        return DB::transaction(function () use ($user, $id, $version) {
            $art = Artwork::when(! $user->hasAnyRole(['Admin', 'SuperAdmin']), function ($q) use ($user) {
                $q->where('user_id', $user->id);
            })->lockForUpdate()->findOrFail($id);
            $this->authorize('update', $art);

            if ($art->is_published) {
                return response()->json(['message' => 'Работа уже опубликована']);
            }
            $art->checkDraftVersion($version);

            if (! $art->getFirstMediaUrl('artworks')) {
                return response()->json(['error' => 'Сначала загрузите файл'], 422);
            }

            if (trim($art->title) === '') {
                return response()->json(['error' => 'Добавьте название'], 422);
            }

            $art->update(['is_published' => true, 'published_at' => now()]);

            return response()->json(['message' => 'Арт опубликован']);
        });
    }

    /* --- Удаление черновика --- */
    public function destroyDraft(Request $request, $id, DeleteArtwork $deleteArtwork)
    {
        $artwork = $this->findManageableArtwork($id, Auth::user());
        $this->authorize('delete', $artwork);
        $version = $request->validate(['draft_version' => 'sometimes|integer|min:0'])['draft_version'] ?? null;
        $deleteArtwork->handle($artwork, draftOnly: true, version: $version);

        return response()->json(['message' => 'Работа удалена']);
    }

    public function destroyArtwork($artwork, DeleteArtwork $deleteArtwork)
    {
        $artwork = $this->findManageableArtwork($artwork, Auth::user());
        $this->authorize('delete', $artwork);
        $deleteArtwork->handle($artwork);

        return response()->json(['message' => 'Работа удалена']);
    }

    /* --- Обновление списка --- */
    public function reorderDrafts(Request $request)
    {
        $order = $request->draft_order ?? [];
        foreach($order as $index => $artworkId){
            Artwork::where('id',$artworkId)->where('user_id',Auth::id())->update(['order_column'=>$index]);
        }
        return response()->json(['message'=>'Порядок обновлен']);
    }

    /* --- Поиск тегов --- */
    public function searchTags(Request $request)
    {
        $query = $request->query('query','');
        $tags = Tag::where('name','like','%'.$query.'%')->limit(10)->get(['id','name']);
        return response()->json(['tags'=>$tags]);
    }

    /* --- Поиск коллекций --- */
    public function searchCollections(Request $request)
    {
        $query = $request->query('query','');
        $collections = Collection::where('user_id',Auth::id())
            ->where('name','like','%'.$query.'%')
            ->limit(10)->get(['id','name','is_private']);
        return response()->json(['collections'=>$collections]);
    }

    /* --- Менеджер артворков --- */
    public function manager(Request $r)
    {
        $u  = $r->user();
        $q  = Artwork::where('user_id',$u->id);

        $filters = \App\Services\ArtworkList::apply($q, $r, 'created');

        $artworks = $q->with(['media','tags:id,name', 'collections' => fn ($q) => $q->where('collections.user_id', Auth::id())->select('collections.id', 'name')])
            ->withCount('likes')
            ->paginate(20)
            ->withQueryString()
            ->through(function($a){
                $tags = $a->tags->pluck('name');
                return [
                    'id'            => $a->id,
                    'title'         => $a->title,
                    'description'   => $a->description,
                    'type'          => $a->type,
                    'is_private'    => (bool)$a->is_private,
                    'is_adult'      => (bool)$a->is_adult,
                    'has_ai'        => (bool)$a->has_ai,
                    'is_published'  => (bool)$a->is_published,
                    'allow_download'=> (bool)$a->allow_download,
                    'allow_comments'=> (bool)$a->allow_comments,
                    'views_count'   => $a->views_count,
                    'likes_count'   => $a->likes_count,
                    'tags'          => $a->tags      ->map->only(['id','name']),
                    'collections'   => $a->collections->map->only(['id','name']),
                    'tags_short'    => $tags->take(2)->implode(', ')
                        .($tags->count()>2 ? ' +' . ($tags->count()-2) : ''),
                    'thumb_url'     => $a->thumb_url,
                    'original_url'     => $a->original_url,
                    'edit_revision'    => \App\Services\ArtworkSuggestions::revision($a),
                    'draft_version'    => (int) $a->draft_version,
                    'can_suggest'      => $a->user_id === Auth::id(),
                    'updated_date'     => $a->updated_at,
                ];
            });

        return inertia('Studio/Manager', [
            'artworks' => $artworks,
            'filters'  => $filters,
            'collections'=> Collection::where('user_id',$u->id)->orderBy('name')->get(['id','name']),
        ]);
    }

    /* --- Менеджер коллекции --- */
    public function collectionsManager(Request $request)
    {
        $user = $request->user();

        $filters = $request->validate([
            'visibility' => ['nullable', 'in:all,public,private'],
            'search'     => ['nullable', 'string', 'max:100'],
            'sort'       => ['nullable', Rule::in(['created', 'items', 'updated'])],
            'dir'        => ['nullable', 'in:asc,desc'],
            'page'       => ['nullable', 'integer'],
        ]);

        $query = Collection::where('user_id', $user->id)
            ->withCount(['artworks' => fn ($q) => $q->visibleToViewer()])
            ->with(['artworks' => fn ($q) => $q->visibleToViewer()->withCardData()]);

        $visibility = $filters['visibility'] ?? 'all';
        if ($visibility !== 'all') {
            $query->where('is_private', $visibility === 'private');
        }

        if (($filters['search'] ?? '') !== '') {
            $query->where('name', 'like', '%'.$filters['search'].'%');
        }

        $sort = $filters['sort'] ?? 'created';
        $dir  = $filters['dir']  ?? 'desc';

        match ($sort) {
            'items'   => $query->orderBy('artworks_count', $dir),
            'updated' => $query->orderBy('updated_at',      $dir),
            default   => $query->orderBy('created_at',      $dir),
        };

        $collections = $query->orderBy('collections.id', $dir)
            ->paginate(10)
            ->withQueryString()
            ->through(function ($c) {
                $thumb = '';
                if ($c->artworks->isNotEmpty()) {
                    $media = $c->artworks->first()->getFirstMedia('artworks');
                    $thumb = $media?->getFullUrl('thumb') ?? $media?->getFullUrl();
                }

                return [
                    'id'              => $c->id,
                    'name'            => $c->name,
                    'is_private'      => (bool) $c->is_private,
                    'artworks_count'  => $c->artworks_count,
                    'thumb'           => $thumb,
                    'updated_date'    => $c->updated_at,
                ];
            });

        return Inertia::render('Studio/CollectionManager', [
            'collections' => $collections,
            'filters'     => [
                'visibility' => $filters['visibility'] ?? 'all',
                'search'     => $filters['search']     ?? '',
                'sort'       => $sort,
                'dir'        => $dir,
            ],
        ]);
    }

    private function findManageableArtwork(int|string $id, \App\Models\User $user): Artwork
    {
        $query = Artwork::query();

        if ($user->hasAnyRole(['Admin', 'SuperAdmin'])) {
            $query->withoutGlobalScopes();
        }

        return $query->findOrFail($id);
    }
}
