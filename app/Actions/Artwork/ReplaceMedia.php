<?php

namespace App\Actions\Artwork;

use App\Models\Artwork;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

final class ReplaceMedia
{
    // Caller holds the artwork row lock until commit, including preview workers.
    public function handle(Artwork $artwork, UploadedFile|string $file, ?int $previewOf = null): Media
    {
        $preview = $previewOf !== null;
        $collection = $preview ? 'preview' : 'artworks';
        $old = $artwork->media()->whereIn('collection_name', $preview ? ['preview'] : ['preview', 'artworks'])->get();
        $filename = Str::uuid().'.'.($preview ? 'mp4' : $file->extension());
        $size = $preview ? filesize($file) : $file->getSize();

        try {
            // Each Media row has its own directory. Both originals exist until commit.
            $adder = $artwork->addMedia($file)->usingFileName($filename);
            if ($preview) {
                $adder->usingName('preview')->withCustomProperties(['source_media_id' => $previewOf]);
            }
            $new = $adder->toMediaCollection($collection);
            if (! $size || Storage::disk($new->disk)->size($new->getPathRelativeToRoot()) !== $size) {
                throw new RuntimeException('Incomplete media write');
            }

            // Model deletion would unlink old files even if SQL later rolls back.
            $artwork->media()->whereKey($old->modelKeys())->delete();
            $artwork->unsetRelation('media');
            DB::afterCommit(function () use ($old) {
                foreach ($old as $media) {
                    $this->removeFiles($media);
                }
            });

            return $new;
        } catch (Throwable $error) {
            // Conversion can throw after Spatie has inserted a row but before it returns it.
            $partial = $new ?? $artwork->media()->where('file_name', $filename)->first();
            if ($partial) {
                $this->removeFiles($partial);
            }
            throw $error;
        }
    }

    private function removeFiles(Media $media): void
    {
        try {
            app(Filesystem::class)->removeAllFiles($media);
        } catch (Throwable $error) {
            report($error);
        }
    }
}
