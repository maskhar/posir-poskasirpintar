<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ModifierGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('catalog.manage') ?? false;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'sort_order' => ['sometimes', 'integer', 'min:-9999', 'max:9999'],
            'active' => ['sometimes', 'boolean'],
            'options' => ['required', 'array', 'min:1', 'max:50'],
            'options.*.id' => ['nullable', 'uuid', 'distinct:strict'],
            'options.*.name' => ['required', 'string', 'max:120'],
            'options.*.price_delta' => ['required', 'integer', 'min:0', 'max:999999999'],
            'options.*.sort_order' => ['sometimes', 'integer', 'min:-9999', 'max:9999'],
            'options.*.active' => ['sometimes', 'boolean'],
        ];
    }
}
