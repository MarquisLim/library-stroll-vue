<?php

namespace Tests\Unit;

use App\Services\AiService\ArtworkIndexingService;
use App\Services\Search\AssistantConstraintEvidence;
use App\Services\Search\AssistantSemanticQualification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AssistantSemanticQualificationTest extends TestCase
{
    #[DataProvider('evidenceCases')]
    public function test_qualifies_canonical_subjects_and_conditions(string $query, array $objects, array $conditions, array $facts, string $expected): void
    {
        $decision = $this->qualification()->inspect($query, compact('objects', 'conditions') + ['ambiguities' => []],
            ['s1' => $this->snapshot($facts)], [])['s1'];

        $this->assertSame($expected, $decision['state']);
    }

    public static function evidenceCases(): array
    {
        $bird = [['name' => 'bird']];
        $background = [['kind' => 'background_color', 'text' => 'yellow background']];
        $beside = [['kind' => 'relation', 'target' => 1, 'other' => 2, 'text' => 'by']];
        $water = [['name' => 'birds'], ['name' => 'water', 'role' => 'additional']];
        $summary = 'Three grey geese with orange beaks and feet stand on a concrete edge beside rippling blue water.';

        return [
            'other main subject' => ['Хочу увидеть черепах', [['name' => 'черепах']], [], ['f3' => 'A group of white pelicans stands on grass.'], 'irrelevant'],
            'missing subject' => ['Find a turtle', [['name' => 'turtle']], [], ['f3' => 'An image with a textured surface.'], 'unknown'],
            'plain background' => ['Yellow background', [], $background, ['f3' => 'An image set against a blurred yellow background.'], 'supported'],
            'contradicting background' => ['Yellow background', [], $background, ['f3' => 'A yellow sphere against a deep black background.', 'f8' => 'yellow, black'], 'contradicted'],
            'palette with yellow object' => ['Yellow background', [], $background, ['f3' => 'A yellow sphere on a table.', 'f8' => 'yellow'], 'unknown'],
            'yellow object' => ['A yellow bird', $bird, [['kind' => 'color', 'text' => 'yellow', 'target' => 1]],
                ['f3' => 'A yellow bird against a black background.'], 'supported'],
            'type of medium' => ['Photo with yellow background', [], [...$background, ['kind' => 'media', 'text' => 'Photo']],
                ['f3' => 'An illustration of a bird on a yellow background.'], 'contradicted'],
            'english relation' => ['Find birds by water', $water, $beside, ['f3' => $summary], 'supported'],
            'russian relation' => ['Найди птиц у воды', [['name' => 'птиц'], ['name' => 'воды', 'role' => 'additional']],
                [['kind' => 'relation', 'text' => 'у', 'target' => 1, 'other' => 2]], ['f3' => $summary], 'supported'],
            'subjects without relation' => ['Find birds by water', $water, $beside,
                ['f3' => 'A bird sits on a branch.', 'f5' => 'bird, water'], 'partial'],
            'other subject despite compound noun' => ['Найди наряды', [['name' => 'наряды']], [],
                ['f3' => 'An ancient silver costume ornament from the 11th century.', 'f10' => 'одежда', 'f11' => 'costume'], 'irrelevant'],
            'garment class' => ['Найди наряды', [['name' => 'наряды']], [],
                ['f3' => 'A woman wearing a dress.'], 'supported'],
            'silence about excluded feature' => ['A bird without a hat', $bird,
                [['kind' => 'presence', 'text' => 'hat', 'cue' => 'without', 'mode' => 'excluded']], ['f3' => 'A bird sits on a branch.'], 'partial'],
            'explicit subject absence' => ['A bird without a hat', $bird,
                [['kind' => 'presence', 'text' => 'hat', 'cue' => 'without', 'mode' => 'excluded']],
                ['f3' => 'A bird sits on a branch. No hat is visible.'], 'supported'],
            'excluded object present' => ['A bird without a hat', $bird,
                [['kind' => 'presence', 'text' => 'hat', 'cue' => 'without', 'mode' => 'excluded']],
                ['f3' => 'A bird stands by a hat.'], 'contradicted'],
            'count mismatch' => ['Two birds', [['name' => 'birds', 'count' => ['n' => 2, 'op' => 'exact', 'text' => 'Two']]], [],
                ['f3' => 'Three grey geese gather on the ground.'], 'contradicted'],
            'lost request condition' => ['Find a red bird', $bird, [], ['f3' => 'A bird on a branch.'], 'unknown'],
        ];
    }

    public function test_packing_cannot_turn_incomplete_absence_into_proof(): void
    {
        $structure = ['objects' => [['name' => 'bird']], 'conditions' => [
            ['kind' => 'presence', 'text' => 'hat', 'cue' => 'without', 'mode' => 'excluded'],
        ], 'ambiguities' => []];
        $decision = $this->qualification()->inspect('A bird without a hat', $structure,
            ['s1' => $this->snapshot(['f3' => 'A bird on a branch. No hat is visible.'])],
            [['source_ref' => 's1', 'fact_ref' => 'f3', 'value' => 'A bird on a branch. No hat…']], comparePacking: true)['s1'];

        $this->assertSame('supported', $decision['state']);
        $this->assertSame('partial', $decision['packed_state']);
        $this->assertSame(['canonical' => 'supported', 'packed' => 'unknown'], $decision['packing_losses']['condition:1']);
        $this->assertSame('f3', $decision['conditions']['condition:1']['evidence'][0]['fact_ref']);
    }

    private function qualification(): AssistantSemanticQualification
    {
        return new AssistantSemanticQualification(new AssistantConstraintEvidence(new ArtworkIndexingService));
    }

    private function snapshot(array $facts): array
    {
        return ['vision' => true, 'revision' => str_repeat('a', 64),
            'facts' => array_map(fn ($value) => ['origin' => 'ai_analysis', 'value' => $value], $facts)];
    }
}
