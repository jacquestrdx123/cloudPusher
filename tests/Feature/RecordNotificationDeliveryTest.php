<?php

use App\Listeners\RecordNotificationDelivery;
use App\Models\NotificationDelivery;
use App\Models\PushNotification;
use App\Models\User;
use App\Notifications\WebhookPushNotification;
use Illuminate\Notifications\Events\NotificationFailed;
use NotificationChannels\Apn\ApnChannel;
use NotificationChannels\Fcm\FcmChannel;

function failedDeliveryFor(string $channel, array $data): NotificationDelivery
{
    $pushNotification = PushNotification::factory()->create();
    $user = User::factory()->create();

    $notification = new WebhookPushNotification(
        pushNotificationId: $pushNotification->id,
        title: 'Device Down',
        body: null,
        channels: ['push'],
    );

    app(RecordNotificationDelivery::class)->handle(
        new NotificationFailed($user, $notification, $channel, $data),
    );

    return NotificationDelivery::query()
        ->where('push_notification_id', $pushNotification->id)
        ->sole();
}

it('records the exception class and message when a channel throws', function () {
    $delivery = failedDeliveryFor(FcmChannel::class, [
        'exception' => new RuntimeException('firebase-credentials.json: Failed to open stream'),
    ]);

    expect($delivery->channel)->toBe('fcm')
        ->and($delivery->status)->toBe(NotificationDelivery::STATUS_FAILED)
        ->and($delivery->error)->toBe('RuntimeException: firebase-credentials.json: Failed to open stream');
});

it('keeps provider failure data alongside an exception message', function () {
    $delivery = failedDeliveryFor(ApnChannel::class, [
        'token' => 'abc123',
        'exception' => new TypeError('Argument #1 must be of type array'),
    ]);

    expect($delivery->channel)->toBe('apns')
        ->and(json_decode($delivery->error, true))->toBe([
            'token' => 'abc123',
            'exception' => 'TypeError: Argument #1 must be of type array',
        ]);
});
