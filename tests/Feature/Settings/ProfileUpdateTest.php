<?php

namespace Tests\Feature\Settings;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Livewire\Exceptions\ComponentNotFoundException;
use Livewire\Livewire;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $this->actingAsWithValidSession($user =
            User::factory()
                ->create());
        $this->get(route('profile.edit'))
            ->assertOk();
    }

    public function test_profile_information_can_be_updated(): void
    {
        $user =
            User::factory()
                ->create();

        $this->actingAsWithValidSession($user);

        $response = Livewire::test('pages::settings.profile')
            ->set('name', 'Test User')
            ->set('email', 'test@example.com')
            ->set('current_password', 'password')
            ->call('updateProfileInformation');

        $response->assertHasNoErrors();
        $response->assertSet('current_password', '');
        $response->assertRedirect(route('verification.notice'));
        $user->refresh();

        $this->assertEquals('Test User', $user->name);
        $this->assertEquals('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_email_is_stored_in_lowercase_so_the_user_can_still_log_in(): void
    {
        $user =
            User::factory()
                ->create();

        $this->actingAsWithValidSession($user);

        Livewire::test('pages::settings.profile')
            ->set('name', 'Test User')
            ->set('email', 'Test@Example.com')
            ->set('current_password', 'password')
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        $this->assertEquals('test@example.com', $user->refresh()->email);

        $this->post(route('logout'));

        $this->post(route('login.store'), [
            'email' => 'Test@Example.com',
            'password' => 'password',
        ]);

        $this->assertAuthenticatedAs($user);
    }

    public function test_email_must_be_unique_regardless_of_case(): void
    {
        User::factory()
            ->create(['email' => 'taken@example.com']);

        $this->actingAsWithValidSession(User::factory()
            ->create());

        Livewire::test('pages::settings.profile')
            ->set('name', 'Test User')
            ->set('email', 'Taken@Example.com')
            ->set('current_password', 'password')
            ->call('updateProfileInformation')
            ->assertHasErrors(['email']);
    }

    public function test_email_verification_status_is_unchanged_when_email_address_is_unchanged(): void
    {
        $user =
            User::factory()
                ->create();

        $this->actingAsWithValidSession($user);

        $response = Livewire::test('pages::settings.profile')
            ->set('name', 'Test User')
            ->set('email', $user->email)
            ->call('updateProfileInformation');

        $response->assertHasNoErrors();

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_profile_does_not_display_account_deletion(): void
    {
        $user =
            User::factory()
                ->create([
                    'email_verified_at' => now(),
                ]);

        $response =
            $this->actingAsWithValidSession($user)
                ->get(route('profile.edit'));

        $response->assertOk();
        $response->assertDontSee('Delete account');
        $response->assertDontSee('delete-user-form');
        $response->assertDontSee('delete-user-modal');
    }

    public function test_account_deletion_form_is_unavailable(): void
    {
        $this->expectException(ComponentNotFoundException::class);

        Livewire::test('pages::settings.delete-user-form');
    }

    public function test_account_deletion_modal_is_unavailable(): void
    {
        $this->expectException(ComponentNotFoundException::class);

        Livewire::test('pages::settings.delete-user-modal');
    }

    public function test_guest_cannot_access_profile(): void
    {
        $this->actingAsGuest()
            ->get(route('profile.edit'))
            ->assertRedirect(route('login'));
    }

    public function test_unverified_user_cannot_access_profile(): void
    {
        $user =
            User::factory()
                ->unverified()
                ->create();
        $this->actingAsWithValidSession($user)
            ->get(route('profile.edit'))
            ->assertRedirect(route('verification.notice'));
    }

    public function test_unverified_user_cannot_update_profile_information(): void
    {
        $user =
            User::factory()
                ->unverified()
                ->create();

        $originalName = $user->name;
        $originalEmail = $user->email;

        $newName = 'Updated User';
        $newEmail = 'updated@example.com';

        $this->actingAsWithValidSession($user);
        $response = Livewire::test('pages::settings.profile')
            ->set('email', $newEmail)
            ->set('name', $newName)
            ->call('updateProfileInformation');

        $response->assertForbidden();
        $this->assertDatabaseHas('users', [
            'email' => $originalEmail,
            'name' => $originalName,
        ]);
        $this->assertDatabaseMissing('users', [
            'email' => $newEmail,
            'name' => $newName,
        ]);
    }

    public function test_email_cannot_be_changed_without_current_password(): void
    {
        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'email_verified_at' => now()->subDays(7),
                ]);

        $originalName = $user->name;
        $originalEmail = $user->email;
        $originalVerifiedAt = $user->email_verified_at;

        $newName = 'Updated Name';
        $newEmail = 'updated@example.com';

        $this->actingAsWithValidSession($user);
        $response = Livewire::test('pages::settings.profile')
            ->set('name', $newName)
            ->set('email', $newEmail)
            ->call('updateProfileInformation');

        $response->assertHasErrors(['current_password']);
        $user->refresh();
        $this->assertSame($originalName, $user->name);
        $this->assertSame($originalEmail, $user->email);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);
    }

    public function test_email_cannot_be_changed_with_incorrect_password(): void
    {
        $currentPassword = 'SecurePassword123!';
        $incorrectPassword = 'IncorrectPassword456!';

        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'password' => Hash::make($currentPassword),
                    'email_verified_at' => now()->subDays(7),
                ]);

        $originalName = $user->name;
        $originalEmail = $user->email;
        $originalVerifiedAt = $user->email_verified_at;
        $originalPasswordHash = $user->password;

        $newName = 'Updated Name';
        $newEmail = 'updated@example.com';

        $this->actingAsWithValidSession($user);
        $response = Livewire::test('pages::settings.profile')
            ->set('name', $newName)
            ->set('email', $newEmail)
            ->set('current_password', $incorrectPassword)
            ->assertSet('current_password', $incorrectPassword)
            ->call('updateProfileInformation');
        $response->assertHasErrors(['current_password']);
        $response->assertSet('current_password', '');
        $user->refresh();
        $this->assertSame($originalName, $user->name);
        $this->assertSame($originalEmail, $user->email);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);
        $this->assertSame($originalPasswordHash, $user->password);
    }

    public function test_equivalent_email_does_not_require_password_or_reverification(): void
    {
        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'email_verified_at' => now()->subDays(7),
                ]);

        $originalEmail = $user->email;
        $originalVerifiedAt = $user->email_verified_at;
        $originalPasswordHash = $user->password;

        $newName = 'Updated Name';
        $submittedEmail = ' Operator@Example.com ';

        $this->actingAsWithValidSession($user);

        $response = Livewire::test('pages::settings.profile')
            ->set('name', $newName)
            ->set('email', $submittedEmail)
            ->call('updateProfileInformation');
        $response->assertSet('email', $originalEmail);
        $response->assertHasNoErrors();
        $response->assertNoRedirect();
        $user->refresh();
        $this->assertSame($newName, $user->name);
        $this->assertSame($originalEmail, $user->email);
        $this->assertEquals($originalVerifiedAt, $user->email_verified_at);
        $this->assertSame($originalPasswordHash, $user->password);
    }

    public function test_password_reset_token_is_invalidated_when_email_is_updated(): void
    {
        $currentPassword = 'SecurePassword123!';

        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                    'password' => Hash::make($currentPassword),
                    'email_verified_at' => now()->subDays(7),
                ]);

        $originalEmail = $user->email;
        $newEmail = 'updated@example.com';

        $broker = Password::broker();
        $token = $broker->createToken($user);

        $this->actingAsWithValidSession($user);
        $this->assertTrue($broker->tokenExists($user, $token));
        $this->assertDatabaseHas('password_reset_tokens', [
            'email' => $user->email,
        ]);

        $response = Livewire::test('pages::settings.profile')
            ->set('email', $newEmail)
            ->set('current_password', $currentPassword)
            ->call('updateProfileInformation');
        $response->assertHasNoErrors();
        $response->assertSet('current_password', '');
        $response->assertRedirect(route('verification.notice'));
        $user->refresh();
        $this->assertSame($newEmail, $user->email);
        $this->assertNull($user->email_verified_at);
        $this->assertDatabaseMissing('password_reset_tokens', [
            'email' => $originalEmail,
        ]);
    }

    public function test_validation_errors_are_cleared_after_successful_profile_update(): void
    {
        $user =
            User::factory()
                ->create([
                    'name' => 'Original Name',
                    'email' => 'operator@example.com',
                ]);

        $newName = 'Updated Name';
        $originalEmail = $user->email;
        $newEmail = 'updated@example.com';

        $this->actingAsWithValidSession($user);
        $component = Livewire::test('pages::settings.profile')
            ->set('name', $newName)
            ->set('email', $newEmail)
            ->call('updateProfileInformation');
        $component->assertHasErrors(['current_password']);
        $component->set('email', $originalEmail)
            ->call('updateProfileInformation');
        $component->assertHasNoErrors();
        $component->assertNoRedirect();
        $user->refresh();
        $this->assertSame($newName, $user->name);
    }

    public function test_last_eligible_administrator_receives_email_validation_error(): void
    {
        $user = User::factory()->create([
            'name' => 'Original Name',
            'email' => 'admin@example.com',
            'role' => UserRole::Admin,
        ]);

        $originalVerifiedAt = $user->email_verified_at;

        $this->actingAsWithValidSession($user);

        Livewire::test('pages::settings.profile')
            ->set('name', 'Updated Name')
            ->set('email', 'updated@example.com')
            ->set('current_password', 'password')
            ->call('updateProfileInformation')
            ->assertHasErrors(['email'])
            ->assertSee(
                'You cannot change your email address because you are the last eligible administrator.',
            )
            ->assertSet('current_password', '')
            ->assertNoRedirect();

        $user->refresh();

        $this->assertSame('Original Name', $user->name);
        $this->assertSame('admin@example.com', $user->email);
        $this->assertEquals(
            $originalVerifiedAt,
            $user->email_verified_at,
        );
        $this->assertTrue($user->isEligibleAdministrator());
    }

    public function test_administrator_can_change_email_when_another_eligible_administrator_exists(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@example.com',
            'role' => UserRole::Admin,
        ]);

        $remainingAdministrator = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $this->actingAsWithValidSession($user);

        Livewire::test('pages::settings.profile')
            ->set('email', 'updated@example.com')
            ->set('current_password', 'password')
            ->call('updateProfileInformation')
            ->assertHasNoErrors()
            ->assertSet('current_password', '')
            ->assertRedirect(route('verification.notice'));

        $user->refresh();

        $this->assertSame('updated@example.com', $user->email);
        $this->assertNull($user->email_verified_at);

        $this->assertTrue(
            $remainingAdministrator->refresh()
                ->isEligibleAdministrator(),
        );
    }

    public function test_continuity_error_is_cleared_after_successful_name_update(): void
    {
        $user = User::factory()->create([
            'name' => 'Original Name',
            'email' => 'admin@example.com',
            'role' => UserRole::Admin,
        ]);

        $this->actingAsWithValidSession($user);

        $component = Livewire::test('pages::settings.profile')
            ->set('email', 'updated@example.com')
            ->set('current_password', 'password')
            ->call('updateProfileInformation')
            ->assertHasErrors(['email']);

        $component
            ->set('email', 'admin@example.com')
            ->set('name', 'Updated Name')
            ->call('updateProfileInformation')
            ->assertHasNoErrors()
            ->assertNoRedirect();

        $user->refresh();

        $this->assertSame('Updated Name', $user->name);
        $this->assertSame('admin@example.com', $user->email);
        $this->assertTrue($user->isEligibleAdministrator());
    }
}
