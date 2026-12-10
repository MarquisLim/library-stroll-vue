<?php

namespace App\Services\DemoContent;

final class NoaaOceanAdapter implements ContentSource
{
    private const TERMS = 'https://oceanexplorer.noaa.gov/faqs/';

    public function candidates(string $query, string $type): iterable
    {
        if ($type !== 'image') {
            return;
        }
        $http = app(SourceHttp::class);
        $config = config('demo_content.sources.noaa-ocean');
        $size = $config['page_size'] ?? 20;
        for ($page = 1; $page <= $config['max_pages']; $page++) {
            $rows = $http->get('noaa-ocean', $config['search_endpoint'], [
                'search' => $query, 'per_page' => $size, 'page' => $page, '_embed' => 'wp:featuredmedia',
            ]);
            foreach ($rows as $row) {
                $id = $row['id'] ?? null;
                $credit = ContentItem::text($row['acf']['credit'] ?? '');
                if (! is_int($id) || isset($http->known['noaa-ocean:'.$id])
                    || ($row['acf']['type'] ?? null) !== 'image'
                    || ! preg_match('/\ANOAA Ocean Exploration(?:, (?:20\d{2}\b|Windows to the Deep\b|Beyond the Blue\b)[^,\/&]+)?\z/i', $credit)) {
                    continue;
                }
                $assetId = $row['featured_media'] ?? null;
                if (! is_int($assetId) || $assetId < 1) {
                    continue;
                }
                $media = $row['_embedded']['wp:featuredmedia'][0] ?? null;
                if (($media['id'] ?? null) !== $assetId || ! in_array($media['mime_type'] ?? null, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                    continue;
                }
                $title = ContentItem::text($row['title']['rendered'] ?? '');
                $alt = ContentItem::text($media['alt_text'] ?? '');
                $caption = $row['excerpt']['rendered'] ?? '';
                $evidence = $title.' '.$alt.' '.ContentItem::text($caption);
                $rightsText = $evidence.' '.ContentItem::text($row['content']['rendered'] ?? '')
                    .' '.ContentItem::text($media['description']['rendered'] ?? '').' '.ContentItem::text($media['caption']['rendered'] ?? '');
                if (preg_match('/copyright|©|all rights reserved|used with permission|with permission from/i', $rightsText)
                    || preg_match('/\b(?:map|chart|diagram|wallpaper|illustration|graphic|logo)\b/i', $title.' '.$alt)
                    || ! preg_match('/\b(?:underwater|deep[- ]sea|seafloor|sea floor|at a depth of|during (?:an? |the )?(?:ROV )?dive)\b/i', $evidence)) {
                    continue;
                }
                $source = $row['link'] ?? '';
                [, $fact] = SourceDescription::capture($caption, 'excerpt.rendered', $source, 'en');
                yield new ContentItem('noaa-ocean', (string) $id, 'image', $source, $media['source_url'] ?? '',
                    $title, 'NOAA Ocean Exploration', 'Public Domain', self::TERMS, ['underwater', 'deep-sea'],
                    attribution_text: $credit, language: 'en',
                    original_metadata: ['metadata_origin' => 'noaa_ocean_exploration_multimedia', 'media_id' => $assetId,
                        'publication_date' => $row['date'] ?? null, 'image_credit' => $credit,
                        'description_provenance' => $fact]);
            }
            if (count($rows) < $size) {
                break;
            }
        }
    }
}
