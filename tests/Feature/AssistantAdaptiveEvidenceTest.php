<?php

namespace Tests\Feature;

use App\Services\Search\AssistantAdaptiveEvidence;
use App\Services\Search\AssistantSemanticQualification;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AssistantAdaptiveEvidenceTest extends TestCase
{
    public function test_relation_beyond_first_six_can_be_completed_by_one_exact_scoped_excerpt(): void
    {
        config(['ai.api_key' => 'test-key', 'ai.service_url' => 'http://ai.test']);
        $unit = 'a bicycle leans against a rail beside the oak tree';
        Http::fake(['http://ai.test/*' => Http::response(['state' => 'supported', 'quote' => $unit],
            200, ['X-Assistant-Model-Calls' => '1'])]);
        [$structure, $decision] = $this->relation();
        $decisions = array_fill_keys(['s1', 's2', 's3', 's4', 's5', 's6', 's7'], $decision);

        $result = app(AssistantAdaptiveEvidence::class)->inspect('Bicycle beside the oak tree', $structure,
            ['s7' => $this->snapshot($unit)], $decisions, null);

        $this->assertSame('supported', $result['s7']['state']);
        $this->assertSame('f3', $result['s7']['conditions']['condition:1']['evidence'][0]['fact_ref']);
        $this->assertSame('unknown', $result['s6']['state']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['kind'] === 'relation' && $request['other'] === 'oak tree');
    }

    public function test_uncertainty_and_explicit_exclusion_never_enter_model_verification(): void
    {
        Http::fake();
        [$structure, $decision] = $this->relation();
        $verifier = app(AssistantAdaptiveEvidence::class);
        $decisions = ['s1' => $decision];

        $this->assertSame($decisions, $verifier->inspect('Bicycle beside the oak tree', $structure,
            ['s1' => $this->snapshot('a bicycle is possibly beside the oak tree')], $decisions, null));
        $this->assertSame($decisions, $verifier->inspect('Bicycle beside the oak tree without a rider', $structure,
            ['s1' => $this->snapshot('a bicycle is beside the oak tree')], $decisions, null));
        Http::assertNothingSent();
    }

    public function test_verifier_cannot_use_a_shortened_quote_without_the_scoped_relation(): void
    {
        config(['ai.api_key' => 'test-key', 'ai.service_url' => 'http://ai.test']);
        Http::fake(['http://ai.test/*' => Http::response(['state' => 'supported', 'quote' => 'beside the oak tree'])]);
        [$structure, $decision] = $this->relation();
        $decisions = ['s1' => $decision];

        $this->assertSame($decisions, app(AssistantAdaptiveEvidence::class)->inspect('Bicycle beside the oak tree', $structure,
            ['s1' => $this->snapshot('a bicycle is beside the oak tree')], $decisions, null));
        Http::assertSentCount(1);
    }

    private function relation(): array
    {
        $structure = ['objects' => [['name' => 'bicycle'], ['name' => 'oak tree']],
            'conditions' => [['kind' => 'relation', 'text' => 'beside', 'target' => 1, 'other' => 2]]];
        $object = ['kind' => 'object', 'mode' => 'required', 'state' => 'supported', 'reason' => 'explicit_match',
            'evidence' => [['fact_ref' => 'f5']]];
        $checks = ['object:1' => $object, 'object:2' => $object,
            'condition:1' => ['kind' => 'relation', 'mode' => 'required', 'state' => 'unknown', 'reason' => 'unsupported_binding', 'evidence' => []]];

        return [$structure, AssistantSemanticQualification::fromChecks($checks, ['object:1', 'object:2'], 'complete')];
    }

    private function snapshot(string $unit): array
    {
        return ['facts' => ['f3' => ['origin' => 'ai_analysis', 'units' => [$unit]]]];
    }
}
