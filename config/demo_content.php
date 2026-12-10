<?php

$source = fn ($url, $search, $detail, $hosts, $types = ['image'], $enabled = true, $template = null, $key = null) => [
    'enabled' => $enabled, 'base_url' => $url, 'search_endpoint' => $search, 'detail_endpoint' => $detail,
    'media_url_template' => $template, 'allowed_media_hosts' => $hosts, 'api_key' => $key,
    'request_timeout' => 45, 'connect_timeout' => 10, 'rate_limit' => 1, 'retry_attempts' => 2,
    'retry_delay' => 1000, 'max_pages' => 3, 'weight' => 1, 'supported_media_types' => $types,
];

$config = [
    'unknown_creator_labels' => ['unknown', 'unknown artist', 'anonymous', 'неизвестен', 'автор неизвестен'],
    'relevance' => ['threshold' => 2, 'weights' => ['title' => 2, 'subject_tags' => 3, 'categories' => 3, 'classification' => 2, 'description' => 1]],
    'small_quota_threshold' => 10, 'metadata_cache_limit' => 256, 'checkpoint_every' => 25,
    'diagnostic_candidates' => 5, 'diagnostic_page_size' => 10, 'diagnostic_max_pages' => 1,
    'diagnostic_queries' => ['met' => 'landscape', 'artic' => 'landscape', 'commons' => 'landscape', 'nasa' => 'moon', 'openverse' => 'landscape', 'smithsonian' => 'landscape', 'gbif' => '212 2025', 'cleveland' => 'portrait of a woman', 'noaa-ocean' => 'coral', 'wp-photo' => 'cat'],
    'max_creator_share' => .25,
    'max_source_share' => .65,
    'root' => storage_path('app/demo-import'),
    'user_agent' => env('DEMO_CONTENT_USER_AGENT', 'LibraryStrollDemo/1.0 (local research catalog; contact: https://github.com/MarquisLim/library-stroll-vue)'),
    'max_image_bytes' => 15 * 1024 * 1024, 'max_video_bytes' => 100 * 1024 * 1024,
    'max_pixels' => 40000000, 'max_video_seconds' => 180, 'failure_threshold' => 3,
    'avatar_script' => base_path('scripts/demo-avatars.mjs'),
    'nasa_license_url' => 'https://www.nasa.gov/nasa-brand-center/images-and-media/',
    'sources' => [
        'met' => $source('https://collectionapi.metmuseum.org', '/public/collection/v1.1/search', '/public/collection/v1/objects/{id}', ['images.metmuseum.org', 'collectionapi.metmuseum.org']),
        'artic' => $source('https://api.artic.edu/api/v1', '/artworks/search', '/artworks/{id}', ['www.artic.edu'], template: 'https://www.artic.edu/iiif/2/{image_id}/full/843,/0/default.jpg'),
        'commons' => $source('https://commons.wikimedia.org', '/w/api.php', '/w/api.php', ['upload.wikimedia.org'], ['image', 'video'])
            + ['expanded_rate_limit' => .25],
        'nasa' => $source('https://images-api.nasa.gov', '/search', '/asset/{id}', ['images-assets.nasa.gov'], ['image', 'video']),
        'openverse' => [...$source('https://api.openverse.org/v1', '/images/', '/images/{id}/', ['live.staticflickr.com', 'images.unsplash.com', 'upload.wikimedia.org', 'images.metmuseum.org', 'www.artic.edu'], enabled: (bool) env('OPENVERSE_ENABLED', false)),
            'client_id' => env('OPENVERSE_CLIENT_ID'), 'client_secret' => env('OPENVERSE_CLIENT_SECRET'), 'token_endpoint' => '/auth_tokens/token/'],
        'smithsonian' => $source('https://api.si.edu/openaccess/api/v1.0', '/search', '/content/{id}', ['ids.si.edu', 'nmaahc.si.edu'], enabled: (bool) env('SMITHSONIAN_ENABLED', false), key: env('SMITHSONIAN_API_KEY')),
        'gbif' => array_replace($source('https://api.gbif.org/v1', '/occurrence/search', '/occurrence/{id}',
            ['inaturalist-open-data.s3.amazonaws.com']), ['rate_limit' => .75, 'request_timeout' => 20]),
        'cleveland' => array_replace($source('https://openaccess-api.clevelandart.org/api', '/artworks', '/artworks/{id}',
            ['openaccess-cdn.clevelandart.org']), ['request_timeout' => 20]),
        'noaa-ocean' => array_replace($source('https://oceanexplorer.noaa.gov/wp-json/wp/v2', '/multimedia', '/media/{id}',
            ['oceanexplorer.noaa.gov']), ['rate_limit' => .75, 'request_timeout' => 20]),
        'wp-photo' => array_replace($source('https://wordpress.org/photos/wp-json/wp/v2', '/photos', '/photos/{id}',
            ['pd.w.org']), ['rate_limit' => .9, 'request_timeout' => 20]),
    ],
    'presets' => ['balanced' => [
        'nature' => ['label' => 'Природа и пейзажи', 'quota' => 60, 'queries' => ['landscape', 'mountains', 'forest'], 'sources' => ['met', 'artic', 'commons']],
        'animals' => ['label' => 'Животные и птицы', 'quota' => 55, 'queries' => ['birds', 'animals', 'horses'], 'sources' => ['met', 'commons', 'artic']],
        'city' => ['label' => 'Город и архитектура', 'quota' => 50, 'queries' => ['architecture', 'city', 'buildings'], 'sources' => ['commons', 'artic', 'met']],
        'people' => ['label' => 'Портреты и люди', 'quota' => 45, 'queries' => ['portrait', 'people'], 'sources' => ['met', 'artic']],
        'abstract' => ['label' => 'Абстракция и геометрия', 'quota' => 40, 'queries' => ['abstract', 'geometric'], 'sources' => ['artic', 'commons']],
        'graphics' => ['label' => 'Иллюстрация и графика', 'quota' => 45, 'queries' => ['drawing', 'engraving', 'illustration'], 'sources' => ['met', 'artic']],
        'history' => ['label' => 'История и архивы', 'quota' => 35, 'queries' => ['historical', 'archive', 'antiquities'], 'sources' => ['met', 'commons', 'smithsonian']],
        'science' => ['label' => 'Наука и технологии', 'quota' => 35, 'queries' => ['science', 'technology', 'laboratory'], 'sources' => ['nasa', 'commons', 'smithsonian']],
        'space' => ['label' => 'Космос', 'quota' => 30, 'queries' => ['moon', 'galaxy', 'space'], 'sources' => ['nasa', 'commons']],
        'transport' => ['label' => 'Транспорт', 'quota' => 30, 'queries' => ['train', 'aircraft', 'transport'], 'sources' => ['commons', 'nasa']],
        'sea' => ['label' => 'Морская тематика', 'quota' => 30, 'queries' => ['ships', 'ocean', 'seascape'], 'sources' => ['met', 'commons', 'artic']],
        'food' => ['label' => 'Еда и натюрморты', 'quota' => 30, 'queries' => ['still life', 'fruit', 'food'], 'sources' => ['met', 'artic']],
        'plants' => ['label' => 'Растения и цветы', 'quota' => 45, 'queries' => ['flowers', 'botanical', 'plants'], 'sources' => ['met', 'commons', 'artic']],
        'culture' => ['label' => 'Культура и мода', 'quota' => 25, 'queries' => ['costume', 'fashion', 'festival'], 'sources' => ['met', 'artic', 'smithsonian']],
        'fantasy' => ['label' => 'Фантастика и фэнтези', 'quota' => 25, 'queries' => ['mythology', 'dragon', 'fantasy'], 'sources' => ['met', 'commons', 'artic']],
        'sport' => ['label' => 'Спорт и движение', 'quota' => 20, 'queries' => ['sport', 'athletics', 'dance'], 'sources' => ['commons', 'artic']],
    ]],
];
$synonyms = require __DIR__.'/demo_relevance.php';
foreach ($config['presets']['balanced'] as $key => &$theme) {
    $theme['synonyms'] = $synonyms[$key];
    $theme['sources'][] = 'openverse';
}
unset($theme);
$config['sources']['smithsonian']['search_query_template'] = '{query} AND online_media_type:Images';
$config['sources']['smithsonian']['media_url_template'] = 'https://ids.si.edu/ids/iiif/{image_id}/full/!1200,1200/0/default.jpg';
$pilot = ['nature' => 8, 'animals' => 8, 'city' => 7, 'people' => 6, 'graphics' => 7, 'space' => 5, 'plants' => 5, 'history' => 4];
foreach ($pilot as $key => $quota) {
    $config['presets']['pilot'][$key] = $config['presets']['balanced'][$key];
    $config['presets']['pilot'][$key]['quota'] = $quota;
}
$config['presets']['pilot']['graphics']['label'] = 'Живопись и графика';
$config['presets']['pilot']['graphics']['synonyms'] = array_merge($config['presets']['pilot']['graphics']['synonyms'], ['painting', 'paintings', 'живопись']);
$config['presets']['pilot']['graphics']['queries'][] = 'painting';
$config['presets']['pilot']['space']['label'] = 'Космос и технологии';
$config['presets']['pilot']['history']['label'] = 'История и культура';
$config['presets']['pilot']['space']['synonyms'] = array_merge($config['presets']['pilot']['space']['synonyms'], $config['presets']['balanced']['science']['synonyms']);
$config['presets']['pilot']['space']['queries'][] = 'technology';
$config['presets']['pilot']['history']['synonyms'] = array_merge($config['presets']['pilot']['history']['synonyms'], $config['presets']['balanced']['culture']['synonyms']);
$config['presets']['pilot']['history']['queries'][] = 'culture';

$config['presets']['vision-quality'] = [
    'birds' => ['label' => 'Птицы', 'quota' => 10, 'queries' => ['sparrow bird perched', 'kingfisher bird', 'duck bird water'],
        'synonyms' => ['bird', 'birds', 'sparrow', 'kingfisher', 'duck', 'owl', 'eagle', 'птица', 'птицы'], 'sources' => ['commons', 'met', 'artic']],
    'portraits' => ['label' => 'Портреты', 'quota' => 10, 'queries' => ['portrait photograph face', 'portrait painting', 'studio portrait photograph'],
        'synonyms' => ['portrait', 'portraits', 'self-portrait', 'headshot', 'портрет'], 'sources' => ['commons', 'met', 'artic']],
    'vehicles' => ['label' => 'Транспорт', 'quota' => 10, 'queries' => ['train railway locomotive', 'vintage automobile', 'airplane aircraft'],
        'synonyms' => ['train', 'locomotive', 'railway', 'car', 'automobile', 'aircraft', 'airplane', 'bicycle', 'vehicle'], 'sources' => ['commons', 'artic', 'met']],
    'sports' => ['label' => 'Спорт', 'quota' => 10, 'queries' => ['wrestling', 'baseball', 'fencing', 'tennis', 'gymnastics'],
        'queries_by_source' => ['commons' => ['incategory:"CC-BY-4.0" basketball player', 'incategory:"CC-BY-4.0" long jump',
            'incategory:"CC-BY-4.0" football match', 'incategory:"CC-BY-4.0" tennis match']],
        'max_per_query' => 4, 'exclude' => ['angel', 'biblical', 'mythological', 'wrestling gods'],
        'synonyms' => ['sport', 'sports', 'athletics', 'athlete', 'football', 'basketball', 'tennis', 'long jump', 'runner', 'running', 'gymnastics',
            'wrestling', 'wrestler', 'baseball', 'fencing', 'fencer'], 'sources' => ['met', 'artic', 'commons']],
    'objects' => ['label' => 'Предметная съёмка', 'quota' => 10, 'queries' => ['vase', 'teapot', 'bottle', 'cup', 'ceramic bowl isolated object'],
        'max_per_query' => 3,
        'queries_by_source' => ['commons' => ['incategory:"CC-BY-4.0" ceramic bowl', 'incategory:"CC-Zero" sculpture vase',
            'incategory:"CC-BY-4.0" cup isolated still life']],
        'synonyms' => ['bowl', 'vase', 'cup', 'bottle', 'vessel', 'teapot', 'ceramic', 'porcelain', 'tableware'], 'sources' => ['met', 'artic', 'commons']],
];

$config['presets'] += require __DIR__.'/demo_expanded.php';

return $config;
