<?php

namespace App\Services\Search;

/** Small bilingual vocabulary for relating grounded query spans to the predominantly English Vision text. */
final class AssistantConstraintTerms
{
    // Whole phrases only. The first alias is the English label used by Vision metadata.
    private const COMPOUND_SUBJECTS = [
        'waterfowl|water bird|water birds|водоплавающая птица|водоплавающие птицы|водоплавающую птицу',
        'basketball hoop|basketball hoops|basketball rim|basketball rims|баскетбольное кольцо|баскетбольного кольца|баскетбольным кольцом|баскетбольном кольце|баскетбольные кольца',
        'traffic light|traffic lights|traffic signal|traffic signals|светофор|светофора|светофором|светофоры',
        'fire hydrant|fire hydrants|пожарный гидрант|пожарного гидранта|пожарным гидрантом|пожарные гидранты',
        'suspension bridge|suspension bridges|подвесной мост|подвесного моста|подвесным мостом|подвесные мосты',
        'street lamp|street lamps|streetlight|streetlights|уличный фонарь|уличного фонаря|уличным фонарем|уличные фонари',
        'building|buildings|здание|здания|зданием|здании',
        'skyscraper|skyscrapers|небоскреб|небоскреба|небоскребом|небоскребы',
        'clock tower|clock towers|часовая башня|часовой башни|часовую башню|башня с часами',
    ];

    private const SUBJECTS = [
        'pond ponds пруд пруда пруде пруду пруды прудом',
        'stem stems стебель стебле стебля стебли', 'branch branches ветка ветке ветви ветку', 'rock rocks скала скале камень камне',
        'bird birds птица птицы птиц птицу', 'sparrow sparrows воробей воробья воробьев воробьи',
        'parrot parrots попугай попугая попугаев попугаи', 'cockatiel cockatiels корелла кореллы кореллу',
        'hawk hawks falcon falcons сокол сокола ястреб ястреба', 'pelican pelicans пеликан пеликана пеликанов пеликаны',
        'duck ducks утка уток утки утку селезень', 'man male мужчины мужчина мужчину мужчины мужик men',
        'woman women женщина женщину женщины женщин female', 'person people human humans люди людей человек человека людьми людям человеку человеком',
        'child children baby infant toddler boy ребенок ребенка малыш малыша дети детей детях детьми младенец младенца мальчик мальчика',
        'beard beards борода бороды бородой бороду', 'hat hats cap caps шапка шляпа кепка кепку кепке кепкой шляпе',
        'dragon dragons дракон дракона драконы драконов', 'tiger tigers тигр тигра тигры тигров',
        'castle castles замок замка замком', 'bridge bridges мост моста мостом', 'water вода воды водой',
        'stream creek brook ручей ручья ручьем', 'river rivers река рекой реки реку',
        'plate plates тарелка тарелки тарелку тарелок', 'bowl bowls миска миску миски чаша чашу чаши',
        'cup cups чашка чашки чашку кружка кружки', 'vase vases ваза вазу вазе вазы',
        'flower flowers цветок цветка цветком цветы цветов цветами', 'costume costumes outfit outfits наряд наряда костюм костюмы костюма костюме',
        'caftan kaftan coat кафтан кафтана кафтане',
        'dress dresses gown gowns платье платья платьем', 'jacket jackets пиджак пиджаке куртка куртке',
        'boat boats лодка лодки лодок лодку', 'ship ships корабль корабли корабля кораблей судно судна суда',
        'mountain mountains гора горы гор горная горный', 'landscape landscapes пейзаж пейзажи пейзажа',
        'tree trees дерево деревья деревьев', 'basket baskets корзина корзине корзину',
        'oar paddle весло весла веслом', 'astronaut astronauts астронавт космонавт астронавта космонавта',
        'pacifier dummy соска соской соску', 'glasses spectacles очки очках очков',
        'zebra zebras зебра зебру зебры', 'bicycle bicycles велосипед велосипеды велосипеда',
    ];

    private const COLORS = [
        'red красный красная красное красные красном красного красной красную красными', 'blue синий синяя синее синие синем синего синей синюю',
        'yellow желтый желтая желтое желтые желтом желтого желтой желтую', 'white белый белая белое белые белом белого белой белую',
        'black черный черная черное черные черном черного черной черную', 'green зеленый зеленая зеленое зеленые зеленом зеленого зеленой зеленую',
        'brown коричневый коричневая коричневое коричневые коричневом коричневого', 'orange оранжевый оранжевая оранжевое оранжевом',
        'pink розовый розовая розовое розовом', 'purple violet фиолетовый фиолетовая фиолетовом',
        'gray grey серый серая серое серые сером', 'turquoise бирюзовый бирюзовая бирюзовом', 'burgundy бордовый бордовая бордовом',
    ];

    private const ATTRIBUTES = [
        'dry|сухой|сухом|сухая|сухую', 'wet|мокром|мокрой|мокрый', 'bare|голой|голом',
        'bearded|бородатый|бородатого|с бородой|with a beard|with beard|a beard|beard',
        'embroidered|вышитый|вышитая|вышитое|с вышивкой|with embroidery|embroidery',
        'striped|полосатый|полосатая|полосатой|в полоску', 'crested|with a crest|raised crest|с хохолком|хохолок',
        'stone|каменный|каменная|каменного|из камня|made of stone', 'wooden|деревянный|деревянная|made of wood',
    ];

    private const FORMATS = [
        'photograph photo photography фотография фото снимок', 'painting paintings картина картины живопись',
        'illustration illustrations иллюстрация иллюстрации', 'drawing drawings рисунок рисунки рисунке sketch набросок',
        'logo logos логотип логотипы emblem знак', 'print prints гравюра гравюры', 'portrait портрет портреты',
    ];

    private const STYLES = [
        'watercolor|watercolour|акварель|акварельный|акварельная|акварельные',
        'black and white|monochrome|grayscale|greyscale|черно белый|черно белая|черно белое|черно белые|черно белом|монохром',
        'abstract|абстрактный|абстрактная|абстрактное|абстракция',
        'minimalist|minimalism|минимализм|минималистичный',
        'ink|тушь|тушью', 'impressionism|impressionist|импрессионизм',
    ];

    private const SCENES = [
        'forest woods woodland лес лесу лесом', 'sea ocean море морем океан океаном',
        'mountains mountain гора горах горы гор', 'harbor harbour port гавань порту порт',
        'night nighttime nocturnal ночь ночью ночной ночная', 'city urban город городе городской',
        'space космос космосе космический', 'indoors interior помещение помещении интерьер',
    ];

    private const RELATIONS = [
        'background_of|на фоне|in the background',
        'above|over|над|выше|spanning|crossing|через',
        'below|under|под|ниже',
        'beside|next to|near|рядом|рядом с|возле|у',
        'left of|to the left of|слева от', 'right of|to the right of|справа от',
        'in front of|перед', 'behind|позади|за',
        'on|на', 'wearing|wears|в|в одежде',
    ];

    public static function normalize(string $text): string
    {
        $text = str_replace('ё', 'е', mb_strtolower($text, 'UTF-8'));

        return trim(preg_replace('/[^\pL\pN]+/u', ' ', $text) ?? '');
    }

    /** @return non-empty-list<string>|list<never> */
    public static function forms(string $type, string $text): array
    {
        $text = self::normalize($text);
        $text = preg_replace('/^(?:the|a|an) /', '', $text);
        $table = match ($type) {
            'object', 'presence' => self::SUBJECTS,
            'color', 'background_color' => self::COLORS,
            'attribute' => self::ATTRIBUTES,
            'media' => self::FORMATS,
            'style' => self::STYLES,
            'scene' => self::SCENES,
            'relation' => self::RELATIONS,
            default => [],
        };
        if ($type === 'background_color') {
            $text = preg_replace('/^(?:on|against|на) /u', '', $text);
            $text = preg_replace('/^(?:a|the|mostly|predominantly|преимущественно) /u', '', $text);
            $text = preg_replace('/ (?:background|backdrop|фон|фоне)$/u', '', $text);
        }
        if ($type === 'scene') {
            $text = preg_replace('/^(?:in|at|within|в|на) /u', '', $text);
        }
        foreach ($table as $row) {
            $forms = explode(str_contains($row, '|') ? '|' : ' ', $row);
            if (in_array($text, $forms, true)) {
                return array_values(array_unique($forms));
            }
        }

        // Unknown subject names can still match a short literal label. Unknown binding cues abstain.
        return in_array($type, ['object', 'presence', 'scene', 'style'], true)
            && preg_match('/\A[\pL\pN]+(?: [\pL\pN]+){0,2}\z/u', $text) ? [$text] : [];
    }

    public static function pattern(array $forms): string
    {
        return '(?:'.implode('|', array_map(fn ($form) => preg_quote($form, '~'), $forms)).')';
    }

    public static function colorForms(): string
    {
        static $pattern;

        return $pattern ??= self::pattern(explode(' ', implode(' ', self::COLORS)));
    }

    public static function semanticObjects(string $text): array
    {
        $forms = self::forms('object', $text);
        $label = self::normalize($text);
        foreach (self::COMPOUND_SUBJECTS as $group) {
            $aliases = explode('|', $group);
            if (in_array($label, $aliases, true)) {
                return match ($aliases[0]) {
                    'building' => [...$aliases, 'skyscraper', 'skyscrapers'],
                    'waterfowl' => [...$aliases, ...self::forms('object', 'duck'), ...self::semanticObjects('goose'), ...self::semanticObjects('swan')],
                    default => $aliases,
                };
            }
        }
        foreach (['goose geese гусь гуси гусей гуся', 'spoonbill spoonbills колпица колпицы колпиц',
            'swan swans лебедь лебеди лебедей', 'starling starlings скворец скворцы скворцов'] as $spellings) {
            $aliases = explode(' ', $spellings);
            if (in_array($label, $aliases, true)) {
                return $aliases;
            }
        }
        foreach (self::subjectGroups() as [$names, $members]) {
            if (in_array($label, $names, true)) {
                return array_values(array_unique([...$forms, ...$names, ...$members]));
            }
        }

        return $forms;
    }

    /** Open search uses directional category membership. A child is not evidence of an adult. */
    public static function openObjects(string $source, ?string $concept): array
    {
        $forms = self::semanticObjects($source);
        $label = self::normalize($source);
        if (in_array($label, explode(' ', 'person people human humans человек человека человеком люди людей людьми'), true)) {
            return array_values(array_unique([...$forms, ...self::semanticObjects('man'), ...self::semanticObjects('woman'),
                ...self::semanticObjects('child'), 'girl', 'girls', 'adult', 'adults', 'teenager', 'teenagers']));
        }
        if (in_array($label, explode(' ', 'девушка девушки девушек девушку девушке девушкой'), true)) {
            return [$label, 'young woman', 'young women'];
        }

        return count($forms) < 2 && $concept !== null
            ? array_values(array_unique([...$forms, ...self::semanticObjects($concept)])) : $forms;
    }

    public static function semanticMedia(string $text): array
    {
        $label = self::normalize($text);
        foreach (['photograph' => 'photos photographs фотографию фотографии фотографий снимки',
            'painting' => 'картину картин картиной',
            'drawing' => 'наброски рисунков рисунка', 'illustration' => 'иллюстрацию иллюстраций'] as $format => $inflections) {
            if (in_array($label, explode(' ', $inflections), true)) {
                return self::forms('media', $format);
            }
        }

        return self::forms('media', $text);
    }

    public static function semanticColor(string $kind, string $text): array
    {
        $label = self::normalize($text);
        $plural = ['красных' => 'red', 'синих' => 'blue', 'голубых' => 'blue', 'желтых' => 'yellow', 'зеленых' => 'green',
            'белых' => 'white', 'черных' => 'black', 'серых' => 'gray', 'розовых' => 'pink', 'оранжевых' => 'orange',
            'фиолетовых' => 'purple', 'коричневых' => 'brown'];
        $instrumental = ['красным' => 'red', 'синим' => 'blue', 'голубым' => 'blue', 'желтым' => 'yellow',
            'зеленым' => 'green', 'белым' => 'white', 'черным' => 'black', 'серым' => 'gray', 'розовым' => 'pink',
            'оранжевым' => 'orange', 'фиолетовым' => 'purple', 'коричневым' => 'brown'];

        return self::forms($kind, $plural[$label] ?? $instrumental[$label] ?? $text);
    }

    public static function alternativeSubjects(array $forms): array
    {
        $groups = array_map(fn ($group) => [...$group[0], ...$group[1]], self::subjectGroups());
        if (! array_any($groups, fn ($group) => array_intersect($forms, $group) !== [])) {
            return [];
        }

        return array_values(array_unique(array_merge(...array_filter($groups, fn ($group) => array_intersect($forms, $group) === []))));
    }

    private static function subjectGroups(): array
    {
        static $groups;

        return $groups ??= [
            [self::forms('object', 'bird'), array_merge(
                explode(' ', 'goose geese waterfowl swan swans spoonbill spoonbills tern terns heron herons starling starlings cormorant cormorants raven ravens crow crows гусь гуси гусей цапля цапли скворец скворцы'),
                ...array_map(fn ($name) => self::forms('object', $name), ['duck', 'pelican', 'parrot', 'sparrow', 'hawk', 'cockatiel']),
            )],
            [explode(' ', 'turtle turtles tortoise tortoises terrapin terrapins черепаха черепахи черепах черепаху'), []],
            [self::forms('object', 'dragon'), []],
            [explode(' ', 'costume costumes outfit outfits garment garments clothing apparel наряд наряды нарядов наряда костюм костюмы костюмов костюма одежда одежды'),
                array_merge(...array_map(fn ($name) => self::forms('object', $name), ['dress', 'jacket', 'caftan']))],
            [explode(' ', 'ornament ornaments brooch brooches pendant pendants buckle buckles clasp clasps украшение украшения украшений брошь броши подвеска подвески пряжка пряжки'), []],
            [explode(' ', 'fish fishes рыба рыбы рыб'), []],
            [explode(' ', 'dog dogs собака собаки собак'), []],
            [explode(' ', 'cat cats кошка кошки кошек кот коты котов'), []],
        ];
    }

    public static function oppositeRelation(array $forms): array
    {
        $opposite = ['above' => 'below', 'below' => 'above', 'left of' => 'right of', 'right of' => 'left of',
            'in front of' => 'behind', 'behind' => 'in front of'][$forms[0]] ?? null;

        return $opposite === null ? [] : self::forms('relation', $opposite);
    }
}
