<?php

namespace App\Http\Resources\Api;

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Conversation
 */
class ConversationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $other = $this->isGroup()
            ? null
            : $this->participants->first(
                fn (User $participant): bool => (int) $participant->id !== (int) $request->user()?->getAuthIdentifier(),
            );

        return [
            'id' => $this->id,
            'type' => $this->type,
            'name' => $this->isGroup() ? $this->group?->name : $other?->name,
            'user' => $other === null ? null : ['id' => $other->id, 'name' => $other->name],
            'group' => $this->isGroup() && $this->group !== null ? [
                'id' => $this->group->id,
                'name' => $this->group->name,
                'users_count' => (int) ($this->group->users_count ?? 0),
            ] : null,
            'unread_count' => (int) ($this->unread_count ?? 0),
            'last_message' => $this->latestMessage === null ? null : new ChatMessageResource($this->latestMessage),
            'last_message_at' => $this->last_message_at,
        ];
    }
}
