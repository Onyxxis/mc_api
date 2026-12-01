<?php

namespace App\Services;

use App\Domain\Decimal;
use App\Domain\LineCalculator;
use App\Domain\RecapReconciler;
use App\Enums\Permission;
use App\Exceptions\DomainRuleException;
use App\Models\DailyProductRecap;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Saisie récapitulative de fin de journée, sans double comptage (cahier des charges §5.3 et §5.4). */
class RecapService
{
    public function __construct(
        private readonly ClosureGuard $guard,
        private readonly ShopClock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{product_id: string, sale_date?: string, mode: string, value: string|int|float, confirm_discrepancy?: bool}  $entry
     * @return array<string, mixed>
     */
    public function apply(User $actor, array $entry): array
    {
        if (! $actor->hasPermission(Permission::SalesCreate)) {
            throw DomainRuleException::forbidden();
        }
        $shop = $actor->shop;
        $date = (string) ($entry['sale_date'] ?? $this->clock->today($shop));
        if ($this->clock->isFuture($shop, $date)) {
            throw new DomainRuleException('La date ne peut pas être dans le futur.', 'future_date');
        }
        $this->guard->assertOpen($actor, $date);

        $product = Product::query()->find($entry['product_id']) ?? throw DomainRuleException::notFound('Produit introuvable.');
        $price = (string) $product->unit_price;
        $mode = $entry['mode'];
        $value = Decimal::norm($entry['value']);
        if (Decimal::isNegative($value)) {
            throw new DomainRuleException('La valeur ne peut pas être négative.', 'invalid_value');
        }

        $declaredQty = $mode === 'quantity' ? Decimal::round($value, 3) : null;
        $declaredAmount = $mode === 'quantity' ? Decimal::mul($value, $price, 2) : Decimal::round($value, 2);

        return DB::transaction(function () use ($actor, $product, $date, $mode, $declaredQty, $declaredAmount, $price, $entry) {
            $detailed = (string) Sale::query()
                ->where('user_id', $actor->id)->where('product_id', $product->id)
                ->whereDate('sale_date', $date)->where('status', 'valid')->where('kind', 'detailed')
                ->sum('amount');
            $detailed = Decimal::round($detailed === '' ? '0' : $detailed, 2);

            $result = RecapReconciler::reconcile($declaredAmount, $detailed);
            if ($result['discrepancy'] && empty($entry['confirm_discrepancy'])) {
                throw DomainRuleException::conflict(
                    'Le total déclaré est inférieur aux ventes déjà saisies.',
                    'recap_discrepancy',
                    ['detailed_total' => $detailed, 'declared_total' => $declaredAmount, 'shortfall' => $result['shortfall']],
                );
            }

            $undetailedSaleId = $this->syncUndetailedSale($actor, $product, $date, $result['undetailed'], $price);

            $recap = DailyProductRecap::query()
                ->where('user_id', $actor->id)->where('product_id', $product->id)
                ->whereDate('sale_date', $date)->first() ?? new DailyProductRecap();
            $recap->forceFill([
                'shop_id' => $actor->shop_id,
                'user_id' => $actor->id,
                'product_id' => $product->id,
                'sale_date' => $date,
                'mode' => $mode,
                'declared_quantity' => $declaredQty,
                'declared_amount' => $declaredAmount,
                'detailed_amount' => $detailed,
                'undetailed_amount' => $result['undetailed'],
                'discrepancy' => $result['discrepancy'],
                'undetailed_sale_id' => $undetailedSaleId,
            ])->save();
            $this->audit->change('recap', $recap->id, 'apply', $actor->shop_id, $actor, null, $recap->only(['declared_amount', 'detailed_amount', 'undetailed_amount', 'discrepancy']));

            return [
                'product_id' => $product->id,
                'sale_date' => $date,
                'declared_total' => $declaredAmount,
                'detailed_total' => $detailed,
                'undetailed_total' => $result['undetailed'],
                'final_total' => $result['final_total'],
                'discrepancy' => $result['discrepancy'],
                'undetailed_sale_id' => $undetailedSaleId,
            ];
        });
    }

    /** Crée, met à jour ou annule la vente « non détaillée » du couple (auteur, produit, date). */
    private function syncUndetailedSale(User $actor, Product $product, string $date, string $amount, string $price): ?string
    {
        $existing = Sale::query()
            ->where('user_id', $actor->id)->where('product_id', $product->id)
            ->whereDate('sale_date', $date)->where('kind', 'undetailed')->where('status', 'valid')->first();

        if (Decimal::isZero($amount)) {
            if ($existing !== null) {
                $existing->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $actor->id, 'cancel_reason' => 'Récapitulatif mis à jour', 'version' => $existing->version + 1])->save();
                $this->audit->change('sale', $existing->id, 'cancel', $actor->shop_id, $actor, ['status' => 'valid'], ['status' => 'cancelled'], 'Récapitulatif mis à jour');
            }

            return null;
        }

        $quantity = Decimal::isZero($price) ? '0.000' : Decimal::div($amount, $price, LineCalculator::QTY_SCALE);
        $sale = $existing ?? new Sale();
        $before = $existing?->only(['quantity', 'amount']);
        $sale->forceFill([
            'id' => $existing?->id ?? (string) Str::uuid7(),
            'shop_id' => $actor->shop_id,
            'user_id' => $actor->id,
            'product_id' => $product->id,
            'label' => $product->name,
            'quantity' => $quantity,
            'unit_price' => $price,
            'amount' => $amount,
            'sale_date' => $date,
            'kind' => 'undetailed',
            'source' => 'recap',
            'status' => 'valid',
            'recorded_at' => $existing?->recorded_at ?? now(),
            'received_at' => now(),
            'version' => ($existing?->version ?? 0) + 1,
        ])->save();
        $this->audit->change('sale', $sale->id, $existing ? 'update' : 'create', $actor->shop_id, $actor, $before, $sale->only(['quantity', 'amount']));

        return $sale->id;
    }
}
