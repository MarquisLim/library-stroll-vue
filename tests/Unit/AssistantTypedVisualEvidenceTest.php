<?php

namespace Tests\Unit;

use App\Services\AiService\ArtworkIndexingService;
use App\Services\Search\AssistantCanonicalEvidence as Canonical;
use App\Services\Search\AssistantConstraintEvidence;
use App\Services\Search\AssistantSemanticQualification;
use App\Services\Search\AssistantTypedVisualEvidence as Typed;
use PHPUnit\Framework\TestCase;

class AssistantTypedVisualEvidenceTest extends TestCase
{
    public function test_typed_records_are_bound_to_the_source_and_validated_independently(): void
    {
        $canonical = $this->snapshot();
        $record = $this->record($canonical);
        $this->assertNotNull($this->verify($record, $canonical));
        $this->assertNull($this->verify($record, [...$canonical, 'artwork_id' => 45]));
        $this->assertNull($this->verify($record, [...$canonical, 'media_uuid' => '303eeadf-3b8a-449f-aced-c12f6b5ed270']));
        $this->assertNull($this->verify($record, [...$canonical, 'revision' => str_repeat('f', 64)]));
        $this->assertNull($this->verify($record, [...$canonical, 'vision' => false]));
        $this->assertNull($this->verify($record, $canonical, str_repeat('f', 64)));
        $this->assertNull($this->verify([...$record, 'analysis_at' => 'yesterday'], $canonical));
        $record['facts']['visual_type'] = 'painting';
        $this->assertNull($this->verify($record, $canonical));

        $record = $this->record($canonical);
        $record['facts']['subjects'][] = $record['facts']['subjects'][0];
        $this->assertNull($this->verify($this->signed($record), $canonical));
        $record = $this->record($canonical);
        $record['facts']['background']['state'] = 'unknown';
        $this->assertNull($this->verify($this->signed($record), $canonical));
    }

    public function test_typed_facts_are_cited_separately_and_conflicts_never_become_supported(): void
    {
        $plan = ['objects' => [], 'conditions' => [['kind' => 'media', 'text' => 'Photo']], 'ambiguities' => []];
        $judge = new AssistantSemanticQualification(new AssistantConstraintEvidence(new ArtworkIndexingService));
        $snapshot = $this->snapshot('A portrait of a bird.');
        $typed = $this->verify($this->record($snapshot), $snapshot);
        $without = $judge->inspect('Photo', $plan, ['s1' => $snapshot], [], visionV1Matching: true)['s1'];
        $with = $judge->inspect('Photo', $plan, ['s1' => $snapshot], [], visionV1Matching: true, typedEvidence: ['s1' => $typed], typedBlocks: ['visual_type'])['s1'];
        $this->assertSame('unknown', $without['state']);
        $this->assertSame('supported', $with['state']);
        $this->assertSame('t1', $with['citation']);
        $this->assertSame('visual_type', $with['conditions']['condition:1']['evidence'][0]['typed_key']);

        $snapshot = $this->snapshot('A painting of a photograph.');
        $typed = $this->verify($this->record($snapshot), $snapshot);
        $conflict = $judge->inspect('Photo', $plan, ['s1' => $snapshot], [], visionV1Matching: true,
            typedEvidence: ['s1' => $typed], typedBlocks: ['visual_type'])['s1'];
        $this->assertSame('unknown', $conflict['state']);
        $this->assertSame('v1_v2_conflict', $conflict['conditions']['condition:1']['reason']);
        $this->assertSame(['f3', 't1'], array_column($conflict['conditions']['condition:1']['evidence'], 'fact_ref'));
    }

    public function test_role_and_multicolor_do_not_infer_constraints_from_lists(): void
    {
        $snapshot = $this->snapshot('An image with a textured surface.');
        $record = $this->record($snapshot);
        $typed = $this->verify($record, $snapshot);
        $judge = new AssistantSemanticQualification(new AssistantConstraintEvidence(new ArtworkIndexingService));
        $background = ['objects' => [], 'conditions' => [['kind' => 'background_color', 'text' => 'Yellow background']], 'ambiguities' => []];
        $this->assertSame('unknown', $judge->inspect('Yellow background', $background, ['s1' => $snapshot], [],
            typedEvidence: ['s1' => $typed], typedBlocks: Typed::BLOCKS)['s1']['state']);
        $garment = ['objects' => [['name' => 'outfits']], 'conditions' => [], 'ambiguities' => []];
        $result = $judge->inspect('Find outfits', $garment, ['s1' => $snapshot], [], typedEvidence: ['s1' => $typed], typedBlocks: Typed::BLOCKS)['s1'];
        $this->assertSame('unknown', $result['state']);
        $this->assertSame('subjects.s2', $result['conditions']['object:1']['evidence'][0]['typed_key']);
        $negative = ['objects' => [['name' => 'bird']], 'conditions' => [['kind' => 'presence', 'text' => 'hat', 'mode' => 'excluded', 'cue' => 'without']], 'ambiguities' => []];
        $this->assertSame('partial', $judge->inspect('Bird without hat', $negative, ['s1' => $snapshot], [],
            typedEvidence: ['s1' => $typed], typedBlocks: Typed::BLOCKS)['s1']['state']);
    }

    public function test_generic_subject_never_proves_a_more_specific_request(): void
    {
        $this->assertFalse(Typed::matchesSubject('bird', ['cormorant', 'cormorants']));
        $this->assertTrue(Typed::matchesSubject('cormorant', ['cormorants']));
        $this->assertTrue(Typed::matchesSubject('white cockatiel', ['bird', 'cockatiel']));
    }

    private function snapshot(string $summary = 'A bird on a branch.'): array
    {
        return ['version' => Canonical::SUMMARY, 'vision' => true, 'artwork_id' => 42, 'media_uuid' => '99b607ac-2fc9-462f-b560-26b58fb30417',
            'revision' => str_repeat('a', 64), 'facts' => ['f3' => ['origin' => 'ai_analysis', 'units' => Canonical::units('f3', $summary, false)]]];
    }

    private function record(array $snapshot): array
    {
        return $this->signed(['artwork_id' => $snapshot['artwork_id'], 'media_uuid' => $snapshot['media_uuid'], 'revision' => $snapshot['revision'],
            'original_sha256' => str_repeat('b', 64), 'v1_sha256' => Canonical::fingerprint($snapshot), 'analysis_at' => '2026-12-05T10:00:00+00:00',
            'schema_version' => 2, 'prompt_version' => Typed::VERSION, 'model' => 'vision-fixture', 'model_digest' => str_repeat('c', 64),
            'source' => 'vision_image', 'variant' => 'C', 'facts' => ['visual_type' => 'photograph',
                'background' => ['state' => 'known', 'colors' => ['yellow', 'black']], 'subjects' => [
                    ['id' => 's1', 'name' => 'bird', 'role' => 'primary'], ['id' => 's2', 'name' => 'costume', 'role' => 'incidental'],
                ]]]);
    }

    private function signed(array $record): array
    {
        unset($record['result_sha256']);

        return [...$record, 'result_sha256' => Typed::hash($record)];
    }

    private function verify(array $record, array $snapshot, ?string $original = null): ?Typed
    {
        return Typed::verify($record, $snapshot, $original ?? str_repeat('b', 64), 'vision-fixture', str_repeat('c', 64));
    }
}
