<?php

namespace App\Http\Requests\Api;

use App\Models\ChatMessage;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreChatMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // A quoted notification can be sent on its own, without extra text.
            'body' => ['required_without:push_notification_id', 'nullable', 'string', 'max:4000'],
            'push_notification_id' => ['nullable', 'integer'],
            'context_kind' => ['nullable', Rule::in([
                ChatMessage::CONTEXT_REPLY,
                ChatMessage::CONTEXT_FORWARD,
                ChatMessage::CONTEXT_REFERENCE,
            ])],
        ];
    }

    /**
     * @return array{body: string, push_notification_id: int|null, context_kind: string|null}
     */
    public function payload(): array
    {
        return [
            'body' => $this->string('body')->trim()->toString(),
            'push_notification_id' => $this->filled('push_notification_id') ? $this->integer('push_notification_id') : null,
            'context_kind' => $this->filled('context_kind') ? $this->string('context_kind')->toString() : null,
        ];
    }
}
