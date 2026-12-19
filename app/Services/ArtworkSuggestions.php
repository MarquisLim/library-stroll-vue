<?php

namespace App\Services;

use App\Contracts\AiServiceClient;
use App\Models\Artwork;
use App\Services\AiService\AssistantRagContext;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class ArtworkSuggestions
{
    public static function revision(Artwork $work): string
    {
        $media = $work->getFirstMedia('artworks');

        return hash('sha256', json_encode([
            $work->id, $work->title, $work->description, $work->tags->pluck('name')->sort()->values(),
            $media?->uuid, $media?->size, $media?->updated_at, (bool) $work->is_published,
            (bool) $work->has_ai, (bool) $work->is_private, (bool) $work->allow_download,
            (bool) $work->allow_comments, (bool) $work->is_adult, (int) $work->draft_version,
        ], JSON_THROW_ON_ERROR));
    }

    public function forAuthor(Artwork $work): array
    {
        $revision = self::revision($work);
        $media = $work->getFirstMedia('artworks');
        abort_unless($work->type === 'image' && $media && $work->indexingEnabled()
            && Storage::disk($media->disk)->exists($media->getPathRelativeToRoot()), 422, 'Изображение недоступно для анализа.');
        $snapshot = app(AssistantRagContext::class)->visualSnapshot($work);
        if ($snapshot['vision']) {
            $data = $work->aiMetadata->toArray();
            $origin = 'metadata';
        } else {
            abort_unless(config('ai.enabled'), 503, 'Модель недоступна. Продолжайте редактирование вручную.');
            try {
                $analysis = app(AiServiceClient::class)->analyzeArtwork($work->id, imagePath: $media->getPath());
                $data = $analysis->toMetadataArray();
            } catch (Throwable) {
                abort(503, 'Не удалось проанализировать изображение. Попробуйте ещё раз.');
            }
            $origin = 'analysis';
        }
        $current = Artwork::where('user_id', $work->user_id)->with(['tags', 'media'])->find($work->id);
        abort_if(! $current || self::revision($current) !== $revision, 409, 'Работа изменилась во время анализа.');
        $clean = static fn ($value) => collect(is_array($value) ? $value : [])->filter(fn ($value) => is_string($value))
            ->map(fn ($s) => trim(strip_tags($s)))
            ->filter(fn ($s) => preg_match('/^[\pL\pN][\pL\pN -]{0,59}$/u', $s))->unique()->take(12)->values()->all();
        $description = mb_substr(AssistantRagContext::plainText((string) ($data['summary'] ?? '')), 0, 1500);
        $tags = $clean(($data['tags_ru'] ?? []) ?: ($data['tags_en'] ?? []) ?: ($data['objects'] ?? []));
        abort_if(! $tags && $description === '', 422, 'Недостаточно данных для предложения.');

        return ['revision' => $revision, 'origin' => $origin, 'description' => $description,
            'tags' => $tags, 'objects' => $clean($data['objects'] ?? [])];
    }
}
