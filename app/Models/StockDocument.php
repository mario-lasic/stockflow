<?php

namespace App\Models;

use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use Carbon\CarbonImmutable;
use Database\Factories\StockDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * @property int $id
 * @property StockDocumentType $type
 * @property StockDocumentStatus $status
 * @property int $lock_version
 * @property int $warehouse_id
 * @property int|null $supplier_id
 * @property int $created_by
 * @property int|null $posted_by
 * @property CarbonImmutable|null $posted_at
 * @property string|null $external_reference
 * @property string|null $reason
 * @property string|null $warehouse_code_snapshot
 * @property string|null $warehouse_name_snapshot
 * @property string|null $supplier_name_snapshot
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Warehouse $warehouse
 * @property-read Supplier|null $supplier
 * @property-read User $creator
 * @property-read User|null $poster
 * @property-read Collection<int, StockDocumentLine> $lines
 * @property-read StockDocumentReversal|null $reversal
 */
class StockDocument extends Model
{
    /**
     * @use HasFactory<StockDocumentFactory>
     */
    use HasFactory;

    protected $guarded = ['*'];

    protected $attributes = [
        'status' => StockDocumentStatus::Draft->value,
        'lock_version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'status' => StockDocumentStatus::class,
            'type' => StockDocumentType::class,
            'lock_version' => 'integer',
            'posted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    /**
     * @return HasMany<StockDocumentLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(StockDocumentLine::class);
    }

    /** @return HasOne<StockDocumentReversal, $this> */
    public function reversal(): HasOne
    {
        return $this->hasOne(StockDocumentReversal::class);
    }

    public function documentNumber(): string
    {
        if ($this->getKey() === null) {
            throw new LogicException('Document number is not available for an unsaved document.');
        }

        $prefix = $this->type->numberPrefix();

        return sprintf('%s-%s', $prefix, str_pad((string) $this->getKey(), 6, '0', STR_PAD_LEFT));
    }

    /**
     * @param  Builder<StockDocument>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $actor): void
    {
        $query->whereIn(
            $this->qualifyColumn('warehouse_id'),
            Warehouse::query()->visibleTo($actor)->select('warehouses.id'),
        );
    }
}
