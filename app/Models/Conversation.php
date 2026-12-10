<?php

namespace App\Models;

use Database\Factories\ConversationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $company_id
 * @property string $type
 * @property int|null $user_group_id
 * @property string|null $direct_key
 * @property Carbon|null $last_message_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read UserGroup|null $group
 * @property-read ChatMessage|null $latestMessage
 * @property-read Collection<int, User> $participants
 * @property-read int|null $unread_count
 */
#[Fillable(['company_id', 'type', 'user_group_id', 'direct_key', 'last_message_at'])]
class Conversation extends Model
{
    /** @use HasFactory<ConversationFactory> */
    use HasFactory;

    public const string TYPE_DIRECT = 'direct';

    public const string TYPE_GROUP = 'group';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
        ];
    }

    public static function directKey(User $first, User $second): string
    {
        return min($first->id, $second->id).':'.max($first->id, $second->id);
    }

    public function isGroup(): bool
    {
        return $this->type === self::TYPE_GROUP;
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<UserGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(UserGroup::class, 'user_group_id');
    }

    /**
     * Members of a direct chat. Group chats use the live group membership instead.
     *
     * @return BelongsToMany<User, $this>
     */
    public function participants(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'conversation_participants')->withTimestamps();
    }

    /**
     * @return HasMany<ChatMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    /**
     * @return HasMany<ChatMessageReceipt, $this>
     */
    public function receipts(): HasMany
    {
        return $this->hasMany(ChatMessageReceipt::class);
    }

    /**
     * @return HasOne<ChatMessage, $this>
     */
    public function latestMessage(): HasOne
    {
        return $this->hasOne(ChatMessage::class)->latestOfMany();
    }

    /**
     * Conversations the user can see: their direct chats and the chats of groups they belong to.
     *
     * @param  Builder<Conversation>  $query
     * @return Builder<Conversation>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $visible) use ($user): void {
            $visible
                ->whereHas('participants', fn (Builder $users) => $users->whereKey($user->id))
                ->orWhereHas('group.users', fn (Builder $users) => $users->whereKey($user->id));
        });
    }

    public function includes(User $user): bool
    {
        if ($this->isGroup()) {
            return $this->group !== null && $this->group->users()->whereKey($user->id)->exists();
        }

        return $this->participants()->whereKey($user->id)->exists();
    }

    /**
     * Everyone in the conversation right now who is still a member of the company.
     *
     * @return Collection<int, User>
     */
    public function members(): Collection
    {
        $users = $this->isGroup() ? $this->group?->users() : $this->participants();

        if ($users === null) {
            return new Collection;
        }

        return $users->membersOf($this->company)->with('deviceTokens')->get();
    }
}
