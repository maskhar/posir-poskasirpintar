<?php

namespace App\Models;

use App\Models\Scopes\StoreScope;
use App\Observers\SyncObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[ScopedBy([StoreScope::class])]
#[ObservedBy([SyncObserver::class])]
class ModifierGroup extends SyncModel
{
    protected function casts(): array
    {
        return array_merge(parent::casts(), ['active' => 'boolean', 'sort_order' => 'integer']);
    }

    public function options(): HasMany
    {
        return $this->hasMany(ModifierOption::class, 'group_id');
    }
}
