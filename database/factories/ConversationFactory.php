<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Conversation;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Conversation>
 */
class ConversationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'type' => Conversation::TYPE_DIRECT,
        ];
    }

    public function between(User $first, User $second): static
    {
        return $this
            ->state(['type' => Conversation::TYPE_DIRECT, 'direct_key' => Conversation::directKey($first, $second)])
            ->afterCreating(function (Conversation $conversation) use ($first, $second): void {
                $conversation->participants()->sync([$first->id, $second->id]);
            });
    }

    public function forGroup(UserGroup $group): static
    {
        return $this->state([
            'company_id' => $group->company_id,
            'type' => Conversation::TYPE_GROUP,
            'user_group_id' => $group->id,
        ]);
    }
}
