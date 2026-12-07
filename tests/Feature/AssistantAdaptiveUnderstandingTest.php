<?php

namespace Tests\Feature;

use App\Services\AiService\AssistantAdaptiveUnderstanding;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AssistantAdaptiveUnderstandingTest extends TestCase
{
    public function test_repair_keeps_original_scope_and_uses_one_feedback_code(): void
    {
        config(['ai.api_key' => 'test-key', 'ai.service_url' => 'http://ai.test']);
        $query = 'Посетители музея без рюкзаков';
        $plan = ['canonical' => 'museum visitors without backpacks',
            'objects' => [['text' => 'Посетители музея', 'concept' => 'museum visitors']],
            'conditions' => []];
        Http::fake(['http://ai.test/*' => Http::sequence()
            ->push($plan, 200, ['X-Assistant-Model-Calls' => '1'])
            ->push(array_replace($plan, ['conditions' => [[
                'kind' => 'attribute', 'text' => 'рюкзаков', 'concept' => 'backpack',
                'target' => 1, 'mode' => 'excluded', 'cue' => 'без',
            ]]]), 200, ['X-Assistant-Model-Calls' => '1'])]);

        $result = app(AssistantAdaptiveUnderstanding::class)->plan($query, canRepair: true);

        $this->assertSame(2, $result['calls']);
        $this->assertSame('excluded', $result['structure']['conditions'][0]['mode']);
        $this->assertSame('Посетители музея', $result['structure']['objects'][0]['name']);
        $this->assertSame(['query' => $query, 'correction' => 'coverage'], Http::recorded()[1][0]->data());
    }

    public function test_fast_mode_rejects_a_missing_required_span_without_retrying(): void
    {
        config(['ai.api_key' => 'test-key', 'ai.service_url' => 'http://ai.test']);
        Http::fake(['http://ai.test/*' => Http::response([
            'canonical' => 'dancer', 'objects' => [['text' => 'dancer', 'concept' => 'dancer']], 'conditions' => [],
        ], 200, ['X-Assistant-Model-Calls' => '1'])]);

        $result = app(AssistantAdaptiveUnderstanding::class)->plan('Watercolor of a dancer wearing a scarf', canRepair: false);

        $this->assertNull($result['structure']);
        $this->assertSame('coverage', $result['issue']);
        Http::assertSentCount(1);
    }
}
