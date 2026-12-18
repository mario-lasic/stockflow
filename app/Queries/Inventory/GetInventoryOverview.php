<?php

namespace App\Queries\Inventory;

use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use stdClass;

class GetInventoryOverview
{
    private const int PER_PAGE = 15;

    /**
     * @return LengthAwarePaginator<int, stdClass>
     */
    public function handle(
        User $actor,
        ?int $warehouseId = null,
        string $search = '',
        bool $lowStockOnly = false,
        int $page = 1,
    ): LengthAwarePaginator {
        Gate::forUser($actor)
            ->authorize('viewAny', Warehouse::class);

        $authorizedIds = Warehouse::query()
            ->visibleTo($actor)
            ->select('warehouses.id');

        $balancePairs = DB::table('inventory_balances')
            ->select('product_id', 'warehouse_id')
            ->whereIn('warehouse_id', $authorizedIds);

        $minimumPairs = DB::table('inventory_minimums')
            ->select('product_id', 'warehouse_id')
            ->whereIn('warehouse_id', $authorizedIds);

        $pairs = $balancePairs->union($minimumPairs);

        $totals = DB::table('inventory_balances')
            ->whereIn('warehouse_id', $authorizedIds)
            ->groupBy('product_id')
            ->selectRaw('product_id, CAST(SUM(quantity) AS TEXT) AS total_quantity');

        $query = DB::query()
            ->fromSub($pairs, 'pairs')
            ->join('products as p', 'p.id', '=', 'pairs.product_id')
            ->join('warehouses as w', 'w.id', '=', 'pairs.warehouse_id')
            ->leftJoin('inventory_balances as b', function (JoinClause $join): void {
                $join->on('b.product_id', '=', 'pairs.product_id')
                    ->on('b.warehouse_id', '=', 'pairs.warehouse_id');
            })
            ->leftJoin('inventory_minimums as m', function (JoinClause $join): void {
                $join->on('m.product_id', '=', 'pairs.product_id')
                    ->on('m.warehouse_id', '=', 'pairs.warehouse_id');
            })
            ->leftJoinSub($totals, 't', 't.product_id', '=', 'pairs.product_id')
            ->selectRaw('
                p.id AS product_id,
                w.id AS warehouse_id,
                p.sku,
                p.name AS product_name,
                w.code AS warehouse_code,
                w.name AS warehouse_name,
                p.is_active AS product_is_active,
                w.is_active AS warehouse_is_active,
                p.unit,
                CAST(COALESCE(b.quantity, 0::numeric(15,3)) AS TEXT) AS quantity,
                CAST(m.minimum_quantity AS TEXT) AS minimum_quantity,
                (m.minimum_quantity IS NOT NULL
                    AND COALESCE(b.quantity, 0) < m.minimum_quantity) AS is_low_stock,
                COALESCE(t.total_quantity, \'0.000\') AS total_quantity
            ');

        if ($warehouseId !== null) {
            $query->where('pairs.warehouse_id', $warehouseId);
        }

        if (str_contains($search, "\0")) {
            $query->whereRaw('1 = 0');
        } else {
            $search = trim($search);

            if ($search !== '') {
                $term = '%'.addcslashes($search, '\\%_').'%';

                $query->where(function (Builder $group) use ($term): void {
                    $group->where('p.sku', 'ilike', $term)
                        ->orWhere('p.name', 'ilike', $term);
                });
            }
        }

        if ($lowStockOnly) {
            $query->whereRaw(
                'm.minimum_quantity IS NOT NULL AND COALESCE(b.quantity, 0) < m.minimum_quantity'
            );
        }

        return $query
            ->orderBy('p.sku')
            ->orderBy('w.code')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }
}
