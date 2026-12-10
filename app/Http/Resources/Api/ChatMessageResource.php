<?php

namespace App\Http\Resources\Api;

use App\Models\ChatMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ChatMessage
 */
class ChatMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isMine = (int) $this->user_id === (int) $request->user()?->getAuthIdentifier();

        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'body' => $this->body,
            'sender' => [
                'id' => $this->user_id,
                'name' => $this->sender->name,
            ],
            'is_mine' => $isMine,
            // Tick state is only meaningful to the sender.
            'status' => $isMine ? $this->status() : null,
            'context' => $this->context_kind === null ? null : [
                'kind' => $this->context_kind,
                'push_notification_id' => $this->push_notification_id,
                'title' => $this->context_title,
                'body' => $this->context_body,
            ],
            'created_at' => $this->created_at,
        ];
    }
}
