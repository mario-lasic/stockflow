<?php

namespace App\Support\Locks;

use Illuminate\Support\Facades\DB;

class AdministratorContinuityLock
{
    private const int LOCK_KEY = 1001;

    public static function acquire(): void
    {
        DB::statement('SELECT pg_advisory_xact_lock(?)', [self::LOCK_KEY]);
    }
}
