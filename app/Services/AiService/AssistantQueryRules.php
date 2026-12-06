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

    private const BACKGROUND_PHRASE = '(?:(?:a|an|the)\s+)?(?<color>\pL+)\s+'.self::BACKGROUND;

    public static function content(string $query): string
    {
        $text = self::withoutSpeaker(trim($query, " \t\r\n.,!?"));
        $text = preg_replace('~\A(?:(?:'.self::SWITCH_CUE.')[,\s]+)?(?:(?:please|пожалуйста)[,\s]+)?'
            .'(?:'.self::REQUEST.')(?=[,\s]|$)[,\s]*~iu', '', $text);
        $text = preg_replace('~\A(?:just|просто|please|пожалуйста)[,\s]+~iu', '', $text);

        return trim(preg_replace('~(?:[,\s]+(?:please|пожалуйста)|\s+for me)\z~iu', '', $text));
    }

    public static function withoutSpeaker(string $query): string
    {
        return preg_replace('~\A(?:(?:вы|you|user|пользователь):\s*){1,4}~iu', '', $query);
    }

    public static function visualContent(string $text): string
    {
        return preg_replace('~\A(?:любые|любая|любую|any)\s+(?=изображени|фотографи|фото\b|картинк|images?\b|pictures?\b|photos?\b|photographs?\b)~iu', '', $text);
    }

    public static function backgroundOnly(string $query): bool
    {
        return preg_match('~\A(?:(?:на|в|с|on|against|with)\s+)?'.self::BACKGROUND_PHRASE.'\z~iu',
            self::content($query), $match) && AssistantConstraintTerms::semanticColor('background_color', $match['color']) !== [];
    }

    public static function parse(string $query): ?array
    {
        $text = self::visualContent(self::content($query));
        if (mb_strlen($query) > 500 || preg_match('~[<>"/;:«»]|\b(?:или|or|не только|not only)\b~iu', $text)) {
            return null;
        }
        $text = preg_replace('~\A(?:(?:a|an|some|the)\s+)?(?:images?|pictures?|изображени[ея]|картинк[уи])\s+(?:(?:of|с)\s+)?~iu', '', $text);
        // Telegraphic Russian catalog searches use plural "картины" as a generic request for images.
        // An explicit construction such as "картина с ... фоном" retains its medium condition.
        if (self::genericPaintingCue($query)) {
            $text = preg_replace('~\Aкартины\s+~iu', '', $text);
        }
        $objects = $conditions = $ambiguities = [];
        if (preg_match('~\Aна\s+(?<format>фото|фотографии)\s+(?:должн[оыа]\s+быть|видн[оыа])\s+(?<subject>.+)\z~iu', $text, $description)) {
            $conditions[] = ['kind' => 'media', 'text' => $description['format']];
            $text = $description['subject'];
        }
        if (($background = self::background($text)) !== null) {
            $conditions[] = ['kind' => 'background_color', 'text' => $background['color']];
            $text = $background['subject'];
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
        if ((preg_match('~\A(?<subject>.+?)(?:,?\s+а)?[,]?\s+(?<link>на фоне)\s+(?<other>.+)\z~iu', $text, $layer)
            || preg_match('~\A(?<subject>.+?),?\s+with\s+(?<other>.+?)\s+(?<link>in the background)\z~iu', $text, $layer))
            && ($secondary = self::object($layer['other'], $conditions, target: 2)) !== null) {
            $text = $layer['subject'];
            $secondary['role'] = 'additional';
            $conditions[] = ['kind' => 'relation', 'text' => $layer['link'], 'target' => 1, 'other' => 2];
        } elseif (preg_match('~\A(?<subject>.+?)\s+(?:and|и)\s+(?<other>.+)\z~iu', $text, $pair)
            && ($secondary = self::object($pair['other'], $conditions, target: 2)) !== null) {
            $text = $pair['subject'];
        } elseif (preg_match('~\A(?<subject>.+?)\s+(?<link>by|next to|near|beside|above|below|under|behind|in front of'
            .'|on|left of|right of|у|возле|рядом с|над|под|на|перед|позади|слева от|справа от)\s+(?<other>.+)\z~iu', $text, $relation)
            && ($secondary = self::object($relation['other'], $conditions, target: 2)) !== null) {
            $text = $relation['subject'];
            $secondary['role'] = 'additional';
            $conditions[] = ['kind' => 'relation', 'text' => $relation['link'], 'target' => 1, 'other' => 2];
        }
        $object = self::object($text, $conditions);
        if ($object === null) {
            return null;
        }
        $objects = $secondary === null ? [$object] : [$object, $secondary];

        return self::validated($query, compact('objects', 'conditions', 'ambiguities'));
    }

    public static function genericPaintingCue(string $query): bool
    {
        return preg_match('~\Aкартины\s+'.self::BACKGROUND_PHRASE.'\z~iu', self::content($query), $match)
            && AssistantConstraintTerms::semanticColor('background_color', $match['color']) !== [];
    }

    /** Identify spans wholly accounted for by a color/background phrase. */
    public static function backgroundRoleConflict(string $query, array $plan): bool
    {
        $text = AssistantConstraintTerms::normalize(self::content($query));
        $withoutBackground = preg_replace_callback('~\b'.self::BACKGROUND_PHRASE.'\b~u',
            fn ($match) => AssistantConstraintTerms::semanticColor('background_color', $match['color']) === [] ? $match[0] : ' ', $text);
        if ($withoutBackground === $text) {
            return false;
        }

        return array_any($plan['objects'], function ($object) use ($text, $withoutBackground) {
            $pattern = '~\b'.preg_quote(AssistantConstraintTerms::normalize($object['name']), '~').'\b~u';

            return preg_match($pattern, $text) && ! preg_match($pattern, $withoutBackground);
        });
    }

    private static function background(string $text): ?array
    {
        $link = '(?:на|в|с|on|against|with)';
        foreach ([
            '~\A(?:(?<subject>.+?)(?:,\s*(?:'.$link.'\s+)?|\s+'.$link.'\s+)|(?:'.$link.'\s+)?)'.self::BACKGROUND_PHRASE.'\z~iu',
            '~\A(?<subject>[\pL-]+)\s+'.self::BACKGROUND_PHRASE.'\z~iu',
            '~\A'.self::BACKGROUND_PHRASE.'\s+(?<subject>[\pL-]+)\z~iu',
        ] as $index => $pattern) {
            if (preg_match($pattern, $text, $match) && AssistantConstraintTerms::semanticColor('background_color', $match['color']) !== []
                && ($index === 0 || self::knownObject($match['subject']))) {
                return $match;
            }
        }

        return null;
    }

    private static function object(string $text, array &$conditions, int $target = 1): ?array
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
                $conditions[] = ['kind' => 'color', 'text' => $color['color'], 'target' => $target];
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
