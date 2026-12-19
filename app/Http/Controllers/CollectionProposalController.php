<?php

namespace App\Http\Controllers;

use App\Models\CollectionProposal;
use App\Services\Search\CollectionCriteria;
use App\Services\Search\ProposalService;
use Illuminate\Http\Request;
use App\Services\Search\ProposalCopy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Arr;

class CollectionProposalController extends Controller
{
    public function __construct(private ProposalService $service) {}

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

    public function suggestion(Request $request, string $id, ProposalCopy $copy)
    {
        $proposal = CollectionProposal::owned($request->user(), $id);
        abort_if(! $proposal->selection || $proposal->version !== $request->integer('version'), 409);
        $cards = $this->service->current($proposal, $request->user());
        abort_if(array_diff($proposal->selection, array_keys($cards)), 409);

        return response()->json($copy->suggest($proposal->criteria, array_intersect_key($cards, array_flip($proposal->selection)),
            $request->boolean('model')));
    }

    public function show(Request $request, string $id)
    {
        $proposal = CollectionProposal::owned($request->user(), $id);

        return response()->json($this->service->present($proposal, $request->user()))->header('Cache-Control', 'private, no-store');
    }
}
