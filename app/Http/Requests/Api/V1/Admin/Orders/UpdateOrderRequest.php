<?php

namespace App\Http\Requests\Api\V1\Admin\Orders;

use App\Models\Order;
use App\Rules\ProductImagePath;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        $order = $this->route('order');

        return $order instanceof Order && ($this->user()?->can('update', $order) ?? false);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'status' => ['required', 'string', Rule::in(['Packed', 'Dispatched', 'Completed', 'Cancelled', 'Refunded'])],
            'cancel_reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'refund_reason' => ['required_if:status,Refunded', 'nullable', 'string', 'max:500'],
            'dispatch_mode' => ['sometimes', 'nullable', 'string', Rule::in(Order::DISPATCH_MODES)],
            'dispatch_reference' => ['sometimes', 'nullable', 'string', 'max:120'],
            'dispatch_contact' => ['sometimes', 'nullable', 'string', 'max:100'],
            'dispatch_eta' => ['sometimes', 'nullable', 'string', 'max:200'],
            'dispatch_photo' => ['sometimes', 'nullable', 'string', 'max:255', new ProductImagePath],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['cancel_reason', 'refund_reason', 'dispatch_mode', 'dispatch_reference', 'dispatch_contact', 'dispatch_eta', 'dispatch_photo'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field))]);
            }
        }
    }
}
