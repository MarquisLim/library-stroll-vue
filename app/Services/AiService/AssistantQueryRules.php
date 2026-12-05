<?php

namespace App\Services\AiService;

use App\Services\Search\AssistantConstraintTerms;

/** A closed grammar. Anything outside it is left to the structured parser. */
final class AssistantQueryRules
{
    public const SWITCH_CUE = 'теперь|а теперь|now|and now';

    private const REQUEST = 'найди(?:те)?|покажи(?:те)?|подбери(?:те)?|ищу|хочу(?: увидеть)?|мне нуж[а-яё]+|нуж[а-яё]+'
        .'|find(?: me)?|show(?: me)?|search for|look for|i want(?: to see)?|i would like(?: to see)?';

    private const BACKGROUND = '(?:background|backdrop|фон(?:а|е|ом|у)?)';

    public static function content(string $query): string
    {
        $text = trim($query, " \t\r\n.,!?");
        $text = preg_replace('~\A(?:(?:'.self::SWITCH_CUE.')[,\s]+)?(?:(?:please|пожалуйста)[,\s]+)?'
            .'(?:'.self::REQUEST.')(?=[,\s]|$)[,\s]*~iu', '', $text);
        $text = preg_replace('~\A(?:just|просто|please|пожалуйста)[,\s]+~iu', '', $text);

        return trim(preg_replace('~(?:[,\s]+(?:please|пожалуйста)|\s+for me)\z~iu', '', $text));
    }

    public static function backgroundOnly(string $query): bool
    {
        return preg_match('~\A(?:(?:на|on|against|with)\s+)?(?:(?:a|an|the)\s+)?(?<color>\pL+)\s+'.self::BACKGROUND.'\z~iu',
            self::content($query), $match) && AssistantConstraintTerms::semanticColor('background_color', $match['color']) !== [];
    }

    public static function parse(string $query): ?array
    {
        if (mb_strlen($query) > 500 || preg_match('~[<>"/;:«»]|\b(?:или|or|не только|not only)\b~iu', $query)) {
            return null;
        }
        $text = self::content($query);
        $text = preg_replace('~\A(?:(?:a|an|some|the)\s+)?(?:images?|pictures?|изображени[ея]|картинк[уи])\s+(?:(?:of|с)\s+)?~iu', '', $text);
        $objects = $conditions = $ambiguities = [];
        if (preg_match('~\A(?:(?<prefix>.+?)(?:,\s*(?:(?:на|on|against|with)\s+)?|\s+(?:на|on|against|with)\s+)|(?:(?:на|on|against|with)\s+)?)'
            .'(?:(?:a|an|the)\s+)?(?<color>\pL+)\s+'.self::BACKGROUND.'\z~iu', $text, $background)
            && AssistantConstraintTerms::semanticColor('background_color', $background['color']) !== []) {
            $conditions[] = ['kind' => 'background_color', 'text' => $background['color']];
            $text = $background['prefix'];
        }
        if (preg_match('~\A(?:(?:a|an|some|the)\s+)?(?<format>\pL+)(?:\s+(?:(?:of|с)\s+)?(?<subject>.+))?\z~iu', $text, $media)
            && AssistantConstraintTerms::semanticMedia($media['format']) !== []) {
            $conditions[] = ['kind' => 'media', 'text' => $media['format']];
            $text = $media['subject'] ?? '';
        }
        if ($text === '') {
            return $conditions === [] ? null : self::validated($query, compact('objects', 'conditions', 'ambiguities'));
        }
        // Optional styles and excluded objects are recognized only as unambiguous final phrases.
        if (preg_match('~\A(?<subject>.+?),\s*(?<cue>preferably|ideally|желательно|предпочтительно)\s+(?<style>.+)\z~iu', $text, $preference)
            && count(AssistantConstraintTerms::forms('style', $preference['style'])) > 1) {
            $text = $preference['subject'];
            $conditions[] = ['kind' => 'style', 'text' => $preference['style'], 'mode' => 'preferred', 'cue' => $preference['cue']];
        }
        if (preg_match('~\A(?<subject>.+?)\s+(?<cue>without|без)\s+(?<other>.+)\z~iu', $text, $excluded)
            && self::knownObject($other = self::withoutArticle($excluded['other']))) {
            $text = $excluded['subject'];
            $conditions[] = ['kind' => 'presence', 'text' => $other, 'mode' => 'excluded', 'cue' => $excluded['cue']];
        }
        $secondary = null;
        if (preg_match('~\A(?<subject>.+?)\s+(?<link>by|next to|near|beside|above|below|under|behind|in front of'
            .'|on|left of|right of|у|возле|рядом с|над|под|на|перед|позади|слева от|справа от)\s+(?<other>.+)\z~iu', $text, $relation)
            && self::knownObject($other = self::withoutArticle($relation['other']))) {
            $text = $relation['subject'];
            $secondary = ['name' => $other, 'role' => 'additional'];
            $conditions[] = ['kind' => 'relation', 'text' => $relation['link'], 'target' => 1, 'other' => 2];
        }
        $object = self::object($text, $conditions);
        if ($object === null) {
            return null;
        }
        $objects = $secondary === null ? [$object] : [$object, $secondary];

        return self::validated($query, compact('objects', 'conditions', 'ambiguities'));
    }

    private static function object(string $text, array &$conditions): ?array
    {
        $object = [];
        if (preg_match('~\A(?<count>(?:(?<cue>at least|at most|exactly|не менее|не более|ровно)\s+)?(?<number>\pL+|\d+))\s+(?<subject>.+)\z~iu', $text, $count)
            && ($n = AssistantQueryStructure::number($count['number'])) !== null) {
            $op = match (AssistantConstraintTerms::normalize($count['cue'] ?? '')) {
                'at least', 'не менее' => 'at_least',
                'at most', 'не более' => 'at_most',
                default => 'exact',
            };
            $object['count'] = ['op' => $op, 'text' => $count['count'], 'n' => $n];
            $text = $count['subject'];
        }
        $text = self::withoutArticle($text);
        foreach (['~\A(?<color>\pL+)\s+(?<name>.+)\z~u', '~\A(?<name>.+?),\s*(?<color>\pL+)\z~u'] as $pattern) {
            if (preg_match($pattern, $text, $color) && AssistantConstraintTerms::semanticColor('color', $color['color']) !== []
                && self::knownObject($color['name'])) {
                $text = $color['name'];
                $conditions[] = ['kind' => 'color', 'text' => $color['color'], 'target' => 1];
                break;
            }
        }

        return self::knownObject($text) ? ['name' => $text, ...$object] : null;
    }

    private static function withoutArticle(string $text): string
    {
        return preg_replace('/\A(?:a|an|the|some)\s+/iu', '', trim($text));
    }

    private static function knownObject(string $text): bool
    {
        return preg_match('/\A[\pL-]+(?:\s+[\pL-]+){0,2}\z/u', $text)
            && count(AssistantConstraintTerms::semanticObjects($text)) > 1;
    }

    private static function validated(string $query, array $plan): ?array
    {
        return AssistantQueryStructure::decode(json_encode($plan, JSON_THROW_ON_ERROR), $query);
    }
}
