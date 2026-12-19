<?php

namespace App\Http\Controllers;

use App\Services\Search\ArtworkEvidence;
use App\Services\Search\AssistantArtworkSearch;
use Illuminate\Http\Request;

final class AssistantEvidenceController extends Controller
{
    public function __invoke(Request $request, AssistantArtworkSearch $search, ArtworkEvidence $evidence)
    {
        $data = $request->validate(['ids' => 'required|list|min:1|max:2', 'ids.*' => 'integer|min:1|distinct',
            'query' => 'nullable|string|max:500']);
        $works = $search->visible(collect(array_map('intval', $data['ids'])), $request->user(), true);
        abort_unless($works->count() === count($data['ids']), 404);
        $cards = $works->map(fn ($work) => $evidence->describe($work, $data['query'] ?? ''))->all();

        return response()->json(['cards' => $cards,
            'contrast' => count($cards) === 2 ? ArtworkEvidence::contrast(...$cards) : null])
            ->header('Cache-Control', 'private, no-store');
    }
}
