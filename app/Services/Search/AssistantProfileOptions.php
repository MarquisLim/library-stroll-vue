<?php

namespace App\Services\Search;

final readonly class AssistantProfileOptions
{
    public ?string $attributeFusion;

    public string $naturalMode;

    public ?array $preset;

    public bool $openSemantics;

    public function usesGroundedVersion(string $version): bool
    {
        return ($this->preset['id'] ?? null) === 'grounded-v1' && version_compare($this->preset['version'], $version, '>=');
    }

    public function __construct(public ?string $search = null, public ?string $answer = null, bool $openSemantics = false,
        public bool $auto = false)
    {
        $this->openSemantics = $openSemantics || $auto;
        $this->preset = config('ai.assistant_preset');
        $this->attributeFusion = match ($search) {
            'intelligent' => 'reserve',
            'attribute_rrf' => 'rrf',
            null => config('ai.assistant_attribute_retrieval_enabled')
                ? (config('ai.assistant_attribute_fusion') === 'rrf' ? 'rrf' : 'reserve') : null,
            default => null,
        };
        $mode = $answer ?? config('ai.assistant_natural_mode');
        $this->naturalMode = AssistantNaturalClaims::enabled($mode ?? 'off') ? $mode : 'off';
    }
}
