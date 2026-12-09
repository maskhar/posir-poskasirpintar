<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Buat outlet baru. */
class StoreStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:24'],
        ];
    }
}
