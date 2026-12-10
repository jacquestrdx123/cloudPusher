<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\MarkChatMessagesReceived;
use App\Actions\OpenDirectConversation;
use App\Actions\SendChatMessage;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreChatMessageRequest;
use App\Http\Resources\Api\ChatMessageResource;
use App\Http\Resources\Api\ConversationResource;
use App\Models\ChatMessage;
use App\Models\ChatMessageReceipt;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class ChatController extends Controller
{
    public function __construct(private MarkChatMessagesReceived $markReceived) {}

    /**
     * List the member's chats: started direct chats plus one chat per group they belong to.
     *
     * Fetching the list confirms the app is online, so pending messages become "delivered".
     */
    public function index(Request $request, Company $company): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();

        $this->ensureGroupConversations($company, $user);
        $this->markReceived->delivered($user, $company);

        $conversations = Conversation::query()
            ->where('company_id', $company->id)
            ->visibleTo($user)
            ->where(fn (Builder $query) => $query
                ->where('type', Conversation::TYPE_GROUP)
                ->orWhereNotNull('last_message_at'))
            ->with([
                'participants',
                'group' => fn ($group) => $group->withCount('users'),
                'latestMessage.sender',
                'latestMessage.receipts',
            ])
            ->withCount(['receipts as unread_count' => fn (Builder $receipts) => $receipts
                ->where('user_id', $user->id)
                ->whereNull('read_at')])
            ->orderByRaw('last_message_at is null')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->get();

        return ConversationResource::collection($conversations);
    }

    /**
     * Open (find or create) the one-to-one chat with a colleague.
     */
    public function openDirect(Request $request, Company $company, OpenDirectConversation $openDirect): ConversationResource
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate(['user_id' => ['required', 'integer']]);

        $conversation = $openDirect->handle($company, $user, (int) $validated['user_id']);

        return new ConversationResource($conversation->load(['participants', 'latestMessage.sender', 'latestMessage.receipts']));
    }

    /**
     * List a chat's messages, oldest first. Pass `before_id` to page back through history.
     */
    public function messages(Request $request, Company $company, Conversation $conversation): AnonymousResourceCollection
    {
        $user = $this->authorizeConversation($request, $company, $conversation);

        $this->markReceived->delivered($user, $company, $conversation);

        $messages = $conversation->messages()
            ->with(['sender', 'receipts', 'pushNotification'])
            ->when($request->filled('before_id'), fn ($query) => $query->where('id', '<', $request->integer('before_id')))
            ->latest('id')
            ->limit(min(max($request->integer('limit', 50), 1), 100))
            ->get()
            ->reverse()
            ->values();

        return ChatMessageResource::collection($messages);
    }

    /**
     * Send a text message, optionally quoting a push notification as context.
     */
    public function storeMessage(
        StoreChatMessageRequest $request,
        Company $company,
        Conversation $conversation,
        SendChatMessage $sendChatMessage,
    ): JsonResponse {
        $user = $this->authorizeConversation($request, $company, $conversation);

        $message = $sendChatMessage->handle($conversation, $user, $request->payload());

        return (new ChatMessageResource($message))->response()->setStatusCode(201);
    }

    /**
     * Mark every message in the chat as read by the member (blue ticks for the senders).
     */
    public function markRead(Request $request, Company $company, Conversation $conversation): Response
    {
        $user = $this->authorizeConversation($request, $company, $conversation);

        $this->markReceived->read($user, $conversation);

        return response()->noContent();
    }

    /**
     * Per-recipient delivery and read times for one of the member's own messages.
     */
    public function receipts(Request $request, Company $company, Conversation $conversation, ChatMessage $message): JsonResponse
    {
        $user = $this->authorizeConversation($request, $company, $conversation);

        abort_unless(
            (int) $message->conversation_id === (int) $conversation->id && (int) $message->user_id === (int) $user->id,
            404,
            'Message not found.',
        );

        $receipts = $message->receipts()->with('user')->get()
            ->sortBy(fn (ChatMessageReceipt $receipt): string => (string) $receipt->user->name)
            ->values()
            ->map(fn (ChatMessageReceipt $receipt): array => [
                'user' => ['id' => $receipt->user_id, 'name' => $receipt->user->name],
                'delivered_at' => $receipt->delivered_at,
                'read_at' => $receipt->read_at,
            ]);

        return response()->json(['data' => $receipts]);
    }

    private function authorizeConversation(Request $request, Company $company, Conversation $conversation): User
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless(
            (int) $conversation->company_id === (int) $company->id && $conversation->includes($user),
            404,
            'Chat not found.',
        );

        return $user;
    }

    /**
     * Every group the member belongs to has exactly one chat; create any that are missing.
     */
    private function ensureGroupConversations(Company $company, User $user): void
    {
        $groupIds = $user->groups()->where('company_id', $company->id)->pluck('user_groups.id');

        $existing = Conversation::query()->whereIn('user_group_id', $groupIds)->pluck('user_group_id');

        foreach ($groupIds->diff($existing) as $groupId) {
            Conversation::query()->firstOrCreate(
                ['user_group_id' => $groupId],
                ['company_id' => $company->id, 'type' => Conversation::TYPE_GROUP],
            );
        }
    }
}
