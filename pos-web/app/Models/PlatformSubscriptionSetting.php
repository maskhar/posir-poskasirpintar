<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformSubscriptionSetting extends Model
{
    protected $fillable = ['annual_price'];

    protected function casts(): array
    {
        return ['annual_price' => 'integer'];
    }

    public static function current(): self
    {
        return static::query()->find(1) ?? static::query()->forceCreate(['id' => 1, 'annual_price' => 99000]);
    }
}
