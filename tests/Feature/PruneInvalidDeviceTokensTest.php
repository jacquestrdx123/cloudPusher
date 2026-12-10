<?php

use App\Listeners\PruneInvalidDeviceTokens;
use App\Models\DeviceToken;
use App\Models\User;
use App\Notifications\WebhookPushNotification;
use Illuminate\Notifications\Events\NotificationFailed;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\ServerUnavailable;
use Kreait\Firebase\Exception\MessagingException;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\SendReport;
use NotificationChannels\Fcm\FcmChannel;

function failFcmToken(User $user, string $token, MessagingException $error): void
{
    $notification = new WebhookPushNotification(
        pushNotificationId: 1,
        title: 'Device Down',
        body: null,
        channels: ['push'],
    );

    app(PruneInvalidDeviceTokens::class)->handle(
        new NotificationFailed($user, $notification, FcmChannel::class, [
            'report' => SendReport::failure(MessageTarget::with(MessageTarget::TOKEN, $token), $error),
        ]),
    );
}

it('prunes an fcm token that firebase reports as unknown', function () {
    $user = User::factory()->create();
    $dead = DeviceToken::factory()->fcm()->for($user)->create();
    $alive = DeviceToken::factory()->fcm()->for($user)->create();

    failFcmToken($user, $dead->token, new NotFound('Requested entity was not found.'));

    expect(DeviceToken::query()->whereKey($dead->id)->exists())->toBeFalse()
        ->and(DeviceToken::query()->whereKey($alive->id)->exists())->toBeTrue();
});

it('keeps an fcm token when the failure is temporary', function () {
    $user = User::factory()->create();
    $token = DeviceToken::factory()->fcm()->for($user)->create();

    failFcmToken($user, $token->token, new ServerUnavailable('The service is currently unavailable.'));

    expect(DeviceToken::query()->whereKey($token->id)->exists())->toBeTrue();
});
