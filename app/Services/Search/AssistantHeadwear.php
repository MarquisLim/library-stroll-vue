<?php

namespace App\Services\Search;

use App\Services\AiService\AssistantQueryRules;

final class AssistantHeadwear
{
    private const CAP = 'кепк(?:а|и|у|е|ой|ах|ами)|бейсболк(?:а|и|у|е|ой|ах)|(?:baseball |ball |flat )?caps?';

    private const HAT = 'шляп(?:а|ы|у|е|ой|ах|ами)|hats?';

    public const CAP_FORMS = ['cap', 'caps', 'кепка', 'кепки', 'кепке', 'кепках', 'бейсболка', 'бейсболке'];

    public const HAT_FORMS = ['hat', 'hats', 'шляпа', 'шляпе', 'шляпах'];

    public static function terms(string $text): array
    {
        $normalized = AssistantConstraintTerms::normalize($text);

        return match (true) {
            (bool) preg_match('~\b(?:baseball caps?|ball caps?|бейсболк\pL*)\b~u', $normalized)
                => ['baseball cap', 'baseball caps', 'ball cap', 'ball caps', 'бейсболка', 'бейсболке'],
            (bool) preg_match('~\bflat caps?\b~u', $normalized) => ['flat cap', 'flat caps'],
            self::kind($text) === 'cap' => self::CAP_FORMS,
            self::kind($text) === 'hat' => self::HAT_FORMS,
            default => [],
        };
    }

    public static function kind(string $span): ?string
    {
        $text = AssistantConstraintTerms::normalize($span);

        return match (true) {
            (bool) preg_match('~\b(?:'.self::CAP.')\b~iu', $text) => 'cap',
            (bool) preg_match('~\b(?:'.self::HAT.')\b~iu', $text) => 'hat',
            default => null,
        };
    }

    public static function requiresBinding(string $query): bool
    {
        return (bool) preg_match('~\b(?:wearing|wears|with|in|в)\s+(?:(?:a|an|the)\s+)?(?:[\pL-]+\s+){0,2}(?:'
            .self::CAP.'|'.self::HAT.')\b~iu', AssistantQueryRules::content($query));
    }

    public static function local(string $query): ?array
    {
        $text = AssistantQueryRules::visualContent(AssistantQueryRules::content($query));
        $person = 'man|men|woman|women|people|person|мужчин(?:а|у|ы)?|женщин(?:а|у|ы)?|люд(?:и|ей)|человек[а-я]*';
        if (! preg_match('~\A(?:(?<media>фото|фотографи[яию]|photos?|photographs?)\s+(?:of\s+)?)?'
            .'(?:(?:a|the|some)\s+)?(?<person>'.$person.')\s+(?:wearing|with|in|в)\s+(?:(?:a|the)\s+)?'
            .'(?<headwear>'.self::CAP.'|'.self::HAT.')\z~iu', $text, $match)) {
            return null;
        }
        $conditions = [['kind' => 'attribute', 'text' => $match['headwear'], 'target' => 1]];
        if ($match['media'] !== '') {
            $conditions[] = ['kind' => 'media', 'text' => $match['media']];
        }

        $object = ['name' => $match['person'], 'role' => 'primary'];
        if (preg_match('~\Aмужчин~iu', $match['person'])) {
            $object['concept'] = 'man';
        }

        return ['objects' => [$object], 'conditions' => $conditions,
            'ambiguities' => [], 'precise_headwear' => true];
    }

    public static function refine(string $query, array $theme, int $sequence): ?array
    {
        $query = AssistantConstraintTerms::normalize($query);
        $ru = preg_match('/\p{Cyrillic}/u', $query);
        if (! preg_match('~\A(?:(?:нет|no)\s+)?(?:только|нужн[ыао]? именно|именно|only|i need|i meant|just)\s+(?:a\s+)?'
            .self::CAP.'(?:\s+(?:это\s+)?(?:не|а не|not|rather than)\s+(?:a\s+)?(?:'.self::HAT.')(?:\s+(?:а|but)\s+(?:a\s+)?'.self::CAP.')?)?\z~iu', $query)) {
            return null;
        }
        $replace = '~\b(?<link>в\s+|(?:in|wearing|with)\s+(?:(?:a|the)\s+)?)(?:'.self::CAP.'|'.self::HAT.')\b~iu';
        $original = $theme['effective'];
        if (preg_match_all($replace, $original) !== 1 || preg_match('~\b(?:без|не|without|not|and|or|или)\b~iu', $original)) {
            return null;
        }
        $change = static function (string $text) use ($replace): string {
            return preg_replace_callback($replace, function (array $match): string {
                if (self::kind($match[0]) === 'cap') {
                    return $match[0];
                }
                if (mb_strtolower(trim($match['link'])) === 'в') {
                    return $match['link'].(preg_match('~шляпах\z~iu', $match[0]) ? 'кепках' : 'кепке');
                }
                $link = preg_replace('~(?:a|the)\s*\z~i', '', $match['link']);

                return $link.(preg_match('~hats\z~i', $match[0]) ? 'caps' : 'a cap');
            }, $text);
        };
        foreach (['subject', 'effective'] as $key) {
            $theme[$key] = $change($theme[$key]);
        }
        if (isset($theme['catalog'])) {
            $theme['catalog']['visual'] = $change($theme['catalog']['visual']);
            unset($theme['catalog_visual_topic']);
        }
        if ($theme['effective'] !== $original) {
            $theme['seen'] = [];
        }
        $theme['last'] = $sequence;

        return ['theme' => $theme, 'edit' => ['key' => 'headwear', 'value' => $ru ? 'кепка' : 'cap']];
    }
}
