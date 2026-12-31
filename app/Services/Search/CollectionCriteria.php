<?php

namespace App\Services\Search;

use Illuminate\Validation\ValidationException;

/** Interpret only explicit spans. Unknown phrases need literal evidence. */
final class CollectionCriteria
{
    private const TERMS = [
        'mountain lake' => ['mountain lake', 'mountain lakes', 'alpine lake', 'alpine lakes',
            'горное озеро', 'горные озера', 'горных озер', 'горного озера', 'горными озерами'],
        'people' => ['people', 'person', 'persons', 'humans', 'human figures', 'людей', 'люди', 'человек', 'человека'],
        'photo' => ['photo', 'photos', 'photograph', 'photographs', 'фото', 'фотографий', 'фотографии'],
        'lake' => ['lake', 'lakes', 'озеро', 'озера', 'озер'],
        'mountain' => ['mountain', 'mountains', 'горы', 'гор', 'гора'],
    ];

    public static function parse(array $input): array
    {
        $topic = preg_replace('~^(?:собери(?:те)?|подбери(?:те)?|найди|покажи|collect|find|show me|create|build)\s+~iu', '', $input['topic']);
        $topic = preg_replace('~^(?:(?:a )?collection of |коллекцию из )?(?:(?:10|20|50)\s+)?(?:(?:разных|разные|different|diverse)\s+)?(?:(?:изображений|работ|images|artworks)\s+)?~iu', '', $topic);
        [$subject, $negative] = array_pad(preg_split('~\s+(?:без|without|excluding|исключая)\s+~iu', $topic, 2), 2, '');
        $negative = preg_replace('~\s+(?:и|and)\s+(?:объясни|поясни|explain)\b.*$~iu', '', $negative);
        $extra = '';
        if (preg_match('~^(фотографий|фотографии|фото|photos?|photographs?)\s+(?:of\s+)?(.+)$~iu', $subject, $parts)) {
            [, $extra, $subject] = $parts;
        }
        $split = static function (string ...$strings): array {
            $parts = preg_split('~[,;\n]+|\s+(?:и|and|без|without|исключая|excluding)\s+~iu', implode(',', $strings));

            return array_values(array_unique(array_filter(array_map(AssistantConstraintTerms::normalize(...), $parts), 'strlen')));
        };
        $must = $split($subject, $extra, $input['required'] ?? '');
        $avoid = $split($negative, $input['excluded'] ?? '');
        if (! $must || count($must) + count($avoid) > 12) {
            throw ValidationException::withMessages(['topic' => 'Уточните тему и укажите до 12 условий. / Specify a subject and up to 12 conditions.']);
        }
        foreach ($must as $term) {
            $requiredForms = self::aliases($term);
            foreach ($avoid as $excluded) {
                if (array_intersect($requiredForms, self::aliases($excluded))) {
                    $message = ($input['locale'] ?? 'ru') === 'en'
                        ? "“{$term}” and “{$excluded}” conflict. Remove one of the conditions."
                        : "Условия «{$term}» и «{$excluded}» противоречат друг другу. Уберите одно из них.";
                    throw ValidationException::withMessages(['conflict' => $message]);
                }
            }
        }

        return [...$input, 'must' => $must, 'avoid' => $avoid, 'search' => trim($subject)];
    }

    public static function aliases(string $term): array
    {
        foreach (self::TERMS as $forms) {
            if (in_array($term, $forms, true)) {
                return $forms;
            }
        }

        return AssistantConstraintTerms::forms('object', $term) ?: [$term];
    }

    public const RULES = 4;

    public static function check(array $criteria, array $snapshot): array
    {
        $facts = $snapshot['facts'] ?? ['f3' => ['units' => $snapshot, 'kind' => 'summary', 'origin' => 'ai_analysis']];
        $checks = [];
        foreach (['must', 'avoid'] as $kind) {
            foreach ($criteria[$kind] as $term) {
                // Reuse the chat verifier for explicitly bound conditions transferred from a dialogue.
                if (isset($snapshot['vision']) && $kind === 'must' && (AssistantHeadwear::requiresBinding($term)
                    || \App\Services\AiService\AssistantQueryRules::backgroundOnly($term))) {
                    $plan = \App\Services\AiService\AssistantAdaptiveUnderstanding::local($term, true);
                    if ($plan) {
                        $judge = app(AssistantConstraintEvidence::class);
                        $decisions = $judge->evaluateFacts($snapshot, $judge->conditions($plan, true));
                        $states = array_column($decisions, 'state');
                        $state = in_array('contradicted', $states, true) || in_array('irrelevant', $states, true)
                            ? 'contradicted' : ($states && !array_diff($states, ['confirmed']) ? 'confirmed' : 'unknown');
                        $sources = [];
                        foreach ($decisions as $result) {
                            foreach ($result['evidence'] as $proof) {
                                $ref = $proof['fact_ref'];
                                $sources[$ref] = ['field' => $ref, 'kind' => $facts[$ref]['kind'],
                                    'origin' => $proof['origin'], 'revision' => $snapshot['revision'] ?? null];
                            }
                        }
                        $checks[] = ['kind' => $kind, 'term' => $term, 'state' => $state,
                            'reason' => 'bound', 'evidence' => array_values($sources)];
                        continue;
                    }
                }
                $forms = self::aliases($term);
                $pattern = AssistantConstraintTerms::pattern($forms);
                $positive = $negative = [];
                foreach ($facts as $ref => $field) {
                    if (! in_array($ref, ['f3', 'f5', 'f10', 'f11'], true)) {
                        continue;
                    }
                    foreach ($field['units'] as $unit) {
                        [$yes, $no] = VisualScope::presence($unit, $pattern, VisualScope::people($forms), in_array('mountain lake', $forms, true));
                        if ($ref !== 'f3') {
                            // A tag can name an object, but cannot certify an absence or a spatial relation.
                            $no = false;
                            $yes = $yes && ! in_array('mountain lake', $forms, true)
                                && (in_array($unit, $forms, true) || VisualScope::people($forms));
                        }
                        if ($yes || $no) {
                            $source = ['field' => $ref, 'origin' => $field['origin'], 'kind' => $field['kind'],
                                'revision' => $snapshot['revision'] ?? null, 'unit' => mb_substr($unit, 0, 180)];
                            if ($yes) {
                                $positive[$ref] ??= $source;
                            }
                            if ($no) {
                                $negative[$ref] ??= $source;
                            }
                        }
                    }
                }
                [$support, $conflict] = $kind === 'avoid' ? [$negative, $positive] : [$positive, $negative];
                $checks[] = ['term' => $term, 'kind' => $kind,
                    'state' => $conflict ? 'contradicted' : ($support ? 'confirmed' : 'unknown'),
                    'evidence' => array_values($conflict ?: $support),
                    'reason' => $conflict ? 'conflict' : ($support ? 'explicit' : (($snapshot['omitted'] ?? []) ? 'omitted' : 'unknown'))];
            }
        }
        $states = array_column($checks, 'state');

        return ['checks' => $checks, 'state' => in_array('contradicted', $states, true) ? 'contradicted'
            : (in_array('unknown', $states, true) ? 'unknown' : 'confirmed')];
    }
}
