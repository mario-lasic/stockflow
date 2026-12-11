<?php

namespace Tests\Feature\Auth;

use App\Actions\Users\DeactivateUser;
use App\Actions\Users\ReactivateUser;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LivewireSessionEnforcementTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_session_can_submit_livewire_profile_update(): void
    {
        $user = User::factory()->create([
            'name' => 'Original Name',
            'session_version' => 7,
        ]);

        $snapshot = $this->openProfile($user);

        $this->submitProfileUpdate($snapshot)
            ->assertOk()
            ->assertJsonStructure(['components']);

        $this->assertSame(
            'Updated Name',
            $user->refresh()->name,
        );

        $this->assertAuthenticatedAs($user);
    }

    #[DataProvider('revokedAccountStateProvider')]
    public function test_revoked_session_cannot_submit_previously_opened_livewire_form(
        bool $reactivate,
    ): void {
        $administrator = User::factory()->create([
            'role' => UserRole::Admin,
        ]);

        $user = User::factory()->create([
            'name' => 'Original Name',
            'session_version' => 7,
        ]);

        $snapshot = $this->openProfile($user);

        $originalSessionId = session()->getId();
        $originalCsrfToken = session()->token();

        session()->put('revocation_probe', 'sensitive-data');

        $deactivate = new DeactivateUser;
        $deactivate->handle($administrator, $user);

        if ($reactivate) {
            $action = new ReactivateUser;
            $action->handle($administrator, $user);
        }

        $user->refresh();

        $this->assertSame($reactivate, $user->is_active);
        $this->assertSame(8, $user->session_version);

        $this->submitProfileUpdate($snapshot)
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.')
            ->assertSessionMissing('auth.session_version')
            ->assertSessionMissing('revocation_probe');

        $this->assertGuest();

        $this->assertSame(
            'Original Name',
            $user->refresh()->name,
        );

        $this->assertNotSame(
            $originalSessionId,
            session()->getId(),
        );

        $this->assertNotSame(
            $originalCsrfToken,
            session()->token(),
        );
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function revokedAccountStateProvider(): array
    {
        return [
            'deactivated account' => [false],
            'reactivated account with revoked session' => [true],
        ];
    }

    private function openProfile(User $user): string
    {
        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas(
                'auth.session_version',
                $user->session_version,
            );

        Auth::forgetGuards();

        $response = $this->get(route('profile.edit'));

        $response->assertOk();

        $html = $response->getContent();

        $this->assertIsString($html);

        preg_match_all(
            '/wire:snapshot="([^"]+)"/',
            $html,
            $matches,
        );

        foreach ($matches[1] as $encodedSnapshot) {
            $snapshot = html_entity_decode(
                $encodedSnapshot,
                ENT_QUOTES | ENT_HTML5,
                'UTF-8',
            );

            $data = json_decode(
                $snapshot,
                true,
                512,
                JSON_THROW_ON_ERROR,
            );

            if (isset(
                $data['data']['name'],
                $data['data']['email'],
                $data['data']['current_password'],
            )) {
                return $snapshot;
            }
        }

        $this->fail('Profile component snapshot was not found.');
    }

    private function submitProfileUpdate(string $snapshot): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson(
            Livewire::getUpdateUri(),
            [
                '_token' => session()->token(),
                'components' => [
                    [
                        'snapshot' => $snapshot,
                        'updates' => [
                            'name' => 'Updated Name',
                        ],
                        'calls' => [
                            [
                                'path' => '',
                                'method' => 'updateProfileInformation',
                                'params' => [],
                            ],
                        ],
                    ],
                ],
            ],
            [
                'X-Livewire' => '1',
            ],
        );
    }
}
