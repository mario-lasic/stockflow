<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_registration_page(): void
    {
        $response = $this->get('/register');
        $response->assertNotFound();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_guest_cannot_register(): void
    {
        $payload = [
            'name' => 'Unauthorized User',
            'email' => 'unauthorized@example.com',
            'password' => 'SecureTestPassword123!',
            'password_confirmation' => 'SecureTestPassword123!',
        ];
        $response = $this->post('/register', $payload);
        $response->assertNotFound();
        $this->assertDatabaseCount('users', 0);

    }
}
