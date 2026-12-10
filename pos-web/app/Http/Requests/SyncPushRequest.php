<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Validasi batch push. Catatan: entity/op yang tidak dikenal TIDAK ditolak di
 * sini — biar tiap envelope dapat alasan reject-nya sendiri di PushResult
 * (unknown_entity, dst). Di sini hanya validasi bentuk amplop.
 */
class SyncPushRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'changes' => ['present', 'array'],
            'changes.*.id' => ['required', 'string'],
            'changes.*.entity' => ['required', 'string'],
            'changes.*.entityId' => ['nullable', 'string'],
            // Fail closed: an untagged queue cannot be safely assigned to the
            // currently selected outlet after an account/store transition.
            'changes.*.sourceStoreId' => ['required', 'integer', 'min:1'],
            'changes.*.op' => ['required', 'string', 'in:insert,update,delete'],
            'changes.*.payload' => ['required', 'array'],
            'changes.*.createdAt' => ['nullable', 'integer'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'changes.*.sourceStoreId.required' => 'Perbarui aplikasi POSIR ke versi 0.3.38 atau lebih baru. Antrean lokal tetap tersimpan.',
            'changes.*.sourceStoreId.integer' => 'Asal outlet antrean tidak valid. Antrean belum diubah.',
            'changes.*.sourceStoreId.min' => 'Asal outlet antrean tidak valid. Antrean belum diubah.',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        foreach (array_keys($validator->errors()->toArray()) as $errorKey) {
            if (! preg_match('/^changes\.\d+\.sourceStoreId$/', $errorKey)) {
                continue;
            }

            throw new HttpResponseException(response()->json([
                'code' => 'sync_client_upgrade_required',
                'message' => 'Perbarui aplikasi POSIR ke versi 0.3.38 atau lebih baru untuk menyinkronkan secara aman. Antrean lokal tetap tersimpan dan tidak diterima server.',
                'errors' => $validator->errors(),
            ], 426));
        }

        parent::failedValidation($validator);
    }
}
