<?php

namespace Tests\Feature;

use App\Models\Artwork;
use App\Models\User;
use App\Services\AiService\ArtworkIndexingService;
use App\Services\Search\CollectionCandidatePool;
use App\Services\Search\HybridSearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CollectionCandidatePoolTest extends TestCase
{
    use RefreshDatabase;

    public function test_pool_is_bounded_read_only_and_filters_private_stale_and_identical_media(): void
    {
        Storage::fake('public');
        $public = $this->vision();
        $duplicate = $this->vision();
        $private = $this->vision(['is_private' => true]);
        $stale = $this->vision();
        $stale->aiMetadata()->update(['status' => 'stale']);
        foreach ([$public, $duplicate] as $work) {
            $work->provenance()->create(['source' => 'test', 'external_id' => (string) $work->id,
                'image_sha256' => str_repeat('a', 64), 'source_url' => 'https://example.test/work',
                'image_url' => 'https://example.test/image', 'license' => 'CC0', 'metadata' => []]);
        }
        $this->mock(HybridSearchService::class)->shouldReceive('search')->once()
            ->with('engravings', ['type' => 'image'], 1, 100, null, null, null, null, false)
            ->andReturn(['artworks' => collect([$private, $public, $duplicate, $stale]), 'total' => 4]);

        $snapshot = app(CollectionCandidatePool::class)->retrieve('engravings', User::factory()->create(), 50);

        $this->assertSame([$public->id], array_column($snapshot['candidates'], 'artwork_id'));
        $this->assertSame(2, $snapshot['candidates'][0]['rank']);
        $this->assertSame(1, $snapshot['duplicates']);
        $this->assertSame(1, $snapshot['stale_or_unavailable']);
        $this->assertSame(1, $snapshot['candidates'][0]['metadata_schema_version']);
        $this->assertDatabaseCount('collections', 0);
        $this->assertDatabaseCount('artwork_collection', 0);
    }

    private function vision(array $attributes = []): Artwork
    {
        $work = Artwork::factory()->create($attributes);
        $media = $work->addMedia(base_path('public/images/favicons/apple.png'))->preservingOriginal()->toMediaCollection('artworks');
        $work->aiMetadata()->create(['status' => 'indexed', 'vision_model' => 'fixture', 'source_media_uuid' => $media->uuid,
            'content_hash' => app(ArtworkIndexingService::class)->contentHash($work),
            'metadata_schema_version' => 1, 'prompt_version' => 1, 'summary' => 'An engraving of a flowering tree.']);

        return $work;
    }
}
