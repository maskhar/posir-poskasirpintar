<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Ubah informasi outlet. */
class UpdateStoreRequest extends FormRequest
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
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:24'],
        ];
    }
}
