<?php

namespace App\Http\Resources\Api;

use App\Models\ChatMessage;
use App\Models\PushNotification;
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
                // Sharing a notification into a chat shares its picture and link
                // too, so members who never received it can still open it.
                'payload' => $this->quotedNotification()?->data,
                'sent_at' => $this->quotedNotification()?->created_at,
            ],
            'created_at' => $this->created_at,
        ];
    }

    private function quotedNotification(): ?PushNotification
    {
        return $this->resource->relationLoaded('pushNotification') ? $this->pushNotification : null;
    }
}
