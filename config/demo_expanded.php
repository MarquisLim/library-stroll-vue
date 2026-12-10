<?php

$nature = ['commons', 'openverse', 'smithsonian'];
$art = ['commons', 'artic', 'met', 'smithsonian', 'openverse'];
$theme = static fn (string $label, array $queries, array $terms, array $sources, int $quota = 50) => [
    'label' => $label, 'quota' => $quota, 'queries' => $queries, 'synonyms' => $terms,
    'sources' => $sources, 'max_per_query' => $quota === 50 ? 18 : 2,
];

$profiles = [
    'expanded-multimodal-v1' => [
        'birds' => $theme('Птицы', ['bird perched branch', 'waterfowl lake', 'bird flight', 'raptor nest', 'bird illustration'], ['bird', 'birds', 'waterfowl', 'duck', 'sparrow', 'kingfisher', 'hawk', 'owl', 'eagle', 'parrot'], $art),
        'wildlife' => $theme('Дикие животные', ['wild mammals forest deer', 'savanna zebra elephant herd', 'fox in snow', 'wildlife illustration'], ['wildlife', 'mammal', 'deer', 'zebra', 'elephant', 'fox', 'wolf', 'bear', 'giraffe', 'wild animal'], $art),
        'pets' => $theme('Домашние животные', ['cat indoor window', 'dog running park', 'domestic rabbit', 'pets painting'], ['cat', 'dog', 'rabbit', 'pet', 'kitten', 'puppy', 'domestic animal'], $art),
        'insects' => $theme('Насекомые', ['butterfly on flower macro', 'beetle leaf', 'bee pollination', 'dragonfly wings', 'insect illustration'], ['insect', 'butterfly', 'beetle', 'bee', 'dragonfly', 'moth', 'ant'], $art),
        'underwater' => $theme('Подводный мир', ['coral reef underwater fish', 'jellyfish dark ocean', 'sea turtle swimming', 'underwater plants'], ['underwater', 'coral', 'fish', 'jellyfish', 'sea turtle', 'marine life', 'diving'], $nature),
        'plants' => $theme('Цветы и растения', ['wildflower meadow macro', 'orchid leaves', 'cactus pot', 'botanical illustration', 'flower watercolor'], ['flower', 'plant', 'orchid', 'cactus', 'botanical', 'blossom', 'tulip', 'fern'], $art),
        'woods_fields' => $theme('Леса и зелёные поля', ['green field landscape', 'sunlit forest path', 'forest aerial view', 'meadow landscape painting'], ['forest', 'field', 'meadow', 'woodland', 'pasture', 'woods', 'grassland'], $art),
        'mountains' => $theme('Горы и пейзажи', ['mountain lake reflection', 'mountain snow ridge', 'hiking landscape cliffs', 'mountain landscape watercolor'], ['mountain', 'mountains', 'peak', 'ridge', 'cliff', 'valley', 'alps'], $art),
        'water' => $theme('Море, реки и озёра', ['sea coast waves', 'river meander aerial', 'lake reflection dusk', 'seascape painting'], ['sea', 'ocean', 'river', 'lake', 'coast', 'seascape', 'waterfall', 'shore'], $art),
        'men' => $theme('Мужские портреты', ['portrait of a man photograph', 'male portrait outdoors', 'portrait of a man painting', 'man portrait drawing'], ['portrait of a man', 'portrait of man', 'male portrait', 'man portrait', 'portrait of a gentleman', 'men portraits', 'portraits of men', 'portrait male'], $art),
        'women' => $theme('Женские портреты', ['portrait of a woman photograph', 'female portrait outdoors', 'portrait of a woman painting', 'woman portrait drawing'], ['portrait of a woman', 'portrait of woman', 'female portrait', 'woman portrait', 'portrait of a lady', 'portraits of women', 'portrait female'], $art),
        'everyday' => $theme('Семья и повседневная жизнь', ['family group portrait', 'people cooking at home', 'daily life market', 'domestic scene drawing'], ['family', 'domestic scene', 'daily life', 'household', 'cooking', 'market', 'everyday life'], $art),
        'architecture' => $theme('Архитектура', ['modern library architecture interior', 'stone arch bridge', 'skyscraper facade', 'architecture drawing'], ['architecture', 'building', 'bridge', 'arch', 'temple', 'skyscraper', 'facade'], $art),
        'streets' => $theme('Города и улицы', ['street scene rainy city', 'night street market', 'city square pedestrians', 'street scene painting'], ['street', 'city', 'urban', 'pedestrian', 'town square', 'cityscape', 'market street'], $art),
        'vehicles' => $theme('Транспорт', ['railway train locomotive', 'cars street transport', 'aircraft airport side', 'bicycle street', 'ship harbor transport'], ['train', 'railway', 'car', 'automobile', 'aircraft', 'airplane', 'bicycle', 'transport', 'vehicle', 'ship'], $art),
        'sports' => $theme('Спорт', ['football match athlete', 'tennis player court', 'gymnastics competition', 'baseball pitching', 'wrestling fencing'], ['sport', 'athletics', 'athlete', 'football', 'tennis', 'basketball', 'wrestling', 'baseball', 'fencing', 'gymnastics'], $art),
        'objects' => $theme('Еда и предметная съёмка', ['food plate cuisine photograph', 'fruit still life', 'ceramic bowl isolated object', 'vase teapot bottle studio'], ['food', 'fruit', 'still life', 'ceramic', 'vase', 'teapot', 'bottle', 'bowl', 'cup', 'porcelain', 'vessel'], $art),
        'science' => $theme('Космос и наука', ['moon crater photograph', 'nebula telescope', 'laboratory microscope science', 'spacecraft orbit'], ['moon', 'lunar surface', 'lunar module', 'nebula', 'telescope', 'spacecraft', 'laboratory', 'microscope', 'planet', 'galaxy', 'astronomy'], ['nasa', ...$nature]),
        'history' => $theme('История и культура', ['historical ceremony archival photograph', 'traditional costume festival', 'ancient artifact archaeology', 'historic illustration'], ['historical', 'festival', 'costume', 'ancient', 'artifact', 'archaeology', 'culture', 'ceremony', 'archive'], $art),
        'ornament' => $theme('Абстракция и орнаменты', ['geometric ornament textile', 'abstract painting composition', 'digital abstract pattern', 'decorative repeat pattern'], ['abstract', 'ornament', 'pattern', 'geometric', 'textile', 'arabesque', 'decorative'], $art),
    ],
    'expanded-video-v1' => [
        'nature' => $theme('Природа и животные', ['waterfall flowing', 'bird feeding', 'wildlife moving'], ['waterfall', 'bird', 'wildlife', 'nature', 'animal'], ['commons'], 4)
            + ['exclude' => ['crusher', 'crushers', 'ivory crush', 'quarry', 'rock crushing', 'videos of machines']],
        'city' => $theme('Город и транспорт', ['street tram moving', 'train arriving', 'city traffic time lapse'], ['street', 'tram', 'city', 'train', 'traffic'], ['commons'], 4),
        'sport' => $theme('Спорт', ['football match', 'tennis serve', 'skiing sport'], ['football', 'tennis', 'skiing', 'sport', 'athletics'], ['commons'], 4),
        'people' => $theme('Люди и повседневная жизнь', ['people market walking', 'cooking demonstration', 'daily life workshop'], ['people', 'market', 'cooking', 'workshop', 'daily life'], ['commons'], 4),
        'science' => $theme('Космос и наука', ['moon orbit animation', 'earth rotation', 'science experiment'], ['moon', 'orbit', 'earth', 'space', 'experiment', 'laboratory'], ['nasa', 'commons'], 4),
    ],
];

// GBIF indexes the iNaturalist open dataset. Photo rights are checked independently of the occurrence record.
foreach (['birds' => 212, 'wildlife' => 359, 'insects' => 216, 'plants' => 6] as $category => $taxon) {
    $profiles['expanded-multimodal-v1'][$category]['sources'][] = 'gbif';
    $profiles['expanded-multimodal-v1'][$category]['queries_by_source']['gbif'] = [
        "$taxon 2025", "$taxon 2024", "$taxon 2023",
    ];
}

foreach ([
    'architecture' => ['skyscraper', 'bridge architecture', 'building facade'],
    'streets' => ['street photograph', 'city street', 'cityscape'],
    'mountains' => ['mountain landscape', 'mountain photograph', 'snowy mountain'],
    'objects' => ['still life', 'teapot', 'ceramic bowl'],
    'men' => ['portrait of a man', 'portrait of a gentleman'],
    'women' => ['portrait of a woman', 'portrait of a lady'],
    'everyday' => ['family group', 'market scene', 'domestic scene'],
    'vehicles' => ['locomotive', 'railway photograph', 'ships in harbor'],
    'sports' => ['baseball', 'wrestling', 'fencing', 'athlete'],
    'history' => ['historical photograph', 'traditional costume', 'ceremony', 'archaeology'],
    'ornament' => ['geometric pattern', 'abstract composition', 'textile ornament'],
] as $category => $queries) {
    $profiles['expanded-multimodal-v1'][$category]['sources'][] = 'cleveland';
    $profiles['expanded-multimodal-v1'][$category]['queries_by_source']['cleveland'] = $queries;
}

$profiles['expanded-multimodal-v1']['science']['queries_by_source']['nasa'] = [
    'Apollo 11 lunar surface', 'Apollo lunar rover', 'Apollo 17 lunar surface', 'moon crater',
    'Saturn rings', 'Mars rover', 'Hubble nebula', 'Earth from orbit',
];
$profiles['expanded-multimodal-v1']['underwater']['sources'][] = 'noaa-ocean';
$profiles['expanded-multimodal-v1']['underwater']['queries_by_source']['noaa-ocean'] = [
    'coral', 'jellyfish', 'octopus', 'deep-sea fish', 'sponge', 'crab',
];

foreach ([
    'men' => ['portrait of a man', 'male portrait photograph'],
    'women' => ['portrait of a woman', 'female portrait photograph'],
    'everyday' => ['people cooking', 'family photography', 'daily life market'],
    'vehicles' => ['train at station', 'bicycle on street', 'airplane at airport'],
    'sports' => ['basketball player', 'football match', 'tennis player', 'long jump'],
] as $category => $queries) {
    $theme = &$profiles['expanded-multimodal-v1'][$category];
    $theme['queries_by_source']['commons'] = [
        ...array_map(fn (string $query) => 'incategory:"CC-BY-4.0" '.$query, $queries),
        ...$theme['queries'],
    ];
    unset($theme);
}

foreach ([
    'birds' => ['bird', 'duck', 'sparrow'],
    'wildlife' => ['wildlife', 'deer', 'squirrel'],
    'pets' => ['cat', 'dog', 'rabbit', 'kitten', 'puppy'],
    'insects' => ['butterfly', 'bee', 'beetle'],
    'underwater' => ['underwater', 'coral', 'jellyfish'],
    'plants' => ['flower', 'orchid', 'cactus'],
    'woods_fields' => ['forest', 'meadow', 'field', 'woodland'],
    'mountains' => ['mountain', 'mountains', 'valley', 'cliff'],
    'water' => ['river', 'lake', 'waterfall', 'ocean'],
    'everyday' => ['cooking', 'market', 'family'],
    'architecture' => ['architecture', 'building', 'bridge', 'facade'],
    'streets' => ['street', 'city', 'cityscape', 'urban'],
    'vehicles' => ['train', 'car', 'airplane', 'bicycle', 'ship'],
    'sports' => ['sport', 'sports', 'basketball', 'football', 'tennis'],
    'objects' => ['food', 'fruit', 'vase', 'bowl', 'cup'],
    'science' => ['moon', 'astronomy', 'telescope'],
    'history' => ['festival', 'costume', 'ceremony', 'archaeology'],
    'ornament' => ['pattern', 'abstract', 'ornament', 'textile'],
] as $category => $queries) {
    $profiles['expanded-multimodal-v1'][$category]['sources'][] = 'wp-photo';
    $profiles['expanded-multimodal-v1'][$category]['queries_by_source']['wp-photo'] = $queries;
}

foreach ([
    'birds' => ['bird perched branch', 'waterfowl lake', 'bird in flight', 'owl closeup', 'parrot in tree', 'duck swimming'],
    'wildlife' => ['wildlife deer forest', 'fox in snow', 'elephant herd', 'wild bear', 'giraffe safari'],
    'underwater' => ['coral reef scuba', 'underwater jellyfish', 'sea turtle underwater', 'deep sea fish'],
    'pets' => ['cat at home', 'dog running', 'domestic rabbit', 'pet portrait', 'kitten indoors', 'puppy on grass'],
    'insects' => ['butterfly on flower', 'beetle macro', 'bee pollination', 'dragonfly on plant', 'moth closeup'],
    'plants' => ['flower macro', 'potted cactus', 'orchid flower', 'fern leaf', 'tulip garden'],
    'mountains' => ['mountain lake reflection', 'mountain snow ridge', 'hiking landscape cliffs', 'mountain landscape watercolor', 'rocky mountain valley', 'snowy mountain panorama'],
    'water' => ['sea coast waves', 'river meander aerial', 'lake reflection dusk', 'seascape painting', 'waterfall in forest', 'rocky ocean shore'],
    'men' => ['male portrait', 'portrait of a man', 'man headshot', 'male portrait outdoors', 'studio portrait of a man', 'portrait of a man painting'],
    'women' => ['female portrait', 'portrait of a woman', 'woman headshot', 'female portrait outdoors', 'studio portrait of a woman', 'portrait of a woman painting'],
    'everyday' => ['people cooking at home', 'family group portrait', 'outdoor market', 'daily life', 'household activity'],
    'architecture' => ['modern library architecture interior', 'stone arch bridge', 'skyscraper facade', 'architecture drawing', 'brick building facade', 'contemporary architecture'],
    'streets' => ['street scene rainy city', 'night street market', 'city square pedestrians', 'street scene painting', 'pedestrian street photograph', 'modern urban street'],
    'vehicles' => ['railway train station', 'locomotive railway', 'airplane runway', 'bicycle on street', 'ship in harbor', 'city bus', 'parked car'],
    'sports' => ['football match', 'tennis player', 'gymnastics competition', 'basketball game', 'baseball pitcher', 'athlete long jump', 'sports cycling race', 'fencing competition'],
    'objects' => ['food plate cuisine photograph', 'fruit still life', 'ceramic bowl isolated object', 'vase teapot bottle studio', 'food overhead', 'porcelain cup', 'teapot still life'],
    'science' => ['telescope observation', 'moon crater', 'nebula telescope', 'astronomy galaxy', 'spacecraft', 'laboratory microscope', 'planet telescope photograph'],
    'woods_fields' => ['forest path', 'green meadow', 'sunlit woodland', 'grassy field'],
    'history' => ['historical ceremony archival photograph', 'traditional costume festival', 'ancient artifact archaeology', 'historic illustration', 'historical street archive', 'cultural festival costume'],
    'ornament' => ['geometric ornament textile', 'abstract painting composition', 'digital abstract pattern', 'decorative repeat pattern', 'decorative textile pattern'],
] as $category => $queries) {
    $profiles['expanded-multimodal-v1'][$category]['queries_by_source']['openverse'] = $queries;
}

$profiles['expanded-video-v1']['nature']['queries_by_source']['commons'] = [
    'incategory:"Videos of birds" bird feeding', 'incategory:"Videos of rivers" waterfall', 'wildlife in motion',
    'incategory:"Videos of animals" bird wildlife', 'close-up waterfall flowing',
];
$profiles['expanded-video-v1']['city']['queries_by_source']['commons'] = [
    'tram passing street', 'train arriving platform', 'bicycle city street',
    'incategory:"Videos of trams" street', 'city street traffic intersection',
];
$profiles['expanded-video-v1']['sport']['queries_by_source']['commons'] = [
    'incategory:"CC-BY-4.0" tennis serve', 'incategory:"CC-BY-4.0" swimming sport',
    'incategory:"CC-BY-4.0" football match', 'incategory:"CC-BY-4.0" sport fencing',
    'incategory:"Videos of sports" skiing', 'tennis serve', 'football match play', 'skiing downhill',
];
$profiles['expanded-video-v1']['people']['queries_by_source']['commons'] = [
    'incategory:"CC-BY-4.0" pottery workshop', 'incategory:"CC-BY-4.0" cooking demonstration',
    'incategory:"CC-BY-4.0" people market', 'incategory:"CC-BY-4.0" workshop demonstration',
    'food cooking demonstration', 'outdoor market people', 'pottery workshop', 'people walking daily life',
];
$profiles['expanded-video-v1']['science']['queries_by_source']['nasa'] = [
    'Apollo Moon rover', 'lunar surface footage', 'Earth orbit timelapse', 'Space Station orbit', 'Mars animation',
    'Gateway polar orbit', 'Earth from orbit timelapse', 'astronaut view earth rotating',
];

return $profiles;
