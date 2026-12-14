<?php

namespace Tests\Feature\Users;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserEmailPersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_canonical_email_is_accepted(): void
    {
        $email = 'admin@example.com';
        $data = [
            'name' => 'StockFlow User',
            'email' => $email,
            'password' => Hash::make('SecureTestPassword123!'),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        DB::table('users')->insert($data);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', ['email' => $email]);
    }

    public function test_uppercase_email_is_rejected(): void
    {
        $email = 'Admin@Example.com';
        $data = [
            'name' => 'StockFlow User',
            'email' => $email,
            'password' => Hash::make('SecureTestPassword123!'),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        try {
            DB::transaction(function () use ($data) {
                DB::table('users')
                    ->insert($data);
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', (string) $exception->getCode());
        }
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseMissing('users', ['email' => $email]);
    }

    public function test_email_with_surrounding_spaces_is_rejected(): void
    {
        $email = ' admin@example.com ';
        $data = [
            'name' => 'StockFlow User',
            'email' => $email,
            'password' => Hash::make('SecureTestPassword123!'),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        try {
            DB::transaction(function () use ($data) {
                DB::table('users')
                    ->insert($data);
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', (string) $exception->getCode());
        }
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseMissing('users', ['email' => $email]);
    }

    public function test_email_with_surrounding_tabs_is_rejected(): void
    {
        $email = "\tadmin@example.com\t";
        $data = [
            'name' => 'StockFlow User',
            'email' => $email,
            'password' => Hash::make('SecureTestPassword123!'),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        try {
            DB::transaction(function () use ($data) {
                DB::table('users')
                    ->insert($data);
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', (string) $exception->getCode());
        }
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseMissing('users', ['email' => $email]);
    }

    public function test_lowercase_unicode_email_is_accepted(): void
    {
        $email = 'čćžšđ@example.com';
        $data = [
            'name' => 'StockFlow User',
            'email' => $email,
            'password' => Hash::make('SecureTestPassword123!'),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        DB::table('users')->insert($data);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', ['email' => $email]);
    }

    public function test_uppercase_unicode_email_is_rejected(): void
    {
        $email = 'ČĆŽŠĐ@example.com';
        $data = [
            'name' => 'StockFlow User',
            'email' => $email,
            'password' => Hash::make('SecureTestPassword123!'),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        try {
            DB::transaction(function () use ($data) {
                DB::table('users')
                    ->insert($data);
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', (string) $exception->getCode());
        }
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseMissing('users', ['email' => $email]);
    }
}
