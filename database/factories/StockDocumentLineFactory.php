<?php

namespace Database\Factories;

use App\Enums\UnitOfMeasurement;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockDocumentLine>
 */
class StockDocumentLineFactory extends Factory
{
    protected $model = StockDocumentLine::class;

    public function definition(): array
    {
        return [
            'stock_document_id' => StockDocument::factory(),
            'product_id' => Product::factory(),
            'unit' => UnitOfMeasurement::Piece,
            'quantity' => '1.000',
            'product_sku_snapshot' => null,
            'product_name_snapshot' => null,
        ];
    }
}
