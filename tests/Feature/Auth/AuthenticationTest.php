<?php

namespace Tests\Feature\Auth;

use App\Actions\Auth\BootstrapAdministrator;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get(route('login'));

        $response->assertOk();
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create();

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticated();
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $response->assertSessionHasErrorsIn('email');

        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAsWithValidSession($user)->post(route('logout'));

        $response->assertRedirect(route('home'));

        $this->assertGuest();
    }

    public function test_bootstrapped_administrator_can_login_access_dashboard_and_logout(): void
    {
        $name = 'StockFlow Administrator';
        $email = 'admin@example.com';
        $password = 'SecureTestPassword123!';

        $administrator = app(BootstrapAdministrator::class)->handle(
            $name,
            $email,
            $password,
        );

        $response = $this->post(route('login.store'), [
            'email' => $administrator->email,
            'password' => $password,
        ]);
        $this->assertAuthenticatedAs($administrator);
        $response->assertRedirect(route('dashboard', absolute: false));
        $response = $this->get(route('dashboard', absolute: false));
        $response->assertOk();
        $this->post(route('logout'));
        $this->assertGuest();
        $response = $this->get(route('dashboard', absolute: false));
        $response->assertRedirect(route('login', absolute: false));
    }

    public function test_user_can_login_regardless_of_email_case(): void
    {
        $name = 'StockFlow Administrator';
        $email = 'Admin@Example.com';
        $password = 'SecureTestPassword123!';

        $administrator = app(BootstrapAdministrator::class)->handle(
            $name,
            $email,
            $password,
        );
        $response = $this->post(route('login.store'), [
            'email' => $administrator->email,
            'password' => $password,
        ]);
        $response->assertRedirect(route('dashboard', absolute: false));
    }
}
