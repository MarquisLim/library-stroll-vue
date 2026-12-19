<?php

namespace App\Models;

use App\Models\Models\Complaint\Complaint;
use App\Services\AiService\ArtworkIndexVisibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Artwork extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia;

    protected $fillable = [
        'user_id','title','description','type','is_published','allow_download','allow_comments','is_adult','has_ai','is_private','views_count', 'is_blocked', 'published_at'
    ];

    protected $appends = ['thumb_url', 'preview_url',   'thumb_width',
        'thumb_height', 'video_duration_formatted','liked_by_user', 'in_collections'];

    protected static function booted()
    {
        static::addGlobalScope('not_blocked', function (Builder $q) {
            $q->where('is_blocked', false)
                ->whereDoesntHave('user', fn($uq) => $uq->where('is_blocked', true));
        });
        static::updated(fn (Artwork $artwork) => app(ArtworkIndexVisibility::class)->artworkUpdated($artwork));
    }

    protected function performUpdate(Builder $query)
    {
        if ($this->isDirty(['is_published', 'is_private', 'is_blocked', 'ai_indexing_enabled'])) {
            return $this->getConnection()->transaction(fn () => parent::performUpdate($query));
        }

        return parent::performUpdate($query);
    }

    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query
            ->where('is_published', true)
            ->where('is_private', false);
    }

    public function scopeVisibleToViewer(Builder $query): Builder
    {
        return $query->where(function (Builder $works) {
            $works->publiclyVisible();
            if (Auth::check()) {
                $works->orWhere('artworks.user_id', Auth::id());
            }
        });
    }

    protected $hidden = ['viewerCollections', 'viewer_liked'];

    // Keep raw membership and liker lists out of public Inertia responses.
    public function scopeWithCardData(Builder $query): Builder
    {
        $query->with(['media', 'user:id,name,profile_photo_path'])->withCount('likes');
        if (Auth::check()) {
            $query->with('viewerCollections:collections.id')
                ->withExists(['likes as viewer_liked' => fn ($likes) => $likes->where('user_id', Auth::id())]);
        }

        return $query;
    }

    public function viewerCollections()
    {
        return $this->collections()->where('collections.user_id', Auth::id());
    }

    // Called after lockForUpdate so a concurrent publication cannot slip past the check.
    public function checkDraftVersion(?int $version): void
    {
        abort_if($this->is_published || ($version !== null && $version !== (int) $this->draft_version),
            409, 'Работа опубликована или изменена в другой вкладке. Скопируйте текст перед обновлением страницы.');
    }

    public function isOwnedBy(?User $user): bool
    {
        return $user !== null && $this->user_id === $user->id;
    }

    public function getLikedByUserAttribute(): bool
    {
        if (isset($this->attributes['viewer_liked'])) {
            return (bool) $this->attributes['viewer_liked'];
        }

        return Auth::check()
            ? $this->likes()->where('user_id', Auth::id())->exists()
            : false;
    }

    public function getInCollectionsAttribute(): array
    {
        if (! Auth::check()) {
            return [];
        }

        return $this->relationLoaded('viewerCollections')
            ? $this->viewerCollections->modelKeys()
            : $this->viewerCollections()->pluck('collections.id')->all();
    }

    public function user()
    {
        return $this
            ->belongsTo(User::class)
            ->withoutGlobalScope('not_blocked');
    }
    public function tags()
    {
        return $this->belongsToMany(Tag::class,'artwork_tag');
    }

    public function collections()
    {
        return $this->belongsToMany(Collection::class,'artwork_collection');
    }

    public function comments()
    {
        return $this->morphMany(Comment::class, 'commentable')->whereNull('parent_id');
    }

    public function likes()
    {
        return $this->hasMany(Like::class);
    }

    public function aiMetadata(): HasOne
    {
        return $this->hasOne(ArtworkAiMetadata::class);
    }

    public function provenance(): HasOne
    {
        return $this->hasOne(ArtworkImport::class);
    }

    public function indexingEnabled(): bool
    {
        return (bool) ($this->getAttributes()['ai_indexing_enabled'] ?? true);
    }

    public function complaints(): MorphMany
    {
        return $this->morphMany(Complaint::class, 'complaintable');
    }

    public function block()
    {
        $this->is_blocked = true;
        $this->save();
    }

    public function unblock()
    {
        $this->is_blocked = false;
        $this->save();
    }

    public function getThumbUrlAttribute(): ?string
    {
        return optional($this->getFirstMedia('artworks'))->getUrl('thumb');
    }

    public function getPreviewUrlAttribute(): ?string
    {
        return optional($this->getFirstMedia('preview'))->getUrl();
    }

    public function getVideoDurationFormattedAttribute(): ?string
    {
        $media = $this->getFirstMedia('artworks');
        if (! $media || ! $media->hasCustomProperty('duration')) {
            return null;
        }

        $secs = $media->getCustomProperty('duration');
        $m = floor($secs / 60);
        $s = str_pad($secs % 60, 2, '0', STR_PAD_LEFT);

        return "{$m}:{$s}";
    }

    public function getOriginalUrlAttribute()
    {
        return $this->getFirstMediaUrl('artworks');
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        if (! $media) {
            return;
        }

        // Image: указываем только ширину, Spatie сохранит пропорции
        if (str_starts_with($media->mime_type, 'image/')) {
            $this->addMediaConversion('thumb')
                ->width(300)
                ->format('webp')
                ->nonQueued();
        }

        // Video: случайный кадр, ширина 300px
        if (str_starts_with($media->mime_type, 'video/')) {
            $randomSecond = 0;
            $this->addMediaConversion('thumb')
                ->extractVideoFrameAtSecond($randomSecond)
                ->width(300)
                ->format('jpg')
                ->nonQueued();
        }
    }

    public function registerMediaCollections(): void
    {
        $this
            ->addMediaCollection('artworks')
            ->useDisk('public');

        $this
            ->addMediaCollection('preview')
            ->useDisk('public');
    }

    public function getThumbWidthAttribute(): ?int
    {
        $media = $this->getFirstMedia('artworks');
        if (! $media || ! $media->hasGeneratedConversion('thumb')) {
            return null;
        }

        // путь до файла конверсии "thumb"
        $path = $media->getPath('thumb');
        if (! file_exists($path)) {
            return null;
        }

        [$w, $h] = getimagesize($path);
        return $w;
    }

    /**
     * Высота файла thumb в px (если конверсия уже есть на диске).
     */
    public function getThumbHeightAttribute(): ?int
    {
        $media = $this->getFirstMedia('artworks');
        if (! $media || ! $media->hasGeneratedConversion('thumb')) {
            return null;
        }

        // путь до файла конверсии "thumb"
        $path = $media->getPath('thumb');
        if (! file_exists($path)) {
            return null;
        }

        [$w, $h] = getimagesize($path);
        return $h;
    }

}
