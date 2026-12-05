<?php

namespace App\Services\Search;

/** Evidence used by the isolated R4 experiment. It is not a saved-source reference. */
final class AssistantTargetedVisualEvidence
{
    public const VERSION = 'targeted-visual-r4.1';

    private const BASIS = ['format' => 'medium_cues', 'background' => 'background_field', 'presence' => 'visible_object', 'role' => 'visual_focus'];

    private function __construct(private readonly array $record) {}

    public static function verify(array $record, array $task, ?string $before, ?string $after, string $digest, string $mode): ?self
    {
        $identity = AssistantTypedVisualEvidence::hash($task['identity']);
        $value = $record['judgment'] ?? null;
        $checksum = $record['sha256'] ?? null;
        $condition = $task['condition'];
        if ($identity !== $before || $identity !== $after
            || ! is_array($record['identity'] ?? null) || AssistantTypedVisualEvidence::hash($record['identity']) !== $identity
            || ! is_array($record['condition'] ?? null) || AssistantTypedVisualEvidence::hash($record['condition']) !== AssistantTypedVisualEvidence::hash($condition)
            || ($record['prompt_version'] ?? null) !== self::VERSION || ($record['model_digest'] ?? null) !== $digest
            || ! in_array($mode, ['D', 'E'], true) || ($record['mode'] ?? null) !== $mode || ! is_string($checksum) || ! is_array($value)
            || count($value) !== 8 || ($value['condition_id'] ?? null) !== $condition['condition_id'] || ($value['kind'] ?? null) !== $condition['kind']
            || ! isset(self::BASIS[$condition['kind']]) || ! in_array($value['state'] ?? null, ['supported', 'contradicted', 'unknown'], true)
            || ! in_array($value['visibility'] ?? null, ['clear', 'limited', 'unknown'], true) || ! is_bool($value['ambiguous'] ?? null)
            || ! in_array($value['basis'] ?? null, [self::BASIS[$condition['kind']], 'insufficient'], true)
            || ! is_string($value['reason'] ?? null) || mb_strlen($value['reason']) > 160 || ! is_string($value['observation'] ?? null)
            || mb_strlen($value['observation']) > 48) {
            return null;
        }
        $payload = $record;
        unset($payload['sha256']);

        return hash_equals($checksum, AssistantTypedVisualEvidence::hash($payload)) ? new self($record) : null;
    }

    public function state(): string
    {
        $value = $this->record['judgment'];
        ['kind' => $kind, 'target' => $target] = $this->record['condition'];
        if ($value['state'] === 'unknown' || $value['ambiguous'] || $value['visibility'] !== 'clear'
            || $value['basis'] !== self::BASIS[$kind] || trim($value['reason']) === '') {
            return 'unknown';
        }
        $observation = $value['observation'];
        $state = match ($kind) {
            'format' => $this->formatState($target, $observation),
            'background' => $this->backgroundState($target, $observation),
            'presence' => $observation === 'visible' && $this->describesRequestedObject($target, $value['reason']) ? 'supported' : 'unknown',
            'role' => match (true) {
                ! $this->describesRequestedObject($target, $value['reason']) => 'unknown',
                $observation === 'primary' => 'supported',
                in_array($observation, ['secondary', 'incidental'], true) => 'contradicted',
                default => 'unknown',
            },
        };

        return $state === $value['state'] ? $state : 'unknown';
    }

    private function formatState(string $target, string $observed): string
    {
        if (! in_array($observed, AssistantTypedVisualEvidence::FORMATS, true) || in_array($observed, ['unknown', 'other', 'mixed'], true)
            || ($target === 'engraving' && $observed === 'print')) {
            return 'unknown';
        }

        return $observed === $target || ($target === 'print' && $observed === 'engraving') ? 'supported' : 'contradicted';
    }

    private function backgroundState(string $target, string $observed): string
    {
        if (! in_array($observed, [...AssistantTypedVisualEvidence::COLORS, 'absent'], true)) {
            return 'unknown';
        }

        return $observed === $target || ($target === 'yellow' && $observed === 'gold') ? 'supported' : 'contradicted';
    }

    private function describesRequestedObject(string $target, string $reason): bool
    {
        $forms = AssistantConstraintTerms::semanticObjects($target);
        $words = explode(' ', AssistantConstraintTerms::normalize($reason));
        for ($i = 0; $i < count($words); $i++) {
            for ($length = 1; $length <= min(3, count($words) - $i); $length++) {
                if (AssistantTypedVisualEvidence::matchesSubject(implode(' ', array_slice($words, $i, $length)), $forms)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function apply(array $decision, string $key, string $policy, bool $presenceIntent = false): array
    {
        $previous = $decision['conditions'][$key] ?? null;
        $state = $this->state();
        if ($policy === 'preserve' || ! in_array($policy, ['novel', 'concrete'], true) || ! in_array($decision['state'], ['unknown', 'partial'], true)
            || ! in_array($decision['reason'], ['target_unverified', 'condition_unverified'], true) || ($previous['state'] ?? null) !== 'unknown'
            || ($previous['mode'] ?? null) !== 'required' || $state === 'unknown') {
            return $decision;
        }
        if (in_array($previous['reason'], ['conflicting_metadata', 'v1_v2_conflict'], true)) {
            $keys = array_column($previous['evidence'], 'typed_key');
            // A named, clear observation may separate visibility and composition. It cannot settle a dispute on the same axis.
            if ($policy !== 'concrete' || ! $presenceIntent || $this->record['condition']['kind'] !== 'presence' || $state !== 'supported'
                || ! array_any($keys, fn ($item) => str_starts_with($item, 'subjects.'))
                || ! in_array('f3', array_column($previous['evidence'], 'fact_ref'), true)) {
                return $decision;
            }
        } elseif ($this->record['condition']['kind'] === 'presence' && ! $presenceIntent && $previous['kind'] === 'object') {
            return $decision;
        }

        $checks = $decision['conditions'];
        $checks[$key]['state'] = $state;
        $checks[$key]['reason'] = 'targeted_visual_'.$policy;
        $checks[$key]['evidence'][] = ['fact_ref' => 'r4', 'origin' => 'vision_image', 'fact_sha256' => $this->record['sha256'],
            'condition_sha256' => AssistantTypedVisualEvidence::hash($this->record['condition'])];

        return AssistantSemanticQualification::fromChecks($checks, $decision['primary'], 'complete') + $decision;
    }
}
