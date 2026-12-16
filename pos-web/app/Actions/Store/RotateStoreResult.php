<?php

namespace App\Actions\Store;

use App\Models\Store;
use App\Models\StoreLifecyclePurge;

final readonly class RotateStoreResult
{
    /** @param array<string, int> $counts */
    public function __construct(
        public ?Store $replacementStore,
        public array $counts,
        public StoreLifecyclePurge $purge,
    ) {}
}
