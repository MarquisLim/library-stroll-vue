<?php

namespace Tests\Feature;

use App\Services\AiService\AssistantAdaptiveUnderstanding;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AssistantAdaptiveUnderstandingTest extends TestCase
{
    public function test_model_cannot_replace_a_known_subject_by_an_unrelated_translation(): void
    {
        config(['ai.api_key' => 'test-key', 'ai.service_url' => 'http://ai.test']);
        Http::fake(['http://ai.test/*' => Http::response([
            'canonical' => 'dove on a stem',
            'objects' => [['text' => 'Воробей', 'concept' => 'dove'], ['text' => 'стебле', 'concept' => 'stem']],
            'conditions' => [],
        ], 200, ['X-Assistant-Model-Calls' => '1'])]);

        $result = app(AssistantAdaptiveUnderstanding::class)->plan('Воробей на стебле', canRepair: false);
        $this->assertSame('sparrow', $result['structure']['objects'][0]['concept']);
        $this->assertSame('stem', $result['structure']['objects'][1]['concept']);
        $this->assertNull($result['canonical']);
    }

    public function test_model_timeout_is_reported_without_a_contract_repair(): void
    {
        config(['ai.api_key' => 'test-key', 'ai.service_url' => 'http://ai.test']);
        Http::fake(['http://ai.test/*' => Http::response([], 504, ['X-Assistant-Model-Calls' => '1'])]);

        $result = app(AssistantAdaptiveUnderstanding::class)->plan('Watercolor of a dancer wearing a scarf', canRepair: true);

        $this->assertSame('timeout', $result['issue']);
        $this->assertNull($result['structure']);
        Http::assertSentCount(1);
    }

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

    public function test_reversed_arguments_cannot_pass_for_a_grounded_interposed_relation(): void
    {
        config(['ai.api_key' => 'test-key', 'ai.service_url' => 'http://ai.test']);
        Http::fake(['http://ai.test/*' => Http::response([
            'canonical' => 'screen behind a cyclist',
            'objects' => [['text' => 'Cyclist', 'concept' => 'cyclist'], ['text' => 'screen', 'concept' => 'screen']],
            'conditions' => [['kind' => 'relation', 'text' => 'behind', 'target' => 2, 'other' => 1, 'concept' => 'behind']],
        ], 200, ['X-Assistant-Model-Calls' => '1'])]);

        $result = app(AssistantAdaptiveUnderstanding::class)->plan('Cyclist behind a screen', canRepair: false);

        $this->assertNull($result['structure']);
        $this->assertSame('binding', $result['issue']);
    }

    public function test_redundant_model_role_does_not_turn_an_object_into_a_genre(): void
    {
        config(['ai.api_key' => 'test-key', 'ai.service_url' => 'http://ai.test']);
        Http::fake(['http://ai.test/*' => Http::response([
            'canonical' => 'walruses',
            'objects' => [['text' => 'walruses', 'concept' => 'walrus']],
            'conditions' => [['kind' => 'genre', 'text' => 'walruses', 'concept' => 'walrus']],
        ], 200, ['X-Assistant-Model-Calls' => '1'])]);

        $result = app(AssistantAdaptiveUnderstanding::class)->plan('Find walruses', canRepair: false);

        $this->assertSame('walruses', $result['structure']['objects'][0]['name']);
        $this->assertSame([], $result['structure']['conditions']);
    }
}
