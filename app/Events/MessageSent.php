<?php

namespace App\Events;

use App\Models\Message;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Arr;

class MessageSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Message $message) {}

    public function broadcastAs(): string
    {
        return 'MessageSent';
    }

    public function broadcastOn(): Channel
    {
        return new PrivateChannel('conversation.'.$this->message->conversation_id);
    }

    public function broadcastWith(): array
    {
        $message = $this->message->loadMissing(Message::chatRelations($this->message->conversation_id))->toArray();
        // HTTP cards are personalized for the sender. A channel is shared by all members.
        Arr::forget($message, ['artwork.in_collections', 'artwork.liked_by_user',
            'reply_to.artwork.in_collections', 'reply_to.artwork.liked_by_user']);

        return ['message' => $message];
    }
}
