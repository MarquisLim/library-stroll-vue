<?php

namespace App\Http\Controllers;

use App\Models\CollectionProposal;
use App\Services\Search\CollectionCriteria;
use App\Services\Search\ProposalService;
use Illuminate\Http\Request;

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

    public function show(Request $request, string $id)
    {
        $proposal = CollectionProposal::owned($request->user(), $id);

        return response()->json($this->service->present($proposal, $request->user()))->header('Cache-Control', 'private, no-store');
    }
}
