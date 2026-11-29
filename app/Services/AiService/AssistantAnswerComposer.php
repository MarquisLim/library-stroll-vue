<?php

namespace App\Services\AiService;

use App\Services\Search\AssistantSearchDiagnostics;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

class AssistantAnswerComposer
{
    public const LEGACY = 'legacy';

    public const EVIDENCE = 'evidence';

    public const SELECTION = 'selection';

    public const MATCHES = ['supported', 'partial'];

    private const MAX_SELECTIONS = 5;

    public function compose(string $query, array $facts, string $strategy = AssistantRagContext::LEGACY, string $composition = self::LEGACY): ?array
    {
        $trace = AssistantSearchDiagnostics::current();
        $key = config('ai.api_key');
        if (! is_string($key) || trim($key) === '') {
            if ($trace) {
                $trace->data['rag']['transport_attempted'] = false;
            }
            $trace?->error('composer', 'service_key_missing');
            $trace?->ragFallback('service_key_missing');
            return null;
        }

        $timeout = max(0.25, min(35.0, (float) config('ai.assistant_llm_timeout')));
        try {
            $request = Http::baseUrl(config('ai.service_url'))
                ->acceptJson()
                ->withHeaders(['X-AI-Service-Key' => $key])
                ->withoutRedirecting()
                ->connectTimeout(min(1.0, $timeout))
                ->timeout($timeout);
            if (defined('CURLOPT_QUICK_EXIT')) {
                $request->withOptions(['curl' => [CURLOPT_QUICK_EXIT => true]]);
            }
            if ($trace) {
                $request->withHeader('X-Assistant-Debug', '1');
                $trace->data['rag']['transport_attempted'] = true;
            }

            $payload = ['query' => $query, 'facts' => $facts];
            if ($strategy !== AssistantRagContext::LEGACY) {
                $payload['packing'] = $strategy;
            }
            if ($composition !== self::LEGACY) {
                $payload['composition'] = $composition;
            }
            $trace?->modelRequest('composer');
            $response = $request->post('/api/v1/assistant/compose', $payload);
            $trace?->observe('composer', $response);
            $trace?->composerUsage($response);
            if (! $response->ok()) {
                $trace?->ragFallback(match (true) {
                    $response->status() === 504 => 'timeout',
                    $response->json('detail') === 'assistant_invalid_evidence_plan' => 'invalid_plan',
                    $response->json('detail') === 'assistant_context_too_large' => 'context_too_large',
                    default => 'service_unavailable',
                });

                return null;
            }
            $plan = json_decode($response->body());
        } catch (Throwable $error) {
            $trace?->error('composer', 'transport_failure');
            $trace?->ragFallback('transport_failure');
            Log::warning('Assistant answer composition unavailable.', ['exception_type' => $error::class]);

            return null;
        }

        $validated = $this->validate($plan, $facts, $composition);
        if ($validated === null) {
            $trace?->ragFallback('invalid_plan');
        }

        return $validated;
    }

    private function validate(mixed $plan, array $facts, string $composition): ?array
    {
        $evidence = $composition === self::EVIDENCE;
        if (! $plan instanceof stdClass || count((array) $plan) !== 2 || ! is_array($plan->selections ?? null)) {
            return null;
        }

        if (($plan->action ?? null) === 'insufficient_evidence' && $plan->selections === []) {
            return ['action' => 'insufficient_evidence', 'selections' => []];
        }

        if (($plan->action ?? null) !== 'compose' || $plan->selections === [] || count($plan->selections) > self::MAX_SELECTIONS) {
            return null;
        }

        $allowed = [];
        foreach ($facts as $fact) {
            $allowed[$fact['source_ref']][$fact['fact_ref']] = $fact['value'];
        }
        $selections = [];
        $matches = [];
        $seen = [];
        foreach ($plan->selections as $selection) {
            if (! $selection instanceof stdClass || count((array) $selection) !== ($evidence ? 3 : 2)
                || ! is_string($selection->source_ref ?? null) || ! is_string($selection->fact_ref ?? null)
                || ! isset($allowed[$selection->source_ref][$selection->fact_ref])) {
                return null;
            }
            if ($evidence) {
                $source = $selection->source_ref;
                $value = Str::lower($allowed[$source][$selection->fact_ref]);
                if (! in_array($selection->match ?? null, self::MATCHES, true) || in_array($selection->fact_ref, ['f7', 'f8'], true)
                    || count($seen[$source] ?? []) >= 2 || isset($seen[$source][$value])
                    || (isset($matches[$source]) && $matches[$source] !== $selection->match)) {
                    return null;
                }
                $seen[$source][$value] = true;
                $matches[$source] = $selection->match;
            } elseif ($composition === self::SELECTION) {
                if (isset($seen[$selection->source_ref]) || in_array($selection->fact_ref, ['f7', 'f8'], true)) {
                    return null;
                }
                $seen[$selection->source_ref] = true;
            }

            unset($allowed[$selection->source_ref][$selection->fact_ref]);
            $selections[] = (array) $selection;
        }

        return ['action' => 'compose', 'selections' => $selections];
    }
}
