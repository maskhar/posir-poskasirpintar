<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Receipt and static QRIS configuration isolated by store. */
class StorePosSettings extends Model
{
    protected $primaryKey = 'store_id';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = ['store_id', 'receipt_settings', 'qris_payload', 'qris_image_path', 'receipt_logo_path'];

    protected function casts(): array
    {
        return ['receipt_settings' => 'array'];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** @return array<string,bool|string> */
    public static function defaultReceiptSettings(): array
    {
        return [
            'show_store_address' => true,
            'show_store_name' => true,
            'show_store_phone' => true,
            'show_cashier_name' => true,
            'show_customer_name' => true,
            'show_payment_method' => true,
            'show_discount' => true,
            'show_tax' => true,
            'compact' => false,
            'one_line' => false,
            'header_text' => '',
            'footer_text' => '',
        ];
    }
}
