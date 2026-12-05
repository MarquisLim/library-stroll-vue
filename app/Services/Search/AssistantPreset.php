<?php

namespace App\Services\Search;

use Closure;
use RuntimeException;

final class AssistantPreset
{
    /** @param Closure(string): ?string $read */
    public static function apply(array $base, ?string $id, Closure $read): array
    {
        $preset = self::resolve($id, $read);
        foreach ($preset['values'] as $environment => $value) {
            $key = match ($environment) {
                'AI_SERVICE_ENABLED' => 'enabled',
                'AI_ASSISTANT_NATURAL_ENABLED' => 'assistant_answer_planning_enabled',
                default => strtolower(substr($environment, 3)),
            };
            if (! array_key_exists($key, $base)) {
                throw new RuntimeException('Unknown Laravel setting in assistant preset: '.$environment.'.');
            }
            $base[$key] = $value;
        }
        $base['assistant_preset'] = $preset['identity'];

        return $base;
    }

    /** @param Closure(string): ?string $read */
    private static function resolve(?string $id, Closure $read): array
    {
        if ($id === null || $id === '') {
            return ['identity' => null, 'values' => []];
        }

        $path = dirname(__DIR__, 3).'/ai-service/app/assistant-presets.json';
        $manifest = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if ($manifest['schema_version'] !== 1) {
            throw new RuntimeException('Unsupported assistant preset manifest version.');
        }
        $definition = $manifest['presets'][$id] ?? throw new RuntimeException('Unknown AI_ASSISTANT_PRESET.');
        $values = $definition['fixed'];
        $conflicts = [];
        foreach ($values as $key => $expected) {
            $raw = $read($key);
            if ($raw !== null && (is_bool($expected) ? self::boolean($raw) : $raw) !== $expected) {
                $conflicts[] = $key;
            }
        }
        foreach ($definition['switches'] as $key => $default) {
            $raw = $read($key);
            $value = $raw === null ? $default : self::boolean($raw);
            if ($value === null) {
                $conflicts[] = $key;
            }
            $values[$key] = $value;
        }
        if ($conflicts !== []) {
            throw new RuntimeException('Invalid or conflicting assistant preset settings: '.implode(', ', $conflicts).'.');
        }

        foreach ($definition['requires'] as $key => $dependencies) {
            $values[$key] = $values[$key] && array_all($dependencies, fn ($dependency) => $values[$dependency]);
        }

        return ['identity' => ['id' => $id, 'version' => $definition['version']], 'values' => $values];
    }

    private static function boolean(string $value): ?bool
    {
        return match (strtolower($value)) {
            'true', '(true)', '1' => true,
            'false', '(false)', '0' => false,
            default => null,
        };
    }
}
