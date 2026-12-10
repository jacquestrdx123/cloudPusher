<?php

namespace App\Actions;

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\PushNotification;
use App\Models\User;
use App\Models\UserNotification;
use App\Notifications\ChatMessageNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SendChatMessage
{
    /**
     * Store a chat message, open a receipt for every other member, and push it to them.
     *
     * @param  array{body: string, push_notification_id?: int|null, context_kind?: string|null}  $message
     */
    public function handle(Conversation $conversation, User $sender, array $message): ChatMessage
    {
        $context = $this->context($conversation, $sender, $message);
        $recipients = $conversation->members()->reject(fn (User $member): bool => $member->is($sender));

        $chatMessage = DB::transaction(function () use ($conversation, $sender, $message, $context, $recipients): ChatMessage {
            $chatMessage = $conversation->messages()->create([
                'user_id' => $sender->id,
                'body' => $message['body'],
                ...$context,
            ]);

            $chatMessage->receipts()->createMany(
                $recipients->map(fn (User $recipient): array => [
                    'conversation_id' => $conversation->id,
                    'user_id' => $recipient->id,
                ])->values()->all(),
            );

            $conversation->update(['last_message_at' => $chatMessage->created_at]);

            return $chatMessage;
        });

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, new ChatMessageNotification(
                chatMessageId: $chatMessage->id,
                conversationId: $conversation->id,
                companySlug: $conversation->company->slug,
                senderId: $sender->id,
                title: $conversation->isGroup()
                    ? $sender->name.' @ '.$conversation->group?->name
                    : $sender->name,
                body: Str::limit($chatMessage->body !== '' ? $chatMessage->body : (string) $chatMessage->context_title, 180),
            ));
        }

        return $chatMessage->load(['sender', 'receipts', 'pushNotification']);
    }

    /**
     * Snapshot the referenced push notification so the quote survives even if the
     * original is later removed. The sender must have received or sent it.
     *
     * @param  array{body: string, push_notification_id?: int|null, context_kind?: string|null}  $message
     * @return array{push_notification_id?: int, context_kind?: string, context_title?: string, context_body?: string|null}
     */
    private function context(Conversation $conversation, User $sender, array $message): array
    {
        $notificationId = $message['push_notification_id'] ?? null;

        if ($notificationId === null) {
            return [];
        }

        $notification = PushNotification::query()
            ->where('company_id', $conversation->company_id)
            ->whereKey($notificationId)
            ->first();

        $canReference = $notification !== null && (
            (int) $notification->sent_by_user_id === (int) $sender->id
            || UserNotification::query()
                ->where('user_id', $sender->id)
                ->where('push_notification_id', $notification->id)
                ->exists()
        );

        if (! $canReference) {
            throw ValidationException::withMessages([
                'push_notification_id' => ['You can only reference a notification you received or sent.'],
            ]);
        }

        return [
            'push_notification_id' => $notification->id,
            'context_kind' => $message['context_kind'] ?? ChatMessage::CONTEXT_REFERENCE,
            'context_title' => $notification->title,
            'context_body' => $notification->body,
        ];
    }
}
