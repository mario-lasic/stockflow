<?php

namespace App\Models;

use App\Enums\UnitOfMeasurement;
use Carbon\CarbonImmutable;
use Database\Factories\StockDocumentLineFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $stock_document_id
 * @property int $product_id
 * @property UnitOfMeasurement $unit
 * @property string $quantity
 * @property string|null $product_sku_snapshot
 * @property string|null $product_name_snapshot
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read StockDocument $document
 * @property-read Product $product
 */
class StockDocumentLine extends Model
{
    /**
     * @use HasFactory<StockDocumentLineFactory>
     */
    use HasFactory;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'unit' => UnitOfMeasurement::class,
            'quantity' => 'decimal:3',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<StockDocument, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class, 'stock_document_id');
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
