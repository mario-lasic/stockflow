<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StockMovementType;
use App\Enums\UnitOfMeasurement;
use Carbon\CarbonImmutable;
use Database\Factories\StockMovementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * @property int $id
 * @property int $stock_document_id
 * @property int $stock_document_line_id
 * @property int $product_id
 * @property int $warehouse_id
 * @property int $actor_id
 * @property int|null $reversal_id
 * @property int|null $reverses_movement_id
 * @property StockMovementType $type
 * @property UnitOfMeasurement $unit
 * @property string $quantity_delta
 * @property CarbonImmutable $occurred_at
 * @property-read StockDocument $document
 * @property-read StockDocumentLine $line
 * @property-read Product $product
 * @property-read Warehouse $warehouse
 * @property-read User $actor
 * @property-read StockDocumentReversal|null $reversal
 * @property-read StockMovement|null $reversedMovement
 * @property-read StockMovement|null $reversedBy
 */
final class StockMovement extends Model
{
    /** @use HasFactory<StockMovementFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        self::updating(static function (): never {
            throw new LogicException('Stock movements are immutable and cannot be updated.');
        });

        self::deleting(static function (): never {
            throw new LogicException('Stock movements are immutable and cannot be deleted.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => StockMovementType::class,
            'unit' => UnitOfMeasurement::class,
            'quantity_delta' => 'decimal:3',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<StockDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class, 'stock_document_id');
    }

    /** @return BelongsTo<StockDocumentLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(StockDocumentLine::class, 'stock_document_line_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return BelongsTo<StockDocumentReversal, $this> */
    public function reversal(): BelongsTo
    {
        return $this->belongsTo(StockDocumentReversal::class, 'reversal_id');
    }

    /** @return BelongsTo<StockMovement, $this> */
    public function reversedMovement(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_movement_id');
    }

    /** @return HasOne<StockMovement, $this> */
    public function reversedBy(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_movement_id');
    }
}
