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
}
