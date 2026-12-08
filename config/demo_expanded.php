<?php

$nature = ['commons', 'openverse', 'smithsonian'];
$art = ['commons', 'artic', 'met', 'smithsonian', 'openverse'];
$theme = static fn (string $label, array $queries, array $terms, array $sources, int $quota = 50) => [
    'label' => $label, 'quota' => $quota, 'queries' => $queries, 'synonyms' => $terms,
    'sources' => $sources, 'max_per_query' => $quota === 50 ? 18 : 2,
];

return [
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
        'science' => $theme('Космос и наука', ['moon crater photograph', 'nebula telescope', 'laboratory microscope science', 'spacecraft orbit'], ['moon', 'nebula', 'telescope', 'spacecraft', 'laboratory', 'microscope', 'planet', 'galaxy', 'astronomy'], ['nasa', ...$nature]),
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
