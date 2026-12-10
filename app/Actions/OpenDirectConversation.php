<?php

namespace App\Actions;

use App\Models\Company;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OpenDirectConversation
{
    /**
     * Find or create the one-to-one chat between two members of the same company.
     */
    public function handle(Company $company, User $user, int $otherUserId): Conversation
    {
        $other = User::query()->membersOf($company)->whereKey($otherUserId)->first();

        if ($other === null || $other->is($user)) {
            throw ValidationException::withMessages([
                'user_id' => ['The selected person is not a member of this company.'],
            ]);
        }

        return DB::transaction(function () use ($company, $user, $other): Conversation {
            $conversation = Conversation::query()->firstOrCreate(
                ['company_id' => $company->id, 'direct_key' => Conversation::directKey($user, $other)],
                ['type' => Conversation::TYPE_DIRECT],
            );

            if ($conversation->wasRecentlyCreated) {
                $conversation->participants()->sync([$user->id, $other->id]);
            }

            return $conversation;
        });
    }
}
