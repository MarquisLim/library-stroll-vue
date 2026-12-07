<?php

namespace Tests\Unit;

use App\Services\AiService\ArtworkIndexingService;
use App\Services\AiService\AssistantQueryRules;
use App\Services\Search\AssistantConstraintEvidence;
use App\Services\Search\AssistantSemanticQualification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AssistantSemanticQualificationTest extends TestCase
{
    public function test_compound_normalization_still_requires_bound_vision_evidence(): void
    {
        $cases = [
            ['уличный фонарь на фоне подвесного моста', 'A street lamp with a long suspension bridge in the background.', 'supported'],
            ['streetlight with a suspension bridge in the background', 'A street lamp with a suspension bridge in the foreground.', 'contradicted'],
            ['fire hydrant with a clock tower in the background', 'A clock tower with a fire hydrant in the background.', 'contradicted'],
            ['подвесной мост', 'An ordinary road bridge.', 'unknown'],
            ['баскетбольное кольцо', 'A gold ring on a wooden table.', 'unknown'],
        ];
        foreach ($cases as [$query, $summary, $expected]) {
            $plan = AssistantQueryRules::parse($query);
            $this->assertNotNull($plan);
            $decision = $this->qualification()->inspect($query, $plan, ['s1' => $this->snapshot(['f3' => $summary])],
                [], recoveryCoverage: true)['s1'];
            $this->assertSame($expected, $decision['state'], $query);
        }
    }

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

    #[DataProvider('visualFormats')]
    public function test_v1_visual_format_requires_an_outer_medium_assertion(string $query, array $facts, string $expected): void
    {
        $structure = ['objects' => [], 'conditions' => [['kind' => 'media', 'text' => $query]], 'ambiguities' => []];
        $decision = $this->qualification()->inspect($query, $structure, ['s1' => $this->snapshot($facts)], [], visionV1Matching: true)['s1'];

        $this->assertSame($expected, $decision['state']);
        if ($expected === 'supported') {
            $this->assertSame('f3', $decision['citation']);
        }
    }

    public static function visualFormats(): array
    {
        return [
            'direct photograph' => ['photo', ['f3' => 'A photograph of plants.'], 'supported'],
            'close-up phrase' => ['photo', ['f3' => 'A close-up photograph of a flower.'], 'supported'],
            'wildlife plus bilingual format' => ['фотография', ['f3' => 'This image is a wildlife photograph of a deer.'], 'supported'],
            'monochrome modifier' => ['photo', ['f3' => 'A black-and-white photograph featuring two cyclists.'], 'supported'],
            'postposed format in a simple caption' => ['photo', ['f3' => 'Two birds perched on a branch in a black-and-white photograph.'], 'supported'],
            'postposed format in an embedded object' => ['photo', ['f3' => 'A visitor looks at a bird perched near a fence in a photograph.'], 'unknown'],
            'drawing' => ['drawing', ['f3' => 'A watercolor drawing from 1903 depicts a tree.'], 'supported'],
            'illustration' => ['illustration', ['f3' => 'A digital illustration depicting a city.'], 'supported'],
            'render' => ['digital rendering', ['f3' => 'A digital rendering of a bicycle.'], 'supported'],
            'engraving' => ['engraving', ['f3' => 'A detailed engraving of a castle.'], 'supported'],
            'engraving is a print' => ['print', ['f3' => 'A detailed engraving of a castle.'], 'supported'],
            'generic printing does not establish engraving' => ['engraving', ['f3' => 'A print of a street.'], 'unknown'],
            'photorealistic painting' => ['photo', ['f3' => 'A photorealistic painting of a city.'], 'contradicted'],
            'photographic style' => ['photo', ['f3' => 'A landscape in a photographic style.', 'f9' => 'photography'], 'unknown'],
            'noun morphology used as a style' => ['photo', ['f3' => 'A photograph style portrait.'], 'unknown'],
            'ambiguous alternative' => ['photo', ['f3' => 'A photograph or a painting of a ship.'], 'unknown'],
            'portrait and photorealism only' => ['photo', ['f3' => 'A portrait of a person.', 'f9' => 'photorealism'], 'unknown'],
            'photo of a painting is a photo' => ['photo', ['f3' => 'A photograph of a painting.'], 'supported'],
            'depicted painting is not the outer format' => ['painting', ['f3' => 'A photograph of a painting.'], 'contradicted'],
            'painting of a photo is a painting' => ['painting', ['f3' => 'A painting of a photograph.'], 'supported'],
            'depicted photo is not the outer format' => ['photo', ['f3' => 'A painting of a photograph.'], 'contradicted'],
            'conflicting outer assertions' => ['photo', ['f3' => 'A photo of an owl. This image is a drawing.'], 'unknown'],
            'explicit negation' => ['photo', ['f3' => 'This image is not a photograph.'], 'contradicted'],
        ];
    }

    public function test_v1_clothing_role_distinguishes_generic_portrait_details_from_garment_focus(): void
    {
        $full = 'A formal portrait of a man in period attire. The image emphasizes texture and detail in the clothing and frame.';
        $snapshot = $this->snapshot(['f3' => $full, 'f5' => 'man, clothing']);
        $query = 'Find outfits';
        $plan = ['objects' => [['name' => 'outfits']], 'conditions' => [], 'ambiguities' => []];
        $before = $this->qualification()->inspect($query, $plan, ['s1' => $snapshot], [])['s1'];
        $after = $this->qualification()->inspect($query, $plan, ['s1' => $snapshot], [], visionV1Matching: true)['s1'];
        $this->assertSame('supported', $before['state']);
        $this->assertSame('unknown', $after['state']);
        $this->assertSame('clothing_incidental_to_portrait', $after['conditions']['object:1']['reason']);

        $focused = $this->snapshot(['f3' => 'A portrait of a woman wearing a dress. The composition highlights the dress.']);
        $this->assertSame('supported', $this->qualification()->inspect($query, $plan, ['s1' => $focused], [], visionV1Matching: true)['s1']['state']);

        foreach (['Man wearing a costume' => ['Man', 'costume', 'wearing'], 'Мужчина в костюме' => ['Мужчина', 'костюме', 'в']] as $prompt => [$person, $garment, $relation]) {
            $wearer = ['objects' => [['name' => $person], ['name' => $garment, 'role' => 'additional']],
                'conditions' => [['kind' => 'relation', 'text' => $relation, 'target' => 1, 'other' => 2]], 'ambiguities' => []];
            $facts = $this->snapshot(['f3' => 'A man wearing a costume sits at a table.']);
            $this->assertSame('supported', $this->qualification()->inspect($prompt, $wearer, ['s1' => $facts], [], visionV1Matching: true)['s1']['state']);
        }
    }

    public function test_v1_matching_preserves_direction_and_never_infers_it_from_cooccurrence(): void
    {
        $query = 'Bird left of vase';
        $plan = ['objects' => [['name' => 'Bird'], ['name' => 'vase', 'role' => 'additional']],
            'conditions' => [['kind' => 'relation', 'text' => 'left of', 'target' => 1, 'other' => 2]], 'ambiguities' => []];
        $snapshots = ['s1' => $this->snapshot(['f3' => 'A bird is left of a vase.']),
            's2' => $this->snapshot(['f3' => 'A bird is right of a vase.']),
            's3' => $this->snapshot(['f3' => 'A bird and a vase are visible.', 'f5' => 'bird, vase'])];

        $decisions = $this->qualification()->inspect($query, $plan, $snapshots, [], visionV1Matching: true);
        $this->assertSame(['supported', 'contradicted', 'partial'], array_values(array_column($decisions, 'state')));
    }

    public function test_open_attribute_uses_modified_noun_and_keeps_its_subject(): void
    {
        $query = 'A cyclist wearing a helmet';
        $plan = ['objects' => [['name' => 'cyclist', 'concept' => 'cyclist']],
            'conditions' => [['kind' => 'attribute', 'text' => 'wearing a helmet', 'concept' => 'helmet', 'target' => 1]],
            'ambiguities' => []];
        $snapshots = ['s1' => $this->snapshot(['f3' => 'A cyclist wears a padded yellow helmet.']),
            's2' => $this->snapshot(['f3' => 'A cyclist stands beside a runner wearing a padded yellow helmet.']),
            's3' => $this->snapshot(['f3' => 'A cyclist is without a helmet.'])];

        $cases = $this->qualification()->inspect($query, $plan, $snapshots, [], adaptive: true);

        $this->assertSame(['supported', 'partial', 'contradicted'], array_values(array_column($cases, 'state')));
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
