<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Features;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function refreshApplication(): void
    {
        parent::refreshApplication();
        $this->ensureSafeTestingDatabase();
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }

    private function ensureSafeTestingDatabase(): void
    {
        if (! $this->app->environment('testing')) {
            throw new RuntimeException('Tests must run in the testing environment.');
        }

        if (config('database.default') !== 'pgsql') {
            throw new RuntimeException('Tests must use the PostgreSQL connection.');
        }

        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException(
                'Tests must use the PostgreSQL driver.'
            );
        }

        $databaseName = DB::connection()
            ->getDatabaseName();

        if ($databaseName !== 'stockflow_test') {
            throw new RuntimeException(
                "Unsafe testing database '$databaseName'. Expected 'stockflow_test'."
            );
        }

        $databaseUser = DB::connection()
            ->getConfig('username');

        if ($databaseUser !== 'stockflow_test') {
            throw new RuntimeException(
                "Unsafe database user '$databaseUser'. Expected 'stockflow_test'."
            );
        }

        $identity = DB::selectOne('SELECT current_database() AS db_name, current_user AS db_user', useReadPdo: false);

        if ($identity === null) {
            throw new RuntimeException('Failed to retrieve database identity.');
        }

        if ($identity->db_name !== 'stockflow_test') {
            throw new RuntimeException(
                "Unsafe testing database '{$identity->db_name}'. Expected 'stockflow_test'."
            );
        }

        if ($identity->db_user !== 'stockflow_test') {
            throw new RuntimeException(
                "Unsafe database user '{$identity->db_user}'. Expected 'stockflow_test'."
            );
        }
    }

    protected function actingAsWithValidSession(User $user): static
    {
        $this->actingAs($user, 'web');

        return $this->withSession([
            'auth.session_version' => $user->session_version,
        ]);
    }
}
