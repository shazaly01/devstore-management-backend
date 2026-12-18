<?php

namespace App\Http\Requests\WhatsAppGateway;

use Illuminate\Foundation\Http\FormRequest;

class SendGatewayMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'phone'           => ['required', 'string', 'max:40'],
            'message'         => ['required', 'string', 'max:4096'],
            'reply_to'        => ['nullable', 'string', 'max:120'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
            'simulate_typing' => ['nullable', 'boolean'],
        ];
    }
}
