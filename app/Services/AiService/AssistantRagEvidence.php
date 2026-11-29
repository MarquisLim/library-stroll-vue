<?php

namespace App\Services\AiService;

final class AssistantRagEvidence
{
    // Only cover explicit color/background constructions. Quoted evidence stays authoritative for other conditions.
    private const COLORS = [
        'yellow' => 'yellow|ж[её]лт\pL*', 'red' => 'red|красн\pL*', 'blue' => 'blue|син\pL*|голуб\pL*',
        'green' => 'green|зел[её]н\pL*', 'white' => 'white|бел\pL*', 'black' => 'black|ч[её]рн\pL*',
        'dark' => 'dark|т[её]мн\pL*', 'light' => 'light|светл\pL*', 'orange' => 'orange|оранж\pL*',
        'pink' => 'pink|розов\pL*', 'gray' => 'gr[ae]y|сер\pL*', 'purple' => 'purple|фиолет\pL*',
    ];

    public static function qualify(string $query, array $selections, array $facts, array $snapshots): array
    {
        $desired = self::backgroundColors($query);
        $observed = $cited = [];
        $selectedPairs = [];
        foreach ($selections as $selection) {
            $selectedPairs[$selection['source_ref']][$selection['fact_ref']] = true;
        }
        $subject = self::phrase(preg_replace(
            '/\A\s*(?:find(?: me)?|show(?: me)?|найди(?:те)?|покажи(?:те)?)(?:\s+(?:(?:an?\s+)?images?\s+of|изображени[ея])\b)?\s+/iu', '', $query,
        ) ?? $query);
        $direct = [];
        foreach ($facts as $fact) {
            $source = $fact['source_ref'];
            $ref = $fact['fact_ref'];
            if (! isset($selectedPairs[$source][$ref])) {
                continue;
            }
            $narrative = in_array($ref, ['f2', 'f3'], true);
            if ($subject !== '' && ($narrative || ! str_contains($subject, ' '))
                && self::affirmed(' '.self::phrase($fact['value']).' ', '(?<!\S)'.preg_quote($subject, '~').'(?!\S)')) {
                $direct[$source] = true;
            }
            if ($desired !== [] && $narrative) {
                $cited[$source] = array_unique([...($cited[$source] ?? []), ...self::backgroundColors($fact['value'])]);
            }
        }
        if ($desired !== []) {
            foreach (array_keys($selectedPairs) as $source) {
                foreach (['f2', 'f3'] as $ref) {
                    $observed[$source] = array_unique([...($observed[$source] ?? []),
                        ...self::backgroundColors($snapshots[$source]['facts'][$ref]['value'] ?? '')]);
                }
            }
        }

        return array_map(static function (array $selection) use ($direct, $desired, $cited, $observed): array {
            $source = $selection['source_ref'];
            if (! isset($direct[$source]) || array_diff($desired, $cited[$source] ?? []) !== []
                || array_diff($observed[$source] ?? [], $desired) !== []) {
                $selection['match'] = 'partial';
            }

            return $selection;
        }, $selections);
    }

    private static function phrase(string $value): string
    {
        $value = mb_strtolower($value, 'UTF-8');

        return trim(preg_replace('/[^\pL\pN]+/u', ' ', preg_replace('/\A(?:an?|the)\s+/u', '', $value) ?? $value) ?? '');
    }

    /** One explicitly requested positive color. Palettes and titles never supply such evidence. */
    public static function previousColor(string $query, array $facts, ?string $topic = null): ?string
    {
        if (preg_match('/\b(?:не|без|кроме|или|not|without|except|or)\b/iu', $query)) {
            return null;
        }
        $requested = array_filter(self::COLORS, fn ($color) => preg_match('~(?<!\pL)(?:'.$color.')(?!\pL)~iu', $query));
        if (count($requested) !== 1) {
            return null;
        }
        $name = array_key_first($requested);
        $background = (bool) preg_match('/\b(?:background|backdrop|фон\pL*)\b/iu', $query);
        if ($background) {
            foreach (['f3', 'f2'] as $ref) {
                $observed[$ref] = self::backgroundColors($facts[$ref]['value'] ?? '');
                if (array_diff($observed[$ref], [$name]) !== []) {
                    return null;
                }
            }

            return in_array($name, $observed['f3'], true) ? 'f3' : (in_array($name, $observed['f2'], true) ? 'f2' : null);
        }
        // Select only a uniquely named object. A red car does not establish the color of a topical bird.
        $objects = ['birds?|птиц\pL*', 'parrots?|попуга\pL*', 'dragons?|дракон\pL*',
            'flowers?|цветок|цветк\pL*|цветы|цветов|цветам', 'dress(?:es)?|плать\pL*',
            'coats?|кафтан\pL*|пальто', 'hats?|шляп\pL*', 'cars?|машин\pL*|автомобил\pL*'];
        $mentions = fn (string $text) => array_values(array_filter($objects,
            fn ($object) => preg_match('~(?<!\pL)(?:'.$object.')(?!\pL)~iu', $text)));
        $subjects = $mentions($query);
        if ($subjects === [] && $topic !== null) {
            $subjects = $mentions($topic);
        }
        if (count($subjects) !== 1) {
            return null;
        }
        $subject = '(?:'.$subjects[0].')';
        $confirmed = null;
        foreach (['f3', 'f2'] as $ref) {
            $value = $facts[$ref]['value'] ?? '';
            foreach (self::COLORS as $observed => $forms) {
                $candidate = '(?<!\pL)(?:'.$forms.')(?!\pL)';
                if (self::affirmed($value, $candidate.'\s+'.$subject.'\b|\b'.$subject.'\s+(?:is|was|выглядит)\s+'.$candidate)) {
                    if ($observed !== $name) {
                        return null;
                    }
                    $confirmed ??= $ref;
                }
            }
        }

        return $confirmed;
    }

    private static function backgroundColors(string $text): array
    {
        $background = '(?:background|backdrop|фон(?:а|е|ом|у)?)(?!\pL)';
        $colors = [];
        foreach (self::COLORS as $name => $forms) {
            $color = '(?<!\pL)(?:'.$forms.')(?!\pL)';
            // A nearby word within a palette or object description does not establish a background binding.
            if (self::affirmed($text, $color.'[\s–-]+'.$background.'|(?<!\pL)'.$background
                .'(?:\s+(?:is|was|of|appears|цвета))?[\s:–-]+'.$color)) {
                $colors[] = $name;
            }
        }

        return $colors;
    }

    private static function affirmed(string $text, string $pattern): bool
    {
        preg_match_all('~'.$pattern.'~iu', $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [, $offset]) {
            if (! preg_match('/(?<!\pL)(?:not|no|without|не|без)(?:\s+\pL+){0,3}\s+$/iu', substr($text, 0, $offset))) {
                return true;
            }
        }

        return false;
    }
}
