<?php

namespace App\Services;

use App\Exceptions\DomainRuleException;
use App\Models\SyncPendingOperation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Réception des opérations enregistrées hors connexion.
 *  - idempotence : identifiant d'opération = identifiant de l'entité ;
 *  - journée verrouillée : l'opération est mise « en attente de rapprochement », sans toucher aux totaux ;
 *  - jamais d'écrasement silencieux.
 */
class SyncService
{
    public const TYPES = ['sale.create', 'transfer.create'];

    public function __construct(
        private readonly SaleService $sales,
        private readonly TransferService $transfers,
        private readonly ShopClock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<array{op_id: string, type: string, payload: array<string, mixed>}>  $ops
     * @return list<array<string, mixed>>
     */
    public function batch(User $actor, array $ops): array
    {
        $results = [];
        foreach ($ops as $op) {
            $results[] = $this->one($actor, $op);
        }
        $failed = count(array_filter($results, fn ($r) => $r['status'] === 'rejected'));
        if ($failed > 0) {
            $this->audit->security('sync.rejected_operations', $actor, ['count' => $failed]);
        }

        return $results;
    }

    /** @return array<string, mixed> */
    private function one(User $actor, array $op): array
    {
        $opId = (string) $op['op_id'];
        try {
            $payload = $op['payload'];
            $payload['id'] = $opId;
            $outcome = match ($op['type']) {
                'sale.create' => $this->sales->create($actor, $payload, ($payload['source'] ?? 'manual') === 'calculator' ? 'calculator' : 'manual'),
                'transfer.create' => $this->transfers->create($actor, $payload),
                default => throw new DomainRuleException('Type d\'opération inconnu.', 'unknown_type'),
            };

            return ['op_id' => $opId, 'status' => ($outcome['duplicate'] ?? false) ? 'duplicate' : 'synced'];
        } catch (DomainRuleException $e) {
            if ($e->errorCode === 'day_locked') {
                return $this->park($actor, $op, $opId);
            }

            return ['op_id' => $opId, 'status' => 'rejected', 'code' => $e->errorCode, 'message' => $e->getMessage()];
        } catch (ValidationException $e) {
            return ['op_id' => $opId, 'status' => 'rejected', 'code' => 'validation', 'errors' => $e->errors()];
        }
    }

    /** Met l'opération en attente de rapprochement (idempotent). */
    private function park(User $actor, array $op, string $opId): array
    {
        $existing = SyncPendingOperation::query()->where('op_id', $opId)->first();
        if ($existing === null) {
            $at = CarbonImmutable::parse($op['payload']['transfer_at'] ?? $op['payload']['sale_date'] ?? now());
            try {
                $row = new SyncPendingOperation();
                $row->forceFill([
                    'shop_id' => $actor->shop_id, 'user_id' => $actor->id, 'op_id' => $opId, 'type' => $op['type'],
                    'payload' => $op['payload'], 'status' => 'pending',
                    'business_date' => $op['type'] === 'sale.create'
                        ? ($op['payload']['sale_date'] ?? $this->clock->today($actor->shop))
                        : $this->clock->businessDate($actor->shop, $at),
                ])->save();
                $this->audit->security('sync.pending_reconciliation', $actor, ['op_id' => $opId, 'type' => $op['type']]);
            } catch (QueryException) {
                // Course avec une requête identique : l'opération est déjà en attente.
            }
        }

        return ['op_id' => $opId, 'status' => 'pending_reconciliation'];
    }

    /** Décision du propriétaire sur une opération en attente. */
    public function resolve(User $owner, string $pendingId, string $action, ?string $targetDate = null, ?string $note = null): SyncPendingOperation
    {
        if (! $owner->isOwner()) {
            throw DomainRuleException::forbidden();
        }
        $pending = SyncPendingOperation::query()->where('status', 'pending')->find($pendingId)
            ?? throw DomainRuleException::notFound('Opération en attente introuvable.');

        return DB::transaction(function () use ($owner, $pending, $action, $targetDate, $note) {
            if ($action === 'accept') {
                $author = User::query()->find($pending->user_id) ?? throw DomainRuleException::notFound('Auteur introuvable.');
                $payload = $pending->payload;
                $payload['id'] = $pending->op_id;
                $date = $targetDate ?? $pending->business_date->toDateString();
                if ($pending->type === 'sale.create') {
                    $payload['sale_date'] = $date;
                    $this->sales->create($author, $payload, ($payload['source'] ?? 'manual') === 'calculator' ? 'calculator' : 'manual');
                } else {
                    $payload['transfer_at'] = CarbonImmutable::parse($date.' 12:00:00', $owner->shop->timezone)->toIso8601String();
                    $this->transfers->create($author, $payload);
                }
                $pending->status = 'accepted';
            } else {
                $pending->status = 'rejected';
            }
            $pending->forceFill(['resolved_by' => $owner->id, 'resolved_at' => now(), 'resolution_note' => $note])->save();
            $this->audit->change('sync_operation', $pending->id, $pending->status, $pending->shop_id, $owner, null, ['target_date' => $targetDate], $note);

            return $pending;
        });
    }

    /** Validation structurelle d'un lot (taille bornée). */
    public static function validateBatch(array $input): array
    {
        return Validator::make($input, [
            'operations' => ['required', 'array', 'min:1', 'max:100'],
            'operations.*.op_id' => ['required', 'uuid', 'distinct'],
            'operations.*.type' => ['required', 'string', 'in:'.implode(',', self::TYPES)],
            'operations.*.payload' => ['required', 'array'],
        ])->validate();
    }
}
