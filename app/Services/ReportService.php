<?php

namespace App\Services;

use App\Domain\Decimal;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Transfer;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tous les indicateurs sont calculés ici, à partir des opérations valides.
 * Les ventes et les transferts sont toujours séparés : leurs montants ne sont jamais additionnés.
 */
class ReportService
{
    /** @return array<string, mixed> */
    public function summary(string $from, string $to, ?string $userId = null, bool $withSales = true, bool $withTransfers = true): array
    {
        $out = ['from' => $from, 'to' => $to];
        if ($withSales) {
            $q = $this->sales($from, $to, $userId);
            $out['sales'] = [
                'total' => $this->money((clone $q)->sum('amount')),
                'count' => (clone $q)->count(),
                'undetailed_total' => $this->money((clone $q)->where('kind', 'undetailed')->sum('amount')),
            ];
        }
        if ($withTransfers) {
            $q = $this->transfers($from, $to, $userId);
            $out['transfers'] = [
                'total' => $this->money((clone $q)->sum('amount')),
                'count' => (clone $q)->count(),
                'by_type' => (clone $q)->selectRaw('type_code, count(*) as count, sum(amount) as total')
                    ->groupBy('type_code')->get()
                    ->map(fn ($r) => ['type' => $r->type_code, 'count' => (int) $r->count, 'total' => $this->money($r->total)])->all(),
            ];
        }

        return $out;
    }

    /** @return list<array{date: string, total: string, count: int}> */
    public function salesByDay(string $from, string $to, ?string $userId = null): array
    {
        return $this->sales($from, $to, $userId)
            ->selectRaw('sale_date as d, sum(amount) as total, count(*) as count')
            ->groupBy('sale_date')->orderBy('sale_date')->get()
            ->map(fn ($r) => ['date' => substr((string) $r->d, 0, 10), 'total' => $this->money($r->total), 'count' => (int) $r->count])->all();
    }

    /** @return list<array{date: string, total: string, count: int}> */
    public function transfersByDay(string $from, string $to, ?string $userId = null): array
    {
        return $this->transfers($from, $to, $userId)
            ->selectRaw('business_date as d, sum(amount) as total, count(*) as count')
            ->groupBy('business_date')->orderBy('business_date')->get()
            ->map(fn ($r) => ['date' => substr((string) $r->d, 0, 10), 'total' => $this->money($r->total), 'count' => (int) $r->count])->all();
    }

    /**
     * Ventes par produit du catalogue (les articles libres sont exclus des statistiques par produit).
     *
     * @return list<array{product_id: string, name: string, quantity: string, total: string}>
     */
    public function salesByProduct(string $from, string $to, ?string $userId = null, int $limit = 50): array
    {
        return $this->sales($from, $to, $userId)->whereNotNull('product_id')
            ->selectRaw('product_id, max(label) as name, sum(quantity) as qty, sum(amount) as total')
            ->groupBy('product_id')->orderByDesc('total')->limit($limit)->get()
            ->map(fn ($r) => ['product_id' => $r->product_id, 'name' => $r->name, 'quantity' => rtrim(rtrim(number_format((float) $r->qty, 3, '.', ''), '0'), '.'), 'total' => $this->money($r->total)])->all();
    }

    /** @return list<array{user_id: string, name: string, total: string, count: int}> */
    public function salesByEmployee(string $from, string $to): array
    {
        return $this->sales($from, $to, null)
            ->join('users', 'users.id', '=', 'sales.user_id')
            ->selectRaw('sales.user_id as uid, max(users.name) as name, sum(sales.amount) as total, count(*) as count')
            ->groupBy('sales.user_id')->orderByDesc('total')->get()
            ->map(fn ($r) => ['user_id' => $r->uid, 'name' => $r->name, 'total' => $this->money($r->total), 'count' => (int) $r->count])->all();
    }

    /**
     * Récapitulatif d'une journée pour une portée (un employé précis, ou toute la boutique si $userId est nul).
     *
     * @return array<string, mixed>
     */
    public function daySummary(string $date, ?string $userId, bool $withSales = true, bool $withTransfers = true): array
    {
        $out = ['date' => $date] + $this->summary($date, $date, $userId, $withSales, $withTransfers);
        if ($withSales) {
            $out['products'] = $this->salesByProduct($date, $date, $userId, 500);
            $soldIds = array_column($out['products'], 'product_id');
            $out['products_without_sales'] = Product::query()->where('is_active', true)
                ->whereNotIn('id', $soldIds)->orderBy('name')->get(['id', 'name'])
                ->map(fn ($p) => ['product_id' => $p->id, 'name' => $p->name])->all();
        }

        return $out;
    }

    public function variationPercent(string $current, string $previous): ?float
    {
        if (Decimal::isZero($previous)) {
            return null;
        }

        return round(((float) Decimal::sub($current, $previous)) / (float) $previous * 100, 1);
    }

    private function sales(string $from, string $to, ?string $userId): Builder
    {
        return Sale::query()->where('status', 'valid')
            ->whereBetween('sale_date', [$from, $to])
            ->when($userId, fn (Builder $q) => $q->where('sales.user_id', $userId));
    }

    private function transfers(string $from, string $to, ?string $userId): Builder
    {
        return Transfer::query()->where('status', 'valid')
            ->whereBetween('business_date', [$from, $to])
            ->when($userId, fn (Builder $q) => $q->where('transfers.user_id', $userId));
    }

    private function money(mixed $v): string
    {
        return Decimal::round((string) ($v ?? '0'), 2);
    }
}
