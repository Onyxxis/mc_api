<?php

namespace App\Services;

use App\Domain\Decimal;
use App\Domain\PhoneNormalizer;
use App\Enums\Permission;
use App\Exceptions\DomainRuleException;
use App\Models\Operator;
use App\Models\Transfer;
use App\Models\TransferType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Registre d'enregistrement manuel des transferts : aucun transfert n'est exécuté par l'application. */
class TransferService
{
    public function __construct(
        private readonly ClosureGuard $guard,
        private readonly ShopClock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{transfer: Transfer, duplicate: bool} */
    public function create(User $actor, array $data): array
    {
        if (! $actor->hasPermission(Permission::TransfersCreate)) {
            throw DomainRuleException::forbidden();
        }
        $id = (string) ($data['id'] ?? Str::uuid7());
        $existing = Transfer::query()->find($id);
        if ($existing !== null) {
            if ($existing->user_id !== $actor->id) {
                throw DomainRuleException::conflict('Identifiant déjà utilisé.', 'id_conflict');
            }

            return ['transfer' => $existing, 'duplicate' => true];
        }

        [$type, $operator, $phone, $amount] = $this->validated($data);
        $at = isset($data['transfer_at']) ? CarbonImmutable::parse($data['transfer_at']) : CarbonImmutable::now();
        if ($at->greaterThan(now()->addMinutes(10))) {
            throw new DomainRuleException('La date du transfert ne peut pas être dans le futur.', 'future_date');
        }
        $businessDate = $this->clock->businessDate($actor->shop, $at);
        $this->guard->assertOpen($actor, $businessDate);

        try {
            $transfer = DB::transaction(function () use ($actor, $id, $type, $operator, $phone, $amount, $at, $businessDate, $data) {
                $t = new Transfer();
                $t->forceFill([
                    'id' => $id,
                    'shop_id' => $actor->shop_id,
                    'user_id' => $actor->id,
                    'type_code' => $type,
                    'beneficiary_phone' => $phone,
                    'beneficiary_name' => $data['beneficiary_name'] ?? null,
                    'operator_code' => $operator,
                    'amount' => $amount,
                    'transfer_at' => $at,
                    'business_date' => $businessDate,
                    'status' => 'valid',
                    'note' => $data['note'] ?? null,
                    'recorded_at' => isset($data['recorded_at']) ? CarbonImmutable::parse($data['recorded_at']) : now(),
                    'received_at' => now(),
                    'version' => 1,
                ])->save();
                $this->audit->change('transfer', $id, 'create', $actor->shop_id, $actor, null, $t->only(['type_code', 'amount', 'business_date']));

                return $t;
            });
        } catch (QueryException) {
            throw DomainRuleException::conflict('Identifiant déjà utilisé.', 'id_conflict');
        }

        return ['transfer' => $transfer->refresh(), 'duplicate' => false];
    }

    public function update(User $actor, Transfer $transfer, array $data): Transfer
    {
        $this->assertEditable($actor, $transfer);
        if (isset($data['expected_version']) && (int) $data['expected_version'] !== $transfer->version) {
            throw DomainRuleException::conflict('Ce transfert a été modifié entre-temps.', 'version_conflict', ['current_version' => $transfer->version]);
        }
        $merged = array_merge([
            'type_code' => $transfer->type_code,
            'beneficiary_phone' => $transfer->beneficiary_phone,
            'operator_code' => $transfer->operator_code,
            'amount' => (string) $transfer->amount,
        ], array_intersect_key($data, array_flip(['type_code', 'beneficiary_phone', 'operator_code', 'amount'])));
        [$type, $operator, $phone, $amount] = $this->validated($merged);

        $at = isset($data['transfer_at']) ? CarbonImmutable::parse($data['transfer_at']) : CarbonImmutable::instance($transfer->transfer_at);
        $businessDate = $this->clock->businessDate($actor->shop, $at);
        $this->guard->assertOpen($transfer->user_id, $businessDate, $transfer->shop_id);

        $before = $transfer->only(['type_code', 'beneficiary_phone', 'operator_code', 'amount', 'business_date']);

        return DB::transaction(function () use ($transfer, $actor, $type, $operator, $phone, $amount, $at, $businessDate, $data, $before) {
            $transfer->forceFill([
                'type_code' => $type,
                'operator_code' => $operator,
                'beneficiary_phone' => $phone,
                'beneficiary_name' => array_key_exists('beneficiary_name', $data) ? $data['beneficiary_name'] : $transfer->beneficiary_name,
                'amount' => $amount,
                'transfer_at' => $at,
                'business_date' => $businessDate,
                'note' => array_key_exists('note', $data) ? $data['note'] : $transfer->note,
                'version' => $transfer->version + 1,
            ])->save();
            $this->audit->change('transfer', $transfer->id, 'update', $transfer->shop_id, $actor, $before, $transfer->only(['type_code', 'beneficiary_phone', 'operator_code', 'amount', 'business_date']));

            return $transfer->refresh();
        });
    }

    public function cancel(User $actor, Transfer $transfer, ?string $reason = null): Transfer
    {
        $this->assertEditable($actor, $transfer);

        return DB::transaction(function () use ($actor, $transfer, $reason) {
            $transfer->forceFill([
                'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $actor->id,
                'cancel_reason' => $reason, 'version' => $transfer->version + 1,
            ])->save();
            $this->audit->change('transfer', $transfer->id, 'cancel', $transfer->shop_id, $actor, ['status' => 'valid'], ['status' => 'cancelled'], $reason);

            return $transfer->refresh();
        });
    }

    private function assertEditable(User $actor, Transfer $transfer): void
    {
        if ($transfer->status !== 'valid') {
            throw new DomainRuleException('Ce transfert est déjà annulé.', 'already_cancelled');
        }
        if ($actor->isEmployee() && ($transfer->user_id !== $actor->id || ! $actor->hasPermission(Permission::TransfersEdit))) {
            throw DomainRuleException::forbidden();
        }
        if (! $actor->isOwner() && ! $actor->isEmployee()) {
            throw DomainRuleException::forbidden();
        }
        $this->guard->assertOpen($transfer->user_id, $transfer->business_date->toDateString(), $transfer->shop_id);
    }

    /** @return array{0: string, 1: ?string, 2: string, 3: string} */
    private function validated(array $data): array
    {
        $type = (string) ($data['type_code'] ?? '');
        if (! TransferType::query()->where('code', $type)->where('is_active', true)->exists()) {
            throw new DomainRuleException('Type d\'opération invalide.', 'invalid_type');
        }
        $operator = $data['operator_code'] ?? null;
        if ($operator !== null && $operator !== '' && ! Operator::query()->where('code', $operator)->where('is_active', true)->exists()) {
            throw new DomainRuleException('Opérateur invalide.', 'invalid_operator');
        }
        $phone = PhoneNormalizer::normalize((string) ($data['beneficiary_phone'] ?? ''), (string) config('mcom.default_country_code'));
        if ($phone === null) {
            throw new DomainRuleException('Numéro de téléphone invalide.', 'invalid_phone');
        }
        $amount = Decimal::round((string) ($data['amount'] ?? '0'), 2);
        if (Decimal::cmp($amount, '0') <= 0) {
            throw new DomainRuleException('Le montant doit être supérieur à zéro.', 'invalid_amount');
        }

        return [$type, ($operator === '' ? null : $operator), $phone, $amount];
    }
}
