<?php

namespace Tests\Feature\Users;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SessionVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_user_has_initial_session_version(): void
    {
        $user = User::factory()->create();

        $this->assertSame(
            1,
            $user->refresh()->session_version,
        );
    }

    public function test_database_provides_default_session_version(): void
    {
        $attributes = User::factory()->raw();

        $userId = DB::table('users')
            ->insertGetId($attributes);

        $this->assertDatabaseHas('users', [
            'id' => $userId,
            'session_version' => 1,
        ]);
    }

    public function test_session_version_can_be_persisted(): void
    {
        $user = User::factory()->create([
            'session_version' => 7,
        ]);

        $this->assertSame(
            7,
            $user->refresh()->session_version,
        );
    }

    public function test_unsaved_user_has_initial_session_version(): void
    {
        $user = new User;

        $this->assertSame(1, $user->session_version);
    }
}
