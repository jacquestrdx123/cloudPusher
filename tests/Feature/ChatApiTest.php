<?php

use App\Actions\IssueUserApiToken;
use App\Models\ChatMessage;
use App\Models\ChatMessageReceipt;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\DeviceToken;
use App\Models\PushNotification;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\UserNotification;
use App\Notifications\ChatMessageNotification;
use Illuminate\Support\Facades\Notification;
use NotificationChannels\Fcm\FcmChannel;

beforeEach(function () {
    Notification::fake();
    config(['pushservice.providers.fcm' => true, 'pushservice.providers.apns' => true]);

    $this->company = Company::factory()->create();
    $this->lerato = User::factory()->forCompany($this->company)->create(['name' => 'Lerato']);
    $this->thabo = User::factory()->forCompany($this->company)->create(['name' => 'Thabo']);
    DeviceToken::factory()->fcm()->create(['user_id' => $this->thabo->id]);
});

/**
 * @return array<string, string>
 */
function chatAuth(User $user): array
{
    return ['Authorization' => 'Bearer '.app(IssueUserApiToken::class)->handle($user)['plain_text_token']];
}

function openDirectChat(Company $company, User $from, User $to): Conversation
{
    $id = test()->postJson(route('api.v1.chats.direct', $company), ['user_id' => $to->id], chatAuth($from))
        ->assertSuccessful()
        ->json('data.id');

    return Conversation::findOrFail($id);
}

it('opens one direct chat per pair of colleagues', function () {
    $first = openDirectChat($this->company, $this->lerato, $this->thabo);
    $second = openDirectChat($this->company, $this->thabo, $this->lerato);

    expect($second->id)->toBe($first->id)
        ->and(Conversation::count())->toBe(1)
        ->and($first->participants()->pluck('users.id')->sort()->values()->all())
        ->toBe([$this->lerato->id, $this->thabo->id]);
});

it('refuses a direct chat with someone outside the company or with yourself', function () {
    $outsider = User::factory()->forCompany(Company::factory()->create())->create();

    $this->postJson(route('api.v1.chats.direct', $this->company), ['user_id' => $outsider->id], chatAuth($this->lerato))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('user_id');

    $this->postJson(route('api.v1.chats.direct', $this->company), ['user_id' => $this->lerato->id], chatAuth($this->lerato))
        ->assertUnprocessable();
});

it('sends a message, pushes it to the other person and starts with a single tick', function () {
    $chat = openDirectChat($this->company, $this->lerato, $this->thabo);

    $this->postJson(route('api.v1.chats.messages.store', [$this->company, $chat]), ['body' => '  Truck 4 is loaded  '], chatAuth($this->lerato))
        ->assertCreated()
        ->assertJsonPath('data.body', 'Truck 4 is loaded')
        ->assertJsonPath('data.is_mine', true)
        ->assertJsonPath('data.status', 'sent')
        ->assertJsonPath('data.context', null);

    expect(ChatMessageReceipt::where('user_id', $this->thabo->id)->count())->toBe(1)
        ->and(ChatMessageReceipt::where('user_id', $this->lerato->id)->count())->toBe(0)
        ->and(UserNotification::count())->toBe(0);

    Notification::assertSentTo($this->thabo, ChatMessageNotification::class, function (ChatMessageNotification $push) use ($chat) {
        return $push->title === 'Lerato'
            && $push->body === 'Truck 4 is loaded'
            && $push->payload()['type'] === 'chat'
            && $push->payload()['conversation_id'] === (string) $chat->id
            && $push->payload()['company_slug'] === $this->company->slug;
    });
    Notification::assertNotSentTo($this->lerato, ChatMessageNotification::class);
});

it('moves ticks from sent to delivered to read', function () {
    $chat = openDirectChat($this->company, $this->lerato, $this->thabo);
    $leratoAuth = chatAuth($this->lerato);
    $thaboAuth = chatAuth($this->thabo);

    $this->postJson(route('api.v1.chats.messages.store', [$this->company, $chat]), ['body' => 'Hello'], $leratoAuth)->assertCreated();

    $status = fn (): ?string => $this->getJson(route('api.v1.chats.messages.index', [$this->company, $chat]), $leratoAuth)
        ->assertOk()
        ->json('data.0.status');

    expect($status())->toBe('sent');

    // Thabo's app syncs its chat list: delivered, and one unread.
    $this->getJson(route('api.v1.chats.index', $this->company), $thaboAuth)
        ->assertOk()
        ->assertJsonPath('data.0.unread_count', 1)
        ->assertJsonPath('data.0.name', 'Lerato')
        ->assertJsonPath('data.0.last_message.body', 'Hello')
        ->assertJsonPath('data.0.last_message.status', null);

    expect($status())->toBe('delivered');

    $this->postJson(route('api.v1.chats.read', [$this->company, $chat]), [], $thaboAuth)->assertNoContent();

    expect($status())->toBe('read');

    $this->getJson(route('api.v1.chats.index', $this->company), $thaboAuth)
        ->assertJsonPath('data.0.unread_count', 0);
});

it('gives every group a chat that only its members can see and post in', function () {
    $group = UserGroup::factory()->for($this->company)->create(['name' => 'Drivers']);
    $sipho = User::factory()->forCompany($this->company)->create(['name' => 'Sipho']);
    $group->users()->attach([$this->lerato->id, $this->thabo->id]);

    $chatId = $this->getJson(route('api.v1.chats.index', $this->company), chatAuth($this->lerato))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.type', 'group')
        ->assertJsonPath('data.0.name', 'Drivers')
        ->assertJsonPath('data.0.group.users_count', 2)
        ->json('data.0.id');

    $this->getJson(route('api.v1.chats.index', $this->company), chatAuth($sipho))
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->postJson(route('api.v1.chats.messages.store', [$this->company, $chatId]), ['body' => 'Hi'], chatAuth($sipho))
        ->assertNotFound();
    $this->getJson(route('api.v1.chats.messages.index', [$this->company, $chatId]), chatAuth($sipho))
        ->assertNotFound();

    $this->postJson(route('api.v1.chats.messages.store', [$this->company, $chatId]), ['body' => 'Road closed'], chatAuth($this->lerato))
        ->assertCreated();

    Notification::assertSentTo($this->thabo, ChatMessageNotification::class, fn (ChatMessageNotification $push) => $push->title === 'Lerato @ Drivers');
    Notification::assertNotSentTo($sipho, ChatMessageNotification::class);
});

it('shows group ticks only once every member has caught up, with a who-read list for the sender', function () {
    $group = UserGroup::factory()->for($this->company)->create();
    $sipho = User::factory()->forCompany($this->company)->create(['name' => 'Sipho']);
    $group->users()->attach([$this->lerato->id, $this->thabo->id, $sipho->id]);
    $chat = Conversation::factory()->forGroup($group)->create();
    $leratoAuth = chatAuth($this->lerato);

    $messageId = $this->postJson(route('api.v1.chats.messages.store', [$this->company, $chat]), ['body' => 'Meeting at 10'], $leratoAuth)
        ->assertCreated()
        ->json('data.id');

    $this->postJson(route('api.v1.chats.read', [$this->company, $chat]), [], chatAuth($this->thabo))->assertNoContent();

    $this->getJson(route('api.v1.chats.messages.index', [$this->company, $chat]), $leratoAuth)
        ->assertJsonPath('data.0.status', 'sent');

    $receipts = $this->getJson(route('api.v1.chats.messages.receipts', [$this->company, $chat, $messageId]), $leratoAuth)
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.user.name', 'Sipho')
        ->assertJsonPath('data.0.read_at', null)
        ->assertJsonPath('data.1.user.name', 'Thabo')
        ->json('data');

    expect($receipts[1]['read_at'])->not->toBeNull()
        ->and($receipts[1]['delivered_at'])->not->toBeNull();

    $this->postJson(route('api.v1.chats.read', [$this->company, $chat]), [], chatAuth($sipho))->assertNoContent();

    $this->getJson(route('api.v1.chats.messages.index', [$this->company, $chat]), $leratoAuth)
        ->assertJsonPath('data.0.status', 'read');

    // Only the sender may see who read a message.
    $this->getJson(route('api.v1.chats.messages.receipts', [$this->company, $chat, $messageId]), chatAuth($this->thabo))
        ->assertNotFound();
});

it('quotes a received push notification as reply or forward context', function () {
    $chat = openDirectChat($this->company, $this->lerato, $this->thabo);
    $notification = PushNotification::factory()->for($this->company)->create([
        'title' => 'Depot closed Friday',
        'body' => 'Public holiday.',
        'sent_by_user_id' => $this->thabo->id,
    ]);
    UserNotification::factory()->create([
        'company_id' => $this->company->id,
        'user_id' => $this->lerato->id,
        'push_notification_id' => $notification->id,
    ]);

    $this->postJson(route('api.v1.chats.messages.store', [$this->company, $chat]), [
        'body' => 'Does this include the night shift?',
        'push_notification_id' => $notification->id,
        'context_kind' => 'reply',
    ], chatAuth($this->lerato))
        ->assertCreated()
        ->assertJsonPath('data.context.kind', 'reply')
        ->assertJsonPath('data.context.push_notification_id', $notification->id)
        ->assertJsonPath('data.context.title', 'Depot closed Friday')
        ->assertJsonPath('data.context.body', 'Public holiday.');

    $this->postJson(route('api.v1.chats.messages.store', [$this->company, $chat]), [
        'body' => 'FYI',
        'push_notification_id' => $notification->id,
        'context_kind' => 'forward',
    ], chatAuth($this->lerato))
        ->assertCreated()
        ->assertJsonPath('data.context.kind', 'forward');

    // Pulling a notification into a chat needs no extra text.
    $this->postJson(route('api.v1.chats.messages.store', [$this->company, $chat]), [
        'push_notification_id' => $notification->id,
        'context_kind' => 'reference',
    ], chatAuth($this->lerato))
        ->assertCreated()
        ->assertJsonPath('data.body', '')
        ->assertJsonPath('data.context.kind', 'reference')
        ->assertJsonPath('data.context.title', 'Depot closed Friday');

    Notification::assertSentTo($this->thabo, ChatMessageNotification::class, fn (ChatMessageNotification $push) => $push->body === 'Depot closed Friday');
});

it('lets a chat member who never received a shared notification open its details', function () {
    $chat = openDirectChat($this->company, $this->lerato, $this->thabo);
    $notification = PushNotification::factory()->for($this->company)->create([
        'title' => 'New price list',
        'body' => 'Effective Monday.',
        'data' => ['image' => 'https://example.com/prices.png', 'url' => 'https://example.com/prices'],
        'sent_by_user_id' => $this->lerato->id,
    ]);

    $this->postJson(route('api.v1.chats.messages.store', [$this->company, $chat]), [
        'push_notification_id' => $notification->id,
        'context_kind' => 'forward',
    ], chatAuth($this->lerato))
        ->assertCreated()
        ->assertJsonPath('data.context.payload.image', 'https://example.com/prices.png');

    // Thabo was never a recipient, yet the chat gives him the whole notification.
    expect(UserNotification::where('user_id', $this->thabo->id)->exists())->toBeFalse();

    $this->getJson(route('api.v1.chats.messages.index', [$this->company, $chat]), chatAuth($this->thabo))
        ->assertOk()
        ->assertJsonPath('data.0.context.title', 'New price list')
        ->assertJsonPath('data.0.context.body', 'Effective Monday.')
        ->assertJsonPath('data.0.context.payload.image', 'https://example.com/prices.png')
        ->assertJsonPath('data.0.context.payload.url', 'https://example.com/prices')
        ->assertJsonPath('data.0.context.sent_at', $notification->created_at->toJSON());
});

it('keeps the quoted title and body when the original notification has been removed', function () {
    $chat = openDirectChat($this->company, $this->lerato, $this->thabo);
    ChatMessage::factory()->create([
        'conversation_id' => $chat->id,
        'user_id' => $this->lerato->id,
        'body' => '',
        'push_notification_id' => null,
        'context_kind' => 'forward',
        'context_title' => 'Old notice',
        'context_body' => 'Gone from the server.',
    ]);

    $this->getJson(route('api.v1.chats.messages.index', [$this->company, $chat]), chatAuth($this->thabo))
        ->assertOk()
        ->assertJsonPath('data.0.context.title', 'Old notice')
        ->assertJsonPath('data.0.context.payload', null)
        ->assertJsonPath('data.0.context.sent_at', null);
});

it('refuses to quote a notification the member never received', function () {
    $chat = openDirectChat($this->company, $this->lerato, $this->thabo);
    $notification = PushNotification::factory()->for($this->company)->create();

    $this->postJson(route('api.v1.chats.messages.store', [$this->company, $chat]), [
        'body' => 'Look at this',
        'push_notification_id' => $notification->id,
    ], chatAuth($this->lerato))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('push_notification_id');

    expect(ChatMessage::count())->toBe(0);
});

it('hides chats from people who are not in them and from other companies', function () {
    $chat = openDirectChat($this->company, $this->lerato, $this->thabo);
    $sipho = User::factory()->forCompany($this->company)->create();
    $otherCompany = Company::factory()->create();
    $this->lerato->companies()->attach($otherCompany);

    $this->getJson(route('api.v1.chats.messages.index', [$this->company, $chat]), chatAuth($sipho))->assertNotFound();
    $this->postJson(route('api.v1.chats.read', [$this->company, $chat]), [], chatAuth($sipho))->assertNotFound();
    $this->getJson(route('api.v1.chats.messages.index', [$otherCompany, $chat]), chatAuth($this->lerato))->assertNotFound();
    $this->getJson(route('api.v1.chats.index', $this->company))->assertUnauthorized();
});

it('validates the message body and pages back through history', function () {
    $chat = openDirectChat($this->company, $this->lerato, $this->thabo);
    $auth = chatAuth($this->lerato);

    $this->postJson(route('api.v1.chats.messages.store', [$this->company, $chat]), ['body' => ''], $auth)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('body');

    $ids = collect(['one', 'two', 'three'])->map(fn (string $body): int => ChatMessage::factory()->create([
        'conversation_id' => $chat->id,
        'user_id' => $this->thabo->id,
        'body' => $body,
    ])->id);

    $this->getJson(route('api.v1.chats.messages.index', [$this->company, $chat]).'?limit=2', $auth)
        ->assertOk()
        ->assertJsonPath('data.0.body', 'two')
        ->assertJsonPath('data.1.body', 'three')
        ->assertJsonPath('data.1.is_mine', false);

    $this->getJson(route('api.v1.chats.messages.index', [$this->company, $chat]).'?before_id='.$ids[1], $auth)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.body', 'one');
});

it('routes chat pushes to the providers the recipient has tokens for', function () {
    $push = new ChatMessageNotification(1, 2, 'acme', $this->lerato->id, 'Lerato', 'Hello');

    expect($push->via($this->thabo->fresh()))->toBe([FcmChannel::class])
        ->and($push->via($this->lerato))->toBe([])
        ->and($push->toFcm($this->thabo)->data)->toMatchArray(['type' => 'chat', 'conversation_id' => '2', 'title' => 'Lerato']);
});
