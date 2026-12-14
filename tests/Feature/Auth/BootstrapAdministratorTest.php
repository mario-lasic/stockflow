<?php

namespace Tests\Feature\Auth;

use App\Actions\Auth\BootstrapAdministrator;
use App\Enums\UserRole;
use App\Exceptions\Auth\BootstrapNotAllowedException;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
use Throwable;

class BootstrapAdministratorTest extends TestCase
{
    use RefreshDatabase;

    public function test_bootstrap_creates_first_user_with_hashed_password(): void
    {
        $name = 'StockFlow Administrator';
        $email = 'admin@example.com';
        $password = 'SecureTestPassword123!';

        $action = new BootstrapAdministrator;

        $action->handle($name, $email, $password);

        $this->assertDatabaseHas('users', [
            'name' => $name,
            'email' => $email,
        ]);
        $this->assertDatabaseCount('users', 1);
        $this->assertTrue(Hash::check($password,
            User::query()
                ->sole()->password));
    }

    public function test_bootstrap_is_rejected_when_users_already_exist(): void
    {
        $existingUser =
            User::factory()
                ->create();

        $name = 'Second Administrator';
        $email = 'second@example.com';
        $password = 'SecureTestPassword123!';

        $action = new BootstrapAdministrator;

        try {
            $action->handle($name, $email, $password);

            $this->fail('BootstrapNotAllowedException expected');
        } catch (BootstrapNotAllowedException) {
            // Expected BootstrapNotAllowedException
        }
        $this->assertDatabaseMissing('users', [
            'name' => $name,
            'email' => $email,
        ]);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', [
            'id' => $existingUser->id,
            'name' => $existingUser->name,
            'email' => $existingUser->email,
        ]);
    }

    public function test_bootstrap_assigns_administrator_role(): void
    {
        $name = 'StockFlow Administrator';
        $email = 'admin@example.com';
        $password = 'SecureTestPassword123!';

        $action = new BootstrapAdministrator;

        $user = $action->handle($name, $email, $password);
        $expectedRole = UserRole::Admin;
        $this->assertSame($expectedRole, $user->role);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => $name,
            'email' => $email,
            'role' => $expectedRole->value,
        ]);
    }

    public function test_bootstrap_creates_active_administrator(): void
    {
        $name = 'StockFlow Administrator';
        $email = 'admin@example.com';
        $password = 'SecureTestPassword123!';

        $action = new BootstrapAdministrator;

        $user = $action->handle($name, $email, $password);

        $this->assertSame(true, $user->is_active);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => $name,
            'email' => $email,
            'is_active' => true,
        ]);
    }

    public function test_bootstrap_creates_administrator_with_verified_email(): void
    {
        $this->freezeSecond();

        $name = 'StockFlow Administrator';
        $email = 'admin@example.com';
        $password = 'SecureTestPassword123!';

        $action = new BootstrapAdministrator;

        $user = $action->handle($name, $email, $password);
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertEquals(now(), $user->email_verified_at);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'email' => $email,
            'email_verified_at' => now(),
        ]);
    }

    /**
     * @throws Throwable
     */
    public function test_bootstrap_respects_advisory_lock(): void
    {
        $name = 'StockFlow Administrator';
        $email = 'admin@example.com';
        $password = 'SecureTestPassword123!';

        $action = new BootstrapAdministrator;

        config([
            'database.connections.bootstrap_lock_holder' => DB::connection()
                ->getConfig(),
        ]);

        $lockHolder = DB::connection('bootstrap_lock_holder');

        $this->assertNotSame(
            DB::scalar('SELECT pg_backend_pid()'),
            $lockHolder->scalar('SELECT pg_backend_pid()'),
        );

        $lockHolder->beginTransaction();

        try {
            $lockHolder->select(
                'SELECT pg_advisory_xact_lock(?)',
                [1001],
            );

            DB::statement("SET LOCAL lock_timeout = '500ms'");

            try {
                DB::transaction(function () use ($name, $email, $password, $action) {
                    $action->handle($name, $email, $password);
                });
                $this->fail('Expected QueryException was not thrown.');
            } catch (QueryException $e) {
                $this->assertSame('55P03', (string) $e->getCode());
            }
            $this->assertDatabaseCount('users', 0);
        } finally {
            $lockHolder->rollBack();
            DB::purge('bootstrap_lock_holder');
        }
    }

    public function test_bootstrap_normalizes_administrator_email(): void
    {
        $name = 'StockFlow Administrator';
        $email = ' Admin@Example.com ';
        $password = 'SecureTestPassword123!';
        $expectedEmail = 'admin@example.com';

        $action = new BootstrapAdministrator;
        $user = $action->handle($name, $email, $password);
        $this->assertSame($expectedEmail, $user->email);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'email' => $expectedEmail,
        ]);
    }
}
