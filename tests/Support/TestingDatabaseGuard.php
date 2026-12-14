<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class TestingDatabaseGuard
{
    public static function ensureSafe(): void
    {
        if (! app()->environment('testing')) {
            throw new RuntimeException(
                'Tests must run in the testing environment.',
            );
        }

        if (config('database.default') !== 'pgsql') {
            throw new RuntimeException(
                'Tests must use the PostgreSQL connection.',
            );
        }

        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException(
                'Tests must use the PostgreSQL driver.',
            );
        }

        $databaseName = DB::connection()->getDatabaseName();

        if ($databaseName !== 'stockflow_test') {
            throw new RuntimeException(
                "Unsafe testing database '$databaseName'. Expected 'stockflow_test'.",
            );
        }

        $databaseUser = DB::connection()->getConfig('username');

        if ($databaseUser !== 'stockflow_test') {
            throw new RuntimeException(
                "Unsafe database user '$databaseUser'. Expected 'stockflow_test'.",
            );
        }

        $identity = DB::selectOne(
            'SELECT current_database() AS db_name, current_user AS db_user',
            useReadPdo: false,
        );

        if ($identity === null) {
            throw new RuntimeException(
                'Failed to retrieve database identity.',
            );
        }

        if ($identity->db_name !== 'stockflow_test') {
            throw new RuntimeException(
                "Unsafe testing database '{$identity->db_name}'. Expected 'stockflow_test'.",
            );
        }

        if ($identity->db_user !== 'stockflow_test') {
            throw new RuntimeException(
                "Unsafe database user '{$identity->db_user}'. Expected 'stockflow_test'.",
            );
        }
    }
}
