<?php

namespace App\Http\Requests\Api\V1\PublicCatalog;

use Illuminate\Foundation\Http\FormRequest;

class AssistantChatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('message'))) {
            $this->merge([
                'message' => trim($this->input('message')),
            ]);
        }
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'min:1', 'max:800'],
            'interaction_id' => ['nullable', 'string', 'max:160'],
            'session_token' => ['nullable', 'string', 'max:128'],
        ];
    }
}
