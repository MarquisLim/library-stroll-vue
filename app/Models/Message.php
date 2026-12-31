<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Message extends Model
{
    protected $fillable = [
        'conversation_id',
        'user_id',
        'body',
        'reply_to_id',
        'has_attachments',
        'last_message_id',
        'artwork_id',
    ];

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    // The calling query joins conversation_user or correlates it through withCount.
    public function scopeUnreadBy(Builder $query, int $userId): Builder
    {
        return $query->where('messages.user_id', '!=', $userId)
            ->where(function ($unread) {
                $unread->whereColumn('messages.id', '>', 'conversation_user.last_read_id')
                    ->orWhere(fn ($legacy) => $legacy->whereNull('conversation_user.last_read_id')
                        ->where(fn ($dates) => $dates->whereNull('conversation_user.last_read_at')
                            ->orWhereColumn('messages.created_at', '>', 'conversation_user.last_read_at')));
            });
    }

    public static function chatRelations(int $conversationId): array
    {
        return [
            'user:id,name,profile_photo_path', 'attachments', 'reactions',
            'replyTo' => fn ($query) => $query->where('conversation_id', $conversationId),
            'replyTo.user:id,name,profile_photo_path', 'replyTo.attachments',
            'replyTo.artwork' => fn ($query) => $query->select('id', 'title')
                ->afterQuery(fn ($works) => $works->withoutAppends()),
            'replies' => fn ($query) => $query->where('conversation_id', $conversationId),
            'artwork' => fn ($query) => $query->withCardData(),
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function replyTo()
    {
        return $this->belongsTo(Message::class,'reply_to_id');
    }

    public function replies()
    {
        return $this->hasMany(Message::class,'reply_to_id');
    }

    public function attachments()
    {
        return $this->hasMany(MessageAttachment::class);
    }

    public function reactions()
    {
        return $this->hasMany(MessageReaction::class);
    }

    public function artwork()
    {
        return $this->belongsTo(Artwork::class)->publiclyVisible();
    }
}
