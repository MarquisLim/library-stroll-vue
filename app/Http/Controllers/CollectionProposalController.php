<?php

namespace App\Http\Controllers;

use App\Models\CollectionProposal;
use App\Services\Search\CollectionCriteria;
use App\Services\Search\ProposalService;
use Illuminate\Http\Request;
use App\Services\Search\ProposalCopy;
use App\Services\CollectionConfirmation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Arr;

class CollectionProposalController extends Controller
{
    public function __construct(private ProposalService $service) {}

    public function drafts(Request $request)
    {
        $request->validate(['page' => 'sometimes|integer|between:1,10000']);
        $drafts = CollectionProposal::where('user_id', $request->user()->id)
            ->where('expires_at', '>', now())->whereNull('editor->saved_id')
            ->latest('updated_at')->latest('id')
            ->simplePaginate(6, ['id', 'version', 'criteria', 'selection', 'expires_at']);

        return response()->json([
            'drafts' => $drafts->getCollection()->map(fn (CollectionProposal $draft) => [
                'id' => $draft->id, 'version' => $draft->version,
                'topic' => $draft->criteria['topic'], 'size' => $draft->criteria['size'],
                'selected' => count($draft->selection), 'expires_at' => $draft->expires_at->toISOString(),
            ]),
            'page' => $drafts->currentPage(), 'has_more' => $drafts->hasMorePages(),
        ]);
    }

    public function discard(Request $request, string $id)
    {
        $data = $request->validate(['version' => 'required|integer|min:1']);
        DB::transaction(function () use ($request, $id, $data) {
            $draft = CollectionProposal::owned($request->user(), $id, true);
            abort_if($draft->version !== (int) $data['version'] || isset($draft->editor['saved_id']), 409);
            $draft->delete();
        });

        return response()->noContent();
    }

    public function form(Request $request, ?string $id = null)
    {
        if ($id) {
            CollectionProposal::owned($request->user(), $id);
        }

        return inertia('Assistant/Proposal', ['proposalId' => $id]);
    }

    public function store(Request $request)
    {
        $criteria = CollectionCriteria::parse($request->validate([
            'topic' => 'required|string|max:500', 'locale' => 'required|in:ru,en',
            'size' => 'required|integer|in:10,20,50', 'diverse' => 'required|boolean',
            'required' => 'nullable|string|max:300', 'excluded' => 'nullable|string|max:300',
        ]));
        if ($request->boolean('interpret')) {
            return response()->json($criteria);
        }

        $proposal = $this->service->create($request->user(), $criteria);

        return response()->json(['id' => $proposal->id], 201);
    }

    public function update(Request $request, string $id)
    {
        $data = $request->validate([
            'version' => 'required|integer', 'selection' => 'present|list|max:50',
            'selection.*' => 'integer|distinct', 'name' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:2000', 'tags' => 'present|list|max:12',
            'tags.*' => 'required|string|max:60|distinct:ignore_case',
        ]);
        $proposal = DB::transaction(function () use ($request, $id, $data) {
            $proposal = CollectionProposal::owned($request->user(), $id, true);
            abort_if(isset($proposal->editor['saved_id']), 409);
            abort_if($proposal->version !== (int) $data['version'], 409);
            $available = collect($this->service->current($proposal, $request->user()))->where('state', 'confirmed')->keys()->all();
            $ids = array_map('intval', $data['selection']);
            abort_if(count($ids) > $proposal->criteria['size'] || array_diff($ids, $available), 409);
            $metrics = $proposal->metrics;
            $metrics['replacements'] = ($metrics['replacements'] ?? 0) + min(count(array_diff($ids, $proposal->selection)),
                count(array_diff($proposal->selection, $ids)));
            $editor = $proposal->editor;
            if ($proposal->selection !== $ids) {
                $editor['stale'] = true;
            }
            if ($request->boolean('applied') && $proposal->selection === $ids) {
                $editor['stale'] = false;
            }
            $editor = [...$editor, ...Arr::only($data, ['name', 'description', 'tags'])];
            $proposal->update(['version' => $proposal->version + 1, 'selection' => $ids, 'editor' => $editor, 'metrics' => $metrics]);

            return $proposal;
        });

        return response()->json($this->service->present($proposal, $request->user()));
    }

    public function verifyImage(Request $request, string $id, \App\Contracts\AiServiceClient $vision)
    {
        $data = $request->validate(['version' => 'required|integer', 'artwork' => 'required|integer']);
        $check = function () use ($id, $request, $data) {
            $proposal = CollectionProposal::owned($request->user(), $id);
            abort_if($proposal->version !== (int) $data['version'] || isset($proposal->editor['saved_id']), 409);
            $item = $this->service->current($proposal, $request->user())[$data['artwork']] ?? null;
            abort_unless($item && $item['state'] === 'unknown', 409);

            return [$proposal, $item];
        };
        [$proposal, $item] = $check();
        abort_unless(config('ai.enabled'), 503);
        $work = app(\App\Services\Search\AssistantArtworkSearch::class)
            ->visible(collect([$item['artwork_id']]), $request->user())->first();
        $media = $work?->getFirstMedia('artworks');
        abort_unless($media && $item['source_media_uuid'] === $media->uuid, 409);
        try {
            $result = $vision->analyzeArtwork($work->id, imagePath: $media->getPath())->toMetadataArray();
        } catch (\Throwable) {
            abort(503);
        }
        $check();
        $summary = \App\Services\AiService\AssistantRagContext::plainText((string) ($result['summary'] ?? ''));
        $units = \App\Services\Search\AssistantCanonicalEvidence::units('f3', mb_substr($summary, 0, 1500), mb_strlen($summary) > 1500);
        $decision = CollectionCriteria::check($proposal->criteria, ['vision' => true, 'facts' => [
            'f3' => ['kind' => 'summary', 'origin' => 'live_vision', 'units' => $units],
        ]]);

        return response()->json(['summary' => mb_substr($summary, 0, 1500), 'checks' => $decision['checks']])
            ->header('Cache-Control', 'private, no-store');
    }

    public function suggestion(Request $request, string $id, ProposalCopy $copy)
    {
        $proposal = CollectionProposal::owned($request->user(), $id);
        abort_if(! $proposal->selection || $proposal->version !== $request->integer('version'), 409);
        $cards = $this->service->current($proposal, $request->user());
        abort_if(array_diff($proposal->selection, array_keys($cards)), 409);

        return response()->json($copy->suggest($proposal->criteria, array_intersect_key($cards, array_flip($proposal->selection)),
            $request->boolean('model')));
    }

    public function checkout(Request $request, string $id, CollectionConfirmation $confirmation)
    {
        $commit = $request->routeIs('assistant.collections.confirm');
        $input = $request->validate([
            'target' => 'nullable|integer|min:1', 'private' => 'required|boolean',
            'fields' => 'present|list|max:4', 'fields.*' => 'in:name,description,tags,is_private|distinct',
            'version' => 'required|integer',
            ...($commit ? ['key' => 'required|uuid', 'token' => 'required|string|size:64'] : []),
        ]);
        if ($commit) {
            $result = $confirmation->confirm($request->user(), $id, $input);

            return response()->json($result, isset($result['conflict']) ? 409 : 200);
        }
        $proposal = CollectionProposal::owned($request->user(), $id);
        abort_if($proposal->version !== (int) $input['version'], 409);

        return response()->json($confirmation->preview($proposal, $request->user(), $input) + [
            'key' => (string) \Illuminate\Support\Str::uuid(),
        ]);
    }

    public function show(Request $request, string $id)
    {
        $proposal = CollectionProposal::owned($request->user(), $id);

        return response()->json($this->service->present($proposal, $request->user()))->header('Cache-Control', 'private, no-store');
    }
}
