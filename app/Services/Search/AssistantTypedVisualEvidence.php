<?php

namespace App\Services\Search;

use DateTimeImmutable;

/** A verified, optional research record. These references are separate from conversation history. */
final class AssistantTypedVisualEvidence
{
    public const VERSION = 'typed-visual-v2.1';

    public const BLOCKS = ['visual_type', 'background', 'subjects'];

    public const FORMATS = ['photograph', 'painting', 'drawing', 'print', 'engraving', 'digital_illustration', 'rendering', 'mixed', 'other', 'unknown'];

    public const COLORS = ['red', 'blue', 'yellow', 'white', 'black', 'green', 'brown', 'orange', 'pink', 'purple', 'gray',
        'turquoise', 'burgundy', 'beige', 'gold', 'cream'];

    private function __construct(private readonly array $record) {}

    public static function verify(array $record, array $canonical, string $originalSha, string $model, string $digest): ?self
    {
        if (! self::keys($record, ['artwork_id', 'media_uuid', 'revision', 'original_sha256', 'v1_sha256', 'analysis_at', 'schema_version',
            'prompt_version', 'model', 'model_digest', 'source', 'variant', 'facts', 'result_sha256'])
            || ($canonical['vision'] ?? null) !== true || ($canonical['version'] ?? null) !== AssistantCanonicalEvidence::SUMMARY
            || ! is_int($canonical['artwork_id'] ?? null) || $canonical['artwork_id'] < 1 || $record['artwork_id'] !== $canonical['artwork_id']
            || ! is_string($canonical['media_uuid'] ?? null) || ! preg_match('/\A[0-9a-f-]{36}\z/i', $canonical['media_uuid'])
            || $record['media_uuid'] !== $canonical['media_uuid'] || ! self::digest($canonical['revision'] ?? null)
            || $record['revision'] !== $canonical['revision'] || ! self::digest($originalSha) || $record['original_sha256'] !== $originalSha
            || $record['v1_sha256'] !== AssistantCanonicalEvidence::fingerprint($canonical) || ! self::digest($digest) || $model === ''
            || $record['schema_version'] !== 2 || $record['prompt_version'] !== self::VERSION || $record['model'] !== $model
            || $record['model_digest'] !== $digest || $record['source'] !== 'vision_image' || ! in_array($record['variant'], ['C', 'D'], true)
            || ! self::timestamp($record['analysis_at']) || ! self::digest($record['result_sha256']) || ! self::validFacts($record['facts'])) {
            return null;
        }
        $payload = $record;
        unset($payload['result_sha256']);

        return hash_equals($record['result_sha256'], self::hash($payload)) ? new self($record) : null;
    }

    private static function validFacts(mixed $facts): bool
    {
        if (! is_array($facts) || ! self::keys($facts, self::BLOCKS) || ! in_array($facts['visual_type'], self::FORMATS, true)
            || ! is_array($facts['background']) || ! self::keys($facts['background'], ['state', 'colors'])
            || ! is_array($facts['subjects']) || ! array_is_list($facts['subjects']) || count($facts['subjects']) > 8) {
            return false;
        }
        ['state' => $state, 'colors' => $colors] = $facts['background'];
        if (! in_array($state, ['known', 'ambiguous', 'absent', 'unknown'], true) || ! is_array($colors) || ! array_is_list($colors)
            || count($colors) > 4 || ($colors !== []) !== ($state === 'known')
            || ! array_all($colors, fn ($color) => in_array($color, self::COLORS, true)) || count(array_unique($colors)) !== count($colors)) {
            return false;
        }
        $ids = $names = [];
        foreach ($facts['subjects'] as $subject) {
            if (! is_array($subject) || ! self::keys($subject, ['id', 'name', 'role']) || ! is_string($subject['id'])
                || ! preg_match('/\As[1-8]\z/', $subject['id']) || ! is_string($subject['name']) || strlen($subject['name']) > 64
                || ! preg_match('/\A[a-z]+(?: [a-z]+){0,3}\z/', $subject['name']) || isset($ids[$subject['id']]) || isset($names[$subject['name']])
                || ! in_array($subject['role'], ['primary', 'secondary', 'incidental', 'unknown'], true)) {
                return false;
            }
            $ids[$subject['id']] = $names[$subject['name']] = true;
        }

        return true;
    }

    private static function keys(array $value, array $keys): bool
    {
        return count($value) === count($keys) && array_all($keys, fn ($key) => array_key_exists($key, $value));
    }

    private static function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }

    private static function timestamp(mixed $value): bool
    {
        if (! is_string($value) || strlen($value) !== 25) {
            return false;
        }
        $date = DateTimeImmutable::createFromFormat(DATE_ATOM, $value);

        return $date !== false && $date->format(DATE_ATOM) === $value;
    }

    private static function ordered(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn ($item) => is_array($item) ? self::ordered($item) : $item, $value);
    }

    public static function hash(array|string $value): string
    {
        return hash('sha256', json_encode(is_array($value) ? self::ordered($value) : $value,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function facts(): array
    {
        return $this->record['facts'];
    }

    public function identity(): array
    {
        return array_diff_key($this->record, ['facts' => true]);
    }

    public function compare(array $condition, array $old, array $blocks): array
    {
        $block = match ($condition['kind']) {
            'media' => 'visual_type',
            'background_color' => 'background',
            'object', 'presence' => 'subjects',
            default => null,
        };
        if (! in_array($block, $blocks, true)) {
            return $old;
        }
        [$state, $factRef, $factKey, $observed] = match ($block) {
            'visual_type' => $this->format($condition),
            'background' => $this->background($condition),
            'subjects' => $this->subject($condition),
        };
        if ($state === null) {
            return $old;
        }
        $proof = ['fact_ref' => $factRef, 'origin' => 'vision_image', 'typed_key' => $factKey,
            'fact_sha256' => self::hash($observed), 'record_sha256' => $this->record['result_sha256']];
        $oldGrade = $old['state'];
        $conflict = ($oldGrade === 'confirmed' && $state !== 'confirmed')
            || (in_array($oldGrade, ['contradicted', 'irrelevant'], true) && $state === 'confirmed')
            || $old['reason'] === 'conflicting_metadata';
        if ($conflict) {
            return ['state' => AssistantConstraintEvidence::UNKNOWN, 'reason' => 'v1_v2_conflict', 'evidence' => [...$old['evidence'], $proof]];
        }
        if ($oldGrade === $state && $state !== AssistantConstraintEvidence::UNKNOWN) {
            return [...$old, 'typed_comparison' => 'agrees'];
        }

        return ['state' => $state, 'reason' => $state === AssistantConstraintEvidence::UNKNOWN ? 'typed_unverified_role_or_background' : 'typed_visual_fact',
            'evidence' => [$proof], 'typed_comparison' => 'supplies_evidence'];
    }

    private function format(array $condition): array
    {
        $format = $this->record['facts']['visual_type'];
        $requested = AssistantVisionV1Matching::formatTarget($condition['text'], $condition['forms']);
        $observed = match ($format) {
            'photograph' => 'photo', 'digital_illustration' => 'illustration', 'rendering' => 'render',
            'other', 'mixed', 'unknown' => null,
            default => $format,
        };
        $state = match (true) {
            $requested === null || $observed === null || ($requested === 'engraving' && $observed === 'print') => null,
            default => $this->polarity(AssistantVisionV1Matching::formatMatches($requested, $observed), $condition),
        };

        return [$state, 't1', 'visual_type', $format];
    }

    private function background(array $condition): array
    {
        $background = $this->record['facts']['background'];
        $colors = array_unique(array_map(fn ($color) => $color === 'gold' ? 'yellow' : $color, $background['colors']));
        $matches = array_intersect($colors, $condition['forms']) !== [];
        $state = match (true) {
            $condition['forms'] === [] || in_array($background['state'], ['unknown', 'ambiguous'], true) => null,
            $matches && count($colors) > 1 && ! str_contains($condition['mode'], 'excluded') => AssistantConstraintEvidence::UNKNOWN,
            default => $this->polarity($matches, $condition),
        };

        return [$state, 't2', 'background', $background];
    }

    private function subject(array $condition): array
    {
        $subject = array_find($this->record['facts']['subjects'], fn ($item) => $item['role'] === 'primary'
            && self::matchesSubject($item['name'], $condition['forms']))
            ?? array_find($this->record['facts']['subjects'], fn ($item) => $item['role'] !== 'unknown'
                && self::matchesSubject($item['name'], $condition['forms']));
        $state = match (true) {
            $subject === null => null,
            str_contains($condition['mode'], 'excluded') => 'contradicted',
            $condition['kind'] === 'object' && $condition['weight'] === 'primary' && $subject['role'] !== 'primary' => AssistantConstraintEvidence::UNKNOWN,
            default => 'confirmed',
        };

        return [$state, 't3', 'subjects.'.($subject['id'] ?? ''), $subject ?? []];
    }

    public static function matchesSubject(string $name, array $queryForms): bool
    {
        $parts = explode(' ', $name, 2);
        if (isset($parts[1]) && in_array($parts[0], self::COLORS, true)) {
            $name = $parts[1];
        }
        // Only the request can expand a class into its members. Observing a bird does not establish a cormorant.
        $observed = AssistantConstraintTerms::forms('object', $name);
        if (array_intersect($observed, $queryForms) !== []) {
            return true;
        }

        return preg_match('/\A[a-z]+\z/', $name) === 1 && array_any($queryForms, fn ($query) => preg_match('/\A[a-z]+\z/', $query) === 1
            && ($query === $name.'s' || $query.'s' === $name));
    }

    private function polarity(bool $supported, array $condition): string
    {
        return $supported !== str_contains($condition['mode'], 'excluded') ? 'confirmed' : 'contradicted';
    }
}
