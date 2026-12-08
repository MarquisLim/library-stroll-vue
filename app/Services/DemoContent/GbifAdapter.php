<?php

namespace App\Services\DemoContent;

final class GbifAdapter implements ContentSource
{
    private const DATASET = '50c9509d-22c7-4a22-a47d-8c48425ef4a7';

    public function candidates(string $query, string $type): iterable
    {
        if ($type !== 'image' || ! preg_match('/\A([1-9]\d*) (20\d{2})\z/', $query, $queryParts)) {
            return;
        }
        [, $taxon, $year] = $queryParts;
        $http = app(SourceHttp::class);
        $config = config('demo_content.sources.gbif');
        $size = $config['page_size'] ?? 50;
        for ($page = 0; $page < $config['max_pages']; $page++) {
            $data = $http->get('gbif', $config['search_endpoint'], [
                'datasetKey' => self::DATASET, 'taxonKey' => $taxon, 'year' => $year,
                'mediaType' => 'StillImage', 'limit' => $size, 'offset' => $size * $page,
            ]);
            foreach ($data['results'] ?? [] as $row) {
                if (($row['datasetKey'] ?? null) !== self::DATASET) {
                    continue;
                }
                foreach ($row['media'] ?? [] as $media) {
                    if ($item = $this->photo($row, $media)) {
                        yield $item;
                        break;
                    }
                }
            }
            if (($data['endOfRecords'] ?? true) || count($data['results'] ?? []) < $size) {
                break;
            }
        }
    }

    private function photo(array $row, array $media): ?ContentItem
    {
        $url = $media['identifier'] ?? '';
        if (! preg_match('~\Ahttps://inaturalist-open-data\.s3\.amazonaws\.com/photos/(\d+)/original\.(?:jpe?g|png|webp)\z~i', $url, $path)
            || ($media['type'] ?? null) !== 'StillImage'
            || ($media['references'] ?? '') !== 'https://www.inaturalist.org/photos/'.$path[1]) {
            return null;
        }
        [$license, $licenseUrl] = $this->openLicense($media['license'] ?? '');
        $creator = ContentItem::text($media['creator'] ?? $media['rightsHolder'] ?? '');
        if ($license === null || $creator === '') {
            return null;
        }
        $source = $media['references'];
        $scientific = ContentItem::text($row['species'] ?? $row['scientificName'] ?? '');
        $common = ContentItem::text($row['vernacularName'] ?? '');
        $tags = array_filter([$common, $scientific, $row['class'] ?? '', $row['order'] ?? '',
            match ($row['class'] ?? '') {
                'Aves' => 'bird', 'Mammalia' => 'wildlife', 'Insecta' => 'insect', default => ($row['kingdom'] ?? '') === 'Plantae' ? 'plant' : '',
            }]);
        [$noteLicense] = $this->openLicense($row['license'] ?? '');
        [$text, $fact] = SourceDescription::capture($row['occurrenceRemarks'] ?? null, 'occurrenceRemarks',
            $row['occurrenceID'] ?? $source, license: $noteLicense, credit: ContentItem::text($row['recordedBy'] ?? ''));

        return new ContentItem('gbif', $path[1], 'image', $source, $url, $common ?: $scientific,
            $creator, $license, $licenseUrl, array_values(array_unique($tags)),
            attribution_text: $creator.' · iNaturalist via GBIF',
            original_description: $text, creation_date: isset($row['year']) ? (string) $row['year'] : null,
            medium: 'photography',
            original_metadata: ['metadata_origin' => 'gbif_inaturalist_occurrence', 'dataset_key' => self::DATASET,
                'gbif_record' => $row['key'] ?? null, 'observation_url' => $row['occurrenceID'] ?? null,
                'taxon_key' => $row['speciesKey'] ?? $row['taxonKey'] ?? null, 'description_provenance' => $fact]);
    }

    private function openLicense(string $url): array
    {
        return match (rtrim(preg_replace('/\Ahttp:/', 'https:', $url), '/')) {
            'https://creativecommons.org/publicdomain/zero/1.0' => ['CC0', 'https://creativecommons.org/publicdomain/zero/1.0/'],
            'https://creativecommons.org/licenses/by/4.0' => ['CC BY 4.0', 'https://creativecommons.org/licenses/by/4.0/'],
            default => [null, null],
        };
    }
}
