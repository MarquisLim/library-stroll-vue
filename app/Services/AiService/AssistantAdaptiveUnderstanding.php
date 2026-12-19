<?php

namespace App\Services\AiService;

use App\Services\Search\AssistantConstraintTerms;
use App\Services\Search\AssistantHeadwear;
use App\Services\Search\AssistantSearchDiagnostics;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

final class AssistantAdaptiveUnderstanding
{
    /** A modifier next to a support belongs to that support, not the primary subject. */
    private static function boundScene(string $query): ?array
    {
        $text = AssistantConstraintTerms::normalize(AssistantQueryRules::visualContent(AssistantQueryRules::content($query)));
        if (! preg_match('~^(?:(?:a|the) )?(\pL+) (?:perched |sitting )?(on|на) (?:a |the )?'
            .'(?:(\pL+) )?(\pL+) (?:against|on|на) (?:a |the )?(?:(clear|plain|чистом|однотонном) )?'
            .'(\pL+) (?:background|backdrop|фоне|sky)$~u', $text, $m)) {
            return null;
        }
        $first = AssistantConstraintTerms::forms('object', $m[1]);
        $second = AssistantConstraintTerms::forms('object', $m[4]);
        $color = AssistantConstraintTerms::semanticColor('background_color', $m[6]);
        $modifier = $m[3] ? AssistantConstraintTerms::forms('attribute', $m[3]) : [];
        if (count($first) < 2 || count($second) < 2 || ! $color || ($m[3] && ! $modifier)) {
            return null;
        }
        $conditions = [['kind' => 'relation', 'text' => $m[2], 'target' => 1, 'other' => 2],
            ['kind' => 'background_color', 'text' => $m[6], 'surface' => $m[5], 'sky' => str_ends_with($text, ' sky')]];
        if ($modifier) {
            $conditions[] = ['kind' => 'attribute', 'text' => $m[3], 'target' => 2];
        }

        return ['objects' => [['name' => $m[1], 'concept' => $first[0], 'role' => 'primary'],
            ['name' => $m[4], 'concept' => $second[0], 'role' => 'secondary']],
            'conditions' => $conditions, 'ambiguities' => []];
    }

    public static function local(string $query, bool $precise): ?array
    {
        // Dialogue edits append the medium after the existing subject and its conditions.
        if (preg_match('~^([^,].*),\s*(фото(?:графии)?|photos?|photographs?)$~iu', $query, $edit)
            && ! preg_match('~,\s*(?:фото(?:графии)?|photos?|photographs?)$~iu', $edit[1])) {
            $plan = self::local(trim($edit[1]), $precise);
            if ($plan && ! in_array('media', array_column($plan['conditions'], 'kind'), true)) {
                $plan['conditions'][] = ['kind' => 'media', 'text' => $edit[2]];

                return $plan;
            }
        }
        $local = ($precise ? AssistantHeadwear::local($query) : null) ?? self::boundScene($query) ?? AssistantQueryRules::parse($query);
        if ($local !== null) {
            foreach ($local['conditions'] as &$condition) {
                if ($condition['kind'] === 'media' && (AssistantConstraintTerms::semanticMedia($condition['text'])[0] ?? null) === 'portrait') {
                    $condition['kind'] = 'genre';
                    $condition['concept'] = 'portrait';
                }
            }
            unset($condition);
            foreach ($local['objects'] as &$object) {
                $known = AssistantConstraintTerms::forms('object', $object['name']);
                if (count($known) > 1 && ! isset($object['concept'])) {
                    $object['concept'] = $known[0];
                }
            }
            unset($object);
            if ($precise) {
                $local['precise_headwear'] = true;
            }
        }

        return $local;
    }

    public function plan(string $query, bool $canRepair, bool $precise = false): array
    {
        if ($local = self::local($query, $precise)) {
            return ['structure' => $local, 'canonical' => null, 'calls' => 0, 'attempts' => 0, 'issue' => null, 'method' => 'adaptive_rules'];
        }

        $started = hrtime(true);
        $result = ['structure' => null, 'canonical' => null, 'calls' => 0, 'attempts' => 0, 'issue' => 'contract', 'method' => 'adaptive_model'];
        for ($i = 0; $i < ($canRepair ? 2 : 1); $i++) {
            $remaining = 6.0 - (hrtime(true) - $started) / 1e9;
            if ($remaining < 1.25) {
                break;
            }
            [$wire, $calls, $issue] = $this->request('adaptive-plan', ['query' => AssistantQueryRules::content($query),
                ...($i > 0 ? ['correction' => $result['issue']] : [])], min($remaining, 4.65));
            $result['attempts']++;
            $result['calls'] = $calls === null ? null : ($result['calls'] === null ? null : $result['calls'] + $calls);
            if ($wire !== null) {
                [$structure, $issue] = self::decode($query, $wire, $precise);
                if ($structure !== null) {
                    if ($precise) {
                        $structure['precise_headwear'] = true;
                    }
                    // Prefer a known source span over a conflicting model translation.
                    // A conflicting rewrite must not be used for a second dense search.
                    $canonical = $wire['canonical'];
                    foreach ($structure['objects'] as &$object) {
                        $forms = AssistantConstraintTerms::forms('object', $object['name']);
                        if (count($forms) > 1 && ! in_array($object['concept'], $forms, true)) {
                            $object['concept'] = $forms[0];
                            $canonical = null;
                        }
                    }
                    unset($object);

                    return [...$result, 'structure' => $structure, 'canonical' => $canonical, 'issue' => null];
                }
            }
            $result['issue'] = $issue;
            if (! in_array($issue, ['contract', 'coverage', 'binding'], true)) {
                break;
            }
        }

        return $result;
    }

    public function verify(array $payload): array
    {
        [$response, $calls] = $this->request('adaptive-evidence', $payload, 2.7);

        return [$response, $calls];
    }

    public static function hasExclusion(string $query): bool
    {
        return (bool) preg_match('~\b(?:without|except|excluding|no|not|never|neither|nor|lacks?|lacking|absent|devoid|'
            .'без|кроме|кромe|не|нет|никаких|отсутств(?:ует|уют|ия))\b~iu', $query);
    }

    private static function decode(string $query, array $wire, bool $precise = false): array
    {
        if (! self::english($wire['canonical'] ?? null, 160) || ! is_array($wire['objects'] ?? null)
            || ! is_array($wire['conditions'] ?? null)) {
            return [null, 'contract'];
        }
        $legacy = ['objects' => [], 'conditions' => [], 'ambiguities' => []];
        $concepts = ['objects' => [], 'conditions' => []];
        $genres = [];
        foreach ($wire['objects'] as $index => $item) {
            if (! is_array($item) || ! self::english($item['concept'] ?? null, 64) || ! is_string($item['text'] ?? null)) {
                return [null, 'contract'];
            }
            if (preg_match('~\b(?:with|wearing|without|beside|behind|с|без|возле|позади)\b~iu', $item['text'])) {
                return [null, 'binding'];
            }
            $legacy['objects'][] = ['name' => $item['text'], ...array_intersect_key($item, ['count' => true])];
            $concepts['objects'][$index] = AssistantConstraintTerms::normalize($item['concept']);
        }
        $hasExclusion = false;
        foreach ($wire['conditions'] as $item) {
            if (! is_array($item) || ! self::english($item['concept'] ?? null, 64) || ! is_string($item['text'] ?? null)) {
                return [null, 'contract'];
            }
            $index = count($legacy['conditions']);
            if (($item['kind'] ?? null) === 'genre' && ($item['mode'] ?? 'required') === 'required'
                && ! isset($item['target']) && ! isset($item['other']) && ! isset($item['cue']) && is_string($item['text'] ?? null)
                && AssistantConstraintTerms::semanticMedia($item['text']) === []
                && array_any($wire['objects'], fn ($object) => AssistantConstraintTerms::normalize($object['text'])
                    === AssistantConstraintTerms::normalize($item['text'])
                    && AssistantConstraintTerms::normalize($object['concept']) === AssistantConstraintTerms::normalize($item['concept']))) {
                continue;
            }
            $genre = $precise && ($item['kind'] ?? null) === 'media' ? self::genre($item['text'] ?? '') : null;
            if ($genre !== null) {
                $item['concept'] = $genre;
            }
            if ($genre !== null || ($item['kind'] ?? null) === 'genre'
                || (($item['kind'] ?? null) === 'media' && (AssistantConstraintTerms::semanticMedia($item['text'] ?? '')[0] ?? null) === 'portrait')) {
                $item['kind'] = 'style'; // Validate its source span and lack of scope using the shared contract.
                $genres[$index] = true;
            }
            if (($item['kind'] ?? null) === 'relation' && in_array(AssistantConstraintTerms::normalize($item['text'] ?? ''), ['and', 'и', 'or', 'или'], true)) {
                return [null, 'binding'];
            }
            if (($item['kind'] ?? null) === 'presence' && count($legacy['objects']) > 1) {
                return [null, 'binding'];
            }
            $hasExclusion = $hasExclusion || ($item['mode'] ?? null) === 'excluded';
            $concepts['conditions'][$index] = AssistantConstraintTerms::normalize($item['concept']);
            unset($item['concept']);
            $legacy['conditions'][] = $item;
        }
        $validated = AssistantQueryStructure::decode(json_encode($legacy, JSON_THROW_ON_ERROR), $query);
        if ($validated === null || ($legacy['objects'] === [] && $legacy['conditions'] === [])) {
            return [null, 'contract'];
        }
        if ($precise && AssistantHeadwear::requiresBinding($query)
            && ! array_any($validated['conditions'], fn ($condition) => match ($condition['kind']) {
                'attribute' => isset($condition['target']) && AssistantHeadwear::kind($condition['text']) !== null,
                'relation' => isset($condition['target'], $condition['other']) && in_array(
                    AssistantConstraintTerms::normalize($condition['text']), ['wearing', 'wears', 'with', 'in', 'в'], true)
                    && AssistantHeadwear::kind($validated['objects'][$condition['other'] - 1]['name'] ?? '') !== null,
                default => false,
            })) {
            return [null, 'binding'];
        }
        if (self::hasExclusion($query) && ! $hasExclusion) {
            return [null, 'coverage'];
        }
        if (preg_match('~\b(?:preferably|ideally|if possible|желательно|предпочтительно)\b~iu', $query)
            && ! in_array('preferred', array_column($validated['conditions'], 'mode'), true)) {
            return [null, 'coverage'];
        }
        $spans = [];
        foreach (['objects', 'conditions'] as $kind) {
            foreach ($validated[$kind] as $index => &$item) {
                $item['concept'] = $concepts[$kind][$index];
                array_push($spans, $item['name'] ?? $item['text'], $item['cue'] ?? '', $item['count']['text'] ?? '');
                if ($kind === 'conditions' && isset($genres[$index])) {
                    $item['kind'] = 'genre';
                }
                if (($item['kind'] ?? null) === 'media' && AssistantConstraintTerms::semanticMedia($item['text']) === []) {
                    $style = AssistantConstraintTerms::forms('style', $item['text']);
                    if (count($style) > 1 && in_array($item['concept'], $style, true)) {
                        $item['kind'] = 'style';
                    }
                }
                if (($item['kind'] ?? null) === 'relation' && ! self::directionGrounded($query, $item, $validated['objects'])) {
                    return [null, 'binding'];
                }
                if (($item['kind'] ?? null) === 'background_color') {
                    array_push($spans, 'фон', 'фоне', 'фоном', 'background', 'backdrop');
                }
            }
            unset($item);
        }
        $remaining = ' '.AssistantConstraintTerms::normalize(AssistantQueryRules::visualContent(AssistantQueryRules::content($query))).' ';
        usort($spans, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($spans as $span) {
            $span = AssistantConstraintTerms::normalize($span);
            if ($span !== '') {
                $remaining = preg_replace('~(?<!\S)'.preg_quote($span, '~').'(?!\S)~u', ' ', $remaining);
            }
        }
        $fillers = explode(' ', 'a an the of in on at with against and is are image images picture pictures с со на в во и а изображение изображения изображений картинку картинки');

        return array_diff(explode(' ', trim($remaining)), ['', ...$fillers]) === [] ? [$validated, null] : [null, 'coverage'];
    }

    private static function genre(string $text): ?string
    {
        return match (AssistantConstraintTerms::normalize($text)) {
            'портрет', 'портреты', 'portrait', 'portraits' => 'portrait',
            'пейзаж', 'пейзажи', 'landscape', 'landscapes' => 'landscape',
            'натюрморт', 'натюрморты', 'still life', 'still lifes' => 'still life',
            'морской пейзаж', 'seascape', 'seascapes' => 'seascape',
            default => null,
        };
    }

    private static function directionGrounded(string $query, array $relation, array $objects): bool
    {
        $source = AssistantConstraintTerms::normalize($query);
        $subject = AssistantConstraintTerms::normalize($objects[$relation['target'] - 1]['name']);
        $other = AssistantConstraintTerms::normalize($objects[$relation['other'] - 1]['name']);
        $link = AssistantConstraintTerms::normalize($relation['text']);
        $positions = [];
        foreach ([$subject, $other, $link] as $span) {
            preg_match_all('~(?<!\S)'.preg_quote($span, '~').'(?!\S)~u', $source, $hits, PREG_OFFSET_CAPTURE);
            if ($span === '' || count($hits[0]) !== 1) {
                return false;
            }
            $positions[] = $hits[0][0][1];
        }
        [$target, $object, $cue] = $positions;
        // A connector between two noun phrases binds the one on its left to the one on its right.
        // Leading and trailing locative clauses are retained for the normal evidence checks.
        return ! ($object < $cue && $cue < $target);
    }

    private static function english(mixed $text, int $max): bool
    {
        return is_string($text) && strlen($text) <= $max && preg_match("~\A[a-z0-9][a-z0-9 ,.\x27-]*\z~iD", $text);
    }

    private function request(string $endpoint, array $payload, float $timeout): array
    {
        $key = config('ai.api_key');
        if (! is_string($key) || trim($key) === '') {
            return [null, 0, 'service_unavailable'];
        }
        try {
            $response = Http::baseUrl(config('ai.service_url'))->acceptJson()->withoutRedirecting()
                ->withHeaders(['X-AI-Service-Key' => $key])->connectTimeout(1)->timeout($timeout)
                ->post('/api/v1/assistant/'.$endpoint, $payload);
        } catch (ConnectionException $error) {
            $cause = $error->getPrevious();
            $timeout = $cause instanceof ConnectException && ($cause->getHandlerContext()['errno'] ?? null) === 28;

            return [null, null, $timeout ? 'timeout' : 'service_unavailable'];
        } catch (Throwable) {
            return [null, null, 'service_unavailable'];
        }
        $calls = AssistantSearchDiagnostics::usage($response, ['Model-Calls'])['model_calls'] ?? null;
        if ($response->ok() && strlen($response->body()) <= 10000 && is_array($response->json())) {
            return [$response->json(), $calls, null];
        }

        return [null, $calls, match (true) {
            $response->status() === 504 => 'timeout',
            $response->ok(), $response->status() === 422 => 'contract',
            default => 'service_unavailable',
        }];
    }
}
