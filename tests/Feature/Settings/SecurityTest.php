<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
    }

    public function test_security_settings_page_can_be_rendered(): void
    {
        $user =
            User::factory()
                ->create();

        $response = $this->actingAsWithValidSession($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'));

        $response->assertOk();
    }

    public function test_security_settings_page_requires_password_confirmation_when_enabled(): void
    {
        $user =
            User::factory()
                ->create();

        $response = $this->actingAsWithValidSession($user)
            ->get(route('security.edit'));

        $response->assertRedirect(route('password.confirm'));
    }

    public function test_security_settings_page_renders_without_two_factor_when_feature_is_disabled(): void
    {
        config(['fortify.features' => []]);

        $user =
            User::factory()
                ->create();

        $this->actingAsWithValidSession($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertOk()
            ->assertSee('Update password')
            ->assertDontSee('Manage your passkeys for passwordless sign-in')
            ->assertDontSee('Add a passkey to sign in without a password')
            ->assertDontSee('Two-factor authentication');
    }

    public function test_password_can_be_updated(): void
    {
        $user =
            User::factory()
                ->create([
                    'password' => Hash::make('password'),
                ]);

        $this->actingAsWithValidSession($user);

        $response = Livewire::test('pages::settings.security')
            ->set('current_password', 'password')
            ->set('password', 'new-password')
            ->set('password_confirmation', 'new-password')
            ->call('updatePassword')
            ->assertSet('current_password', '')
            ->assertSet('password', '')
            ->assertSet('password_confirmation', '');

        $response->assertHasNoErrors();

        $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
    }

    public function test_correct_password_must_be_provided_to_update_password(): void
    {
        $user =
            User::factory()
                ->create([
                    'password' => Hash::make('password'),
                ]);

        $this->actingAsWithValidSession($user);

        $response = Livewire::test('pages::settings.security')
            ->set('current_password', 'wrong-password')
            ->set('password', 'new-password')
            ->set('password_confirmation', 'new-password')
            ->call('updatePassword')
            ->assertSet('current_password', '')
            ->assertSet('password', '')
            ->assertSet('password_confirmation', '');

        $response->assertHasErrors(['current_password']);
    }

    public function test_password_update_invalidates_existing_reset_token(): void
    {
        $currentPassword = 'CurrentPassword123!';
        $newPassword = 'NewSecurePassword456!';

        $user =
            User::factory()
                ->create([
                    'password' => Hash::make($currentPassword),
                    'email_verified_at' => now(),
                ]);

        $broker = Password::broker();
        $token = $broker->createToken($user);
        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);
        $this->actingAsWithValidSession($user);

        $response =
            Livewire::test('pages::settings.security')
                ->set('current_password', $currentPassword)
                ->set('password', $newPassword)
                ->set('password_confirmation', $newPassword)
                ->call('updatePassword');
        $response->assertHasNoErrors();
        $user->refresh();
        $this->assertTrue(Hash::check($newPassword, $user->password));
        $this->assertFalse($broker->tokenExists($user, $token));
        $this->assertDatabaseMissing('password_reset_tokens', [
            'email' => $user->email,
        ]);
    }

    public function test_unverified_user_cannot_update_password_through_livewire(): void
    {
        $currentPassword = 'CurrentPassword123!';
        $newPassword = 'NewSecurePassword456!';

        $user = User::factory()
            ->unverified()
            ->create([
                'password' => Hash::make($currentPassword),
            ]);

        $originalPasswordHash = $user->password;

        $broker = Password::broker();
        $token = $broker->createToken($user);

        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);
        $this->actingAsWithValidSession($user);

        Livewire::test('pages::settings.security')
            ->set('current_password', $currentPassword)
            ->set('password', $newPassword)
            ->set('password_confirmation', $newPassword)
            ->call('updatePassword')
            ->assertForbidden();

        $user->refresh();
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertTrue(Hash::check($currentPassword, $user->password));
        $this->assertFalse(Hash::check($newPassword, $user->password));
        $this->assertNull($user->email_verified_at);
        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);
    }

    public function test_password_update_clears_previous_validation_errors(): void
    {
        $currentPassword = 'CurrentPassword123!';
        $newPassword = 'NewSecurePassword456!';

        $user =
            User::factory()
                ->create([
                    'password' => Hash::make($currentPassword),
                ]);

        $originalPasswordHash = $user->password;

        $this->actingAsWithValidSession($user);

        $component =
            Livewire::test('pages::settings.security')
                ->set('current_password', 'InvalidPassword')
                ->set('password', $newPassword)
                ->set('password_confirmation', $newPassword)
                ->call('updatePassword');
        $component->assertHasErrors(['current_password']);
        $user->refresh();
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertTrue(Hash::check($currentPassword, $user->password));

        $component->set('current_password', $currentPassword)
            ->set('password', $newPassword)
            ->set('password_confirmation', $newPassword)
            ->call('updatePassword');
        $component->assertHasNoErrors();
        $component->assertSet('current_password', '')
            ->assertSet('password', '')
            ->assertSet('password_confirmation', '');
        $user->refresh();
        $this->assertTrue(Hash::check($newPassword, $user->password));
    }

    public function test_guest_cannot_access_security_settings(): void
    {
        $this->actingAsGuest()
            ->get(route('security.edit'))
            ->assertRedirect(route('login'));
    }

    public function test_unverified_user_cannot_access_security_settings(): void
    {
        $user =
            User::factory()
                ->unverified()
                ->create();
        $this->actingAsWithValidSession($user)
            ->withSession([
                'auth.password_confirmed_at' => time(),
            ]);
        $this->get(route('security.edit'))
            ->assertRedirect(route('verification.notice'));
    }
}
