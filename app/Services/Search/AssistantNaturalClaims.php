<?php

namespace App\Services\Search;

use App\Models\Artwork;
use App\Services\AiService\AssistantRagContext;

final class AssistantNaturalClaims
{
    private const COLORS = [
        'red' => 'красный', 'yellow' => 'жёлтый', 'green' => 'зелёный', 'black' => 'чёрный', 'white' => 'белый',
        'blue' => 'синий', 'orange' => 'оранжевый', 'brown' => 'коричневый', 'pink' => 'розовый',
        'purple' => 'фиолетовый', 'gray' => 'серый', 'turquoise' => 'бирюзовый', 'burgundy' => 'бордовый',
    ];

    private const FORMATS = [
        'photograph' => 'фотография', 'painting' => 'картина', 'drawing' => 'рисунок',
        'illustration' => 'иллюстрация', 'print' => 'печатная графика',
    ];

    private const SUBJECTS = [
        'bird' => 'птица', 'plate' => 'тарелка', 'turtle' => 'черепаха', 'costume' => 'костюм',
        'dragon' => 'дракон', 'flower' => 'цветок', 'landscape' => 'пейзаж', 'person' => 'человек',
        'mountain' => 'гора', 'ship' => 'корабль', 'dog' => 'собака', 'cat' => 'кошка',
    ];

    public function __construct(private AssistantConstraintEvidence $evidence) {}

    public static function enabled(?string $mode = null): bool
    {
        return in_array($mode ?? config('ai.assistant_natural_mode'), ['deterministic', 'planned', 'adaptive'], true);
    }

    public static function search(string $source, array $reference, array $decision, array $conditions): array
    {
        if (($reference['evidence_version'] ?? null) !== AssistantCanonicalEvidence::SUMMARY || ($reference['match'] ?? null) !== 'supported') {
            return [];
        }

        $claims = [];
        $subject = null;
        foreach ($decision['conditions'] ?? [] as $key => $check) {
            if ($check['state'] !== 'supported' || $check['evidence'] === [] || $check['mode'] !== 'required') {
                continue;
            }
            $kind = $check['kind'];
            $term = $conditions[$key]['forms'][0] ?? null;
            $value = match ($kind) {
                'background_color' => isset(self::COLORS[$term]) ? $term : null,
                'media' => isset(self::FORMATS[$term]) ? $term : null,
                'object' => isset(self::SUBJECTS[$term]) ? $term : 'verified',
                'relation' => in_array('water', $conditions[$key]['other'] ?? [], true)
                    && in_array('beside', $conditions[$key]['forms'] ?? [], true) ? 'by_water' : 'verified',
                'color' => isset(self::COLORS[$term]) ? $term : 'verified',
                'count' => ($conditions[$key]['count']['op'] ?? null) === 'exact'
                    ? (string) $conditions[$key]['count']['n'] : 'verified',
                default => null,
            };
            if ($value !== null) {
                $claim = self::claim($kind, $value, $source, $reference);
                $target = $conditions[$key]['target'][0] ?? null;
                if (($kind === 'color' && $value !== 'verified' || $kind === 'relation' && $value === 'by_water')
                    && isset($claims['object:'.$target])) {
                    $claim['subject'] = $target;
                }
                $claims[$kind.':'.$value] = $claim;
            }
            if ($kind === 'object' && ($conditions[$key]['weight'] ?? null) === 'primary' && isset(self::SUBJECTS[$term])) {
                $subject ??= $term;
            }
        }
        if ($subject !== null) {
            foreach ($claims as &$claim) {
                if ($claim['kind'] === 'background_color') {
                    $claim['subject'] = $subject;
                }
            }
            unset($claim);
        }

        uksort($claims, static fn ($a, $b) => str_starts_with($a, 'object:') <=> str_starts_with($b, 'object:'));

        return array_values($claims);
    }

    public function previous(string $query, string $action, string $source, Artwork $work, array $snapshot, bool $expanded = false): array
    {
        $question = self::question($query);
        if ($action !== 'compare_previous' && in_array($question, ['credit', 'year'], true)) {
            $fact = $question === 'credit' ? 'f7' : 'f2';
            $value = $snapshot['facts'][$fact]['value'] ?? '';
            if (self::literal($question, $value) === null) {
                return [];
            }

            return [self::claim($question, 'literal', $source, AssistantSavedSources::reference($work, $snapshot, $fact))];
        }
        if ($question === 'other') {
            return [];
        }

        $canonical = AssistantCanonicalEvidence::snapshot($work, $snapshot, AssistantCanonicalEvidence::SUMMARY);
        if (! isset($canonical['facts']['f3'], $snapshot['facts']['f3'])) {
            return [];
        }
        $ref = AssistantSavedSources::reference($work, $snapshot, 'f3', 'supported', qualification: $canonical);
        $claims = [];
        if ($expanded && $question === 'general' && in_array($action, ['compare_previous', 'describe_previous'], true)) {
            $claims[] = self::claim('visual_summary', 'observed', $source, $ref);
        }
        foreach (['background_color' => self::COLORS, 'media' => self::FORMATS, 'object' => self::SUBJECTS] as $kind => $values) {
            if ($question !== 'general' && $question !== $kind) {
                continue;
            }
            if ($kind === 'object' && ($action === 'compare_previous' || $claims !== [] && $claims[0]['kind'] === 'visual_summary')) {
                continue;
            }
            $structure = $kind === 'object'
                ? ['objects' => array_map(fn ($name) => ['name' => $name], array_keys($values)), 'conditions' => []]
                : ['objects' => [], 'conditions' => array_map(
                    fn ($name) => ['kind' => $kind, 'text' => $name, 'mode' => 'required'], array_keys($values))];
            $conditions = $this->evidence->conditions($structure, semantic: true);
            $checks = $this->evidence->evaluateFacts($canonical, $conditions, visionV1Matching: true);
            $supported = array_keys(array_filter($checks, fn ($check) => $check['state'] === 'confirmed' && $check['evidence'] !== []));
            if (count($supported) === 1) {
                $value = $conditions[$supported[0]]['forms'][0] ?? '';
                if (isset($values[$value])) {
                    $claims[] = self::claim($kind, $value, $source, $ref);
                }
            }
        }

        return $claims;
    }

    public static function question(string $query): string
    {
        return match (true) {
            preg_match('/\b(?:автор\pL*|художник\pL*|кто (?:создал|нарисовал)|who (?:made|created|painted)|author|artist|creator)\b/iu', $query) === 1 => 'credit',
            preg_match('/\b(?:когда|год\pL*|when|year|date)\b/iu', $query) === 1 => 'year',
            preg_match('/\b(?:фон\pL*|background|backdrop)\b/iu', $query) === 1 => 'background_color',
            preg_match('/\b(?:фото\pL*|формат\pL*|photograph\pL*|format|photo)\b/iu', $query) === 1 => 'media',
            preg_match('/\b(?:цвет\pL*|сколько|почему|какой вид|colou?r|how many|why|species)\b/iu', $query) === 1 => 'other',
            preg_match('/\b(?:опиши\pL*|сравни\pL*|отлича\pL*|расскажи\pL*|describe|compare|difference\pL*|differ|different|tell me about)\b/iu', $query) === 1 => 'general',
            default => 'other',
        };
    }

    public static function comparison(array $claims): array
    {
        $result = [];
        foreach (['visual_summary', 'background_color', 'media'] as $kind) {
            $pair = array_values(array_filter($claims, fn ($claim) => $claim['kind'] === $kind));
            if (count($pair) === 2 && $pair[0]['sources'] !== $pair[1]['sources']) {
                $result[] = ['kind' => $kind, 'values' => [$pair[0]['values'][0], $pair[1]['values'][0]],
                    'sources' => [$pair[0]['sources'][0], $pair[1]['sources'][0]],
                    'refs' => [$pair[0]['refs'][0], $pair[1]['refs'][0]]];
            }
        }

        return $result;
    }

    public static function technique(string $summary, bool $ru): ?string
    {
        $parts = preg_split('~[.!?;]+~u', AssistantSearchDiagnostics::redactSecrets($summary));
        $patterns = [
            ['albumen (?:photograph|print)', 'альбуминовая фотография', 'albumen photograph'],
            ['pen and (?:black |brown )?ink|pen (?:drawing|sketch)', 'перо и чернила', 'pen and ink'],
            ['woodblock print|woodcut', 'ксилография', 'woodblock print'],
            ['etching', 'офорт', 'etching'],
            ['watercolou?r', 'акварель', 'watercolor'],
            ['oil (?:painting|on canvas|on panel|on paper)', 'масляная живопись', 'oil painting'],
        ];
        foreach ($parts as $part) {
            if (preg_match('~\b(?:not|no|without|possibly|perhaps|may be|seems?|appears?|suggests?|не|без|возможно)\b~iu', $part)) {
                continue;
            }
            foreach ($patterns as [$pattern, $russian, $english]) {
                if (preg_match('~\b(?:'.$pattern.')\b~iu', $part)) {
                    return $ru ? $russian : $english;
                }
            }
        }

        return null;
    }

    private static function claim(string $kind, string $value, string $source, array $reference): array
    {
        return ['kind' => $kind, 'values' => [$value], 'sources' => [$source], 'refs' => [$reference]];
    }

    public static function literal(string $kind, string $text): ?string
    {
        if ($kind === 'credit') {
            return preg_match('/\A[\pL\pM.\x{2019}\x{27} -]{2,80}\z/uD', $text) === 1
                && ! in_array(AssistantConstraintTerms::normalize($text), ['unknown', 'unknown artist', 'anonymous', 'неизвестен', 'неизвестный автор', 'аноним'], true)
                && AssistantSearchDiagnostics::redactSecrets($text) === $text ? $text : null;
        }
        return AssistantPreviousDates::recordedYear($text);
    }

    public static function label(string $kind, string $value, string $locale): ?string
    {
        return match ($kind) {
            'background_color', 'color' => isset(self::COLORS[$value]) ? ($locale === 'ru' ? self::COLORS[$value] : $value)
                : ($kind === 'color' && $value === 'verified' ? $value : null),
            'media' => isset(self::FORMATS[$value]) ? ($locale === 'ru' ? self::FORMATS[$value] : $value) : null,
            'object' => isset(self::SUBJECTS[$value]) ? ($locale === 'ru' ? self::SUBJECTS[$value] : $value) : ($value === 'verified' ? $value : null),
            'relation' => in_array($value, ['verified', 'by_water'], true) ? $value : null,
            'count' => $value === 'verified' || preg_match('/\A\d{1,2}\z/', $value) ? $value : null,
            default => null,
        };
    }
}
