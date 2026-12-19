<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\StockMovementType;
use App\Enums\UnitOfMeasurement;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockMovement>
 */
final class StockMovementFactory extends Factory
{
    protected $model = StockMovement::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $document = StockDocument::factory()->posted()->create();

        $product = Product::factory()->create([
            'unit' => UnitOfMeasurement::Piece,
        ]);

        $line = StockDocumentLine::factory()->create([
            'stock_document_id' => $document->getKey(),
            'product_id' => $product->getKey(),
            'unit' => UnitOfMeasurement::Piece,
            'quantity' => '1.000',
            'product_sku_snapshot' => $product->sku,
            'product_name_snapshot' => $product->name,
        ]);

        return [
            'stock_document_id' => $document->getKey(),
            'stock_document_line_id' => $line->getKey(),
            'product_id' => $product->getKey(),
            'warehouse_id' => $document->warehouse_id,
            'actor_id' => $document->posted_by,
            'type' => StockMovementType::Receipt,
            'unit' => UnitOfMeasurement::Piece,
            'quantity_delta' => '1.000',
            'occurred_at' => $document->posted_at,
        ];
    }
}
