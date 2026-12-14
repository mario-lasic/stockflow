<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BootstrapAdministratorCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_creates_initial_administrator(): void
    {
        $name = 'StockFlow Administrator';
        $email = 'admin@example.com';
        $password = 'SecureTestPassword123!';

        $this->expectOutputString('');
        $this->artisan('stockflow:bootstrap-admin')
            ->expectsQuestion('Administrator name:', $name)
            ->expectsQuestion('Administrator email:', $email)
            ->expectsQuestion('Password:', $password)
            ->expectsQuestion('Confirm password:', $password)
            ->expectsOutput('Administrator created successfully.')
            ->doesntExpectOutputToContain($password)
            ->assertSuccessful();

        $user =
            User::where('email', $email)
                ->first();
        $this->assertNotNull($user);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', [
            'name' => $name,
            'email' => $email,
        ]);
        $this->assertSame(UserRole::Admin, $user->role);
        $this->assertTrue($user->is_active);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Hash::check($password, $user->password));
    }

    public function test_command_rejects_bootstrap_when_users_exist(): void
    {
        $existingUser =
            User::factory()
                ->create();

        $name = 'StockFlow Administrator';
        $email = 'admin@example.com';
        $password = 'SecureTestPassword123!';

        $this->artisan('stockflow:bootstrap-admin')
            ->expectsQuestion('Administrator name:', $name)
            ->expectsQuestion('Administrator email:', $email)
            ->expectsQuestion('Password:', $password)
            ->expectsQuestion('Confirm password:', $password)
            ->expectsOutput('Bootstrap is not allowed when user accounts already exist.')
            ->assertExitCode(1);

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', [
            'id' => $existingUser->id,
            'name' => $existingUser->name,
            'email' => $existingUser->email,
        ]);
        $this->assertDatabaseMissing('users', [
            'email' => $email,
        ]);
    }

    public function test_command_rejects_empty_name(): void
    {
        $this->artisan('stockflow:bootstrap-admin')
            ->expectsQuestion('Administrator name:', '')
            ->expectsQuestion('Administrator email:', 'admin@example.com')
            ->expectsQuestion('Password:', 'SecureTestPassword123!')
            ->expectsQuestion('Confirm password:', 'SecureTestPassword123!')
            ->expectsOutput('Administrator data is invalid.')
            ->assertExitCode(1);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_command_rejects_invalid_email(): void
    {
        $this->artisan('stockflow:bootstrap-admin')
            ->expectsQuestion('Administrator name:', 'StockFlow Administrator')
            ->expectsQuestion('Administrator email:', 'invalid-email')
            ->expectsQuestion('Password:', 'SecureTestPassword123!')
            ->expectsQuestion('Confirm password:', 'SecureTestPassword123!')
            ->expectsOutput('Administrator data is invalid.')
            ->assertExitCode(1);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_command_rejects_weak_password(): void
    {
        $this->artisan('stockflow:bootstrap-admin')
            ->expectsQuestion('Administrator name:', 'StockFlow Administrator')
            ->expectsQuestion('Administrator email:', 'admin@example.com')
            ->expectsQuestion('Password:', '123')
            ->expectsQuestion('Confirm password:', '123')
            ->expectsOutput('Administrator data is invalid.')
            ->assertExitCode(1);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_command_rejects_mismatched_passwords(): void
    {
        $this->artisan('stockflow:bootstrap-admin')
            ->expectsQuestion('Administrator name:', 'StockFlow Administrator')
            ->expectsQuestion('Administrator email:', 'admin@example.com')
            ->expectsQuestion('Password:', 'SecureTestPassword123!')
            ->expectsQuestion('Confirm password:', 'DifferentPassword123!')
            ->expectsOutput('Administrator data is invalid.')
            ->assertExitCode(1);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_command_rejects_missing_password(): void
    {
        $this->artisan('stockflow:bootstrap-admin')
            ->expectsQuestion('Administrator name:', 'StockFlow Administrator')
            ->expectsQuestion('Administrator email:', 'admin@example.com')
            ->expectsQuestion('Password:', '')
            ->expectsQuestion('Confirm password:', '')
            ->expectsOutput('Administrator data is invalid.')
            ->assertExitCode(1);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_command_rejects_null_password(): void
    {
        $this->artisan('stockflow:bootstrap-admin')
            ->expectsQuestion('Administrator name:', 'StockFlow Administrator')
            ->expectsQuestion('Administrator email:', 'admin@example.com')
            ->expectsQuestion('Password:', null)
            ->expectsQuestion('Confirm password:', null)
            ->expectsOutput('Administrator data is invalid.')
            ->assertExitCode(1);
    }

    public function test_command_accepts_and_normalizes_email(): void
    {
        $name = 'StockFlow Administrator';
        $email = ' Admin@example.com';
        $expectedEmail = 'admin@example.com';
        $password = 'SecureTestPassword123!';

        $this->expectOutputString('');
        $this->artisan('stockflow:bootstrap-admin')
            ->expectsQuestion('Administrator name:', $name)
            ->expectsQuestion('Administrator email:', $email)
            ->expectsQuestion('Password:', $password)
            ->expectsQuestion('Confirm password:', $password)
            ->expectsOutput('Administrator created successfully.')
            ->doesntExpectOutputToContain($password)
            ->assertSuccessful();

        $user =
            User::where('email', $expectedEmail)
                ->first();
        $this->assertNotNull($user);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', [
            'name' => $name,
            'email' => $expectedEmail,
        ]);
        $this->assertSame(UserRole::Admin, $user->role);
        $this->assertSame($expectedEmail, $user->email);
        $this->assertTrue($user->is_active);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Hash::check($password, $user->password));
    }

    public function test_command_rejects_missing_email(): void
    {
        $name = 'StockFlow Administrator';
        $password = 'SecureTestPassword123!';

        $this->expectOutputString('');
        $this->artisan('stockflow:bootstrap-admin')
            ->expectsQuestion('Administrator name:', $name)
            ->expectsQuestion('Administrator email:', null)
            ->expectsQuestion('Password:', $password)
            ->expectsQuestion('Confirm password:', $password)
            ->expectsOutput('Administrator data is invalid.')
            ->assertExitCode(1);

        $this->assertDatabaseCount('users', 0);
    }
}
