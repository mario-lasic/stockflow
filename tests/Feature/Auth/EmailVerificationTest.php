<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Laravel\Fortify\Features;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::emailVerification());
    }

    public function test_email_verification_screen_can_be_rendered(): void
    {
        $user =
            User::factory()
                ->unverified()
                ->create();

        $response =
            $this->actingAsWithValidSession($user)
                ->get(route('verification.notice'));

        $response->assertOk();
    }

    public function test_unverified_users_are_redirected_to_the_email_verification_prompt(): void
    {
        $user =
            User::factory()
                ->unverified()
                ->create();

        $response =
            $this->actingAsWithValidSession($user)
                ->get(route('appearance.edit'));

        $response->assertRedirect(route('verification.notice'));
    }

    public function test_email_can_be_verified(): void
    {
        $user =
            User::factory()
                ->unverified()
                ->create();

        Event::fake();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)],
        );

        $response =
            $this->actingAsWithValidSession($user)
                ->get($verificationUrl);

        Event::assertDispatched(Verified::class);

        $this->assertTrue($user->fresh()
            ->hasVerifiedEmail());
        $response->assertRedirect(route('dashboard', absolute: false).'?verified=1');
    }

    public function test_email_is_not_verified_with_invalid_hash(): void
    {
        Event::fake();
        $user =
            User::factory()
                ->unverified()
                ->create();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1('wrong-email')],
        );

        $this->actingAsWithValidSession($user)
            ->get($verificationUrl)
            ->assertForbidden();

        $this->assertFalse($user->fresh()
            ->hasVerifiedEmail());

        Event::assertNotDispatched(Verified::class);
    }

    public function test_already_verified_user_visiting_verification_link_is_redirected_without_firing_event_again(
    ): void {
        $user =
            User::factory()
                ->create([
                    'email_verified_at' => now(),
                ]);

        Event::fake();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)],
        );

        $this->actingAsWithValidSession($user)
            ->get($verificationUrl)
            ->assertRedirect(route('dashboard', absolute: false).'?verified=1');

        $this->assertTrue($user->fresh()
            ->hasVerifiedEmail());
        Event::assertNotDispatched(Verified::class);
    }

    public function test_unverified_user_can_request_verification_link(): void
    {
        Notification::fake();

        $user =
            User::factory()
                ->unverified()
                ->create([
                    'role' => UserRole::Operator,
                    'is_active' => true,
                ]);

        $this->actingAsWithValidSession($user)
            ->post(route('verification.send'))
            ->assertRedirect();
        Notification::assertSentTo($user, VerifyEmail::class);
        Notification::assertCount(1);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_verified_user_does_not_receive_verification_notification(): void
    {
        Notification::fake();

        $user =
            User::factory()
                ->create([
                    'role' => UserRole::Operator,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $originalVerifiedAt = $user->email_verified_at;

        $this->actingAsWithValidSession($user)
            ->post(route('verification.send'))
            ->assertRedirect(route('dashboard'));
        Notification::assertNothingSent();
        $this->assertEquals($originalVerifiedAt, $user->fresh()->email_verified_at);
    }

    public function test_user_can_verify_email_using_received_notification(): void
    {
        Notification::fake();
        Event::fake([Verified::class]);

        $user =
            User::factory()
                ->unverified()
                ->create([
                    'role' => UserRole::Operator,
                    'is_active' => true,
                ]);

        $originalPasswordHash = $user->password;

        $this->actingAsWithValidSession($user);
        $this->get(route('dashboard'))
            ->assertRedirect(route('verification.notice'));
        $this->post(route('verification.send'))
            ->assertRedirect(route('dashboard'));

        $notification = Notification::sent(
            $user,
            VerifyEmail::class,
        )
            ->sole();

        $verificationUrl = $notification->toMail($user)->actionUrl;
        $this->get($verificationUrl)
            ->assertRedirect(route('dashboard'));

        Event::assertDispatched(Verified::class);
        $user->refresh();
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame($originalPasswordHash, $user->password);
        $this->assertSame(UserRole::Operator, $user->role);
        $this->assertTrue($user->is_active);
        $this->get(route('dashboard'))
            ->assertOk();
    }

    public function test_expired_verification_url_is_rejected(): void
    {
        $user =
            User::factory()
                ->unverified()
                ->create();

        Event::fake([Verified::class]);

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1($user->email),
            ],
        );

        $this->travel(61)
            ->minutes();

        $this->actingAsWithValidSession($user)
            ->get($verificationUrl)
            ->assertForbidden();
        $user->refresh();
        $this->assertNull($user->email_verified_at);
        Event::assertNotDispatched(Verified::class);
        $this->travelBack();
    }

    public function test_verification_url_with_invalid_signature_is_rejected(): void
    {
        $user =
            User::factory()
                ->unverified()
                ->create();

        Event::fake([Verified::class]);

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1($user->email),
            ],
        );
        $invalidUrl = preg_replace(
            '/signature=[^&]+/',
            'signature=invalid',
            $verificationUrl,
        );

        $this->actingAsWithValidSession($user)
            ->get($invalidUrl)
            ->assertForbidden();
        $user->refresh();
        $this->assertNull($user->email_verified_at);
        Event::assertNotDispatched(Verified::class);
    }

    public function test_user_cannot_verify_another_users_email(): void
    {
        $firstUser =
            User::factory()
                ->unverified()
                ->create();
        $secondUser =
            User::factory()
                ->unverified()
                ->create();

        Event::fake([Verified::class]);

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $firstUser->id,
                'hash' => sha1($firstUser->email),
            ],
        );
        $this->actingAsWithValidSession($secondUser)
            ->get($verificationUrl)
            ->assertForbidden();
        $firstUser->refresh();
        $secondUser->refresh();
        $this->assertNull($firstUser->email_verified_at);
        $this->assertNull($secondUser->email_verified_at);
        Event::assertNotDispatched(Verified::class);
    }

    public function test_guest_cannot_verify_email(): void
    {
        Event::fake([Verified::class]);

        $user =
            User::factory()
                ->unverified()
                ->create();
        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1($user->email),
            ],
        );
        $this->actingAsGuest()
            ->get($verificationUrl)
            ->assertRedirect(route('login'));
        $user->refresh();
        $this->assertNull($user->email_verified_at);
        Event::assertNotDispatched(Verified::class);
        $this->assertGuest();
    }

    public function test_verification_notification_requests_are_throttled(): void
    {
        Notification::fake();

        $user =
            User::factory()
                ->unverified()
                ->create([
                    'role' => UserRole::Operator,
                    'is_active' => true,
                ]);

        $this->actingAsWithValidSession($user);

        for ($i = 0; $i < 6; $i++) {
            $this->post(route('verification.send'))
                ->assertRedirect();
        }

        $this->post(route('verification.send'))
            ->assertTooManyRequests();

        Notification::assertSentToTimes($user, VerifyEmail::class, 6);

        $this->travel(61)
            ->seconds();
        $this->post(route('verification.send'))
            ->assertRedirect();

        Notification::assertSentToTimes($user, VerifyEmail::class, 7);

        $this->assertNull($user->fresh()->email_verified_at);
        $this->travelBack();
    }
}
