<?php

namespace App\Services\Search;

final class AssistantVisionV1Matching
{
    private const FORMATS = [
        'photo' => 'photograph|photographs|photo|photos|фотография|фотографии|фотографию|фото|снимок|снимки',
        'painting' => 'painting|paintings|oil painting|watercolor|watercolour|картина|картины|живопись',
        'drawing' => 'drawing|drawings|sketch|sketches|рисунок|рисунки|набросок|наброски',
        'illustration' => 'illustration|illustrations|digital art|digital artwork|иллюстрация|иллюстрации|иллюстрацию',
        'render' => 'digital rendering|digital render|3d rendering|3d render|cgi render|цифровой рендер|рендер',
        'engraving' => 'engraving|engravings|etching|etchings|woodcut|lithograph|гравюра|гравюры',
        'print' => 'print|prints',
        'logo' => 'logo|logos|emblem|логотип|логотипы',
    ];

    private const MODIFIER = 'close up|black and white|wildlife|documentary|studio|macro|aerial|color|colour|'
        .'vintage|archival|historical|sepia toned|digital|detailed|minimalist|abstract|traditional|watercolor|watercolour|'
        .'realistic|photographic|photorealistic|photo realistic|stylized|hand drawn|pen and brown ink|ink wash|ink|'
        .'fan|still life|landscape|portrait|oil|tempera|figurative|monochromatic|monochrome|'
        .'черно белая|черно белый|цветная|цветной|цифровая|детальная|фотореалистичная';

    public static function formatTarget(string $label, array $legacyForms): ?string
    {
        $label = AssistantConstraintTerms::normalize($label);
        $fallback = null;
        foreach (self::FORMATS as $format => $forms) {
            $spellings = explode('|', $forms);
            if (in_array($label, $spellings, true)) {
                return $format;
            }
            if ($fallback === null && array_intersect($legacyForms, $spellings) !== []) {
                $fallback = $format;
            }
        }

        return $fallback;
    }

    /** Read the asserted outer medium, stopping before the subject of the image. */
    public static function formatAssertion(string $sentence): ?array
    {
        $head = implode('|', self::FORMATS);
        $pattern = '~\A(?:(?:this|it|the image|the artwork|the work|this image|the medium) is )?'
            .'(?<negation>not )?(?:a |an |the )?(?:(?:'.self::MODIFIER.') ){0,3}(?<head>'.$head.')'
            .'(?=$| (?:of|by|from|in|on|depict\pL*|show\pL*|featur\pL*|composed|created|executed|от|с|на которой)(?: |$))~u';
        if (preg_match($pattern, $sentence, $match)) {
            return ['format' => self::formatTarget($match['head'], []), 'negated' => $match['negation'] !== ''];
        }

        $caption = '~\A(?<scene>[\pL\pN]+(?: [\pL\pN]+){0,4} (?:perch\pL*|stand\pL*|sit\pL*|pos(?:e|es|ed|ing))'
            .'(?: [\pL\pN]+){0,9}) in (?:a |an |the |this )(?:(?:'.self::MODIFIER.') ){0,3}(?<head>'.$head.')'
            .'(?=$| (?:with|one|both|taken|captured)(?: |$))~u';
        if (preg_match($caption, $sentence, $match)
            && ! preg_match('~\b(?:'.$head.'|looking|looks|watching|watches|depicts|showing|shows|holding|holds|studying)\b~u', $match['scene'])) {
            return ['format' => self::formatTarget($match['head'], []), 'negated' => false];
        }

        return null;
    }

    public static function formatMatches(string $requested, string $observed): bool
    {
        return $requested === $observed || ($requested === 'print' && $observed === 'engraving');
    }

    public static function incidentalClothingInPortrait(string $sentence, array $forms): bool
    {
        if (array_intersect($forms, AssistantConstraintTerms::semanticObjects('costume')) === []) {
            return false;
        }

        // A named garment, or a composition explicitly about clothing, can still be the target.
        return preg_match('~\A(?:a |an |the )?(?:formal |historical |engraved )?portrait of '
            .'(?:a |an |the )?(?:[\pL\pN]+ ){0,3}(?:man|woman|person|figure|gentleman|lady) '
            .'(?:in|wearing|dressed in) (?:[\pL\pN]+ ){0,4}(?:attire|clothing|garb)(?= |$)~u', $sentence) === 1
            && preg_match('~\b(?:focus\pL* on|highlight\pL*|emphasiz\pL*|showcas\pL*)\b~u', $sentence) !== 1;
    }

    public static function incidentalClothingDetail(string $sentence): bool
    {
        return preg_match('~\b(?:texture and detail|details?|texture) (?:in|of|on) (?:the )?(?:attire|clothing|garb)\b~u', $sentence) === 1;
    }
}
