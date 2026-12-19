<?php

namespace Tests\Feature;

use App\Contracts\AiServiceClient;
use App\DTOs\AiAnalysisResult;
use App\Models\Artwork;
use App\Models\User;
use App\Services\AiService\ArtworkIndexingService;
use App\Services\ArtworkSuggestions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ArtworkSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    private Artwork $work;
    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Queue::fake();
        $author = User::factory()->create();
        $this->actingAs($author);
        $this->work = Artwork::factory()->for($author)->draft()->create(['description' => 'Original']);
        $media = $this->work->addMedia(public_path('images/favicons/apple.png'))->preservingOriginal()->toMediaCollection('artworks');
        $this->work->aiMetadata()->create(['status' => 'indexed', 'source_media_uuid' => $media->uuid,
            'content_hash' => app(ArtworkIndexingService::class)->contentHash($this->work),
            'summary' => 'A lake in the mountains.', 'objects' => ['lake'], 'tags_ru' => ['вода', 'горы'], 'vision_model' => 'fixture']);
        $this->url = '/studio/artworks/'.$this->work->id;
    }

    public function test_suggestions_do_not_update_the_draft_or_publish_until_the_author_applies_fields(): void
    {
        $this->postJson($this->url.'/suggestions', ['draft_version' => 0])->assertOk()
            ->assertJsonPath('tags.0', 'вода')->assertJsonPath('description', 'A lake in the mountains.');
        $this->assertSame('Original', $this->work->fresh()->description);
        $this->assertCount(0, $this->work->tags);
        $this->patchJson($this->url, ['description' => 'My lake', 'tags' => ['горы'], 'draft_only' => true, 'draft_version' => 0])->assertOk();
        $this->assertSame(['горы'], $this->work->fresh()->tags->pluck('name')->all());
        $this->assertFalse((bool) $this->work->fresh()->is_published);
        $this->postJson($this->url.'/suggestions', ['draft_version' => 0])->assertConflict();
        $this->actingAs(User::factory()->create())->postJson($this->url.'/suggestions')->assertNotFound();
        Queue::assertNothingPushed();
    }

    public function test_published_text_and_media_have_independent_conflict_checks(): void
    {
        $this->postJson('/studio/publish/'.$this->work->id)->assertOk();
        $rev = ArtworkSuggestions::revision($this->work->fresh());
        $this->patchJson($this->url, ['description' => 'Other tab'])->assertOk();
        $this->patchJson($this->url, ['edit_revision' => $rev, 'description' => 'Lost'])->assertConflict();
        $next = ArtworkSuggestions::revision($this->work->fresh());
        $this->work->getFirstMedia('artworks')->update(['uuid' => (string) \Illuminate\Support\Str::uuid()]);
        $this->patchJson($this->url, ['edit_revision' => $next, 'tags' => ['water']])->assertConflict();
        $this->assertSame('Other tab', $this->work->fresh()->description);
    }

    public function test_unavailable_model_and_late_analysis_are_safe(): void
    {
        $this->work->aiMetadata()->delete();
        config(['ai.enabled' => false]);
        $this->postJson($this->url.'/suggestions', ['draft_version' => 0])->assertStatus(503);
        config(['ai.enabled' => true]);
        $this->mock(AiServiceClient::class)->shouldReceive('analyzeArtwork')->once()->andReturnUsing(function () {
            $this->work->update(['description' => 'Concurrent change']);

            return AiAnalysisResult::fromResponse(['artwork_id' => $this->work->id, 'summary' => 'Obsolete']);
        });
        $this->postJson($this->url.'/suggestions', ['draft_version' => 0])->assertConflict()->assertDontSee('Obsolete');
        $this->assertSame('Concurrent change', $this->work->fresh()->description);
    }

    public function test_unchanged_fields_do_not_schedule_indexing(): void
    {
        $this->postJson('/studio/publish/'.$this->work->id)->assertOk();
        config(['ai.enabled' => true, 'ai.auto_reindex_on_update' => true]);
        $this->mock(\App\Services\AiService\ArtworkIndexVisibility::class)->shouldNotReceive('indexAfterCommit');
        $this->patchJson($this->url, ['description' => 'Original', 'tags' => []])->assertOk();
    }
}
