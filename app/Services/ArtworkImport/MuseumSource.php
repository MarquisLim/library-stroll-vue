<?php

namespace App\Services\ArtworkImport;

use App\Services\DemoContent\SourceHttp;
use App\Services\DemoContent\SourceDescription;
use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

class MuseumSource
{
    public const SOURCES = ['artic', 'met'];

    private const PAGE_SIZE = 40;

    public function __construct(private readonly SourceTags $tags) {}

    /** @return Generator<SourceArtwork> */
    public function candidates(string $source, string $query, int $page, int $maxPages, ?callable $skip = null): Generator
    {
        $pageSize = config("demo_content.sources.$source.page_size", self::PAGE_SIZE);
        $expanded = config('demo_content.expanded_capture', false);
        for ($current = $page; $current < $page + $maxPages; $current++) {
            $params = $source === 'artic'
                ? ['q' => $query, 'page' => $current, 'limit' => $pageSize,
                    'query' => ['bool' => ['filter' => [
                        ['term' => ['is_public_domain' => true]],
                        ['exists' => ['field' => 'image_id']],
                    ]]],
                    'fields' => 'id,title,image_id,is_public_domain,artist_title,date_display,medium_display,subject_titles,style_titles,classification_title,artwork_type_title'
                        .($expanded ? ',description,culture_titles,place_of_origin,category_titles,material_titles' : '')]
                : ['q' => $query ?: 'painting', 'hasImages' => 'true',
                    'offset' => ($current - 1) * $pageSize, 'limit' => $pageSize];

            $url = rtrim(config("demo_content.sources.$source.base_url"), '/').config("demo_content.sources.$source.search_endpoint");
            // JSON preserves boolean true. Bracket query encoding turns it into "1",
            // which the museum's Elasticsearch API rejects as a boolean.
            $queryParams = $source === 'artic'
                ? ['params' => json_encode($params, JSON_THROW_ON_ERROR)]
                : $params;
            if ($expanded && $source === 'met') {
                $queryParams = ['q' => $query ?: 'painting', 'hasImages' => 'true'];
            }
            $data = app(SourceHttp::class)->get($source, config("demo_content.sources.$source.search_endpoint"), $queryParams);
            $items = $source === 'artic' ? ($data['data'] ?? []) : ($data['objectIDs'] ?? []);
            if ($expanded && $source === 'met') {
                $items = array_slice($items, ($current - 1) * $pageSize, $pageSize);
            }
            if (! is_array($items) || $items === []) {
                return;
            }

            foreach ($items as $item) {
                $externalId = (string) ($source === 'met' ? $item : ($item['id'] ?? ''));
                if ($skip && $skip($externalId)) {
                    continue;
                }
                if ($source === 'met') {
                    try {
                        $item = app(SourceHttp::class)->get($source, str_replace('{id}', (string) (int) $item, config("demo_content.sources.$source.detail_endpoint")));
                    } catch (RequestException $e) {
                        if ($e->response->status() === 404) {
                            continue;
                        } throw $e;
                    }
                }
                $artwork = $source === 'artic' ? $this->fromArtic($item, $expanded) : $this->fromMet($item, $expanded);
                if ($artwork !== null) {
                    yield $artwork;
                }
            }
            if (count($items) < $pageSize) {
                return;
            }
        }
    }

    private function fromArtic(array $item, bool $expanded): ?SourceArtwork
    {
        if (($item['is_public_domain'] ?? false) !== true || empty($item['image_id']) || empty($item['id'])) {
            return null;
        }

        $url = 'https://www.artic.edu/artworks/'.(int) $item['id'];
        [$description, $fact] = SourceDescription::capture($item['description'] ?? null, 'description', $url, 'en',
            'CC BY 4.0', 'Art Institute of Chicago');

        return new SourceArtwork(
            source: 'artic', externalId: (string) (int) $item['id'],
            title: trim($item['title'] ?? '') ?: 'Untitled',
            artist: trim($item['artist_title'] ?? ''), date: trim($item['date_display'] ?? ''),
            medium: trim($item['medium_display'] ?? ''),
            sourceUrl: $url,
            imageUrl: str_replace('{image_id}', rawurlencode($item['image_id']), config('demo_content.sources.artic.media_url_template')),
            tags: $this->tags->normalize([
                ...($item['subject_titles'] ?? []), ...($item['style_titles'] ?? []),
                $item['classification_title'] ?? '', $item['artwork_type_title'] ?? '',
            ]),
            originalDescription: $expanded ? $description : null,
            enrichment: $expanded ? ['metadata_origin' => 'artic_collection_api', 'description_provenance' => $fact,
                'culture' => $item['culture_titles'] ?? [], 'place_of_origin' => $item['place_of_origin'] ?? null,
                'categories' => $item['category_titles'] ?? [], 'materials' => $item['material_titles'] ?? [],
                'classification' => $item['classification_title'] ?? null, 'media_variant' => 'iiif_configured'] : [],
        );
    }

    private function fromMet(array $item, bool $expanded): ?SourceArtwork
    {
        $image = ($item['primaryImageSmall'] ?? '') ?: ($item['primaryImage'] ?? '');
        if (($item['isPublicDomain'] ?? false) !== true || ! $image || empty($item['objectID'])) {
            return null;
        }

        return new SourceArtwork(
            source: 'met', externalId: (string) (int) $item['objectID'],
            title: trim($item['title'] ?? '') ?: 'Untitled',
            artist: trim($item['artistDisplayName'] ?? ''), date: trim($item['objectDate'] ?? ''),
            medium: trim($item['medium'] ?? ''),
            sourceUrl: 'https://www.metmuseum.org/art/collection/search/'.(int) $item['objectID'],
            imageUrl: $image,
            tags: $this->tags->normalize([
                ...array_column($item['tags'] ?? [], 'term'),
                $item['classification'] ?? '', $item['objectName'] ?? '',
            ]),
            enrichment: $expanded ? ['metadata_origin' => 'met_collection_api',
                'classification' => $item['classification'] ?? null, 'object_name' => $item['objectName'] ?? null,
                'culture' => $item['culture'] ?? null, 'period' => $item['period'] ?? null, 'dynasty' => $item['dynasty'] ?? null,
                'media_variant' => $image === ($item['primaryImage'] ?? null) ? 'primaryImage' : 'primaryImageSmall',
                'description_provenance' => ['kind' => 'source_description', 'available' => false, 'reuse' => 'unverified']] : [],
        );
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->withUserAgent('LibraryStroll artwork importer')
            ->connectTimeout(10)->timeout(30)->retry(2, 500, throw: false);
    }
}
