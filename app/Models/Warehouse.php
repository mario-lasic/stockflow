<?php

namespace App\Models;

use App\Enums\UserRole;
use Carbon\CarbonImmutable;
use Database\Factories\WarehouseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $address
 * @property bool $is_active
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['code', 'name', 'address'])]
class Warehouse extends Model
{
    /** @use HasFactory<WarehouseFactory> */
    use HasFactory;

    /**
     * Default attribute values.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    /**
     * @param  Builder<Warehouse>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $actor): void
    {
        $query->where(function (Builder $query) use ($actor): void {
            $query
                ->whereExists(
                    User::query()
                        ->eligibleAdministrators()
                        ->whereKey($actor->getKey())
                        ->select('users.id')
                )
                ->orWhereHas('users', function (Builder $users) use ($actor): void {
                    $users
                        ->whereKey($actor->getKey())
                        ->whereIn('users.role', [UserRole::Manager, UserRole::Operator])
                        ->where('users.is_active', true)
                        ->whereNotNull('users.email_verified_at');
                });
        });
    }
}
