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
            'colloquial Russian background' => ['найди птицу в желтом фоне', [['name' => 'птицу']],
                [['kind' => 'background_color', 'text' => 'желтом']]],
            'pasted speaker label' => ['Вы: найди птицу в желтом фоне', [['name' => 'птицу']],
                [['kind' => 'background_color', 'text' => 'желтом']]],
            'Russian background after subject' => ['птица жёлтый фон', [['name' => 'птица']],
                [['kind' => 'background_color', 'text' => 'жёлтый']]],
            'Russian background before subject' => ['желтый фон птица', [['name' => 'птица']],
                [['kind' => 'background_color', 'text' => 'желтый']]],
            'English background before subject' => ['yellow background bird', [['name' => 'bird']],
                [['kind' => 'background_color', 'text' => 'yellow']]],
            'English background' => ['bird on a yellow background', [['name' => 'bird']],
                [['kind' => 'background_color', 'text' => 'yellow']]],
            'media cue used colloquially' => ['картины фиолетовый фон', [],
                [['kind' => 'background_color', 'text' => 'фиолетовый']]],
            'explicit painting medium' => ['картину с фиолетовым фоном', [],
                [['kind' => 'background_color', 'text' => 'фиолетовым'], ['kind' => 'media', 'text' => 'картину']]],
            'color of subject' => ['изображение фиолетовых цветов', [['name' => 'цветов']],
                [['kind' => 'color', 'text' => 'фиолетовых', 'target' => 1]]],
            'color of a related subject' => ['птица рядом с жёлтым цветком', [['name' => 'птица'], ['name' => 'цветком', 'role' => 'additional']],
                [['kind' => 'color', 'text' => 'жёлтым', 'target' => 2], ['kind' => 'relation', 'text' => 'рядом с', 'target' => 1, 'other' => 2]]],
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

    public function test_structural_acceptance_is_distinct_from_background_role_coverage(): void
    {
        $plan = ['objects' => [['name' => 'птицу'], ['name' => 'желтом', 'role' => 'additional']],
            'conditions' => [['kind' => 'background_color', 'text' => 'желтом']], 'ambiguities' => []];
        $query = 'найди птицу в желтом фоне';
        $this->assertSame($plan, AssistantQueryStructure::decode(json_encode($plan), $query));
        $this->assertSame('ambiguous_query', AssistantQueryCoverage::inspect($query, $plan));
        $this->assertNull(AssistantQueryRules::parse('птица или цветы на жёлтом фоне'));
        $this->assertFalse(AssistantQueryRules::backgroundRoleConflict('red backdrop behind a painted backdrop', [
            'objects' => [['name' => 'backdrop']],
        ]));
    }

    public function test_layers_compounds_and_attribute_only_searches_keep_original_spans(): void
    {
        $cases = [
            'User: Вы: на фото должно быть баскетбольное кольцо а на фоне здание' => [
                ['баскетбольное кольцо', 'здание'], ['media', 'relation']],
            'баскетбольное кольцо и здание' => [['баскетбольное кольцо', 'здание'], []],
            'fire hydrant with a clock tower in the background' => [['fire hydrant', 'clock tower'], ['relation']],
            'уличным фонарём на фоне подвесного моста' => [['уличным фонарём', 'подвесного моста'], ['relation']],
            'Найди любые изображения на фиолетовом фоне' => [[], ['background_color']],
            'любые фотографии на синем фоне' => [[], ['background_color', 'media']],
            'изображения с красным фоном' => [[], ['background_color']],
            'images with a purple background' => [[], ['background_color']],
            'any photographs with a blue background' => [[], ['background_color', 'media']],
        ];
        foreach ($cases as $query => [$objects, $kinds]) {
            $plan = AssistantQueryRules::parse($query);
            $this->assertNotNull($plan, $query);
            $this->assertSame($objects, array_column($plan['objects'], 'name'), $query);
            $this->assertSame($kinds, array_column($plan['conditions'], 'kind'), $query);
            $this->assertSame('complete', AssistantQueryCoverage::inspect($query, $plan), $query);
        }
        $this->assertNull(AssistantQueryRules::parse('кольцо'));
        $this->assertNull(AssistantQueryRules::parse('a suspension bridge or a street lamp'));
    }
}
