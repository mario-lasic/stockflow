<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserRolePersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_defaults_user_role_to_operator(): void
    {
        $attributes = [
            'name' => 'Warehouse Employee',
            'email' => 'employee@example.com',
            'password' => Hash::make('SecureTestPassword123!'),
        ];

        $id =
            DB::table('users')
                ->insertGetId($attributes);

        $this->assertDatabaseHas('users', [
            'id' => $id,
            'name' => $attributes['name'],
            'email' => $attributes['email'],
            'role' => UserRole::Operator->value,
        ]);
    }

    public function test_database_defaults_user_activity_to_active(): void
    {
        $attributes = [
            'name' => 'Warehouse Employee',
            'email' => 'employee@example.com',
            'password' => Hash::make('SecureTestPassword123!'),
        ];

        $id =
            DB::table('users')
                ->insertGetId($attributes);

        $this->assertDatabaseHas('users', [
            'id' => $id,
            'name' => $attributes['name'],
            'email' => $attributes['email'],
            'role' => UserRole::Operator->value,
            'is_active' => true,
        ]);
    }

    public static function validRoles(): array
    {
        return [
            'administrator' => [UserRole::Admin],
            'manager' => [UserRole::Manager],
            'operator' => [UserRole::Operator],
        ];
    }

    #[DataProvider('validRoles')]
    public function test_database_accepts_valid_user_roles(
        UserRole $role,
    ): void {
        $attributes = [
            'name' => 'Warehouse Employee',
            'email' => 'employee@example.com',
            'password' => Hash::make('SecureTestPassword123!'),
            'role' => $role->value,
        ];

        $id =
            DB::table('users')
                ->insertGetId($attributes);

        $this->assertDatabaseHas('users', [
            'id' => $id,
            'name' => $attributes['name'],
            'email' => $attributes['email'],
            'role' => $role->value,
        ]);
    }

    public function test_database_rejects_invalid_user_role(): void
    {
        $attributes = [
            'name' => 'Warehouse Employee',
            'email' => 'employee@example.com',
            'password' => Hash::make('SecureTestPassword123!'),
            'role' => 'superadmin',
        ];

        try {
            DB::transaction(function () use ($attributes) {
                DB::table('users')
                    ->insert($attributes);
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', (string) $exception->getCode());
        }

        $this->assertDatabaseMissing('users', [
            'email' => $attributes['email'],
        ]);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_database_rejects_null_user_role(): void
    {
        $attributes = [
            'name' => 'Warehouse Employee',
            'email' => 'employee@example.com',
            'password' => Hash::make('SecureTestPassword123!'),
            'role' => null,
        ];

        try {
            DB::transaction(function () use ($attributes) {
                DB::table('users')
                    ->insert($attributes);
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame('23502', (string) $exception->getCode());
        }

        $this->assertDatabaseMissing('users', [
            'email' => $attributes['email'],
        ]);
        $this->assertDatabaseCount('users', 0);
    }
}
