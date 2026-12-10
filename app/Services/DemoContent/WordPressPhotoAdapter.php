<?php

namespace App\Services\DemoContent;

use Illuminate\Http\Client\RequestException;

final class WordPressPhotoAdapter implements ContentSource
{
    private const LICENSE = 'https://creativecommons.org/publicdomain/zero/1.0/';

    public function candidates(string $query, string $type): iterable
    {
        if ($type !== 'image' || ! preg_match('/\A[a-z][a-z0-9-]*\z/', $query)) {
            return;
        }
        $http = app(SourceHttp::class);
        $configuration = config('demo_content.sources.wp-photo');
        $tag = $http->get('wp-photo', '/photo-tags', ['slug' => $query, 'per_page' => 1])[0] ?? null;
        if (($tag['slug'] ?? null) !== $query || ! is_int($tag['id'] ?? null) || empty($tag['name'])) {
            return;
        }
        $size = $configuration['page_size'] ?? 25;
        for ($page = 1; $page <= $configuration['max_pages']; $page++) {
            try {
                $rows = $http->get('wp-photo', $configuration['search_endpoint'], [
                    'photo-tags' => ['terms' => [$tag['id']]],
                    'page' => $page, 'per_page' => $size, '_embed' => 'author,wp:featuredmedia',
                ]);
            } catch (RequestException $error) {
                if ($error->response->status() === 400 && $error->response->json('code') === 'rest_post_invalid_page_number') {
                    break;
                }
                throw $error;
            }
            foreach ($rows as $row) {
                $id = $row['id'] ?? null;
                $pageUrl = $row['link'] ?? '';
                $media = $row['_embedded']['wp:featuredmedia'][0] ?? [];
                $mediaUrl = $media['source_url'] ?? '';
                if (! is_int($id) || isset($http->known['wp-photo:'.$id])
                    || ($row['status'] ?? null) !== 'publish' || ($row['type'] ?? null) !== 'photo'
                    || ! in_array($tag['id'], $row['photo-tags'] ?? [], true)
                    || ! preg_match('~\Ahttps://wordpress\.org/photos/photo/[a-z0-9-]+/\z~', $pageUrl)
                    || ! preg_match('~\Ahttps://pd\.w\.org/20\d\d/\d\d/[a-z0-9_.-]+\.(?:jpe?g|png|webp)\z~i', $mediaUrl)
                    || ($row['featured_media'] ?? 0) < 1 || $row['featured_media'] !== ($media['id'] ?? null)) {
                    continue;
                }
                $creator = ContentItem::text($row['_embedded']['author'][0]['name'] ?? '');
                if ($creator === '') {
                    continue;
                }
                [, $description] = SourceDescription::capture($row['content']['rendered'] ?? null, 'content.rendered', $pageUrl);
                yield new ContentItem('wp-photo', (string) $id, 'image', $pageUrl, $mediaUrl,
                    ContentItem::text($row['title']['rendered'] ?? ''), $creator, 'CC0', self::LICENSE,
                    [ContentItem::text($tag['name'])], attribution_text: $creator, medium: 'photography',
                    original_metadata: ['metadata_origin' => 'wordpress_photo_directory', 'photo_tag' => $tag['slug'],
                        'media_id' => $media['id'], 'source_usage_policy' => 'https://wordpress.org/photos/license/',
                        'publication_date' => $row['date'] ?? null, 'description_provenance' => $description]);
            }
            if (count($rows) < $size) {
                break;
            }
        }
    }
}
