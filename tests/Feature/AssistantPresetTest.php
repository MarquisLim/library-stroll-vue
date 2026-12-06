<?php

namespace Tests\Feature;

use App\Contracts\AiServiceClient;
use App\DTOs\AiSearchResult;
use App\Models\AssistantConversation;
use App\Models\User;
use App\Services\Search\AssistantArtworkSearch;
use App\Services\Search\AssistantPreset;
use App\Services\Search\AssistantProfiles;
use App\Services\Search\HybridSearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class AssistantPresetTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_and_empty_preset_preserve_configured_legacy_values(): void
    {
        $legacy = array_replace(config('ai'), ['assistant_natural_mode' => 'planned', 'assistant_rag_partial_policy' => 'grouped']);
        foreach ([null, ''] as $id) {
            $this->assertSame($legacy, AssistantPreset::apply($legacy, $id, fn () => null));
        }
    }

    public function test_grounded_preset_preserves_limits_and_exposes_only_enabled_profiles(): void
    {
        config(['ai' => $this->grounded(['AI_ASSISTANT_QUERY_RECOVERY_ENABLED' => 'TRUE'])]);
        $catalog = app(AssistantProfiles::class);
        $this->assertSame(['id' => 'grounded-v1', 'version' => '1.2'], $catalog->catalog()['server_preset']);
        $this->assertSame(['intelligent', 'hybrid', 'dense', 'lexical'], $catalog->availableIds('search'));
        $this->assertSame(['deterministic'], $catalog->availableIds('answer'));
        $this->assertSame('ranked', config('ai.assistant_rag_preselection'));
        $this->assertSame('vision-summary-v2', config('ai.assistant_rag_full_evidence'));
        $this->assertSame('strict', config('ai.assistant_rag_partial_policy'));
        $this->assertSame('reserve', config('ai.assistant_attribute_fusion'));
        $this->assertFalse(config('ai.assistant_attribute_full_summary_enabled'));
        $this->assertTrue(config('ai.assistant_vision_v1_matching_enabled'));
        $this->assertSame(12, config('ai.assistant_history.max_turns'));

        config(['ai' => $this->grounded(['AI_ASSISTANT_NATURAL_ENABLED' => 'true', 'AI_ASSISTANT_ATTRIBUTE_RRF_PROFILE_ENABLED' => '1'])]);
        $this->assertContains('attribute_rrf', $catalog->availableIds('search'));
        $this->assertSame(['deterministic', 'adaptive', 'planned'], $catalog->availableIds('answer'));
    }

    public function test_preset_error_reports_conflicting_keys_without_values(): void
    {
        try {
            $this->grounded(['AI_ASSISTANT_QUERY_RECOVERY_ENABLED' => 'false',
                'AI_ASSISTANT_RAG_PARTIAL_POLICY' => 'sensitive-looking-value', 'AI_ASSISTANT_NATURAL_ENABLED' => '']);
            $this->fail('Expected preset conflict.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('AI_ASSISTANT_QUERY_RECOVERY_ENABLED', $error->getMessage());
            $this->assertStringContainsString('AI_ASSISTANT_RAG_PARTIAL_POLICY', $error->getMessage());
            $this->assertStringContainsString('AI_ASSISTANT_NATURAL_ENABLED', $error->getMessage());
            $this->assertStringNotContainsString('sensitive-looking-value', $error->getMessage());
        }

        $this->expectExceptionMessage('Unknown AI_ASSISTANT_PRESET.');
        AssistantPreset::apply(config('ai'), 'unknown', fn () => null);
    }

    public function test_deployment_switches_close_profile_availability_and_keep_history_readable(): void
    {
        $user = User::factory()->create();
        $conversation = AssistantConversation::factory()->for($user)->create();
        $this->actingAs($user);
        foreach (['AI_SERVICE_ENABLED', 'AI_ASSISTANT_ENABLED', 'AI_ASSISTANT_RAG_ENABLED', 'AI_ASSISTANT_CONTEXT_ENABLED'] as $switch) {
            config(['ai' => $this->grounded([$switch => '(false)'])]);
            $this->assertFalse(config('ai.assistant_dialogue_v2_enabled'));
            $this->assertSame([], app(AssistantProfiles::class)->availableIds('search'));
            $this->assertSame([], app(AssistantProfiles::class)->availableIds('answer'));
            $this->getJson('/assistant/conversations/'.$conversation->id)->assertOk();
            if (in_array($switch, ['AI_SERVICE_ENABLED', 'AI_ASSISTANT_ENABLED'], true)) {
                $this->getJson('/assistant')->assertNotFound();
            }
        }
    }

    public function test_history_keeps_the_original_preset_after_configuration_changes(): void
    {
        $user = User::factory()->create();
        $conversation = AssistantConversation::factory()->for($user)->create();
        $url = '/assistant/conversations/'.$conversation->id;
        $settings = config('ai');
        config(['ai' => $this->grounded()]);
        $this->actingAs($user);

        $this->postJson($url.'/turns', ['query' => 'Привет', 'answer_mode' => 'planned'])->assertUnprocessable();
        $turn = $this->postJson($url.'/turns', ['query' => 'Привет', 'answer_mode' => 'deterministic'])
            ->assertCreated()->assertJsonPath('status', 'informational')
            ->assertJsonPath('execution.server_preset', ['id' => 'grounded-v1', 'version' => '1.2']);

        config(['ai' => array_replace($settings, ['assistant_history_enabled' => true])]);
        $this->getJson($url)->assertOk()->assertJsonPath('turns.0.execution', $turn->json('execution'));
        $export = json_decode($this->get($url.'/export')->assertOk()->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($turn->json('execution'), $export['messages'][1]['execution']);
    }

    public function test_grounded_assistant_keeps_catalog_reranking_independent(): void
    {
        config(['ai' => $this->grounded(), 'ai.rerank_enabled' => true]);
        $client = $this->mock(AiServiceClient::class);
        $hit = ['artwork_id' => 123, 'rank' => 1, 'score' => 0.9];
        $client->shouldReceive('search')->twice()->andReturn(new AiSearchResult([$hit], 'fixture', 0));
        $client->shouldReceive('rerank')->never()->with('Assistant query', [123], 1);
        $client->shouldReceive('rerank')->once()->with('Catalog query', [123], 1)
            ->andReturn(new AiSearchResult([$hit], 'fixture', 0, reranked: true));

        app(AssistantArtworkSearch::class)->retrieve('Assistant query', User::factory()->create());
        app(HybridSearchService::class)->search('Catalog query');
    }

    private function grounded(array $overrides = []): array
    {
        $environment = $overrides + ['AI_SERVICE_ENABLED' => 'true'];
        $base = config('ai');
        $base['api_key'] = 'preset-test-key';
        $base['assistant_history']['max_turns'] = 12;

        return AssistantPreset::apply($base, 'grounded-v1', fn ($key) => $environment[$key] ?? null);
    }
}
