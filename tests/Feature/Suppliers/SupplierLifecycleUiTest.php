<?php

namespace Tests\Feature\Suppliers;

use App\Enums\UserRole;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupplierLifecycleUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_archive_and_reactivate_from_supplier_details(): void
    {
        $this->signIn(UserRole::Admin);
        $supplier = Supplier::factory()->create(['name' => 'Lifecycle UI Supplier']);

        Livewire::test('pages::suppliers.show', ['supplier' => $supplier])
            ->assertSeeHtml('data-test="archive-supplier"')
            ->assertDontSeeHtml('data-test="reactivate-supplier"')
            ->call('archiveSupplier')
            ->assertRedirect(route('suppliers.show', $supplier));

        $this->assertFalse($supplier->fresh()->is_active);

        Livewire::test('pages::suppliers.show', ['supplier' => $supplier->fresh()])
            ->assertSee('Archived')
            ->assertSeeHtml('data-test="reactivate-supplier"')
            ->assertDontSeeHtml('data-test="archive-supplier"')
            ->call('reactivateSupplier')
            ->assertRedirect(route('suppliers.show', $supplier));

        $this->assertTrue($supplier->fresh()->is_active);
        $this->assertSame('Lifecycle UI Supplier', $supplier->fresh()->name);

        Livewire::test('pages::suppliers.show', ['supplier' => $supplier->fresh()])
            ->assertSee('Active')
            ->assertSeeHtml('data-test="archive-supplier"')
            ->assertDontSeeHtml('data-test="reactivate-supplier"');
    }

    public static function deniedPersonas(): array
    {
        return [
            'manager / active' => [UserRole::Manager, true],
            'manager / archived' => [UserRole::Manager, false],
            'operator / active' => [UserRole::Operator, true],
            'operator / archived' => [UserRole::Operator, false],
        ];
    }

    #[DataProvider('deniedPersonas')]
    public function test_lifecycle_controls_are_hidden_from_non_administrators(UserRole $role, bool $isActive): void
    {
        $this->signIn($role);
        $supplier = Supplier::factory()->create(['is_active' => $isActive]);

        $component = Livewire::test('pages::suppliers.show', ['supplier' => $supplier])
            ->assertSee($supplier->name)
            ->assertDontSeeHtml('data-test="archive-supplier"')
            ->assertDontSeeHtml('data-test="reactivate-supplier"');

        if ($role === UserRole::Manager) {
            $component->assertSee('Edit supplier');
        } else {
            $component->assertDontSee('Edit supplier');
        }
    }

    public static function deniedCalls(): array
    {
        $cases = [];

        foreach (self::deniedPersonas() as $label => [$role, $isActive]) {
            foreach (['archiveSupplier', 'reactivateSupplier'] as $method) {
                $cases[$label.' / '.$method] = [$role, $isActive, $method];
            }
        }

        return $cases;
    }

    #[DataProvider('deniedCalls')]
    public function test_non_administrator_cannot_invoke_lifecycle_action_directly(UserRole $role, bool $isActive, string $method): void
    {
        $this->signIn($role);
        $supplier = Supplier::factory()->create(['is_active' => $isActive]);
        $original = $supplier->fresh()->getAttributes();

        Livewire::test('pages::suppliers.show', ['supplier' => $supplier])
            ->call($method)
            ->assertForbidden();

        $this->assertSame($original, $supplier->fresh()->getAttributes());
    }

    public static function lifecycleCalls(): array
    {
        return [
            'archive' => ['archiveSupplier', true],
            'reactivate' => ['reactivateSupplier', false],
        ];
    }

    #[DataProvider('lifecycleCalls')]
    public function test_open_supplier_details_cannot_change_status_after_administrator_is_demoted(string $method, bool $isActive): void
    {
        $actor = $this->signIn(UserRole::Admin);
        $supplier = Supplier::factory()->create(['is_active' => $isActive]);
        $original = $supplier->fresh()->getAttributes();
        $component = Livewire::test('pages::suppliers.show', ['supplier' => $supplier]);

        $actor->role = UserRole::Manager;
        $actor->save();
        $this->actingAsWithValidSession($actor->fresh());

        $component->call($method)->assertForbidden();

        $this->assertSame($original, $supplier->fresh()->getAttributes());
    }

    public function test_supplier_lifecycle_target_cannot_be_changed_by_client(): void
    {
        $this->signIn(UserRole::Admin);
        $supplier = Supplier::factory()->create();
        $other = Supplier::factory()->create();
        $component = Livewire::test('pages::suppliers.show', ['supplier' => $supplier]);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $component->set('supplierId', $other->id);
    }

    private function signIn(UserRole $role): User
    {
        $actor = User::factory()->create(['role' => $role]);
        $this->actingAsWithValidSession($actor);

        return $actor;
    }
}
