<?php

namespace Tests\Feature;

use App\Contracts\AiServiceClient;
use App\DTOs\AiSearchResult;
use App\Models\Artwork;
use App\Models\ArtworkAiMetadata;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class SemanticSimilarTest extends TestCase
{
    use RefreshDatabase;

    public function test_recommendations_keep_the_method_and_recheck_seen_cards(): void
    {
        config(['ai.enabled' => true]);
        $anchor = $this->publishedArtwork();
        $a = $this->publishedArtwork();
        $b = $this->publishedArtwork();
        $tag = Tag::create(['name' => 'sea']);
        foreach ([$anchor, $a, $b] as $work) {
            $work->tags()->attach($tag);
        }
        $anchor->aiMetadata()->create(['status' => ArtworkAiMetadata::STATUS_INDEXED]);
        $this->mock(AiServiceClient::class)->shouldReceive('similar')->twice()
            ->andReturnUsing(function () use ($anchor, $a, $b) {
                static $calls = 0;
                if ($calls++) {
                    throw new \RuntimeException('Qdrant offline');
                }

                return new AiSearchResult(results: array_map(fn ($work) =>
                    ['artwork_id' => $work->id, 'score' => 0.8, 'rank' => 1], [$anchor, $b, $b, $a]), model: 'test', latencyMs: 10);
            });
        $url = "/artworks/{$anchor->id}/similar?per_page=1";
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'artworks')
            ->assertJsonPath('artworks.0.recommendation.method', 'vector')
            ->assertJsonPath('artworks.0.recommendation.shared.0.value', 'sea')
            ->assertJsonMissingPath('artworks.0.ai_metadata')->assertJsonPath('artworks.0.id', $b->id);
        $this->getJson($url."&page=2&method=vector&seen[]={$b->id}")->assertStatus(503);
        config(['ai.enabled' => false]);
        $this->getJson($url)->assertOk()->assertJsonPath('artworks.0.id', $a->id)
            ->assertJsonPath('artworks.0.recommendation.method', 'tag');
        Artwork::withoutEvents(fn () => $a->update(['is_private' => true]));
        $this->getJson($url."&page=2&method=tag&seen[]={$a->id}")->assertOk()
            ->assertJsonPath('removed.0', $a->id)->assertJsonPath('artworks.0.id', $b->id);
        Artwork::withoutEvents(fn () => $b->delete());
        $this->getJson($url.'&method=tag')->assertOk()->assertJsonCount(0, 'artworks');
    }

    public function test_edited_source_rejects_a_stale_vector_and_matches_a_literal_title(): void
    {
        config(['ai.enabled' => true]);
        $anchor = $this->publishedArtwork(['title' => 'Sea_1']);
        $target = $this->publishedArtwork(['title' => 'Blue Sea_1']);
        $this->publishedArtwork(['title' => 'SeaX1']);
        $anchor->aiMetadata()->create(['status' => ArtworkAiMetadata::STATUS_INDEXED, 'content_hash' => str_repeat('a', 64)]);
        $this->mock(AiServiceClient::class)->shouldNotReceive('similar');
        $this->getJson("/artworks/{$anchor->id}/similar")->assertOk()->assertJsonCount(1, 'artworks')
            ->assertJsonPath('artworks.0.id', $target->id)->assertJsonPath('artworks.0.recommendation.method', 'title');
    }

    private function publishedArtwork(array $attrs = []): Artwork
    {
        return Artwork::factory()->create(array_merge([
            'is_published' => true,
            'is_private' => false,
        ], $attrs));
    }

    public function test_similar_uses_semantic_when_ai_enabled_and_indexed(): void
    {
        config(['ai.enabled' => true]);

        $source = $this->publishedArtwork();
        $target = $this->publishedArtwork();

        ArtworkAiMetadata::create([
            'artwork_id' => $source->id,
            'status' => ArtworkAiMetadata::STATUS_INDEXED,
        ]);

        $mock = Mockery::mock(AiServiceClient::class);
        $mock->shouldReceive('similar')
            ->once()
            ->andReturn(new AiSearchResult(
                results: [['artwork_id' => $target->id, 'score' => 0.9, 'rank' => 1]],
                model: 'test',
                latencyMs: 50,
            ));
        $this->app->instance(AiServiceClient::class, $mock);

        $response = $this->getJson("/artworks/{$source->id}/similar");

        $response->assertOk()
            ->assertJsonCount(1, 'artworks')
            ->assertJsonPath('artworks.0.id', $target->id);
    }

    public function test_similar_falls_back_to_tags_when_ai_disabled(): void
    {
        config(['ai.enabled' => false]);

        $source = $this->publishedArtwork(['title' => 'Test Art']);
        $this->publishedArtwork(['title' => 'Another Art']);

        $response = $this->getJson("/artworks/{$source->id}/similar");

        $response->assertOk()
            ->assertJsonStructure(['artworks', 'hasMore']);
    }

    public function test_similar_falls_back_when_metadata_not_indexed(): void
    {
        config(['ai.enabled' => true]);

        $source = $this->publishedArtwork();

        $response = $this->getJson("/artworks/{$source->id}/similar");

        $response->assertOk();
    }

    public function test_similar_falls_back_to_tags_when_ai_cannot_verify_visibility(): void
    {
        config(['ai.enabled' => true, 'ai.service_url' => 'http://ai.test']);
        $source = $this->publishedArtwork();
        $target = $this->publishedArtwork();
        $tag = Tag::create(['name' => 'landscape']);
        $source->tags()->attach($tag);
        $target->tags()->attach($tag);
        $source->aiMetadata()->create(['status' => ArtworkAiMetadata::STATUS_INDEXED]);
        Http::fake(['ai.test/api/v1/similar' => Http::response(['detail' => 'artwork_visibility_unavailable'], 503)]);

        $this->getJson("/artworks/{$source->id}/similar")
            ->assertOk()->assertJsonCount(1, 'artworks')->assertJsonPath('artworks.0.id', $target->id);
        Http::assertSentCount(1);
    }

    public function test_similar_excludes_private_artworks_from_python_results(): void
    {
        config(['ai.enabled' => true]);

        $source = $this->publishedArtwork();
        $privateArt = Artwork::factory()->create([
            'is_published' => true,
            'is_private' => true,
        ]);

        ArtworkAiMetadata::create([
            'artwork_id' => $source->id,
            'status' => ArtworkAiMetadata::STATUS_INDEXED,
        ]);

        $mock = Mockery::mock(AiServiceClient::class);
        $mock->shouldReceive('similar')
            ->andReturn(new AiSearchResult(
                results: [['artwork_id' => $privateArt->id, 'score' => 0.9, 'rank' => 1]],
                model: 'test',
                latencyMs: 50,
            ));
        $this->app->instance(AiServiceClient::class, $mock);

        $response = $this->getJson("/artworks/{$source->id}/similar");

        $response->assertOk()
            ->assertJsonCount(0, 'artworks');
    }

    public function test_similar_excludes_unpublished_artworks_from_python_results(): void
    {
        config(['ai.enabled' => true]);

        $source = $this->publishedArtwork();
        $draft = Artwork::factory()->create([
            'is_published' => false,
            'is_private' => false,
        ]);

        ArtworkAiMetadata::create([
            'artwork_id' => $source->id,
            'status' => ArtworkAiMetadata::STATUS_INDEXED,
        ]);

        $mock = Mockery::mock(AiServiceClient::class);
        $mock->shouldReceive('similar')
            ->andReturn(new AiSearchResult(
                results: [['artwork_id' => $draft->id, 'score' => 0.9, 'rank' => 1]],
                model: 'test',
                latencyMs: 50,
            ));
        $this->app->instance(AiServiceClient::class, $mock);

        $response = $this->getJson("/artworks/{$source->id}/similar");

        $response->assertOk()
            ->assertJsonCount(0, 'artworks');
    }

    public function test_similar_excludes_source_artwork_from_results(): void
    {
        config(['ai.enabled' => true]);

        $source = $this->publishedArtwork();

        ArtworkAiMetadata::create([
            'artwork_id' => $source->id,
            'status' => ArtworkAiMetadata::STATUS_INDEXED,
        ]);

        $mock = Mockery::mock(AiServiceClient::class);
        $mock->shouldReceive('similar')
            ->andReturn(new AiSearchResult(
                results: [['artwork_id' => $source->id, 'score' => 1.0, 'rank' => 1]],
                model: 'test',
                latencyMs: 50,
            ));
        $this->app->instance(AiServiceClient::class, $mock);

        $response = $this->getJson("/artworks/{$source->id}/similar");

        $response->assertOk()
            ->assertJsonCount(0, 'artworks');
    }

    public function test_similar_preserves_python_order(): void
    {
        config(['ai.enabled' => true]);

        $source = $this->publishedArtwork();
        $a = $this->publishedArtwork();
        $b = $this->publishedArtwork();

        ArtworkAiMetadata::create([
            'artwork_id' => $source->id,
            'status' => ArtworkAiMetadata::STATUS_INDEXED,
        ]);

        $mock = Mockery::mock(AiServiceClient::class);
        $mock->shouldReceive('similar')
            ->andReturn(new AiSearchResult(
                results: [
                    ['artwork_id' => $b->id, 'score' => 0.9, 'rank' => 1],
                    ['artwork_id' => $a->id, 'score' => 0.8, 'rank' => 2],
                ],
                model: 'test',
                latencyMs: 50,
            ));
        $this->app->instance(AiServiceClient::class, $mock);

        $response = $this->getJson("/artworks/{$source->id}/similar");

        $response->assertOk();
        $ids = collect($response->json('artworks'))->pluck('id')->all();
        $this->assertSame([$b->id, $a->id], $ids);
    }

    public function test_similar_falls_back_on_ai_timeout(): void
    {
        config(['ai.enabled' => true]);

        $source = $this->publishedArtwork();

        ArtworkAiMetadata::create([
            'artwork_id' => $source->id,
            'status' => ArtworkAiMetadata::STATUS_INDEXED,
        ]);

        $mock = Mockery::mock(AiServiceClient::class);
        $mock->shouldReceive('similar')
            ->andThrow(new \Exception('Connection timed out'));
        $this->app->instance(AiServiceClient::class, $mock);

        $response = $this->getJson("/artworks/{$source->id}/similar");

        $response->assertOk()
            ->assertJsonStructure(['artworks', 'hasMore']);
    }

    public function test_similar_ignores_nonexistent_artwork_ids(): void
    {
        config(['ai.enabled' => true]);

        $source = $this->publishedArtwork();

        ArtworkAiMetadata::create([
            'artwork_id' => $source->id,
            'status' => ArtworkAiMetadata::STATUS_INDEXED,
        ]);

        $mock = Mockery::mock(AiServiceClient::class);
        $mock->shouldReceive('similar')
            ->andReturn(new AiSearchResult(
                results: [['artwork_id' => 99999, 'score' => 0.9, 'rank' => 1]],
                model: 'test',
                latencyMs: 50,
            ));
        $this->app->instance(AiServiceClient::class, $mock);

        $response = $this->getJson("/artworks/{$source->id}/similar");

        $response->assertOk()
            ->assertJsonCount(0, 'artworks');
    }
}
