<?php

namespace App\Http\Requests\Web;

use Illuminate\Foundation\Http\FormRequest;

class StoreSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:24'],
            'attendance_latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:attendance_longitude'],
            'attendance_longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:attendance_latitude'],
            'attendance_radius_m' => ['sometimes', 'integer', 'between:25,5000'],
        ];
    }

    /** @return array<string,string> */
    public function attributes(): array
    {
        return [
            'name' => 'nama toko', 'address' => 'alamat outlet', 'phone' => 'nomor telepon outlet',
            'attendance_latitude' => 'latitude lokasi absensi',
            'attendance_longitude' => 'longitude lokasi absensi',
            'attendance_radius_m' => 'radius absensi',
        ];
    }
}
