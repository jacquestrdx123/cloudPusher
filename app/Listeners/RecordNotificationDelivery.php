<?php

namespace App\Listeners;

use App\Actions\RecordUserInboxNotification;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Notifications\WebhookPushNotification;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Str;
use Kreait\Firebase\Messaging\SendReport;
use NotificationChannels\Apn\ApnChannel;
use NotificationChannels\Fcm\FcmChannel;
use Throwable;

class RecordNotificationDelivery
{
    /**
     * Map the internal channel identifier to a stored delivery label.
     */
    private const array CHANNEL_LABELS = [
        FcmChannel::class => 'fcm',
        ApnChannel::class => 'apns',
        'mail' => 'mail',
        'vonage' => 'sms',
    ];

    public function __construct(private RecordUserInboxNotification $recordUserInboxNotification) {}

    /**
     * Record a delivery row whenever one of our webhook notifications is
     * sent or fails on a given channel.
     */
    public function handle(NotificationSent|NotificationFailed $event): void
    {
        if (! $event->notification instanceof WebhookPushNotification) {
            return;
        }

        $failed = $event instanceof NotificationFailed;
        $channel = self::CHANNEL_LABELS[$event->channel] ?? $event->channel;

        NotificationDelivery::create([
            'push_notification_id' => $event->notification->pushNotificationId,
            'user_id' => $event->notifiable->getKey(),
            'channel' => $channel,
            'status' => $failed ? NotificationDelivery::STATUS_FAILED : NotificationDelivery::STATUS_SENT,
            'error' => $failed ? $this->errorMessage($event) : null,
            'sent_at' => $failed ? null : now(),
        ]);

        if (! $failed && $event->notifiable instanceof User) {
            $this->recordUserInboxNotification->handle(
                $event->notification,
                $event->notifiable,
                $channel,
            );
        }
    }

    /**
     * Build a readable error for the delivery row. Exceptions and FCM send
     * reports JSON-encode to an empty object, so their details are extracted
     * explicitly.
     */
    private function errorMessage(NotificationFailed $event): string
    {
        $report = $event->data['report'] ?? null;

        if ($report instanceof SendReport) {
            $error = $report->error();

            return Str::limit((string) json_encode([
                'token' => $report->target()->value(),
                'error' => $error !== null
                    ? class_basename($error).': '.$error->getMessage()
                    : 'FCM rejected the message without an error.',
            ], JSON_UNESCAPED_SLASHES), 1000);
        }

        $data = array_map(
            fn (mixed $value): mixed => $value instanceof Throwable
                ? class_basename($value).': '.$value->getMessage()
                : $value,
            $event->data,
        );

        if (count($data) === 1 && is_string($data['exception'] ?? null)) {
            return Str::limit($data['exception'], 1000);
        }

        return Str::limit(json_encode($data) ?: 'Delivery failed.', 1000);
    }
}
