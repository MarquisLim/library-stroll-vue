<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;

final class ResearchController extends Controller
{
    // Only the reviewed publication is accessible here. No request-controlled paths or live services.
    private function publication(): array
    {
        $data = json_decode(file_get_contents(base_path('docs/ru/stage-5-metrics.json')), true, flags: JSON_THROW_ON_ERROR);
        abort_unless($data['version'] === 1, 503);
        $archive = json_decode(file_get_contents(base_path('docs/ru/stage-4-metrics.json')), true, flags: JSON_THROW_ON_ERROR);

        return ['archiveCount' => $archive['catalog']['images']] + Arr::only($data, [
            'id', 'version', 'sha', 'count', 'checksum', 'at', 'split', 'annotations', 'results', 'pairs',
            'collections', 'verification', 'noPlan', 'development', 'summary', 'timings', 'comparisons',
            'model', 'depth', 'seed', 'source', 'tags', 'participants', 'availability',
        ]);
    }

    public function index(): Response
    {
        return $this->page(false);
    }

    public function data(): Response
    {
        return response()->json($this->publication())->header('Cache-Control', 'private, no-store');
    }

    private function page(bool $offline): Response
    {
        $html = view('research', ['publication' => $this->publication(), 'offline' => $offline])->render();
        return response($html)->withHeaders([
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; img-src data:; base-uri 'none'; frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function export(string $format): Response
    {
        if ($format === 'html') {
            $response = $this->page(true);
        } elseif ($format === 'json') {
            $response = $this->data();
        } else {
            abort_unless($format === 'csv', 404);
            $report = $this->publication();
            $response = response()->stream(function () use ($report) {
                $out = fopen('php://output', 'wb');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['run', 'section', 'row', 'field', 'value'], ';', '"', '');
                foreach (['timings', 'results', 'collections', 'pairs', 'annotations', 'verification', 'development', 'summary', 'participants', 'tags', 'availability'] as $key) {
                    foreach ($report[$key] ?? [] as $i => $row) {
                        foreach (Arr::dot(is_array($row) ? $row : ['value' => $row]) as $field => $value) {
                            if (is_array($value)) continue;
                            $cells = [$key === 'timings' ? 'stage4' : $report['id'], $key, $i, $field, $value];
                            fputcsv($out, array_map(static fn ($v) => is_string($v) && preg_match('/^\s*[=+@-]/', $v)
                                ? "'".$v : (is_bool($v) ? (int) $v : $v), $cells), ';', '"', '');
                        }
                    }
                }
                fclose($out);
            }, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
        }

        $response->headers->set('Content-Disposition', 'attachment; filename="library-stroll-research.'.$format.'"');

        return $response;
    }
}
