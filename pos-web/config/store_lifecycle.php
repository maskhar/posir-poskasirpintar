<?php

return [
    // Explicit operator opt-in after verifying an external backup of SQLite and storage.
    // A supplied backup reference is an attestation, not automatic backup verification.
    'destructive_enabled' => env('STORE_DESTRUCTIVE_ACTIONS_ENABLED', false),
];
