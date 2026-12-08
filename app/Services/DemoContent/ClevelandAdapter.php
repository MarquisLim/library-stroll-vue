<?php

namespace App\Services\DemoContent;

final class ClevelandAdapter implements ContentSource
{
    public function candidates(string $query, string $type): iterable
    {
        if ($type !== 'image') {
            return;
        }
        $config = config('demo_content.sources.cleveland');
        $size = $config['page_size'] ?? 25;
        for ($page = 0; $page < $config['max_pages']; $page++) {
            $response = app(SourceHttp::class)->get('cleveland', $config['search_endpoint'], [
                'q' => $query, 'cc0' => 1, 'has_image' => 1, 'limit' => $size, 'skip' => $page * $size,
            ]);
            $rows = $response['data'] ?? [];
            foreach ($rows as $row) {
                $image = $row['images']['web']['url'] ?? '';
                if (($row['share_license_status'] ?? null) !== 'CC0' || $image === '' || empty($row['id'])) {
                    continue;
                }
                $url = $row['url'] ?? '';
                $creator = implode('; ', array_filter(array_column($row['creators'] ?? [], 'description')));
                $tags = array_values(array_unique(array_filter([$row['type'] ?? '', $row['technique'] ?? '', ...($row['culture'] ?? [])])));
                [$description, $fact] = SourceDescription::capture($row['description'] ?? null,
                    'description', $url, 'en', 'CC0', 'The Cleveland Museum of Art');
                yield new ContentItem('cleveland', (string) $row['id'], 'image', $url, $image,
                    ContentItem::text($row['title'] ?? ''), ContentItem::text($creator) ?: null, 'CC0',
                    'https://creativecommons.org/publicdomain/zero/1.0/', $tags,
                    attribution_text: trim(($creator ? $creator.' · ' : '').'The Cleveland Museum of Art'),
                    original_description: $description, creation_date: $row['creation_date'] ?? null,
                    medium: $row['technique'] ?? null, language: 'en',
                    original_metadata: ['metadata_origin' => 'cleveland_open_access', 'image_variant' => 'web',
                        'classification' => $row['type'] ?? null, 'description_provenance' => $fact]);
            }
            if (count($rows) < $size) {
                break;
            }
        }
    }
}
