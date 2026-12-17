<?php

namespace Tests\Feature\Database;

use App\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupplierConstraintsTest extends TestCase
{
    use RefreshDatabase;

    public function test_supplier_can_be_persisted_with_contact_and_address_details(): void
    {
        $supplier = Supplier::factory()->create([
            'name' => 'Industrial Components Ltd',
            'contact_name' => 'Alex Smith',
            'email' => 'orders@example.test',
            'phone' => '+385 35 123 456',
            'address' => 'Industrial Street 12, Slavonski Brod',
        ])->refresh();

        $this->assertDatabaseHas('suppliers', [
            'id' => $supplier->id,
            'name' => 'Industrial Components Ltd',
            'contact_name' => 'Alex Smith',
            'email' => 'orders@example.test',
            'phone' => '+385 35 123 456',
            'address' => 'Industrial Street 12, Slavonski Brod',
            'is_active' => true,
        ]);
        $this->assertTrue($supplier->is_active);
        $this->assertInstanceOf(CarbonImmutable::class, $supplier->created_at);
        $this->assertInstanceOf(CarbonImmutable::class, $supplier->updated_at);
    }

    public function test_database_defaults_supplier_to_active_and_contact_details_are_optional(): void
    {
        DB::table('suppliers')->insert($this->supplierData());
        $supplier = Supplier::query()->sole();

        $this->assertTrue($supplier->is_active);
        $this->assertNull($supplier->contact_name);
        $this->assertNull($supplier->email);
        $this->assertNull($supplier->phone);
        $this->assertNull($supplier->address);
    }

    public function test_distinct_supplier_records_can_share_a_name_including_archived_records(): void
    {
        DB::table('suppliers')->insert($this->supplierData(['is_active' => false]));
        DB::table('suppliers')->insert($this->supplierData());

        $this->assertDatabaseCount('suppliers', 2);
        $this->assertDatabaseHas('suppliers', ['name' => 'Shared supplier name', 'is_active' => false]);
        $this->assertDatabaseHas('suppliers', ['name' => 'Shared supplier name', 'is_active' => true]);
    }

    public function test_database_accepts_field_length_boundaries_and_long_address(): void
    {
        $data = $this->supplierData([
            'name' => str_repeat('N', 255),
            'contact_name' => str_repeat('C', 255),
            'email' => str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 56).'.test',
            'phone' => '+'.str_repeat('1', 49),
            'address' => str_repeat('Industrial business park. ', 20),
        ]);

        $this->assertSame(254, strlen($data['email']));
        DB::table('suppliers')->insert($data);

        $this->assertDatabaseHas('suppliers', [
            'name' => $data['name'],
            'contact_name' => $data['contact_name'],
            'email' => $data['email'],
            'phone' => $data['phone'],
            'address' => $data['address'],
        ]);
    }

    public function test_default_factory_creates_valid_suppliers_without_overrides(): void
    {
        $suppliers = Supplier::factory()->count(3)->create();

        $this->assertDatabaseCount('suppliers', 3);

        foreach ($suppliers as $supplier) {
            $supplier->refresh();

            $this->assertNotSame('', trim($supplier->name));
            $this->assertTrue($supplier->is_active);
        }
    }

    public static function invalidSupplierData(): array
    {
        return [
            'null name' => [['name' => null], '23502'],
            'null activity' => [['is_active' => null], '23502'],
            'name too long' => [['name' => str_repeat('N', 256)], '22001'],
            'contact name too long' => [['contact_name' => str_repeat('C', 256)], '22001'],
            'email too long' => [['email' => str_repeat('E', 255)], '22001'],
            'phone too long' => [['phone' => str_repeat('1', 51)], '22001'],
        ];
    }

    #[DataProvider('invalidSupplierData')]
    public function test_database_rejects_invalid_supplier_data(array $overrides, string $sqlState): void
    {
        try {
            DB::transaction(function () use ($overrides): void {
                DB::table('suppliers')->insert($this->supplierData($overrides));
            });

            $this->fail('Expected QueryException was not thrown.');
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, (string) $exception->getCode());
        }

        $this->assertDatabaseCount('suppliers', 0);
    }

    private function supplierData(array $overrides = []): array
    {
        return array_replace([
            'name' => 'Shared supplier name',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides);
    }

    public function test_supplier_timestamps_preserve_time(): void
    {
        DB::table('suppliers')->insert([
            'name' => 'Industrial Components',
            'created_at' => '2026-12-17 10:15:30',
            'updated_at' => '2026-12-17 14:25:36',
        ]);

        $supplier = Supplier::query()->sole();

        $this->assertSame(
            '2026-12-17 10:15:30',
            $supplier->created_at->format('Y-m-d H:i:s'),
        );

        $this->assertSame(
            '2026-12-17 14:25:36',
            $supplier->updated_at->format('Y-m-d H:i:s'),
        );
    }
}
