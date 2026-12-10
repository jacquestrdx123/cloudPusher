<?php

namespace App\Actions;

use App\Models\ChatMessageReceipt;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class MarkChatMessagesReceived
{
    /**
     * Record that the user's app has fetched their pending chat messages (second tick).
     */
    public function delivered(User $user, Company $company, ?Conversation $conversation = null): int
    {
        return ChatMessageReceipt::query()
            ->where('user_id', $user->id)
            ->whereNull('delivered_at')
            ->when(
                $conversation !== null,
                fn (Builder $query) => $query->where('conversation_id', $conversation?->id),
                fn (Builder $query) => $query->whereIn(
                    'conversation_id',
                    Conversation::query()->where('company_id', $company->id)->select('id'),
                ),
            )
            ->update(['delivered_at' => now()]);
    }

    /**
     * Record that the user has opened the conversation (blue ticks).
     */
    public function read(User $user, Conversation $conversation): int
    {
        $now = now();

        ChatMessageReceipt::query()
            ->where('user_id', $user->id)
            ->where('conversation_id', $conversation->id)
            ->whereNull('delivered_at')
            ->update(['delivered_at' => $now]);

        return ChatMessageReceipt::query()
            ->where('user_id', $user->id)
            ->where('conversation_id', $conversation->id)
            ->whereNull('read_at')
            ->update(['read_at' => $now]);
    }
}
