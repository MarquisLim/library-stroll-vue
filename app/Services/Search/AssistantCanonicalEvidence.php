<?php

namespace App\Services\Search;

use App\Models\Artwork;
use App\Services\AiService\AssistantRagContext;

final class AssistantCanonicalEvidence
{
    public const SUMMARY = 'vision-summary-v2';

    public const EXPANDED = 'vision-expanded-v2';

    public const DIGEST_PATTERN = '/\A[A-Za-z0-9_-]{42}[AEIMQUYcgkosw048]\z/';

    private const MAX_SUMMARY_BYTES = 8192;

    private const MAX_LIST_ITEMS = 32;

    private const MAX_LIST_BYTES = 4096;

    public static function version(mixed $value): bool
    {
        return in_array($value, [self::SUMMARY, self::EXPANDED], true);
    }

    public static function snapshot(Artwork $artwork, array $display, string $version): array
    {
        $metadata = $artwork->aiMetadata;
        $vision = $display['vision'] && $metadata?->metadata_schema_version === 1;
        $snapshot = [
            'version' => $version, 'artwork_id' => $artwork->id, 'revision' => $display['revision'],
            'media_uuid' => $artwork->getFirstMedia('artworks')?->uuid,
            'metadata_schema' => $metadata?->metadata_schema_version, 'prompt_version' => $metadata?->prompt_version,
            'vision_model' => $metadata?->vision_model, 'vision' => $vision, 'facts' => [], 'omitted' => [],
        ];
        if (! $vision) {
            return $snapshot;
        }

        foreach (AssistantConstraintEvidence::VISION_FACTS as $field => $ref) {
            $bounded = $ref !== 'f3' && $version === self::SUMMARY;
            $text = $bounded ? ($display['facts'][$ref]['value'] ?? '') : self::field($metadata->$field, $ref);
            if ($text === null) {
                $snapshot['omitted'][] = $ref;
            } elseif ($text !== '') {
                $units = self::units($ref, $text, clipped: $bounded && str_ends_with($text, '…'));
                $snapshot['facts'][$ref] = ['origin' => 'ai_analysis', 'kind' => $field, 'units' => $units];
            }
        }

        return $snapshot;
    }

    private static function field(mixed $value, string $ref): ?string
    {
        if ($ref === 'f3') {
            if (strlen($value ?? '') > self::MAX_SUMMARY_BYTES) {
                return null;
            }

            return AssistantRagContext::plainText($value, preserveNewlines: true);
        }
        $items = array_values(array_filter($value ?? [], 'is_string'));
        if (count($items) > self::MAX_LIST_ITEMS) {
            return null;
        }
        $joined = implode(', ', $items);

        return strlen($joined) > self::MAX_LIST_BYTES ? null : AssistantRagContext::plainText($joined);
    }

    public static function units(string $ref, string $text, bool $clipped): array
    {
        $parts = preg_split($ref === 'f3' ? '/[.!?;\r\n]+/u' : '/, /u', $text) ?: [];
        if ($clipped) {
            array_pop($parts);
        }

        return array_map(AssistantConstraintTerms::normalize(...), $parts);
    }

    public static function fingerprint(array $snapshot): string
    {
        return hash('sha256', AssistantRagContext::inputJson($snapshot));
    }

    public static function factHash(array $fact): string
    {
        return isset($fact['units']) ? self::fingerprint($fact['units']) : hash('sha256', $fact['value']);
    }

    public static function compactDigest(string $hex): string
    {
        return rtrim(strtr(base64_encode(hex2bin($hex)), '+/', '-_'), '=');
    }

    public static function validCompactDigest(mixed $digest): bool
    {
        return is_string($digest) && preg_match(self::DIGEST_PATTERN, $digest) === 1;
    }

    private static function hexDigest(string $digest): string
    {
        return bin2hex(base64_decode(strtr($digest, '-_', '+/'), true));
    }

    public static function proof(array $reference, array $snapshot): array
    {
        $fact = $snapshot['facts'][$reference['fact_ref']];

        return ['version' => $reference['evidence_version'], 'origin' => $fact['origin'], 'kind' => $fact['kind'],
            'metadata_schema_version' => $snapshot['metadata_schema'], 'source_media_uuid' => $snapshot['media_uuid'],
            'revision_hash' => $reference['revision_hash'], 'full_fact_sha256' => self::hexDigest($reference['full_fact_sha256']),
            'excerpt_sha256' => $reference['fact_sha256'], 'evidence_sha256' => self::hexDigest($reference['evidence_sha256'])];
    }
}
