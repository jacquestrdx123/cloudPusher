<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use NotificationChannels\Apn\ApnChannel;
use NotificationChannels\Apn\ApnMessage;
use NotificationChannels\Fcm\FcmChannel;
use NotificationChannels\Fcm\FcmMessage;

class ChatMessageNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public int $chatMessageId,
        public int $conversationId,
        public string $companySlug,
        public int $senderId,
        public string $title,
        public string $body,
    ) {}

    /**
     * Chat messages are delivered by push only, to whichever providers the recipient has tokens for.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        if (! $notifiable instanceof User) {
            return [];
        }

        $via = [];

        if (config('pushservice.providers.fcm') && $notifiable->routeNotificationForFcm() !== []) {
            $via[] = FcmChannel::class;
        }

        if (config('pushservice.providers.apns') && $notifiable->routeNotificationForApn() !== []) {
            $via[] = ApnChannel::class;
        }

        return $via;
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        /*
         * Data-only with an Android-specific notification block, for the same
         * reason as WebhookPushNotification: web clients would otherwise show
         * the message twice.
         */
        return (new FcmMessage)
            ->data(array_merge($this->payload(), [
                'title' => $this->title,
                'body' => $this->body,
                'sound' => (string) config('pushservice.notification_sound', 'default'),
            ]))
            ->android([
                'priority' => 'high',
                'notification' => [
                    'title' => $this->title,
                    'body' => $this->body,
                    'channel_id' => (string) config('pushservice.android_channel_id', 'rich_messages_v1'),
                    'sound' => (string) config('pushservice.android_notification_sound', 'notification'),
                    'tag' => 'chat-'.$this->conversationId,
                    'visibility' => 'PRIVATE',
                ],
            ]);
    }

    public function toApn(object $notifiable): ApnMessage
    {
        return ApnMessage::create()
            ->title($this->title)
            ->body($this->body)
            ->sound((string) config('pushservice.notification_sound', 'default'))
            ->custom($this->payload());
    }

    /**
     * @return array<string, string>
     */
    public function payload(): array
    {
        return [
            'type' => 'chat',
            'conversation_id' => (string) $this->conversationId,
            'chat_message_id' => (string) $this->chatMessageId,
            'company_slug' => $this->companySlug,
            'sender_id' => (string) $this->senderId,
        ];
    }
}
