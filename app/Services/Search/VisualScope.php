<?php

namespace App\Services\Search;

/** Polarity of an object in a single normalized assertion. A local absence
 * cannot establish absence across the frame. A subtype only proves presence. */
final class VisualScope
{
    private const GLOBAL = '(?:in (?:the |this )?(?:image|scene|picture|frame|view|photo)|in view|anywhere|во всем кадре|в кадре|на (?:изображении|снимке|фото)|на всей картине)';
    private const NEG = '(?:no|not any|without|not a|not an|без|нет|отсутствуют|не видно) (?:(?:any|visible|discernible|никаких|видимых) )?';
    private const LOCAL = '(?:foreground|background|distance|shore|left|right|behind|near|beside|on the|in the middle|на берегу|вдали|рядом|слева|справа|на \pL+ плане|у \pL+|на фоне)';
    private const PEOPLE = 'people|person|persons|humans?|human figures|людей|люди|человек|человека|людьми|людям|человеком|человеку|людях';
    private const SUBTYPES = 'men|man|women|woman|child|children|adults?|infants?|babies|teenagers?|crowds?|hikers?|tourists?|boys?|girls?|pedestrians?'
        .'|swimmers?|cyclists?|runners?|fishermen|fisherman|skiers?|sailors?|surfers?|climbers?|athletes?|workers?|drivers?'
        .'|мужчин\pL*|женщин\pL*|дети|детей|детям|детьми|детях|ребенок|ребенк\pL*|мальчик\pL*|девоч\pL*|девуш\pL*|юнош\pL*|подрост\pL*'
        .'|толпа|турист\pL*|пешеход\pL*|плов(?:ец|ц\pL*)|рыбак\pL*|велосипедист\pL*|лыжник\pL*|альпинист\pL*|спортсмен\pL*|купальщи\pL*';

    public static function presence(string $unit, string $term, bool $people = false, bool $lake = false): array
    {
        if (! $people && ! $lake && ! preg_match('~\\b'.$term.'\\b~u', $unit)) {
            return [false, false];
        }
        if ($unit === '' || preg_match('~\b(?:perhaps|possibly|maybe|unclear|might|возможно|предположительно|неясно|not without|не без|не отсутствуют|not no)\b~u', $unit)) {
            return [false, false];
        }
        if ($people) {
            $term = '(?:'.self::PEOPLE.')';
        }
        if ($lake) {
            $term = '(?:'.$term.'|lakes? (?:nestled |set |located |situated )?(?:(?:surrounded|encircled|framed) by|between|amid|among|in) (?:the )?(?:snow capped |tall |high )?mountains|озер[оа] (?:окруженн\pL* горами|среди гор|в горах|у подножия гор))';
        }
        $affirmed = $absent = false;
        foreach (preg_split('~\b(?:but|however|yet|но|однако|зато)\b~u', $unit) as $clause) {
            $s = trim($clause);
            $negative = '(?:'.self::NEG.$term.'(?: (?:is |are )?(?:visible|present|shown|seen|depicted))?|'
                .$term.' (?:нет|не видно|отсутствуют|отсутствует|не видны|(?:are |is )?(?:absent|not visible|not present))'
                .($people ? '|(?:nobody|no one)(?: is)?(?: visible| present)?|никого нет|ни одного человека(?: нет)?' : '').')';
            // A preceding place or object can restrict even an apparently complete final negative.
            // Only accept frame-level prefixes for absence of people.
            $prefix = $people
                ? '^(?:'.self::GLOBAL.' )?(?:(?:there (?:are|is)|(?:the |this )?(?:image|scene|picture|frame|photo) (?:shows|contains)|'
                    .'(?:an? |the )?(?:(?:mountain|alpine) )?(?:lake|landscape)|(?:горное )?озеро|пейзаж) )?(?:with )?'
                : '\b';
            // Extend a frame-level negative over a coordinated list of nouns only.
            // A location, verb or new subject must not be swallowed by the list.
            $list = $people ? '(?: (?:and|or|nor|и|или|ни) (?:no |ни |нет )?(?:cars?|boats?|vehicles?|animals?|buildings?|trees?|машин|лодок|людей|животных|зданий|деревьев|'.self::SUBTYPES.'))*' : '';
            if (! preg_match('~\b'.self::LOCAL.'\b~u', $s)
                && preg_match('~'.$prefix.$negative.$list.'(?: '.self::GLOBAL.')?$~u', $s)) {
                $absent = true;
                continue;
            }
            $rest = preg_replace('~\b'.$negative.'\b~u', '', $s);
            $all = $people ? '(?:'.$term.'|'.self::SUBTYPES.')' : $term;
            if (preg_match('~\b'.$all.'\b~u', $rest)
                && ! preg_match('~\b(?:no|without|not|без|нет|не|ни одного|отсутствуют)\b.*\b'.$all.'\b|\b'.$all.' (?:нет|отсутствуют|не)\b~u', $rest)) {
                $affirmed = true;
            }
        }

        return [$affirmed, $absent];
    }

    public static function people(array $forms): bool
    {
        return in_array('people', $forms, true) || in_array('людей', $forms, true);
    }
}
