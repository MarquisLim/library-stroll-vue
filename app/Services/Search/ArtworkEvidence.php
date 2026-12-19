<?php

namespace App\Services\Search;

use App\Models\Artwork;
use App\Services\AiService\AssistantAdaptiveUnderstanding;
use App\Services\AiService\AssistantRagContext;

final class ArtworkEvidence
{
    public function __construct(private AssistantRagContext $context, private AssistantConstraintEvidence $rules) {}

    public function describe(Artwork $work, string $query = ''): array
    {
        $display = $this->context->visualSnapshot($work);
        $snapshot = AssistantCanonicalEvidence::snapshot($work, $display, AssistantCanonicalEvidence::EXPANDED);
        $facts = $snapshot['facts'];
        $summary = $facts['f3']['units'] ?? [];
        $composition = array_values(array_filter($summary, fn ($s) => preg_match(
            '~\b(?:foreground|background|composition|perspective|close up|framed|angle|centered|panoramic|portrait|horizon|композици\pL*|плане|фоне|портрет)\b~u', $s)));
        $checks = [];
        if ($query !== '' && ($plan = AssistantAdaptiveUnderstanding::local($query, true))) {
            $conditions = $this->rules->conditions($plan, true);
            foreach ($this->rules->evaluateFacts($snapshot, $conditions, withFragments: true) as $key => $result) {
                $condition = $conditions[$key];
                $ref = $result['evidence'][0]['fact_ref'] ?? null;
                $checks[] = ['term' => $condition['text'], 'negative' => str_contains($condition['mode'], 'excluded'),
                    'state' => $result['state'], 'field' => $facts[$ref]['kind'] ?? null,
                    'excerpt' => implode(' · ', array_column($result['evidence'], 'fragment'))];
            }
        }
        $medium = [];
        foreach ($summary as $sentence) {
            if (preg_match('~^(?:a |an |the |this )?(?:(?:detailed|vintage|albumen|sepia toned|digital|oil|ink|pencil|black and white) ){0,3}(photograph|painting|drawing|illustration|engraving|sketch|watercolor|print)\b~u', $sentence, $m)) {
                $medium[] = $m[1];
            }
        }

        return [
            'id' => $work->id, 'title' => $work->title, 'checks' => $checks,
            'tags' => $work->tags->pluck('name')->take(12)->values()->all(),
            'creator' => $work->provenance?->creator_name,
            'visual' => [
                'colors' => $facts['f8']['units'] ?? [], 'objects' => $facts['f5']['units'] ?? [],
                'styles' => $facts['f9']['units'] ?? [], 'medium' => array_values(array_unique($medium)),
                'composition' => $composition ? [mb_substr($composition[0], 0, 240)] : [],
            ],
        ];
    }

    public function recommendation(Artwork $anchor, Artwork $target, string $method): array
    {
        $rows = ['tags' => ['shared' => array_values(array_intersect(
            $anchor->tags->pluck('name')->all(), $target->tags->pluck('name')->all()
        ))]];
        if ($anchor->ai_indexing_enabled && $target->ai_indexing_enabled
            && $anchor->aiMetadata?->isIndexed() && $target->aiMetadata?->isIndexed()) {
            $rows += self::contrast($this->describe($anchor), $this->describe($target));
        }
        $shared = [];
        $difference = null;
        foreach ($rows as $field => $row) {
            if ($difference === null && isset($row['left'][0], $row['right'][0])) {
                $difference = ['field' => $field, 'left' => $row['left'][0], 'right' => $row['right'][0]];
            }
            foreach ($row['shared'] as $i => $value) {
                // Prefer distinct fields when several observations are available.
                $shared[$i][] = ['field' => $field, 'value' => $value];
            }
        }

        return ['method' => $method, 'anchor_id' => $anchor->id, 'target_id' => $target->id,
            'shared' => array_slice(array_merge(...array_values($shared)), 0, 2), 'difference' => $difference];
    }

    public function currentVector(Artwork $work): bool
    {
        $meta = $work->aiMetadata;
        if (! $work->ai_indexing_enabled || ! $meta?->isIndexed()) {
            return false;
        }
        // Older installations stored only the index status.
        return ($meta->content_hash === null && $meta->source_media_uuid === null)
            || ($meta->content_hash === $this->context->visualSnapshot($work)['revision']
                && $meta->source_media_uuid && $meta->source_media_uuid === $work->getFirstMedia('artworks')?->uuid);
    }

    public static function contrast(array $first, array $second): array
    {
        $rows = [];
        foreach ($first['visual'] as $field => $a) {
            $b = $second['visual'][$field];
            $rows[$field] = ['shared' => array_values(array_intersect($a, $b)),
                'left' => array_values(array_diff($a, $b)), 'right' => array_values(array_diff($b, $a))];
        }

        return $rows;
    }
}
