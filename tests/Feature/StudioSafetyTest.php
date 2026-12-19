<?php

namespace Tests\Feature;

use App\Jobs\ProcessVideoPreviewJob;
use App\Models\Artwork;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Tests\TestCase;

class StudioSafetyTest extends TestCase
{
    use RefreshDatabase;

    private Artwork $draft;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Queue::fake();
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->draft = Artwork::factory()->for($user)->draft()->create(['title' => 'Original']);
        $this->draft->addMedia(base_path('public/images/favicons/apple.png'))->preservingOriginal()->toMediaCollection('artworks');
    }

    public function test_second_publish_preserves_first_publication_and_rejects_delayed_draft_edits(): void
    {
        $id = $this->draft->id;
        $this->postJson("/studio/publish/$id")->assertOk();
        $date = $this->draft->fresh()->published_at;
        $this->travel(1)->hour();
        $this->postJson("/studio/publish/$id")->assertOk();
        $this->assertEquals($date, $this->draft->fresh()->published_at);
        $this->patchJson("/studio/artworks/$id", ['draft_only' => true, 'title' => 'Late'])->assertConflict();
        $this->assertSame('Original', $this->draft->fresh()->title);
        $this->patchJson("/studio/artworks/$id", ['title' => 'Normal edit'])->assertOk();
        $this->get('/studio')->assertInertia(fn ($page) => $page->has('drafts', 0));
        $this->deleteJson("/studio/draft/$id")->assertConflict();
        $this->assertModelExists($this->draft);
    }

    public function test_other_tab_cannot_overwrite_or_publish_an_unseen_revision(): void
    {
        $id = $this->draft->id;
        $payload = ['draft_only' => true, 'draft_version' => 0, 'title' => 'New'];
        $this->patchJson("/studio/artworks/$id", $payload)->assertOk();
        $this->patchJson("/studio/artworks/$id", $payload)->assertConflict();
        $this->postJson("/studio/publish/$id", ['draft_version' => 0])->assertConflict();
        $this->postJson("/studio/publish/$id", ['draft_version' => 1])->assertOk();
    }

    private function upload()
    {
        return $this->postJson('/studio/upload-file', [
            'draftId' => $this->draft->id, 'file' => UploadedFile::fake()->image('next.png'),
        ]);
    }

    public function test_storage_failure_keeps_original_preview_and_text(): void
    {
        $old = $this->draft->fresh()->getFirstMedia('artworks');
        $preview = $this->draft->addMedia(base_path('public/images/favicons/apple.png'))->preservingOriginal()->toMediaCollection('preview');
        $before = Storage::disk('public')->allFiles();
        $this->partialMock(Filesystem::class, function ($mock) {
            $mock->shouldReceive('add')->once()->andReturnUsing(function ($path, $media) {
                Storage::disk('public')->put($media->getPathRelativeToRoot(), 'partial');
                throw new \RuntimeException('simulated storage failure');
            });
            $mock->shouldReceive('removeAllFiles')->andReturnUsing(fn ($media) => Storage::disk('public')->delete($media->getPathRelativeToRoot()));
        });
        $this->upload()->assertStatus(503);
        $fresh = $this->draft->fresh();
        $this->assertSame('Original', $fresh->title);
        $this->assertSame($old->id, $fresh->getFirstMedia('artworks')->id);
        $this->assertSame($preview->id, $fresh->getFirstMedia('preview')->id);
        $this->assertEqualsCanonicalizing($before, Storage::disk('public')->allFiles());

        $this->app->forgetInstance(Filesystem::class);
        $this->upload()->assertOk();
        $this->assertNotSame($old->id, $this->draft->fresh()->getFirstMedia('artworks')->id);
    }

    public function test_video_replacement_installs_new_preview_and_rejects_obsolete_uploads(): void
    {
        $finder = new \Symfony\Component\Process\ExecutableFinder;
        $ffmpeg = $finder->find('ffmpeg');
        $ffprobe = $finder->find('ffprobe');
        if (! $ffmpeg || ! $ffprobe) {
            $this->markTestSkipped('FFmpeg/FFprobe required');
        }
        config(['media-library.ffmpeg_path' => $ffmpeg, 'media-library.ffprobe_path' => $ffprobe]);
        $path = Storage::disk('public')->path('fixture.mp4');
        (new \Symfony\Component\Process\Process([$ffmpeg, '-y', '-f', 'lavfi', '-i', 'color=c=blue:s=64x64:d=1', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', $path]))->mustRun();
        $this->postJson('/studio/upload-file', ['draftId' => $this->draft->id,
            'file' => new UploadedFile($path, 'fixture.mp4', 'video/mp4', null, true)])->assertOk();
        $video = $this->draft->fresh()->getFirstMedia('artworks');
        $job = new ProcessVideoPreviewJob($video);
        $job->handle();
        $this->assertEquals($video->id, $this->draft->fresh()->getFirstMedia('preview')->getCustomProperty('source_media_id'));
        $this->postJson('/studio/upload-file', ['draftId' => $this->draft->id, 'draft_version' => 0,
            'file' => UploadedFile::fake()->image('stale.png')])->assertConflict();
        $this->upload()->assertOk();
        $job->handle();
        $this->assertNull($this->draft->fresh()->getFirstMedia('preview'));
        $this->assertSame('image', $this->draft->fresh()->type);
    }

    public function test_replacement_and_stale_video_job_and_foreign_upload(): void
    {
        $old = $this->draft->fresh()->getFirstMedia('artworks');
        $old->update(['mime_type' => 'video/mp4']);
        $job = new ProcessVideoPreviewJob($old);
        $this->upload()->assertOk();
        $job->handle();
        $fresh = $this->draft->fresh();
        $this->assertCount(1, $fresh->getMedia('artworks'));
        $this->assertNotEquals($old->id, $fresh->getFirstMedia('artworks')->id);
        $this->assertNull($fresh->getFirstMedia('preview'));
        $this->postJson("/studio/publish/$fresh->id")->assertOk();
        $this->upload()->assertStatus(422);
        $this->actingAs(User::factory()->create());
        $this->upload()->assertUnprocessable();
    }
}
