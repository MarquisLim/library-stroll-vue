<?php

namespace App\Services\DemoContent;

use Illuminate\Http\Client\RequestException;

class NasaAdapter implements ContentSource
{
    public function candidates(string $query, string $type): iterable
    {
        for ($page = 1; $page <= config('demo_content.sources.nasa.max_pages'); $page++) {
            $data = app(SourceHttp::class)->get('nasa', config('demo_content.sources.nasa.search_endpoint'), ['q' => $query, 'media_type' => $type, 'page' => $page, 'page_size' => config('demo_content.sources.nasa.page_size', 25)]);
            $rows = $data['collection']['items'] ?? [];
            if (! $rows) {
                break;
            }
            foreach ($rows as $row) {
                $d = $row['data'][0] ?? [];
                $id = $d['nasa_id'] ?? '';
                $credit = ContentItem::text($d['photographer'] ?? $d['secondary_creator'] ?? $d['center'] ?? '');
                // Only explicit NASA credits, no blanket CC0 assignment or third-party credits.
                $safe = preg_match('/^(NASA|JSC|JPL|GSFC|KSC|MSFC|GRC|ARC|AFRC|LaRC)(\s|$)/i', $credit)
                    && ! preg_match('/copyright|©|ESA|Getty|Reuters|SpaceX|STScI|Caltech/i', json_encode($d));
                try {
                    $assets = $id && $safe && ! isset(app(SourceHttp::class)->known['nasa:'.$id]) ? app(SourceHttp::class)->get('nasa', str_replace('{id}', rawurlencode($id), config('demo_content.sources.nasa.detail_endpoint'))) : [];
                } catch (RequestException $error) {
                    if ($error->response->status() !== 404) {
                        throw $error;
                    }
                    continue;
                }
                $urls = array_column($assets['collection']['items'] ?? [], 'href');
                $urls = array_values(array_filter($urls, fn ($url) => preg_match($type === 'video' ? '/\.mp4$/i' : '/\.(jpg|jpeg|png)$/i', $url)));
                $urls = array_map(fn ($url) => preg_replace('~\Ahttp://images-assets\.nasa\.gov/~i', 'https://images-assets.nasa.gov/', $url), $urls);
                usort($urls, fn ($a, $b) => ((str_contains($a, '~medium') ? 0 : (str_contains($a, '~small') ? 1 : 2)) <=> (str_contains($b, '~medium') ? 0 : (str_contains($b, '~small') ? 1 : 2))) ?: strcmp($a, $b));
                $url = 'https://images.nasa.gov/details/'.$id;
                [$descriptionText, $descriptionFact] = SourceDescription::capture($d['description'] ?? null, 'data.description', $url);
                yield new ContentItem('nasa', $id, $type, $url, $urls[0] ?? '', ContentItem::text($d['title'] ?? ''),
                    $credit ?: null, $safe ? 'NASA Media Usage Guidelines' : 'unverified', config('demo_content.nasa_license_url'),
                    $d['keywords'] ?? [], original_description: $descriptionText, creation_date: $d['date_created'] ?? null,
                    attribution_text: $credit ?: null, original_metadata: array_intersect_key($d, array_flip(['nasa_id', 'title', 'keywords', 'center', 'photographer', 'secondary_creator', 'date_created']))
                        + ['metadata_origin' => 'nasa_image_library', 'description_provenance' => $descriptionFact]);
            }
            if (count($rows) < config('demo_content.sources.nasa.page_size', 25)) {
                break;
            }
        }
    }
}
