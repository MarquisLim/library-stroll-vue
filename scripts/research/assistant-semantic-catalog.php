<?php

use App\Models\Artwork;
use App\Models\User;
use App\Services\AiService\AssistantRagContext;
use App\Services\Search\AssistantArtworkSearch;
use App\Services\Search\AssistantSearchDiagnostics;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

function assistantResearchCatalog(array $frozen): array
{
    if (! app()->environment('local') || DB::getDriverName() !== 'mysql') {
        throw new RuntimeException('Expected local MySQL');
    }
    DB::statement('SET SESSION TRANSACTION READ ONLY');
    $ids = collect($frozen['cases'])->flatMap(fn ($case) => array_column($case['available'], 'artwork_id'))->unique()->values();
    $demo = Artwork::publiclyVisible()->where('is_demo', true)->whereKey($ids->all())->pluck('id');
    if ($ids->diff($demo)->isNotEmpty()) {
        throw new RuntimeException('Candidate outside public demo corpus');
    }
    $user = User::query()->where('is_blocked', false)->whereNotNull('email_verified_at')->orderBy('id')->firstOrFail();
    $works = app(AssistantArtworkSearch::class)->visible($ids, $user, withMetadata: true)->keyBy('id');
    $snapshots = $works->map(app(AssistantRagContext::class)->snapshot(...));
    $hashes = $works->map(function ($work) {
        $media = $work->getFirstMedia('artworks');

        return hash('sha256', Storage::disk($media->disk)->get($media->getPathRelativeToRoot()));
    });

    return compact('works', 'snapshots', 'hashes');
}

function assistantResearchSources(array $case, array $catalog): array
{
    $sources = $facts = $vision = [];
    $safe = fn (?string $input) => AssistantSearchDiagnostics::publicText($input, 12000);
    foreach ($case['available'] as $row) {
        $id = $row['artwork_id'];
        $work = $catalog['works']->get($id);
        $snapshot = $catalog['snapshots']->get($id);
        if ($work === null || $catalog['hashes']->get($id) !== $row['original_sha256']
            || (isset($row['fact_refs']) && array_keys($snapshot['facts']) !== $row['fact_refs'])) {
            throw new RuntimeException('Source facts or original changed');
        }
        foreach (['summary', 'objects', 'styles', 'colors', 'tags_ru', 'tags_en', 'themes', 'vision_model'] as $field) {
            $value = $work->aiMetadata?->$field;
            $observed = in_array($field, ['summary', 'vision_model'], true) ? $safe($value) : array_map($safe, $value ?? []);
            if ($observed !== $row[$field]) {
                throw new RuntimeException('Frozen Vision metadata changed');
            }
        }
        $source = $row['source_ref'];
        $sources[$source] = $id;
        $facts[$source] = $snapshot;
        if ($snapshot['vision'] && isset($snapshot['facts']['f3']) && $row['summary'] !== null) {
            $snapshot['facts']['f3']['value'] = $row['summary'];
        }
        $vision[$source] = $snapshot;
    }

    return compact('sources', 'facts', 'vision');
}
