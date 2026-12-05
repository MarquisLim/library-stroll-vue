<?php

namespace Tests\Unit;

use App\Services\Search\AssistantTargetedVisualEvidence as Targeted;
use App\Services\Search\AssistantTypedVisualEvidence as Typed;
use PHPUnit\Framework\TestCase;

class AssistantTargetedVisualEvidenceTest extends TestCase
{
    public function test_revocation_source_change_and_changed_condition_invalidate_the_proof(): void
    {
        [$task, $record, $stamp] = $this->observation();
        $this->assertNotNull($this->verify($task, $record, $stamp, $stamp));
        $this->assertNull($this->verify($task, $record, $stamp, null));
        $this->assertNull($this->verify($task, $record, $stamp, str_repeat('2', 64)));
        foreach (['revision','media_uuid','original_sha256','v1_sha256','v2_sha256'] as $key) {
            $changed = $task;
            $changed['identity'][$key] = 'changed';
            $this->assertNull($this->verify($changed, $record, $stamp, $stamp));
        }
        $task['condition']['target'] = 'sparrow';
        $this->assertNull($this->verify($task, $record, $stamp, $stamp));
    }

    public function test_a_generic_mention_and_absence_do_not_confirm_the_species(): void
    {
        foreach ([['reason' => 'A black bird.'], ['observation' => 'not_visible', 'state' => 'contradicted'], ['ambiguous' => true]] as $override) {
            [$task, $record, $stamp] = $this->observation($override);
            $this->assertSame('unknown', $this->verify($task, $record, $stamp, $stamp)->state());
        }
    }

    public function test_clear_presence_addresses_a_role_conflict_only_with_explicit_intent_and_preserves_prior_facts(): void
    {
        [$task, $record, $stamp] = $this->observation();
        $evidence = $this->verify($task, $record, $stamp, $stamp);
        $prior = ['state' => 'unknown', 'reason' => 'target_unverified', 'primary' => ['object:1'], 'conditions' => [
            'object:1' => ['state' => 'unknown', 'kind' => 'object', 'mode' => 'required', 'reason' => 'v1_v2_conflict',
                'evidence' => [['fact_ref' => 'f3'], ['fact_ref' => 't3', 'typed_key' => 'subjects.s2']]],
        ]];
        $this->assertSame($prior, $evidence->apply($prior, 'object:1', 'novel', true));
        $this->assertSame($prior, $evidence->apply($prior, 'object:1', 'concrete'));
        $selected = $evidence->apply($prior, 'object:1', 'concrete', true);
        $this->assertSame('supported', $selected['state']);
        $this->assertSame(['f3','t3','r4'], array_column($selected['conditions']['object:1']['evidence'], 'fact_ref'));
        $contradicted = [...$prior, 'state' => 'contradicted'];
        $this->assertSame($contradicted, $evidence->apply($contradicted, 'object:1', 'concrete', true));
    }

    private function observation(array $override = []): array
    {
        $task = ['identity' => ['artwork_id' => 12, 'media_uuid' => 'c511d222-4e9d-48f1-a073-65c6568fd068',
            'revision' => str_repeat('a', 64), 'original_sha256' => str_repeat('b', 64), 'v1_sha256' => str_repeat('c', 64), 'v2_sha256' => str_repeat('d', 64)],
            'condition' => ['condition_id' => 'c1', 'kind' => 'presence', 'target' => 'cormorant']];
        $record = [...$task, 'prompt_version' => Targeted::VERSION, 'model_digest' => str_repeat('e', 64), 'mode' => 'D', 'started_at' => '2026-12-05T11:30:00+00:00',
            'judgment' => array_replace(['condition_id' => 'c1', 'kind' => 'presence', 'state' => 'supported', 'observation' => 'visible',
                'visibility' => 'clear', 'ambiguous' => false, 'basis' => 'visible_object', 'reason' => 'A clearly visible cormorant.'], $override)];

        return [$task, [...$record, 'sha256' => Typed::hash($record)], Typed::hash($task['identity'])];
    }

    private function verify(array $task, array $record, ?string $before, ?string $after): ?Targeted
    {
        return Targeted::verify($record, $task, $before, $after, str_repeat('e', 64), 'D');
    }
}
