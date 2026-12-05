<?php

namespace Tests\Unit;

use App\Services\AiService\AssistantQueryCoverage;
use App\Services\AiService\AssistantQueryRules;
use App\Services\AiService\AssistantQueryStructure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AssistantQueryRecoveryTest extends TestCase
{
    #[DataProvider('closedGrammar')]
    public function test_closed_grammar_extracts_grounded_structures(string $query, array $objects, array $conditions): void
    {
        $plan = AssistantQueryRules::parse($query);

        $this->assertSame(['objects' => $objects, 'conditions' => $conditions, 'ambiguities' => []], $plan);
        $this->assertSame('complete', AssistantQueryCoverage::inspect($query, $plan));
    }

    public static function closedGrammar(): array
    {
        return [
            'nearby objects in Russian' => ['Найди птиц у воды', [['name' => 'птиц'], ['name' => 'воды', 'role' => 'additional']],
                [['kind' => 'relation', 'text' => 'у', 'target' => 1, 'other' => 2]]],
            'eng relation' => ['Please look for boats below a bridge.', [['name' => 'boats'], ['name' => 'bridge', 'role' => 'additional']],
                [['kind' => 'relation', 'text' => 'below', 'target' => 1, 'other' => 2]]],
            'background alone' => ['Green backdrop', [], [['kind' => 'background_color', 'text' => 'Green']]],
            'generic image wrapper' => ['Look for an image with a blue backdrop', [], [['kind' => 'background_color', 'text' => 'blue']]],
            'background and explicit media' => ['Хочу фото на жёлтом фоне', [],
                [['kind' => 'background_color', 'text' => 'жёлтом'], ['kind' => 'media', 'text' => 'фото']]],
            'exact count and color' => ['Ищу две синие чашки', [['name' => 'чашки', 'count' => ['op' => 'exact', 'text' => 'две', 'n' => 2]]],
                [['kind' => 'color', 'text' => 'синие', 'target' => 1]]],
            'bounded quantity' => ['Show at least three bowls', [['name' => 'bowls', 'count' => ['op' => 'at_least', 'text' => 'at least three', 'n' => 3]]], []],
            'negative scope' => ['Найди лодки без весла', [['name' => 'лодки']],
                [['kind' => 'presence', 'text' => 'весла', 'mode' => 'excluded', 'cue' => 'без']]],
            'preference separate from required color' => ['Red vases, preferably watercolor', [['name' => 'vases']],
                [['kind' => 'style', 'text' => 'watercolor', 'mode' => 'preferred', 'cue' => 'preferably'], ['kind' => 'color', 'text' => 'Red', 'target' => 1]]],
            'effective context string' => ['Покажи птиц, красных', [['name' => 'птиц']], [['kind' => 'color', 'text' => 'красных', 'target' => 1]]],
        ];
    }

    public function test_coverage_checks_the_type_and_binding_of_recognized_conditions(): void
    {
        $query = 'Найди птиц у воды';
        $scene = ['objects' => [['name' => 'птиц']], 'conditions' => [['kind' => 'scene', 'text' => 'у воды']], 'ambiguities' => []];
        $this->assertSame('missing_query_condition', AssistantQueryCoverage::inspect($query, $scene));
        $wrong = AssistantQueryRules::parse($query);
        $wrong['conditions'][0]['target'] = 2;
        $wrong['conditions'][0]['other'] = 1;
        $this->assertSame('missing_query_condition', AssistantQueryCoverage::inspect($query, $wrong));
        $this->assertSame('missing_query_condition', AssistantQueryCoverage::inspect('Хочу фото на жёлтом фоне',
            ['objects' => [], 'conditions' => [['kind' => 'background_color', 'text' => 'жёлтом']], 'ambiguities' => []]));
    }

    public function test_filler_does_not_mask_a_genuine_reference_or_a_qualifier(): void
    {
        $plan = ['objects' => [['name' => 'наряды']], 'conditions' => [], 'ambiguities' => [['kind' => 'missing_subject', 'text' => 'Найди']]];
        $this->assertSame('complete', AssistantQueryCoverage::inspect('Найди просто наряды', $plan));
        $this->assertSame('unresolved_query_terms', AssistantQueryCoverage::inspect('Найди просто наряды древние', $plan));
        $plan['ambiguities'] = [['kind' => 'reference', 'text' => 'эти']];
        $this->assertSame('ambiguous_query', AssistantQueryCoverage::inspect('Найди эти наряды', $plan));
        $this->assertNull(AssistantQueryRules::parse('Find birds or bowls'));
        $this->assertNull(AssistantQueryRules::parse('Найди наряды без синего фона и украшений'));
    }

    public function test_validator_accepts_backdrop_and_rejects_a_case_only_duplicate(): void
    {
        $query = 'Red backdrop';
        $plan = ['objects' => [], 'conditions' => [['kind' => 'background_color', 'text' => 'Red']], 'ambiguities' => []];
        $this->assertSame($plan, AssistantQueryStructure::decode(json_encode($plan), $query));
        $plan['conditions'][] = ['kind' => 'background_color', 'text' => 'red'];
        $this->assertNull(AssistantQueryStructure::decode(json_encode($plan), $query));
    }
}
