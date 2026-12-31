<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Conversation extends Model
{
    protected $fillable = ['type', 'title', 'avatar'];

    protected $appends = ['avatar_url'];

    // участники
    public function users()
    {
        return $this->belongsToMany(User::class)
            ->withPivot(['joined_at', 'role', 'last_read_at', 'last_read_id'])
            ->withTimestamps();
    }

    public function messages()
    {
        return $this->hasMany(Message::class);
    }

    public function markReadThrough(int $userId, int $messageId): void
    {
        $this->users()->newPivotQuery()->where('user_id', $userId)
            ->where(fn ($pivot) => $pivot->whereNull('last_read_id')->orWhere('last_read_id', '<', $messageId))
            ->update(['last_read_id' => $messageId, 'last_read_at' => now(), 'updated_at' => now()]);
    }

    public function lastMessage()
    {
        return $this->belongsTo(Message::class,'last_message_id');
    }

    /** true, если это диалог на двоих */
    public function isDialog(): bool
    {
        return $this->type === 'dialog';
    }

    public function getAvatarUrlAttribute(): ?string
    {
        if (! $this->avatar) {
            return null;
        }
        return Storage::disk('public')->url($this->avatar);
    }
}
