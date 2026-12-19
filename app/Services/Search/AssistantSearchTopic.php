<?php

namespace App\Services\Search;

use App\Services\AiService\AssistantQueryRules;
use Illuminate\Support\Str;

/** A bounded edit log for explicit search conditions. No model-generated query enters retrieval. */
final class AssistantSearchTopic
{
    public const MAX_SEEN = 200;

    private const COLOR = '(?:красн\pL*|сини?\pL*|голуб\pL*|ж[её]лт\pL*|зел[её]н\pL*|бел\pL*|ч[её]рн\pL*|фиолет\pL*|розов\pL*|оранж\pL*|сер\pL*|коричнев\pL*|red|blue|yellow|green|white|black|purple|pink|orange|gr[ae]y|brown)';

    private const BACKGROUND = '(?:на\s+'.self::COLOR.'\s+фон(?:е|у)|(?:on|against|with)\s+(?:(?:a|an|the)\s+)?'.self::COLOR.'\s+(?:background|backdrop)|'.self::COLOR.'\s+(?:background|backdrop))';

    private const STYLE = '(?:в\s+стиле\s+[\pL-]+|(?:in\s+)?(?:watercolou?r|oil painting|ink sketch)|акварел\pL*)';

    private const QUANTITY = '(?:(?:(?:ровно|около|exactly|about|approximately|at least|at most)\s+)?'
        .'(?:[1-9]\d?|один|одна|одно|два|две|двух|три|тр[её]х|четыре|пять|one|two|three|four|five))';

    public static function start(string $query, int $sequence): array
    {
        $subject = $query;
        $conditions = [];
        // Keep the binding in negated, relational or compound queries. Editing their original conditions
        // requires clarification unless the existing subject and scopes can be retained safely.
        $recovery = config('ai.assistant_query_recovery_enabled');
        $genericPainting = $recovery && AssistantQueryRules::genericPaintingCue($query);
        if ($recovery && ($genericPainting || AssistantQueryRules::backgroundOnly($query))) {
            $subject = '';
            $background = AssistantQueryRules::content($query);
            $conditions['background'] = $genericPainting ? preg_replace('~\Aкартины\s+~iu', '', $background) : $background;
        } elseif (! preg_match('~\b(?:не|без|или|кроме|рядом|перед|позади|и|not|no|without|or|except|beside|next to|in front of|behind|and)\b~iu', $query)) {
            foreach (self::conditionPatterns() as $key => $pattern) {
                if ($key === 'media') {
                    continue;
                }
                preg_match_all('~(?<![\pL\d-])'.$pattern.'(?![\pL\d-])~iu', $subject, $matches, PREG_OFFSET_CAPTURE);
                if (count($matches[0]) !== 1) {
                    continue;
                }
                [$text, $offset] = $matches[0][0];
                $remaining = trim(Str::squish(substr_replace($subject, '', $offset, strlen($text))), ' ,.!?');
                if ($remaining !== '' && ! preg_match('~\A(?:найди(?:те)?|покажи(?:те)?|find(?: me)?|show(?: me)?)\z~iu', $remaining)) {
                    $subject = $remaining;
                    $conditions[$key] = $text;
                }
            }
        }

        return ['start' => $sequence, 'last' => $sequence, 'original' => $query, 'subject' => $subject,
            'effective' => $query, 'conditions' => $conditions, 'seen' => []];
    }

    public static function edit(string $query, ?array $topic = null): ?array
    {
        $text = mb_trim(Str::squish($query), " \t.,!?…");
        if (preg_match('~^(?:(?:теперь|now)\s+)?(?:только|only)\s+(фото(?:графии)?|photographs?|photos?)(?:[.,! ]+(?:покажи ещ[её]|show more))?$~iu', $text, $m)) {
            return ['key' => 'media', 'value' => $m[1]];
        }
        $removals = [
            'color' => 'любой цвет|цвет не важен|убери(?:те)? условие цвета|any colo[u]?r|remove the colo[u]?r (?:restriction|requirement)|colo[u]?r does not matter',
            'background' => 'любой фон|фон не важен|убери(?:те)? условие фона|any background|remove the background (?:restriction|requirement)|background does not matter',
            'style' => 'любой стиль|стиль не важен|убери(?:те)? условие стиля|any style|remove the style (?:restriction|requirement)',
            'quantity' => 'любое количество|количество не важно|any number|remove the count (?:restriction|requirement)',
        ];
        foreach ($removals as $key => $pattern) {
            if (preg_match('~\A(?:'.$pattern.')\z~iu', $text)) {
                return ['key' => $key, 'value' => null];
            }
        }

        $now = config('ai.assistant_query_recovery_enabled') ? '|now' : '';
        $text = preg_replace('~\A(?:(?:а|and|but)\s+)?(?:(?:только|лучше|теперь|only|preferably|make (?:it|them)|instead'.$now.')[,\s]+)?~iu', '', $text);
        $text = preg_replace('~\s+(?:instead|please|пожалуйста)\z~iu', '', $text);
        if (config('ai.assistant_query_recovery_enabled')) {
            if (AssistantQueryRules::content($text) === $text && AssistantQueryRules::backgroundOnly($text)) {
                return ['key' => 'background', 'value' => $text];
            }
            $hasBackground = isset($topic['conditions']['background'])
                || (isset($topic['subject']) && AssistantQueryRules::backgroundOnly($topic['subject']));
            if ($hasBackground && preg_match('~\A(?<prefix>на|on|against)\s+(?:(?:a|an|the)\s+)?'.self::COLOR.'\z~iu', $text, $match)) {
                return ['key' => 'background', 'value' => $text.(mb_strtolower($match['prefix']) === 'на' ? ' фоне' : ' background')];
            }
            $text = preg_replace('~\A('.self::COLOR.')\s+ones?\z~iu', '$1', $text);
        }
        foreach (self::conditionPatterns() as $key => $pattern) {
            if (preg_match('~\A'.$pattern.'\z~iu', $text)) {
                return ['key' => $key, 'value' => $text];
            }
        }

        return null;
    }

    public static function apply(array $topic, array $edit, int $sequence): ?array
    {
        $key = $edit['key'];
        if (config('ai.assistant_query_recovery_enabled') && $key === 'background' && $topic['conditions'] === []
            && AssistantQueryRules::backgroundOnly($topic['subject'])) {
            $topic['subject'] = ''; // Topics saved by R2B can store a standalone background as the subject.
        }
        if ($topic['subject'] === '' && ($key !== 'background' || $edit['value'] === null)) {
            return null;
        }
        $conditionPatterns = self::conditionPatterns();
        if (preg_match('~(?<![\pL\d-])'.$conditionPatterns[$key].'(?![\pL\d-])~iu', $topic['subject'])
            || ($key === 'quantity' && preg_match('/\b(?:несколько|много|мало|several|many|few|a pair)\b/iu', $topic['subject']))) {
            return null; // An unparsed existing constraint would make the edit ambiguous.
        }
        if ($edit['value'] === null) {
            unset($topic['conditions'][$key]);
        } else {
            $topic['conditions'][$key] = $edit['value'];
        }
        $effective = implode(', ', array_filter([trim($topic['subject'], ' ,.!?'), ...array_values($topic['conditions'])],
            fn ($part) => $part !== ''));
        if (Str::length($effective) > config('ai.assistant_history.max_query_chars')) {
            return null;
        }
        $topic['last'] = $sequence;
        $topic['effective'] = $effective;

        return $topic;
    }

    private static function conditionPatterns(): array
    {
        $background = config('ai.assistant_query_recovery_enabled')
            ? '(?:'.self::BACKGROUND.'|в\s+'.self::COLOR.'\s+фоне|с\s+'.self::COLOR.'\s+фоном|'.self::COLOR.'\s+фон)'
            : self::BACKGROUND;

        return ['media' => '(?:фото|фотографи[яию]|photos?|photographs?)', 'background' => $background, 'color' => self::COLOR, 'style' => self::STYLE, 'quantity' => self::QUANTITY];
    }
}
