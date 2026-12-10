<?php

namespace App\Models;

use Database\Factories\ChatMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $conversation_id
 * @property int $user_id
 * @property string $body
 * @property int|null $push_notification_id
 * @property string|null $context_kind
 * @property string|null $context_title
 * @property string|null $context_body
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Conversation $conversation
 * @property-read User $sender
 * @property-read PushNotification|null $pushNotification
 * @property-read Collection<int, ChatMessageReceipt> $receipts
 */
#[Fillable([
    'conversation_id', 'user_id', 'body',
    'push_notification_id', 'context_kind', 'context_title', 'context_body',
])]
class ChatMessage extends Model
{
    /** @use HasFactory<ChatMessageFactory> */
    use HasFactory;

    public const string CONTEXT_REPLY = 'reply';

    public const string CONTEXT_FORWARD = 'forward';

    public const string CONTEXT_REFERENCE = 'reference';

    public const string STATUS_SENT = 'sent';

    public const string STATUS_DELIVERED = 'delivered';

    public const string STATUS_READ = 'read';

    /**
     * @return BelongsTo<Conversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * The push notification this message quotes, while it still exists.
     *
     * @return BelongsTo<PushNotification, $this>
     */
    public function pushNotification(): BelongsTo
    {
        return $this->belongsTo(PushNotification::class);
    }

    /**
     * @return HasMany<ChatMessageReceipt, $this>
     */
    public function receipts(): HasMany
    {
        return $this->hasMany(ChatMessageReceipt::class);
    }

    /**
     * Tick state for the sender: one tick (sent), two ticks (delivered to
     * every recipient), blue ticks (read by every recipient).
     */
    public function status(): string
    {
        $receipts = $this->receipts;

        if ($receipts->isEmpty()) {
            return self::STATUS_SENT;
        }

        if ($receipts->every(fn (ChatMessageReceipt $receipt): bool => $receipt->read_at !== null)) {
            return self::STATUS_READ;
        }

        if ($receipts->every(fn (ChatMessageReceipt $receipt): bool => $receipt->delivered_at !== null)) {
            return self::STATUS_DELIVERED;
        }

        return self::STATUS_SENT;
    }
}
