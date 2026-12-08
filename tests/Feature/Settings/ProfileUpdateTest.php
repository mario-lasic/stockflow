<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Exceptions\ComponentNotFoundException;
use Livewire\Livewire;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $this->actingAs($user =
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

        $this->actingAs($user);

        $response = Livewire::test('pages::settings.profile')
            ->set('name', 'Test User')
            ->set('email', 'test@example.com')
            ->call('updateProfileInformation');

        $response->assertHasNoErrors();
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

        $this->actingAs($user);

        Livewire::test('pages::settings.profile')
            ->set('name', 'Test User')
            ->set('email', 'Test@Example.com')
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

        $this->actingAs(User::factory()
            ->create());

        Livewire::test('pages::settings.profile')
            ->set('name', 'Test User')
            ->set('email', 'Taken@Example.com')
            ->call('updateProfileInformation')
            ->assertHasErrors(['email']);
    }

    public function test_email_verification_status_is_unchanged_when_email_address_is_unchanged(): void
    {
        $user =
            User::factory()
                ->create();

        $this->actingAs($user);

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
            $this->actingAs($user)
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
        $this->actingAs($user)
            ->get(route('profile.edit'))
            ->assertRedirect(route('verification.notice'));
    }

    public function test_unverified_user_cannot_update_profile_information(
    ): void {
        $user =
            User::factory()
                ->unverified()
                ->create();

        $originalName = $user->name;
        $originalEmail = $user->email;

        $newName = 'Updated User';
        $newEmail = 'updated@example.com';

        $this->actingAs($user);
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
}
