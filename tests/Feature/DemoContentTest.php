<?php

namespace Tests\Feature;

use App\Contracts\AiServiceClient;
use App\Jobs\AnalyzeAndIndexArtworkJob;
use App\Models\Artwork;
use App\Models\Collection;
use App\Models\User;
use App\Services\AiService\ArtworkIndexingService;
use App\Services\DemoContent\ContentItem;
use App\Services\DemoContent\DemoImporter;
use App\Services\DemoContent\DemoProfiles;
use App\Services\DemoContent\ExpandedCorpusManifest;
use App\Services\DemoContent\Manifest;
use App\Services\DemoContent\MediaUrlPolicy;
use App\Services\DemoContent\SourceHttp;
use App\Services\DemoContent\SourceDescription;
use App\Services\DemoContent\SourceRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class DemoContentTest extends TestCase
{
    public function test_public_profile_with_collections_exposes_biography(): void
    {
        $user = User::factory()->create(['description' => 'Curator biography']);
        $art = Artwork::factory()->create(['user_id' => $user->id, 'is_published' => true, 'is_private' => false]);
        $collection = Collection::create(['user_id' => $user->id, 'name' => 'Landscape archive', 'is_private' => false]);
        $collection->artworks()->attach($art);
        $this->get('/profile/'.$user->id)->assertOk()->assertSee('Curator biography');
    }

    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Http::preventStrayRequests();
        config(['demo_content.root' => storage_path('framework/testing/demo-'.bin2hex(random_bytes(6))), 'media-library.image_optimizers' => [], 'ai.enabled' => true]);
        foreach (array_keys(config('demo_content.sources')) as $s) {
            config(["demo_content.sources.$s.rate_limit" => 1000000, "demo_content.sources.$s.retry_delay" => 0]);
        }
        $this->mock(MediaUrlPolicy::class, function ($mock) {
            $mock->shouldReceive('options')->andReturn(['allow_redirects' => false]);
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(config('demo_content.root'));
        parent::tearDown();
    }

    private function image(): string
    {
        $im = imagecreatetruecolor(20, 20);
        ob_start();
        imagepng($im);
        $bytes = ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    private function item(array $overrides = []): ContentItem
    {
        return new ContentItem(...array_replace(['source' => 'met', 'external_id' => '123', 'media_type' => 'image', 'source_url' => 'https://www.metmuseum.org/art/123', 'media_url' => 'https://images.metmuseum.org/a.jpg', 'original_title' => 'Mountain landscape', 'creator_name' => 'Original painter', 'license' => 'Public Domain', 'license_url' => 'https://creativecommons.org/publicdomain/zero/1.0/', 'original_tags' => ['landscape', 'flowers'], 'creation_date' => '1889'], $overrides));
    }

    private function owner(): User
    {
        $u = User::factory()->create();
        $u->forceFill(['is_demo' => true])->save();

        return $u;
    }

    public function test_expansion_dry_run_checks_hash_and_does_not_import_or_dispatch(): void
    {
        Queue::fake();
        Http::fake();
        $manifest = config('demo_content.root').'/expansion.json';
        $item = $this->item();
        app(Manifest::class)->save($manifest, ['version' => 2, 'preset' => ExpandedCorpusManifest::IMAGE,
            'seed' => ExpandedCorpusManifest::SEED, 'approval' => 'pending', 'media_type' => 'image',
            'entries' => ['met:123' => ['item' => (array) $item, 'category' => 'mountains', 'query' => 'mountain landscape',
                'sha256' => str_repeat('a', 64), 'dhash' => str_repeat('a', 16), 'indexing_permission' => 'pending',
                'original_available' => true]]]);
        $options = ['--preset' => ExpandedCorpusManifest::IMAGE, '--seed' => ExpandedCorpusManifest::SEED,
            '--images' => 1000, '--videos' => 0, '--approved-manifest' => $manifest];
        $this->artisan('demo:populate', $options + ['--approval-sha256' => str_repeat('f', 64)])->assertExitCode(2);
        $this->artisan('demo:populate', $options + ['--approval-sha256' => hash_file('sha256', $manifest), '--dry-run' => true])
            ->assertSuccessful();
        $this->assertDatabaseCount('artworks', 0);
        $this->assertDatabaseCount('artwork_imports', 0);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_expansion_respects_an_api_retry_after_across_runs_and_deferred_refresh(): void
    {
        Http::fake(['commons.wikimedia.org/*' => Http::response([], 429, ['Retry-After' => '900'])]);
        $path = config('demo_content.root').'/review.json';
        $corpus = app(ExpandedCorpusManifest::class);
        $first = $corpus->discover($path, ExpandedCorpusManifest::IMAGE, null, 1, 1, ['commons'], false, ['women']);
        $pause = $first['source_pauses']['commons'];
        $this->assertSame(429, $pause['status']);
        $this->assertSame('api', $pause['channel']);
        $this->assertGreaterThan(time() + 895, $pause['retry_at']);

        $second = $corpus->discover($path, ExpandedCorpusManifest::IMAGE, null, 1, 1, ['commons'], true, ['women']);
        $this->assertSame($pause, $second['source_pauses']['commons']);
        $this->assertSame('api_http_429', $second['last_run']['stopped_sources']['commons']);
        Http::assertSentCount(1);
    }

    public function test_discovery_frees_a_quota_slot_only_for_a_reviewed_hold_without_cached_bytes(): void
    {
        Http::fake();
        $root = config('demo_content.root');
        File::ensureDirectoryExists($root);
        $path = $root.'/discovery.json';
        $file = $root.'/image.png';
        file_put_contents($file, $this->image());
        $digest = hash_file('sha256', $file);
        $corpus = app(ExpandedCorpusManifest::class);
        $corpus->cache($path, $digest, $file);
        $entry = ['category' => 'mountains', 'query' => 'mountain', 'dhash' => str_repeat('a', 16),
            'item' => (array) $this->item()];
        $entries = ['met:123' => $entry + ['sha256' => $digest], 'met:124' => $entry + ['sha256' => str_repeat('b', 64)]];
        $targets = array_map(fn ($theme) => $theme['quota'], config('demo_content.presets.'.ExpandedCorpusManifest::IMAGE));
        app(Manifest::class)->save($path, ['version' => 2, 'preset' => ExpandedCorpusManifest::IMAGE,
            'seed' => ExpandedCorpusManifest::SEED, 'approval' => 'pending', 'media_type' => 'image',
            'targets' => $targets, 'entries' => $entries, 'deferred' => [], 'completed_searches' => [], 'rejected' => []]);
        $holds = ['met:123' => ['sha256' => $digest, 'reason' => 'old_hold'],
            'met:124' => ['sha256' => str_repeat('b', 64), 'reason' => 'original_unavailable']];
        $state = $corpus->discover($path, ExpandedCorpusManifest::IMAGE, null, 0, 1, holds: $holds);
        $this->assertSame(['met:123'], array_keys($state['entries']));
        $this->assertSame($entries['met:124'], $state['held_entries']['met:124']['entry']);
        $this->assertSame('original_unavailable', $state['held_entries']['met:124']['reason']);
        $this->assertSame(1, $state['counts']['mountains']);
        Http::assertNothingSent();
    }

    public function test_open_biodiversity_and_museum_records_keep_independent_photo_and_text_rights(): void
    {
        $media = ['type' => 'StillImage', 'creator' => 'Photo contributor', 'license' => 'http://creativecommons.org/licenses/by/4.0/',
            'identifier' => 'https://inaturalist-open-data.s3.amazonaws.com/photos/19/original.jpeg',
            'references' => 'https://www.inaturalist.org/photos/19'];
        $occurrence = ['key' => 100, 'datasetKey' => '50c9509d-22c7-4a22-a47d-8c48425ef4a7', 'class' => 'Aves',
            'species' => 'Turdus merula', 'year' => 2025, 'recordedBy' => 'Observer', 'occurrenceRemarks' => 'Seen at dawn.',
            'license' => 'https://creativecommons.org/licenses/by-nc/4.0/', 'occurrenceID' => 'https://www.inaturalist.org/observations/3'];
        $museum = ['id' => 64, 'title' => 'Family group', 'type' => 'Photography', 'share_license_status' => 'CC0',
            'url' => 'https://clevelandart.org/art/1.1', 'images' => ['web' => ['url' => 'https://openaccess-cdn.clevelandart.org/1.1/1.1_web.jpg']],
            'description' => '<p>A family is seated together.</p>'];
        Http::fake([
            'api.gbif.org/*' => Http::response(['endOfRecords' => true, 'results' => [
                $occurrence + ['media' => [$media]],
                array_replace($occurrence, ['key' => 101, 'license' => 'https://creativecommons.org/publicdomain/zero/1.0/',
                    'media' => [array_replace($media, ['license' => 'http://creativecommons.org/licenses/by-nc/4.0/'])]]),
            ]]),
            'openaccess-api.clevelandart.org/*' => Http::response(['data' => [
                $museum, array_replace($museum, ['id' => 65, 'share_license_status' => 'Copyrighted']),
            ]]),
        ]);
        $registry = app(SourceRegistry::class);
        [$bird] = $birds = iterator_to_array($registry->get('gbif')->candidates('212 2025', 'image'));
        $this->assertCount(1, $birds);
        $this->assertSame('19', $bird->external_id);
        $this->assertSame('CC BY 4.0', $bird->license);
        $this->assertNull($bird->original_description);
        $this->assertTrue($bird->original_metadata['description_provenance']['available']);
        $this->assertTrue($registry->allowed($bird));

        [$portrait] = $portraits = iterator_to_array($registry->get('cleveland')->candidates('family', 'image'));
        $this->assertCount(1, $portraits);
        $this->assertSame('A family is seated together.', $portrait->original_description);
        $this->assertSame('CC0', $portrait->original_metadata['description_provenance']['license']);
        Http::assertSentCount(2);
    }

    public function test_noaa_ocean_ingest_requires_agency_credit_and_underwater_photo_evidence(): void
    {
        $media = ['id' => 14, 'mime_type' => 'image/jpeg', 'alt_text' => 'Hydroid on the rocky seafloor',
            'source_url' => 'https://oceanexplorer.noaa.gov/wp-content/uploads/hydroid.jpg'];
        $row = ['id' => 27, 'featured_media' => 14, 'link' => 'https://oceanexplorer.noaa.gov/multimedia/hydroid/',
            'title' => ['rendered' => 'Hydroid'], 'excerpt' => ['rendered' => '<p>Observed during Dive 04.</p>'],
            'acf' => ['credit' => 'NOAA Ocean Exploration, 2026 ROV Shakedown', 'type' => 'image'],
            '_embedded' => ['wp:featuredmedia' => [$media]]];
        Http::fake(['oceanexplorer.noaa.gov/*' => Http::response([
            $row,
            array_replace($row, ['id' => 28, 'acf' => ['type' => 'image', 'credit' => 'NOAA Ocean Exploration / another contributor']]),
            array_replace($row, ['id' => 29, 'content' => ['rendered' => 'Shown here with permission from the photographer.']]),
            array_replace($row, ['id' => 30, 'title' => ['rendered' => 'Hydroid identification chart']]),
        ])]);

        [$item] = $items = iterator_to_array(app(SourceRegistry::class)->get('noaa-ocean')->candidates('hydroid', 'image'));
        $this->assertCount(1, $items);
        $this->assertSame('27', $item->external_id);
        $this->assertSame('Public Domain', $item->license);
        $this->assertSame($row['acf']['credit'], $item->attribution_text);
        $this->assertNull($item->original_description);
        $this->assertTrue($item->original_metadata['description_provenance']['available']);
        Http::assertSentCount(1);
    }

    public function test_nasa_uses_https_assets_and_skips_missing_records_without_changing_rights(): void
    {
        $record = ['title' => 'Apollo lunar module on the Moon', 'center' => 'JSC', 'keywords' => ['Moon']];
        Http::fake([
            'images-api.nasa.gov/search*' => Http::response(['collection' => ['items' => [
                ['data' => [$record + ['nasa_id' => 'missing']]],
                ['data' => [$record + ['nasa_id' => 'public']]],
                ['data' => [$record + ['nasa_id' => 'third-party', 'photographer' => 'NASA Reuters']]],
            ]]]),
            'images-api.nasa.gov/asset/missing' => Http::response([], 404),
            'images-api.nasa.gov/asset/public' => Http::response(['collection' => ['items' => [
                ['href' => 'http://images-assets.nasa.gov/image/public/public~medium.jpg'],
            ]]]),
        ]);

        $source = app(SourceRegistry::class)->get('nasa');
        $items = iterator_to_array($source->candidates('Apollo', 'image'));
        $this->assertSame(['public', 'third-party'], array_column($items, 'external_id'));
        $this->assertSame('https://images-assets.nasa.gov/image/public/public~medium.jpg', $items[0]->media_url);
        $this->assertSame('NASA Media Usage Guidelines', $items[0]->license);
        $this->assertSame('unverified', $items[1]->license);
        $this->assertSame('', $items[1]->media_url);
        Http::assertSentCount(3);
    }

    public function test_wordpress_photo_directory_requires_a_published_record_matching_its_tag_and_original(): void
    {
        $item = ['id' => 10, 'type' => 'photo', 'status' => 'publish', 'featured_media' => 14,
            'link' => 'https://wordpress.org/photos/photo/abc710/', 'title' => ['rendered' => 'A cat sleeping'],
            'photo-tags' => [156], '_embedded' => ['author' => [['name' => 'Photographer']],
                'wp:featuredmedia' => [['id' => 14, 'source_url' => 'https://pd.w.org/2026/11/abc.jpeg']]]];
        Http::fake([
            'wordpress.org/photos/wp-json/wp/v2/photo-tags*' => Http::response([['id' => 156, 'slug' => 'cat', 'name' => 'cat']]),
            'wordpress.org/photos/wp-json/wp/v2/photos*' => Http::response([
                $item, array_replace($item, ['id' => 11, 'status' => 'draft']),
                array_replace($item, ['id' => 12, 'photo-tags' => [174]]),
                array_replace($item, ['id' => 13, 'featured_media' => 999]),
            ]),
        ]);
        [$photo] = $results = iterator_to_array(app(SourceRegistry::class)->get('wp-photo')->candidates('cat', 'image'));
        $this->assertCount(1, $results);
        $this->assertSame('CC0', $photo->license);
        $this->assertSame('10', $photo->external_id);
        $this->assertSame(['cat'], $photo->original_tags);
        $this->assertSame('https://pd.w.org/2026/11/abc.jpeg', $photo->media_url);
        Http::assertSentCount(2);
    }

    public function test_expansion_reuses_only_hash_verified_bytes_and_checks_text_rights_separately(): void
    {
        Queue::fake();
        Http::fake();
        $root = config('demo_content.root');
        File::ensureDirectoryExists($root);
        $source = $root.'/input.png';
        file_put_contents($source, $this->image());
        $sha = hash_file('sha256', $source);
        app(ExpandedCorpusManifest::class)->cache($root.'/review.json', $sha, $source);
        $cache = ExpandedCorpusManifest::cached($root.'/review.json', $sha);
        [$unlicensed, $fact] = SourceDescription::capture('<p>A source note</p>', 'description', 'https://example.test/record', 'en');
        $this->assertNull($unlicensed);
        $this->assertTrue($fact['available']);
        $this->assertSame('unverified', $fact['reuse']);
        [$text, $fact] = SourceDescription::capture('<p>Mountain study.</p><script>ignored</script>',
            'description', 'https://example.test/record', 'en', 'CC0');
        config(['demo_content.active_preset' => ExpandedCorpusManifest::IMAGE]);
        $item = $this->item(['original_description' => $text, 'original_metadata' => ['description_provenance' => $fact]]);
        $result = app(DemoImporter::class)->import($item, $this->owner(), 'mountains', ExpandedCorpusManifest::SEED, $sha, $cache);
        $this->assertSame('imported', $result['status']);
        $work = Artwork::findOrFail($result['artwork_id']);
        $this->assertSame('Mountain study.', $work->description);
        $this->assertFalse($work->indexingEnabled());
        $this->assertSame($sha, hash_file('sha256', $cache));
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_approved_expansion_resumes_and_enqueues_only_the_verified_import(): void
    {
        config(['queue.default' => 'redis']);
        Queue::fake();
        Http::fake();
        $old = Artwork::factory()->create(['is_demo' => true, 'ai_indexing_enabled' => false]);
        $root = config('demo_content.root');
        File::ensureDirectoryExists($root);
        $source = $root.'/input.png';
        file_put_contents($source, $this->image());
        $sha = hash_file('sha256', $source);
        $review = $root.'/review.json';
        app(ExpandedCorpusManifest::class)->cache($review, $sha, $source);
        app(Manifest::class)->save($review, ['version' => 2, 'preset' => ExpandedCorpusManifest::IMAGE,
            'seed' => ExpandedCorpusManifest::SEED, 'approval' => 'pending', 'media_type' => 'image',
            'entries' => ['met:123' => ['item' => (array) $this->item(), 'category' => 'mountains',
                'query' => 'mountain landscape', 'sha256' => $sha, 'dhash' => str_repeat('a', 16),
                'indexing_permission' => 'pending', 'original_available' => true]]]);
        $approval = hash_file('sha256', $review);
        $populate = ['--preset' => ExpandedCorpusManifest::IMAGE, '--seed' => ExpandedCorpusManifest::SEED,
            '--images' => 1000, '--videos' => 0, '--authors' => 1,
            '--approved-manifest' => $review, '--approval-sha256' => $approval];
        $index = ['manifest' => $review, '--approval-sha256' => $approval];
        $this->artisan('demo:expanded-index', $index + ['--enqueue' => true])->assertExitCode(2);
        $this->artisan('demo:populate', $populate)->assertSuccessful();
        $this->artisan('demo:populate', $populate)->assertSuccessful();
        $this->assertDatabaseCount('artwork_imports', 1);
        $added = Artwork::whereKeyNot($old->id)->sole();
        $this->assertFalse($added->indexingEnabled());
        $this->artisan('demo:expanded-index', $index)->assertSuccessful();
        Queue::assertNothingPushed();
        $this->artisan('demo:expanded-index', $index + ['--enqueue' => true])->assertSuccessful();
        $this->assertTrue($added->fresh()->indexingEnabled());
        $this->assertFalse($old->fresh()->indexingEnabled());
        Queue::assertPushed(AnalyzeAndIndexArtworkJob::class, 1);
        Http::assertNothingSent();
    }

    public function test_partially_failed_expansion_batch_resumes_without_replacing_successful_import(): void
    {
        Queue::fake();
        Http::fake(['images.metmuseum.org/*' => Http::response('', 403)]);
        $root = config('demo_content.root');
        File::ensureDirectoryExists($root);
        $review = $root.'/review.json';
        $entries = [];
        $paths = [];
        $corpus = app(ExpandedCorpusManifest::class);
        foreach ([123 => 'a', 124 => '5'] as $id => $fingerprint) {
            $paths[$id] = $root.'/'.$id.'.png';
            $image = imagecreatetruecolor(20, 20);
            imagefill($image, 0, 0, imagecolorallocate($image, $id, 0, 0));
            imagepng($image, $paths[$id]);
            imagedestroy($image);
            $sha = hash_file('sha256', $paths[$id]);
            $entries['met:'.$id] = ['item' => (array) $this->item(['external_id' => (string) $id]),
                'category' => 'mountains', 'query' => 'mountain landscape', 'sha256' => $sha,
                'dhash' => str_repeat($fingerprint, 16), 'indexing_permission' => 'pending', 'original_available' => true];
        }
        $corpus->cache($review, $entries['met:123']['sha256'], $paths[123]);
        app(Manifest::class)->save($review, ['version' => 2, 'preset' => ExpandedCorpusManifest::IMAGE,
            'seed' => ExpandedCorpusManifest::SEED, 'approval' => 'pending', 'media_type' => 'image', 'entries' => $entries]);
        $args = ['--preset' => ExpandedCorpusManifest::IMAGE, '--seed' => ExpandedCorpusManifest::SEED,
            '--images' => 1000, '--videos' => 0, '--authors' => 1, '--take' => 2,
            '--approved-manifest' => $review, '--approval-sha256' => hash_file('sha256', $review)];
        $this->artisan('demo:populate', $args)->assertFailed();
        $first = Artwork::sole();
        $this->assertDatabaseCount('artwork_imports', 1);

        $corpus->cache($review, $entries['met:124']['sha256'], $paths[124]);
        $this->artisan('demo:populate', $args)->assertSuccessful();
        $this->assertDatabaseCount('artwork_imports', 2);
        $this->assertDatabaseHas('artwork_imports', ['source' => 'met', 'external_id' => '123', 'artwork_id' => $first->id]);
        Http::assertSentCount(1);
        Queue::assertNothingPushed();
    }

    public function test_import_preserves_creator_tags_media_and_defers_all_ai_paths(): void
    {
        Queue::fake();
        Http::fake(['images.metmuseum.org/*' => fn () => Http::response($this->image(), 200)]);
        $owner = $this->owner();
        $r = app(DemoImporter::class)->import($this->item(), $owner, 'nature', 42);
        $this->assertSame('imported', $r['status']);
        $a = Artwork::findOrFail($r['artwork_id']);
        $this->assertSame($owner->id, $a->user_id);
        $this->assertSame('Original painter', $a->provenance->creator_name);
        $this->assertContains('цветы', $a->tags->pluck('name')->all());
        $this->assertFalse($a->indexingEnabled());
        $this->assertFalse((bool) $a->has_ai);
        $this->assertTrue(is_file($a->getFirstMedia('artworks')->getPath('thumb')));
        $this->assertFalse(app(ArtworkIndexingService::class)->dispatch($a, true));
        $this->artisan('ai:reconcile')->assertSuccessful();
        (new AnalyzeAndIndexArtworkJob($a->id))->handle(app(AiServiceClient::class));
        Queue::assertNotPushed(AnalyzeAndIndexArtworkJob::class);
        $this->artisan('ai:reindex-all')->assertSuccessful();
        $this->artisan('ai:index-artwork', ['id' => $a->id])->assertFailed();
        $this->assertDatabaseCount('artwork_ai_metadata', 0);
        $this->assertSame('existing', app(DemoImporter::class)->import($this->item(), $owner, 'nature', 42)['status']);
        $this->assertSame('duplicate', app(DemoImporter::class)->import($this->item(['external_id' => '124']), $owner, 'nature', 42)['status']);
        $this->assertDatabaseCount('artworks', 1);
    }

    public function test_license_and_missing_metadata_are_rejected_without_download(): void
    {
        $owner = $this->owner();
        foreach (['CC BY-SA', 'CC BY-NC', 'unverified', 'copyright'] as $license) {
            $this->assertSame('license', app(DemoImporter::class)->import($this->item(['license' => $license]), $owner, 'nature', 42)['status']);
        }
        $this->assertSame('metadata', app(DemoImporter::class)->import($this->item(['original_tags' => []]), $owner, 'nature', 42)['status']);
        Http::assertNothingSent();
        $this->assertFalse((bool) app(SourceRegistry::class)->allowed($this->item(['license' => 'CC BY'])));
        $this->assertTrue((bool) app(SourceRegistry::class)->allowed($this->item(['license' => 'CC BY', 'license_url' => 'https://creativecommons.org/licenses/by/4.0/', 'attribution_text' => 'Original painter, CC BY 4.0'])));
    }

    public function test_dry_run_and_production_are_side_effect_free(): void
    {
        $this->artisan('demo:populate', ['--images' => 50, '--videos' => 0, '--authors' => 8, '--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('users', 0);
        $this->assertDirectoryDoesNotExist(config('demo_content.root'));
        Http::assertNothingSent();
        $this->app->detectEnvironment(fn () => 'production');
        $this->artisan('demo:populate', ['--dry-run' => true])->assertFailed();
        $this->artisan('demo:verify')->assertFailed();
    }

    public function test_profiles_use_local_png_and_repeated_runs_do_not_overwrite_user_edits(): void
    {
        $profiles = app(DemoProfiles::class)->prepare(2, 42, config('demo_content.presets.balanced'));
        $first = $profiles[0];
        $this->assertTrue((bool) $first->is_demo);
        $this->assertStringEndsWith('.test', $first->email);
        $this->assertSame('image/png', getimagesize(Storage::disk('public')->path($first->profile_photo_path))['mime']);
        $this->assertNotSame(Storage::disk('public')->get($first->profile_photo_path), Storage::disk('public')->get($profiles[1]->profile_photo_path));
        $first->update(['description' => 'User-edited bio']);
        app(DemoProfiles::class)->prepare(2, 42, config('demo_content.presets.balanced'));
        $this->assertSame('User-edited bio', $first->fresh()->description);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_manifest_resumes_stored_candidate_and_verifier_detects_missing_file(): void
    {
        Queue::fake();
        $man = app(Manifest::class);
        config(['demo_content.presets.tiny' => ['nature' => ['label' => 'Nature', 'quota' => 1, 'queries' => ['landscape'], 'sources' => ['met']]]]);
        $man->save($man->path(42, 'tiny'), ['seed' => 42, 'preset' => 'tiny', 'entries' => ['met:123' => ['item' => (array) $this->item(), 'category' => 'nature', 'status' => 'processing']], 'api_errors' => []]);
        Http::fake(['images.metmuseum.org/*' => Http::response($this->image(), 200)]);
        $this->artisan('demo:populate', ['--preset' => 'tiny', '--images' => 1, '--videos' => 0, '--authors' => 1, '--resume' => true])->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('artworks', 1);
        $this->artisan('demo:verify')->assertSuccessful();
        $a = Artwork::first();
        unlink($a->getFirstMedia('artworks')->getPath());
        $this->artisan('demo:verify')->assertFailed();
    }

    public function test_api_403_404_and_429_do_not_cause_unbounded_retries(): void
    {
        config(['demo_content.sources.met.retry_attempts' => 1]);
        Http::fake(['*' => Http::sequence()->push([], 403)->push([], 404)->push([], 429, ['Retry-After' => '0'])->push(['ok' => true])]);
        $sent = 0;
        foreach ([403, 404] as $status) {
            try {
                app(SourceHttp::class)->get('met', '/test');
                $this->fail('Expected failure');
            } catch (RequestException $e) {
                $this->assertSame($status, $e->response->status());
            }
            Http::assertSentCount(++$sent);
        }
        $this->assertTrue(app(SourceHttp::class)->get('met', '/test')['ok']);
        Http::assertSentCount(4);
    }

    public function test_private_addresses_and_redirects_are_rejected(): void
    {
        $policy = new class extends MediaUrlPolicy
        {
            public function addresses(string $host): array
            {
                return ['127.0.0.1'];
            }
        };
        foreach (['http://images.metmuseum.org/a', 'https://localhost/a', 'https://images.metmuseum.org/a', 'https://x:y@images.metmuseum.org/a'] as $url) {
            try {
                $policy->options($url, ['images.metmuseum.org']);
                $this->fail('Unsafe URL accepted');
            } catch (\RuntimeException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_short_video_has_real_preview_duration_and_thumbnail(): void
    {
        $finder = new ExecutableFinder;
        $ffmpeg = $finder->find('ffmpeg');
        $ffprobe = $finder->find('ffprobe');
        if (! $ffmpeg || ! $ffprobe) {
            $this->markTestSkipped('FFmpeg/FFprobe required');
        }
        config(['media-library.ffmpeg_path' => $ffmpeg, 'media-library.ffprobe_path' => $ffprobe]);
        $path = storage_path('framework/testing/demo-video-'.bin2hex(random_bytes(5)).'.mp4');
        (new Process([$ffmpeg, '-y', '-f', 'lavfi', '-i', 'color=c=black:s=64x64:d=1', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', $path]))->mustRun();
        try {
            Http::fake(['images.metmuseum.org/*' => fn () => Http::response(file_get_contents($path), 200)]);
            $item = $this->item(['media_type' => 'video', 'media_url' => 'https://images.metmuseum.org/test.mp4']);
            $result = app(DemoImporter::class)->import($item, $this->owner(), 'science', 42);
            $this->assertSame('imported', $result['status']);
            $a = Artwork::find($result['artwork_id']);
            $this->assertGreaterThan(0, $a->getFirstMedia('artworks')->getCustomProperty('duration'));
            $this->assertFileExists($a->getFirstMedia('preview')->getPath());
            $this->artisan('artworks:check-imports')->assertSuccessful();
            $this->assertFileExists($a->getFirstMedia('artworks')->getPath('thumb'));
        } finally {
            @unlink($path);
        }
    }
}
