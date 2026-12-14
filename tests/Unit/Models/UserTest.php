<?php

namespace Tests\Unit\Models;

use App\Enums\UserRole;
use App\Models\User;
use Tests\TestCase;

class UserTest extends TestCase
{
    public function test_new_user_has_default_role_and_activity_status(): void
    {
        $user = new User;
        $this->assertSame(UserRole::Operator, $user->role);
        $this->assertTrue($user->is_active);
    }
}
