<?php

namespace App\Support;

use App\Models\StorePosSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class StorePosSettingsData
{
    /** @return array<string,mixed> */
    public function payload(StorePosSettings $settings): array
    {
        $version = $settings->updated_at?->getTimestamp() ?? 0;

        return [
            'receipt_settings' => $this->normalizeReceiptSettings($settings->receipt_settings),
            'qris_payload' => $settings->qris_payload,
            'qris_image_url' => $settings->qris_image_path
                ? Storage::disk((string) config('sync.media_disk', 'public'))->url($settings->qris_image_path).'?v='.$version
                : null,
            'receipt_logo_url' => $settings->receipt_logo_path
                ? Storage::disk((string) config('sync.media_disk', 'public'))->url($settings->receipt_logo_path).'?v='.$version
                : null,
        ];
    }

    /** @param array<string,mixed> $input */
    public function save(
        StorePosSettings $settings,
        array $input,
        ?UploadedFile $image = null,
        ?UploadedFile $receiptLogo = null,
    ): StorePosSettings
    {
        if (array_key_exists('receipt_settings', $input)) {
            $settings->receipt_settings = $this->normalizeReceiptSettings($input['receipt_settings'] ?? []);
        } elseif ($settings->receipt_settings === null) {
            $settings->receipt_settings = StorePosSettings::defaultReceiptSettings();
        }

        if (array_key_exists('qris_payload', $input)) {
            $settings->qris_payload = $input['qris_payload'] ?: null;
        }

        $diskName = (string) config('sync.media_disk', 'public');
        $disk = Storage::disk($diskName);
        $oldPaths = [
            'qris' => $settings->qris_image_path,
            'receipt_logo' => $settings->receipt_logo_path,
        ];
        $newPaths = [];

        try {
            if (in_array($input['remove_qris_image'] ?? false, [true, 1, '1'], true)) {
                $settings->qris_image_path = null;
            } elseif ($image) {
                $path = $image->storeAs(
                    "media/stores/{$settings->store_id}/qris",
                    Str::uuid().'.'.$image->guessExtension(),
                    $diskName,
                );
                if (! is_string($path) || $path === '') {
                    throw new \RuntimeException('Gagal menyimpan gambar QRIS.');
                }
                $newPaths[] = $path;
                $settings->qris_image_path = $path;
            }

            if (in_array($input['remove_receipt_logo'] ?? false, [true, 1, '1'], true)) {
                $settings->receipt_logo_path = null;
            } elseif ($receiptLogo) {
                $path = $receiptLogo->storeAs(
                    "media/stores/{$settings->store_id}/receipt-logo",
                    Str::uuid().'.'.$receiptLogo->guessExtension(),
                    $diskName,
                );
                if (! is_string($path) || $path === '') {
                    throw new \RuntimeException('Gagal menyimpan logo struk.');
                }
                $newPaths[] = $path;
                $settings->receipt_logo_path = $path;
            }

            $settings->save();
        } catch (\Throwable $exception) {
            // Keep previous files available when storage or database persistence fails.
            foreach ($newPaths as $path) {
                try {
                    $disk->delete($path);
                } catch (\Throwable) {
                    // Cleanup failure must not hide the original save error.
                }
            }

            throw $exception;
        }

        // The DB now points at the new state. Remove superseded files only after
        // persistence succeeds; deletion failure leaves a harmless orphan, not a
        // broken reference from the outlet settings.
        foreach ($oldPaths as $key => $oldPath) {
            $currentPath = $key === 'qris' ? $settings->qris_image_path : $settings->receipt_logo_path;
            if ($oldPath && $oldPath !== $currentPath) {
                try {
                    $disk->delete($oldPath);
                } catch (\Throwable) {
                    // Do not report a successful DB save as failed due to cleanup.
                }
            }
        }

        return $settings->refresh();
    }

    /** @param array<string,mixed>|null $settings
     *  @return array<string,bool|string>
     */
    private function normalizeReceiptSettings(?array $settings): array
    {
        $defaults = StorePosSettings::defaultReceiptSettings();
        $normalized = array_replace($defaults, $settings ?? []);
        foreach ([
            'show_store_address', 'show_store_name', 'show_store_phone',
            'show_cashier_name', 'show_customer_name', 'show_payment_method',
            'show_discount', 'show_tax', 'compact', 'one_line',
        ] as $key) {
            $value = $normalized[$key] ?? null;
            if (! is_bool($value)) {
                $normalized[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
                    ?? $defaults[$key];
            }
        }

        return $normalized;
    }
}
