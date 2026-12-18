<?php

namespace Database\Factories;

use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Models\StockDocument;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockDocument>
 */
class StockDocumentFactory extends Factory
{
    protected $model = StockDocument::class;

    public function definition(): array
    {
        return [
            'type' => StockDocumentType::Receipt,
            'status' => StockDocumentStatus::Draft,
            'lock_version' => 1,
            'warehouse_id' => Warehouse::factory(),
            'supplier_id' => fn (array $attributes) => self::typeOf($attributes) === StockDocumentType::Issue
                ? null
                : Supplier::factory(),
            'created_by' => User::factory(),
            'posted_by' => null,
            'posted_at' => null,
            'external_reference' => fake()
                ->optional()
                ->bothify('PO-####-??'),
            'reason' => fn (array $attributes) => self::typeOf($attributes) === StockDocumentType::Issue
                ? fake()->sentence()
                : null,
            'warehouse_code_snapshot' => null,
            'warehouse_name_snapshot' => null,
            'supplier_name_snapshot' => null,
        ];
    }

    public function receipt(): static
    {
        return $this->state(fn () => ['type' => StockDocumentType::Receipt]);
    }

    public function issue(): static
    {
        return $this->state(fn () => ['type' => StockDocumentType::Issue]);
    }

    public function draft(): static
    {
        return $this->state(fn () => [
            'status' => StockDocumentStatus::Draft,
            'lock_version' => 1,
            'posted_by' => null,
            'posted_at' => null,
            'warehouse_code_snapshot' => null,
            'warehouse_name_snapshot' => null,
            'supplier_name_snapshot' => null,
        ]);
    }

    public function posted(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => StockDocumentStatus::Posted,
            'lock_version' => 2,
            'posted_by' => User::factory(),
            'posted_at' => CarbonImmutable::now(),
            'warehouse_code_snapshot' => strtoupper(fake()->bothify('WH-###')),
            'warehouse_name_snapshot' => fake()->company(),
            'supplier_name_snapshot' => fn (array $attributes) => self::typeOf($attributes) === StockDocumentType::Receipt
                ? fake()->company()
                : null,
        ]);
    }

    public function reversed(): static
    {
        return $this->posted()->state(fn () => [
            'status' => StockDocumentStatus::Reversed,
            'lock_version' => 3,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function typeOf(array $attributes): StockDocumentType
    {
        $type = $attributes['type'];

        return $type instanceof StockDocumentType
            ? $type
            : StockDocumentType::from($type);
    }
}
