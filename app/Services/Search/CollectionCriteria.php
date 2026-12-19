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
        $topic = preg_replace('~^(?:(?:a )?collection of |коллекцию из )?(?:10|20|50)?\s*(?:(?:разных|разные|different|diverse)\s+)?(?:(?:изображений|работ|images|artworks)\s+)?~iu', '', $topic);
        [$subject, $negative] = array_pad(preg_split('~\s+(?:без|without|excluding|исключая)\s+~iu', $topic, 2), 2, '');
        $extra = '';
        if (preg_match('~^(фотографий|фотографии|фото|photos?|photographs?)\s+(?:of\s+)?(.+)$~iu', $subject, $parts)) {
            [, $extra, $subject] = $parts;
        }
        $split = static function (string ...$strings): array {
            $parts = preg_split('~[,;\n]+|\s+(?:и|and|без|without)\s+~iu', implode(',', $strings));

            return array_values(array_unique(array_filter(array_map(AssistantConstraintTerms::normalize(...), $parts), 'strlen')));
        };
        $must = $split($subject, $extra, $input['required'] ?? '');
        $avoid = $split($negative, $input['excluded'] ?? '');
        if (! $must || count($must) + count($avoid) > 12) {
            throw ValidationException::withMessages(['topic' => 'Уточните тему и укажите до 12 условий. / Specify a subject and up to 12 conditions.']);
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

    public static function check(array $criteria, array $facts): array
    {
        $checks = [];
        foreach (['must', 'avoid'] as $kind) {
            foreach ($criteria[$kind] as $term) {
                $forms = self::aliases($term);
                $people = in_array('people', $forms, true);
                $pattern = '(?:'.implode('|', array_map(fn ($v) => preg_quote($v, '~'), $forms)).')';
                $yes = $no = false;
                foreach ($facts as $fact) {
                    if (preg_match('~\b(?:not without|не без|не отсутствуют)\s+'.$pattern.'\b~u', $fact)) {
                        continue;
                    }
                    $negative = '~\b(?:no(?: visible)?|without(?: any)?|нет|без|отсутствуют)\s+'.$pattern.'\b~u';
                    $no = $no || preg_match($negative, $fact);
                    $rest = preg_replace($negative, '', $fact);
                    // Don't turn ambiguous negated phrases into positive evidence.
                    if (preg_match('~\b(?:no|not|without|нет|без|не)\b.*\b'.$pattern.'\b~u', $rest)) {
                        continue;
                    }
                    $yes = $yes || preg_match('~\b'.$pattern.'\b~u', $rest)
                        || ($people && preg_match('~\b(man|men|woman|women|child|children|crowd|hikers?|мужчин\pL*|женщин\pL*|дети|толпа)\b~u', $rest));
                }
                $conflict = $kind === 'avoid' ? $yes : $no;
                $supported = $kind === 'avoid' ? $no : $yes;
                $checks[] = ['term' => $term, 'kind' => $kind,
                    'state' => $conflict ? 'contradicted' : ($supported ? 'confirmed' : 'unknown')];
            }
        }
        $states = array_column($checks, 'state');

        return ['checks' => $checks, 'state' => in_array('contradicted', $states, true) ? 'contradicted'
            : (in_array('unknown', $states, true) ? 'unknown' : 'confirmed')];
    }
}
