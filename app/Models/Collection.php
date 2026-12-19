<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\InteractsWithMedia;

class Collection extends Model
{
    use HasFactory;

    protected $fillable = ['user_id', 'name', 'is_private', 'description', 'tags'];

    protected $casts = ['tags' => 'array', 'is_private' => 'boolean'];

    public static function choices()
    {
        return auth()->check()
            ? static::where('user_id', auth()->id())->orderBy('name')->get(['id', 'name', 'is_private'])
            : collect();
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function artworks()
    {
        return $this->belongsToMany(Artwork::class,'artwork_collection')
            ->orderByRaw('artwork_collection.position IS NULL')
            ->orderByPivot('position')->orderBy('artworks.id');
    }

}
