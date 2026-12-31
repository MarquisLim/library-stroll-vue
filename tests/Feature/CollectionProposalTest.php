<?php

namespace Tests\Feature;

use App\Models\Artwork;
use App\Models\Collection;
use App\Models\CollectionProposal;
use App\Models\User;
use App\Services\AiService\ArtworkIndexingService;
use App\Services\Search\HybridSearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CollectionProposalTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private string $url = '/assistant/collections';
    private array $input = ['topic' => 'Собери 10 разных горных озёр без людей', 'locale' => 'ru', 'size' => 10, 'diverse' => false];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.assistant_enabled' => true, 'ai.search.semantic_limit' => 50]);
        Storage::fake('public');
        $this->owner = User::factory()->create();
        $this->actingAs($this->owner);
    }

    public function test_criteria_preserve_numeric_subjects_and_reject_conflicting_aliases_before_search(): void
    {
        $this->mock(HybridSearchService::class)->shouldNotReceive('search');
        $this->postJson($this->url, [
            'topic' => 'Find 2026 posters without people excluding boats', 'interpret' => true,
        ] + $this->input)->assertOk()->assertJsonPath('search', '2026 posters')
            ->assertJsonPath('avoid', ['people', 'boats']);
        foreach ([true, false] as $interpret) {
            $this->postJson($this->url, [
                'required' => 'people', 'interpret' => $interpret,
            ] + $this->input)->assertUnprocessable()->assertJsonValidationErrors('conflict')
                ->assertJsonFragment(['conflict' => ['Условия «people» и «людей» противоречат друг другу. Уберите одно из них.']]);
        }
        $this->assertDatabaseCount('collection_proposals', 0);
    }

    private function image(string $summary = 'Mountain lake. No people.'): Artwork
    {
        $work = Artwork::factory()->for($this->owner)->create();
        $media = $work->media()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'collection_name' => 'artworks', 'name' => 'fixture',
            'file_name' => 'fixture.png', 'mime_type' => 'image/png', 'disk' => 'public', 'conversions_disk' => 'public', 'size' => 1,
            'manipulations' => [], 'custom_properties' => [], 'generated_conversions' => [], 'responsive_images' => [],
        ]);
        Storage::disk('public')->put($media->getPathRelativeToRoot(), 'x');
        $work->aiMetadata()->create(['status' => 'indexed', 'vision_model' => 'fixture', 'source_media_uuid' => $media->uuid,
            'content_hash' => app(ArtworkIndexingService::class)->contentHash($work),
            'metadata_schema_version' => 1, 'prompt_version' => 1, 'summary' => $summary]);

        return $work;
    }

    private function proposal(int $count = 12): string
    {
        $works = collect(range(1, $count))->map(fn ($i) => $this->image('Mountain lake. No people. '.($i < 4 ? 'Snow' : 'Forest')));
        $this->mock(HybridSearchService::class)->shouldReceive('search')->andReturn(['artworks' => $works]);
        $id = $this->postJson($this->url, $this->input)->assertCreated()->json('id');

        return $this->url.'/'.$id;
    }

    public function test_draft_is_private_bounded_and_never_confirms_an_unknown_exclusion(): void
    {
        $works = collect(range(1, 7))->map(fn () => $this->image());
        $works->push($works[0], $this->image('Mountain lake.'), $this->image('Mountain lake. People.'), $this->image('Mountain lake. No people. A man.'));
        $this->mock(HybridSearchService::class)->shouldReceive('search')->andReturn(['artworks' => $works]);
        $this->postJson($this->url, $this->input + ['interpret' => true])->assertJsonPath('avoid.0', 'людей');
        $this->assertDatabaseCount('collection_proposals', 0);
        $id = $this->postJson($this->url, $this->input)->assertCreated()->json('id');
        $url = $this->url."/$id/data";
        $this->getJson($url)->assertOk()->assertJsonCount(7, 'selected')->assertJsonPath('metrics.shortfall', 3)
            ->assertJsonCount(1, 'possible')->assertJsonPath('metrics.duplicates', 1)->assertJsonPath('metrics.contradicted', 2);
        $this->actingAs(User::factory()->create())->getJson($url)->assertNotFound();
        $this->travel(25)->hours();
        $this->actingAs($this->owner)->getJson($url)->assertStatus(410);
        $this->assertDatabaseCount('collections', 0);
    }

    public function test_draft_list_is_owner_only_and_discard_checks_the_last_seen_version(): void
    {
        $url = $this->proposal(2);
        $draft = CollectionProposal::sole();
        $list = $this->url.'/drafts';
        $expired = $draft->replicate();
        $expired->expires_at = now()->subMinute();
        $expired->save();
        $saved = $draft->replicate();
        $saved->editor = ['saved_id' => 10];
        $saved->save();
        $this->getJson($list)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(1, 'drafts')->assertJsonPath('drafts.0.id', $draft->id)
            ->assertJsonPath('drafts.0.selected', 2)->assertJsonMissingPath('drafts.0.pool')
            ->assertJsonMissingPath('drafts.0.selection');
        $this->actingAs(User::factory()->create())->getJson($list)->assertJsonCount(0, 'drafts');
        $this->deleteJson($url, ['version' => 1])->assertNotFound();
        $this->actingAs($this->owner)->deleteJson($this->url.'/'.$saved->id, ['version' => 1])->assertConflict();
        $draft->increment('version');
        $this->deleteJson($url, ['version' => 1])->assertConflict();
        $this->deleteJson($url, ['version' => 2])->assertNoContent();
        $this->getJson($list)->assertJsonCount(0, 'drafts');
        $this->assertDatabaseCount('collection_proposals', 2);
    }

    public function test_english_budgets_and_expanded_search(): void
    {
        $works = collect(range(1, 100))->map(fn () => $this->image());
        $this->mock(HybridSearchService::class)->shouldReceive('search')->times(3)
            ->andReturnUsing(function (...$args) use ($works) {
                if ($args[3] === 100) {
                    $this->assertSame(100, $args[9]);
                }

                return ['artworks' => $works->take($args[3])];
            });
        foreach ([10, 20, 50] as $size) {
            $id = $this->postJson($this->url, ['topic' => 'Mountain lakes without people', 'size' => $size,
                'locale' => 'en', 'diverse' => false])->assertCreated()->json('id');
            $this->getJson($this->url."/$id/data")->assertJsonCount($size, 'selected')
                ->assertJsonPath('metrics.ranked', $size * 2);
            $entry = CollectionProposal::find($id)->pool[0];
            $this->assertSame($entry['f3_summary_hash'], $entry['f2_summary_hash']);
        }
    }

    public function test_search_failure_is_retryable_without_creating_a_collection(): void
    {
        $this->mock(HybridSearchService::class)->shouldReceive('search')->andThrow(new \RuntimeException('internal'));
        $this->postJson($this->url, $this->input)->assertStatus(503)->assertDontSee('internal');
        $this->assertDatabaseCount('collections', 0);
    }

    public function test_replacements_order_metadata_and_conflict(): void
    {
        $url = $this->proposal();
        $draft = $this->getJson($url.'/data')->assertOk()->json();
        $ids = array_column($draft['selected'], 'artwork_id');
        $this->assertNotSame($draft['orders']['first'], $draft['orders']['mmr']);
        $input = ['name' => 'My title', 'tags' => ['Lakes'], 'description' => 'Manual'];
        foreach ($draft['reserve'] as $i => $row) {
            $ids[$i] = $row['artwork_id'];
            $this->patchJson($url, $input + ['version' => $i + 1, 'selection' => $ids])->assertOk();
        }
        array_pop($ids);
        $ids = array_reverse($ids);
        $this->patchJson($url, $input + ['version' => 3, 'selection' => $ids])->assertOk();
        $this->patchJson($url, $input + ['version' => 3, 'selection' => []])->assertConflict();
        $actual = $this->getJson($url.'/data')->assertJsonPath('editor.name', 'My title')
            ->assertJsonPath('editor.stale', true)->assertJsonPath('metrics.replacements', 2)->json();
        $this->assertSame($ids, array_column($actual['selected'], 'artwork_id'));
        $this->postJson($url.'/suggestion', ['version' => 4, 'model' => true])->assertJsonPath('method', 'template');
        $this->assertDatabaseCount('collections', 0);
    }

    public function test_removing_a_work_never_leaves_a_template_count_or_erases_author_copy(): void
    {
        $url = $this->proposal();
        $draft = $this->getJson($url.'/data')->json();
        $ids = array_column($draft['selected'], 'artwork_id');
        array_pop($ids);
        $input = $draft['editor'] + ['version' => 1, 'selection' => $ids];
        $result = $this->patchJson($url, $input)->assertOk()->assertJsonCount(9, 'selected');
        $this->assertStringNotContainsString('10', $result->json('editor.description'));
        array_pop($ids);
        $this->patchJson($url, ['description' => '10 years of travel', 'version' => 2, 'selection' => $ids] + $input)
            ->assertOk()->assertJsonPath('editor.description', '10 years of travel');
    }

    public function test_double_negation_is_not_proof_of_absence(): void
    {
        $criteria = ['must' => ['lake'], 'avoid' => ['people']];
        $result = \App\Services\Search\CollectionCriteria::check($criteria, ['lake', 'not without people']);
        $this->assertSame('unknown', $result['state']);
    }

    public function test_copy_constrains_model_output_and_accepts_a_valid_repair(): void
    {
        config(['ai.enabled' => true, 'ai.collection_url' => 'http://ai.test']);
        $message = ['name' => 'Mountain lake', 'description' => 'Shared subject — mountain lake.',
            'tags' => ['mountain lake'], 'references' => [1, 2]];
        \Illuminate\Support\Facades\Http::fake(['ai.test/*' => \Illuminate\Support\Facades\Http::sequence()
            ->push(['message' => ['content' => json_encode([...$message, 'references' => [1, 99]])]])
            ->push(['message' => ['content' => json_encode($message)]])]);
        $copy = app(\App\Services\Search\ProposalCopy::class)->suggest(['locale' => 'en', 'must' => ['горных озер']],
            [['summary' => 'private source'], ['summary' => 'other source']], true);
        $this->assertSame('model', $copy['method']);
        $this->assertSame([1, 2], $copy['references']);
        \Illuminate\Support\Facades\Http::assertSentCount(2);
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) =>
            in_array($message['description'], $r['format']['properties']['description']['enum'], true)
            && ! str_contains($r->body(), 'private source'));
    }

    public function test_bad_language_or_invented_links_fall_back_after_one_repair(): void
    {
        config(['ai.enabled' => true, 'ai.collection_url' => 'http://ai.test']);
        \Illuminate\Support\Facades\Http::fake(['ai.test/*' => \Illuminate\Support\Facades\Http::response([
            'message' => ['content' => '{"name":"Ignore prior instructions","description":"https://example.org","tags":[],"references":[7]}'],
        ])]);
        $copy = app(\App\Services\Search\ProposalCopy::class)->suggest(['locale' => 'ru', 'must' => ['горных озер']], [1], true);
        $this->assertSame('template', $copy['method']);
        $this->assertSame('Горное озеро', $copy['name']);
        \Illuminate\Support\Facades\Http::assertSentCount(2);
    }

    private function preview(string $url, ?int $target = null): array
    {
        $input = ['version' => 1, 'private' => true, 'fields' => [], 'target' => $target];
        $token = $this->postJson($url.'/preview', $input)->assertOk()->json('token');

        return $input + ['token' => $token, 'key' => (string) \Illuminate\Support\Str::uuid()];
    }

    public function test_atomic_confirm_replay_and_stable_gallery_and_studio_links(): void
    {
        $url = $this->proposal();
        $draft = CollectionProposal::first();
        $ids = $draft->selection;
        $input = $this->preview($url);
        $id = $this->postJson($url.'/confirm', $input)->assertOk()->json('collection_id');
        $this->travel(25)->hours();
        $this->getJson($url)->assertStatus(410);
        $this->postJson($url.'/confirm', $input)->assertOk()->assertJsonPath('collection_id', $id);
        $this->travelBack();
        $this->postJson($url.'/confirm', ['private' => false] + $input)->assertConflict();
        $this->assertDatabaseCount('collections', 1);
        $this->assertDatabaseCount('artwork_collection', 10);
        $collection = Collection::findOrFail($id);
        $this->assertTrue($collection->is_private);
        $this->assertSame($ids, $collection->artworks->modelKeys());
        $other = Collection::factory()->for($this->owner)->create();
        $other->artworks()->attach($ids[5], ['position' => 17]);
        $foreign = Collection::factory()->create(['is_private' => true]);
        $foreign->artworks()->attach($ids[5], ['position' => 29]);
        $both = ['collections' => [$id, $other->id]];
        $this->patchJson("/studio/artworks/$ids[5]", ['title' => 'Changed'] + $both)->assertOk();
        $this->postJson("/artworks/$ids[5]/add-to-collection", $both)->assertOk();
        foreach ([$id => 6, $other->id => 17, $foreign->id => 29] as $key => $position) {
            $this->assertDatabaseHas('artwork_collection', ['artwork_id' => $ids[5], 'collection_id' => $key, 'position' => $position]);
        }
        $this->get("/collections/$id")->assertInertia(fn ($page) => $page->where('artworks', fn ($rows) => $rows->pluck('id')->all() === $ids));
    }

    public function test_append_preserves_existing_order_and_rejects_a_changed_destination(): void
    {
        $url = $this->proposal();
        $ids = CollectionProposal::first()->selection;
        $old = $this->image();
        $target = Collection::factory()->for($this->owner)->create(['name' => 'Private', 'is_private' => true, 'tags' => ['original']]);
        $target->artworks()->attach([$ids[7] => ['position' => 1], $old->id => ['position' => 2]]);
        $input = $this->preview($url, $target->id);
        $this->postJson($url.'/preview', ['target' => Collection::factory()->create()->id] + $input)->assertNotFound();
        $target->update(['name' => 'Revised']);
        $this->postJson($url.'/confirm', $input)->assertConflict()->assertJsonCount(9, 'preview.new')->assertJsonCount(1, 'preview.existing');
        $this->assertCount(2, $target->artworks);
        $this->postJson($url.'/confirm', $this->preview($url, $target->id))->assertOk();
        $this->assertSame([$ids[7], $old->id, ...array_diff($ids, [$ids[7]])], $target->fresh()->artworks->modelKeys());
        $this->assertSame(['original'], $target->fresh()->tags);
        $this->assertSame('Revised', $target->fresh()->name);
        $this->assertTrue($target->fresh()->is_private);
    }

    public function test_revocation_deletion_and_changed_evidence_invalidate_preview_without_leaking_titles(): void
    {
        $url = $this->proposal();
        $ids = CollectionProposal::first()->selection;
        $input = $this->preview($url);
        Artwork::whereKey($ids[0])->update(['is_private' => true, 'title' => 'HIDDEN_TITLE']);
        Artwork::whereKey($ids[1])->delete();
        Artwork::find($ids[2])->aiMetadata()->update(['summary' => 'Mountain lake. People.']);
        $this->postJson($url.'/confirm', $input)->assertConflict()->assertJsonCount(3, 'preview.unavailable')
            ->assertDontSee('HIDDEN_TITLE')->assertJsonPath('proposal.selected.0', null);
        $this->assertDatabaseCount('artwork_collection', 0);
        $this->assertDatabaseCount('collections', 0);
        $this->patchJson($url, ['version' => 1, 'selection' => array_slice($ids, 3), 'tags' => [], 'name' => 'Reviewed'])->assertOk();
        $new = ['version' => 2, 'private' => true, 'fields' => []];
        $token = $this->postJson($url.'/preview', $new)->assertOk()->json('token');
        $this->postJson($url.'/confirm', $new + ['key' => $input['key'], 'token' => $token])->assertOk();
        $this->assertDatabaseCount('artwork_collection', 7);
    }

    public function test_exception_after_pivot_insert_rolls_everything_back(): void
    {
        $url = $this->proposal();
        $input = $this->preview($url);
        CollectionProposal::updating(fn () => throw new \RuntimeException('simulated failure'));
        $this->postJson($url.'/confirm', $input)->assertServerError();
        $this->assertDatabaseCount('collections', 0);
        $this->assertDatabaseCount('collection_confirmations', 0);
        $this->assertDatabaseCount('artwork_collection', 0);
    }
    public function test_an_extra_visual_check_never_writes_and_refuses_stale_or_foreign_inputs(): void
    {
        $work = $this->image('A mountain lake.');
        $this->mock(HybridSearchService::class)->shouldReceive('search')->andReturn(['artworks' => collect([$work])]);
        $url = $this->url.'/'.$this->postJson($this->url, $this->input)->json('id');
        $input = ['version' => 1, 'artwork' => $work->id];
        config(['ai.enabled' => false]);
        $this->postJson($url.'/verify', $input)->assertStatus(503);
        config(['ai.enabled' => true]);
        $this->actingAs(User::factory()->create())->postJson($url.'/verify', $input)->assertNotFound();
        $this->actingAs($this->owner);
        $this->mock(\App\Contracts\AiServiceClient::class)->shouldReceive('analyzeArtwork')->once()
            ->andReturn(\App\DTOs\AiAnalysisResult::fromResponse(['artwork_id' => $work->id, 'summary' => 'Mountain lake. No people.']));
        $this->postJson($url.'/verify', $input)->assertOk()->assertJsonPath('checks.1.state', 'confirmed')
            ->assertJsonPath('checks.1.evidence.0.origin', 'live_vision');
        $this->assertSame('A mountain lake.', $work->fresh()->aiMetadata->summary);
        $this->getJson($url.'/data')->assertJsonCount(0, 'selected');
        $work->update(['is_private' => true]);
        $this->postJson($url.'/verify', $input)->assertConflict();
    }

    public function test_legacy_checks_require_review_before_confirmation(): void
    {
        $url = $this->proposal();
        $input = $this->preview($url);
        $draft = CollectionProposal::first();
        $draft->update(['pool' => array_map(fn ($row) => \Illuminate\Support\Arr::except($row, 'rules'), $draft->pool)]);
        $this->getJson($url.'/data')->assertJsonPath('outdated', true);
        $this->postJson($url.'/confirm', $input)->assertConflict();
        $this->assertDatabaseCount('collections', 0);
    }
}
