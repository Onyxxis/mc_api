<?php

namespace App\Services;

use App\Domain\Decimal;
use App\Domain\LineCalculator;
use App\Enums\Permission;
use App\Exceptions\DomainRuleException;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class SaleService
{
    public function __construct(
        private readonly ClosureGuard $guard,
        private readonly ShopClock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Crée une vente. Idempotent : rejouer le même identifiant par le même auteur renvoie la vente existante.
     *
     * @param  array<string, mixed>  $data  id?, product_id?, label?, quantity?, unit_price?, amount?, sale_date?, note?, recorded_at?
     * @return array{sale: Sale, duplicate: bool}
     */
    public function create(User $actor, array $data, string $source = 'manual'): array
    {
        if (! $actor->hasPermission(Permission::SalesCreate)) {
            throw DomainRuleException::forbidden();
        }
        $shop = $actor->shop;
        $id = (string) ($data['id'] ?? Str::uuid7());

        $existing = Sale::query()->find($id);
        if ($existing !== null) {
            if ($existing->user_id !== $actor->id) {
                throw DomainRuleException::conflict('Identifiant déjà utilisé.', 'id_conflict');
            }

            return ['sale' => $existing, 'duplicate' => true];
        }

        $date = (string) ($data['sale_date'] ?? $this->clock->today($shop));
        if ($this->clock->isFuture($shop, $date)) {
            throw new DomainRuleException('La date de vente ne peut pas être dans le futur.', 'future_date');
        }
        $this->guard->assertOpen($actor, $date);

        [$product, $label, $price] = $this->resolveProduct($data, $source);

        try {
            $line = LineCalculator::resolve(
                isset($data['quantity']) ? (string) $data['quantity'] : null,
                $price,
                isset($data['amount']) ? (string) $data['amount'] : null,
            );
        } catch (InvalidArgumentException $e) {
            throw new DomainRuleException($e->getMessage(), 'invalid_line');
        }
        if (Decimal::isZero($line['total']) || Decimal::isZero($line['quantity'])) {
            throw new DomainRuleException('Le montant et la quantité doivent être supérieurs à zéro.', 'invalid_line');
        }

        try {
            $sale = DB::transaction(function () use ($actor, $id, $product, $label, $line, $date, $source, $data) {
                $sale = new Sale();
                $sale->forceFill([
                    'id' => $id,
                    'shop_id' => $actor->shop_id,
                    'user_id' => $actor->id,
                    'product_id' => $product?->id,
                    'label' => $label,
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'amount' => $line['total'],
                    'sale_date' => $date,
                    'kind' => 'detailed',
                    'source' => $source,
                    'status' => 'valid',
                    'note' => $data['note'] ?? null,
                    'recorded_at' => isset($data['recorded_at']) ? CarbonImmutable::parse($data['recorded_at']) : now(),
                    'received_at' => now(),
                    'version' => 1,
                ])->save();
                $this->audit->change('sale', $id, 'create', $actor->shop_id, $actor, null, $sale->only(['label', 'quantity', 'unit_price', 'amount', 'sale_date']));

                return $sale;
            });
        } catch (QueryException $e) {
            throw DomainRuleException::conflict('Identifiant déjà utilisé.', 'id_conflict');
        }

        return ['sale' => $sale->refresh(), 'duplicate' => false];
    }

    /** @param array<string, mixed> $data  quantity? | amount?, note?, sale_date?, expected_version? */
    public function update(User $actor, Sale $sale, array $data): Sale
    {
        $this->assertEditable($actor, $sale);
        if (isset($data['expected_version']) && (int) $data['expected_version'] !== $sale->version) {
            throw DomainRuleException::conflict('Cette vente a été modifiée entre-temps.', 'version_conflict', ['current_version' => $sale->version]);
        }

        $newDate = (string) ($data['sale_date'] ?? $sale->sale_date->toDateString());
        if ($this->clock->isFuture($actor->shop, $newDate)) {
            throw new DomainRuleException('La date de vente ne peut pas être dans le futur.', 'future_date');
        }
        $this->guard->assertOpen($sale->user_id, $newDate, $sale->shop_id);

        $before = $sale->only(['quantity', 'amount', 'sale_date', 'note']);
        $quantity = $sale->quantity;
        $amount = $sale->amount;

        if (isset($data['quantity']) || isset($data['amount'])) {
            try {
                // Le prix unitaire historique de la vente est conservé : il n'est jamais recalculé.
                $line = LineCalculator::resolve(
                    isset($data['quantity']) ? (string) $data['quantity'] : null,
                    (string) $sale->unit_price,
                    isset($data['quantity']) ? null : (string) $data['amount'],
                );
            } catch (InvalidArgumentException $e) {
                throw new DomainRuleException($e->getMessage(), 'invalid_line');
            }
            if (Decimal::isZero($line['total'])) {
                throw new DomainRuleException('Le montant doit être supérieur à zéro.', 'invalid_line');
            }
            $quantity = $line['quantity'];
            $amount = $line['total'];
        }

        return DB::transaction(function () use ($sale, $actor, $quantity, $amount, $newDate, $data, $before) {
            $sale->forceFill([
                'quantity' => $quantity,
                'amount' => $amount,
                'sale_date' => $newDate,
                'note' => array_key_exists('note', $data) ? $data['note'] : $sale->note,
                'version' => $sale->version + 1,
            ])->save();
            $this->audit->change('sale', $sale->id, 'update', $sale->shop_id, $actor, $before, $sale->only(['quantity', 'amount', 'sale_date', 'note']));

            return $sale->refresh();
        });
    }

    public function cancel(User $actor, Sale $sale, ?string $reason = null): Sale
    {
        $this->assertEditable($actor, $sale);

        return DB::transaction(function () use ($actor, $sale, $reason) {
            $sale->forceFill([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => $reason,
                'version' => $sale->version + 1,
            ])->save();
            $this->audit->change('sale', $sale->id, 'cancel', $sale->shop_id, $actor, ['status' => 'valid'], ['status' => 'cancelled'], $reason);

            return $sale->refresh();
        });
    }

    private function assertEditable(User $actor, Sale $sale): void
    {
        if ($sale->status !== 'valid') {
            throw new DomainRuleException('Cette vente est déjà annulée.', 'already_cancelled');
        }
        if ($sale->kind === 'undetailed') {
            throw new DomainRuleException('Une vente non détaillée se corrige depuis le récapitulatif du produit.', 'use_recap');
        }
        if ($actor->isOwner()) {
            // Le propriétaire peut corriger toutes les opérations de sa boutique.
        } elseif ($actor->isEmployee()) {
            if ($sale->user_id !== $actor->id || ! $actor->hasPermission(Permission::SalesEdit)) {
                throw DomainRuleException::forbidden();
            }
        } else {
            throw DomainRuleException::forbidden();
        }
        $this->guard->assertOpen($sale->user_id, $sale->sale_date->toDateString(), $sale->shop_id);
    }

    /** @return array{0: ?Product, 1: string, 2: ?string} produit, libellé, prix unitaire à appliquer */
    private function resolveProduct(array $data, string $source): array
    {
        if (! empty($data['product_id'])) {
            $product = Product::query()->find($data['product_id']);
            if ($product === null) {
                throw DomainRuleException::notFound('Produit introuvable.');
            }
            if (! $product->is_active) {
                throw new DomainRuleException('Ce produit est désactivé.', 'product_inactive');
            }
            // Seule la calculatrice peut utiliser un prix différent du catalogue (« pour le calcul »).
            $price = ($source === 'calculator' && isset($data['unit_price'])) ? (string) $data['unit_price'] : (string) $product->unit_price;

            return [$product, $product->name, $price];
        }

        if ($source !== 'calculator') {
            throw new DomainRuleException('Un article libre n\'est possible que depuis la calculatrice.', 'free_item_not_allowed');
        }
        $label = trim((string) ($data['label'] ?? ''));
        if ($label === '') {
            throw new DomainRuleException('Le libellé de l\'article libre est obligatoire.', 'label_required');
        }

        return [null, $label, isset($data['unit_price']) ? (string) $data['unit_price'] : null];
    }
}
