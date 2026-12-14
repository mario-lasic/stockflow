<?php

namespace Tests\Feature\Users;

use App\Enums\UserRole;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_manage_access_from_directory(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $target = User::factory()->create();
        $this->actingAsWithValidSession($actor);
        $directory = Livewire::test('pages::users.index');
        $directory->call('changeUserRole', $target->id, 'manager')->assertHasNoErrors();
        $this->assertSame(UserRole::Manager, $target->refresh()->role);
        $directory->call('deactivateUser', $target->id)->assertHasNoErrors();
        $this->assertFalse($target->refresh()->is_active);
        $directory->call('reactivateUser', $target->id)->assertHasNoErrors();
        $this->assertTrue($target->refresh()->is_active);
    }

    public function test_directory_preserves_the_last_administrator(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAsWithValidSession($actor);
        $directory = Livewire::test('pages::users.index');
        $directory->call('deactivateUser', $actor->id)->assertHasErrors('account');
        $directory->call('changeUserRole', $actor->id, 'operator')->assertHasErrors('account');
        $this->assertTrue($actor->refresh()->isEligibleAdministrator());
    }

    public function test_directory_rejects_an_invalid_role(): void
    {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $target = User::factory()->create();
        $this->actingAsWithValidSession($actor);
        Livewire::test('pages::users.index')
            ->call('changeUserRole', $target->id, 'owner')->assertHasErrors('account');
        $this->assertSame(UserRole::Operator, $target->refresh()->role);
    }

    public function test_administrator_can_view_registered_users(): void
    {
        $administrator =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $manager =
            User::factory()
                ->create([
                    'name' => 'Warehouse Manager',
                    'email' => 'manager@example.com',
                    'role' => UserRole::Manager,
                ]);

        $operator =
            User::factory()
                ->create([
                    'name' => 'Warehouse Operator',
                    'email' => 'operator@example.com',
                    'role' => UserRole::Operator,
                ]);

        $this->actingAsWithValidSession($administrator);
        $response = $this->get(route('users.index'));
        $response->assertOk();
        $response->assertSee([$manager->name, $manager->email]);
        $response->assertSee([$operator->name, $operator->email]);
    }

    #[DataProvider('unauthorizedDirectoryUsers')]
    public function test_unauthorized_user_cannot_access_user_directory_component(
        UserRole $role,
        bool $isActive,
        bool $isVerified,
    ): void {
        $user =
            User::factory()
                ->create([
                    'role' => $role,
                    'is_active' => $isActive,
                    'email_verified_at' => $isVerified ? now() : null,
                ]);

        $this->actingAsWithValidSession($user);
        Livewire::test('pages::users.index')
            ->assertForbidden();
    }

    public static function unauthorizedDirectoryUsers(): array
    {
        return [
            'manager' => [UserRole::Manager, true, true],
            'operator' => [UserRole::Operator, true, true],
            'inactive administrator' => [UserRole::Admin, false, true],
            'unverified administrator' => [UserRole::Admin, true, false],
        ];
    }

    #[DataProvider('accountStatusData')]
    public function test_user_directory_displays_account_status(
        bool $isActive,
        bool $isVerified,
        string $expectedActivityStatus,
        string $expectedVerificationStatus,
    ): void {
        $administrator =
            User::factory()
                ->create([
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $user =
            User::factory()
                ->create([
                    'name' => 'Warehouse Employee',
                    'email' => 'employee@example.com',
                    'role' => UserRole::Operator,
                    'is_active' => $isActive,
                    'email_verified_at' => $isVerified ? now() : null,
                ]);

        $this->actingAsWithValidSession($administrator);

        $response = Livewire::test('pages::users.index');

        $response->assertOk();

        $document = new DOMDocument;

        $this->assertTrue($document->loadHTML(
            $response->html(),
            LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET,
        ));

        $xpath = new DOMXPath($document);

        $rowSelector = sprintf(
            '//*[@data-test="user-%d"]',
            $user->id,
        );

        $activityStatus = $xpath->evaluate(
            'normalize-space(string('
            .$rowSelector
            .'//*[@data-test="account-activity"]))'
        );

        $verificationStatus = $xpath->evaluate(
            'normalize-space(string('
            .$rowSelector
            .'//*[@data-test="email-verification"]))'
        );

        $this->assertSame(
            $expectedActivityStatus,
            $activityStatus,
        );

        $this->assertSame(
            $expectedVerificationStatus,
            $verificationStatus,
        );
    }

    public static function accountStatusData(): array
    {
        return [
            'active verified' => [
                true,
                true,
                'Active',
                'Verified',
            ],
            'active unverified' => [
                true,
                false,
                'Active',
                'Unverified',
            ],
            'inactive verified' => [
                false,
                true,
                'Inactive',
                'Verified',
            ],
            'inactive unverified' => [
                false,
                false,
                'Inactive',
                'Unverified',
            ],
        ];
    }

    public function test_user_directory_paginates_users(): void
    {
        $administrator =
            User::factory()
                ->create([
                    'name' => 'Administrator',
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        User::factory()
            ->count(20)
            ->create([
                'role' => UserRole::Operator,
            ]);

        $this->assertDatabaseCount('users', 21);

        $this->actingAsWithValidSession($administrator);

        $response = Livewire::test('pages::users.index');

        $response->assertOk();

        $document = new DOMDocument;

        $this->assertTrue($document->loadHTML(
            $response->html(),
            LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET,
        ));

        $xpath = new DOMXPath($document);

        $rows = $xpath->query(
            '//*[@data-test and starts-with(@data-test, "user-")]'
        );

        $this->assertNotFalse($rows);
        $this->assertSame(15, $rows->length);
    }

    public function test_user_directory_displays_users_in_deterministic_order(): void
    {
        $administrator =
            User::factory()
                ->create([
                    'name' => 'Zachary Smith',
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $firstEmma =
            User::factory()
                ->create([
                    'name' => 'Emma Carter',
                ]);

        $adam =
            User::factory()
                ->create([
                    'name' => 'Adam Wilson',
                ]);

        $secondEmma =
            User::factory()
                ->create([
                    'name' => 'Emma Carter',
                ]);

        $daniel =
            User::factory()
                ->create([
                    'name' => 'Daniel Brown',
                ]);

        $this->actingAsWithValidSession($administrator);

        $response = Livewire::test('pages::users.index');

        $response->assertOk();

        $document = new DOMDocument;

        $this->assertTrue($document->loadHTML(
            $response->html(),
            LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET,
        ));

        $xpath = new DOMXPath($document);

        $rows = $xpath->query(
            '//*[@data-test and starts-with(@data-test, "user-")]'
        );

        $this->assertNotFalse($rows);

        $actualOrder = [];

        foreach ($rows as $row) {
            $actualOrder[] = $row->getAttribute('data-test');
        }

        $expectedOrder = [
            "user-{$adam->id}",
            "user-{$daniel->id}",
            "user-{$firstEmma->id}",
            "user-{$secondEmma->id}",
            "user-{$administrator->id}",
        ];

        $this->assertSame($expectedOrder, $actualOrder);
    }

    public function test_administrator_can_navigate_between_user_directory_pages(): void
    {
        $administrator =
            User::factory()
                ->create([
                    'name' => 'Administrator',
                    'role' => UserRole::Admin,
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

        $expectedOrder = ["user-{$administrator->id}"];

        for ($index = 1; $index <= 20; $index++) {
            $user =
                User::factory()
                    ->create([
                        'name' => sprintf('Employee %02d', $index),
                        'role' => UserRole::Operator,
                    ]);

            $expectedOrder[] = "user-{$user->id}";
        }

        $this->actingAsWithValidSession($administrator);

        $extractUserRows = function (string $html): array {
            $document = new DOMDocument;

            $this->assertTrue($document->loadHTML(
                $html,
                LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET,
            ));

            $xpath = new DOMXPath($document);

            $rows = $xpath->query(
                '//*[@data-test and starts-with(@data-test, "user-")]'
            );

            $this->assertNotFalse($rows);

            $userRows = [];

            foreach ($rows as $row) {
                $this->assertInstanceOf(\DOMElement::class, $row);

                $userRows[] = $row->getAttribute('data-test');
            }

            return $userRows;
        };

        $component = Livewire::test('pages::users.index');

        $component->assertOk();

        $this->assertSame(
            array_slice($expectedOrder, 0, 15),
            $extractUserRows($component->html()),
        );

        $component->call('nextPage')
            ->assertOk();

        $this->assertSame(
            array_slice($expectedOrder, 15),
            $extractUserRows($component->html()),
        );

        $component->call('previousPage')
            ->assertOk();

        $this->assertSame(
            array_slice($expectedOrder, 0, 15),
            $extractUserRows($component->html()),
        );
    }

    #[DataProvider('userCreationFeedbackData')]
    public function test_user_directory_displays_user_creation_feedback(
        ?string $status,
        ?string $expectedMessage,
        ?string $unexpectedMessage,
    ): void {
        $administrator = User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $this->actingAsWithValidSession($administrator);

        if ($status !== null) {
            $this->withSession([
                'user_creation_status' => $status,
            ]);
        }

        $response = $this->get(route('users.index'));

        $response->assertOk();

        if ($expectedMessage !== null) {
            $response->assertSeeText($expectedMessage);
        }

        if ($unexpectedMessage !== null) {
            $response->assertDontSeeText($unexpectedMessage);
        }

        if ($status === null) {
            $response->assertDontSeeText('User created successfully');
            $response->assertDontSeeText('User created with a warning');
        }
    }

    public static function userCreationFeedbackData(): array
    {
        return [
            'successful delivery' => [
                'setup_sent',
                'User created successfully',
                'User created with a warning',
            ],
            'failed delivery' => [
                'setup_failed',
                'User created with a warning',
                'User created successfully',
            ],
            'no feedback' => [
                null,
                null,
                null,
            ],
        ];
    }
}
