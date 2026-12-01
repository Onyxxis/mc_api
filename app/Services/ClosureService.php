<?php

namespace App\Services;

use App\Exceptions\DomainRuleException;
use App\Models\ClosureEvent;
use App\Models\DayClosure;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Clôtures individuelles (employé), générale (boutique) et réouverture (propriétaire uniquement). */
class ClosureService
{
    public function __construct(
        private readonly ShopClock $clock,
        private readonly ReportService $reports,
        private readonly AuditLogger $audit,
    ) {}

    public function closeEmployee(User $actor, string $date): DayClosure
    {
        if (! $actor->isEmployee()) {
            throw new DomainRuleException('Seul un employé effectue une clôture individuelle.', 'not_employee', 403);
        }
        $this->assertDate($actor, $date);
        $key = 'user:'.$actor->id;

        return DB::transaction(function () use ($actor, $date, $key) {
            $row = DayClosure::query()->whereDate('business_date', $date)->where('scope_key', $key)->lockForUpdate()->first();
            if ($row !== null && $row->status === 'closed') {
                throw DomainRuleException::conflict('Votre journée est déjà clôturée.', 'already_closed');
            }
            $row ??= new DayClosure();
            $row->forceFill([
                'shop_id' => $actor->shop_id, 'business_date' => $date, 'scope' => 'employee', 'user_id' => $actor->id,
                'scope_key' => $key, 'status' => 'closed', 'closed_by' => $actor->id, 'closed_at' => now(),
                'reopened_by' => null, 'reopened_at' => null,
            ])->save();
            $this->event($actor, $date, 'employee', $actor->id, 'close', $this->reports->daySummary($date, $actor->id));

            return $row;
        });
    }

    public function closeShop(User $owner, string $date): DayClosure
    {
        $this->assertOwner($owner);
        $this->assertDate($owner, $date);

        return DB::transaction(function () use ($owner, $date) {
            $row = DayClosure::query()->whereDate('business_date', $date)->where('scope_key', 'shop')->lockForUpdate()->first();
            if ($row !== null && $row->status === 'closed') {
                throw DomainRuleException::conflict('La journée est déjà clôturée.', 'already_closed');
            }
            $row ??= new DayClosure();
            $row->forceFill([
                'shop_id' => $owner->shop_id, 'business_date' => $date, 'scope' => 'shop', 'user_id' => null,
                'scope_key' => 'shop', 'status' => 'closed', 'closed_by' => $owner->id, 'closed_at' => now(),
                'reopened_by' => null, 'reopened_at' => null,
            ])->save();
            $this->event($owner, $date, 'shop', null, 'close', $this->reports->daySummary($date, null));

            return $row;
        });
    }

    /** Rouvre la journée de la boutique : les clôtures individuelles de cette date sont rouvertes avec elle. */
    public function reopenShop(User $owner, string $date): void
    {
        $this->assertOwner($owner);
        DB::transaction(function () use ($owner, $date) {
            $shop = DayClosure::query()->whereDate('business_date', $date)->where('scope_key', 'shop')->where('status', 'closed')->lockForUpdate()->first();
            if ($shop === null) {
                throw new DomainRuleException('Cette journée n\'est pas clôturée.', 'not_closed', 409);
            }
            $rows = DayClosure::query()->whereDate('business_date', $date)->where('status', 'closed')->lockForUpdate()->get();
            foreach ($rows as $row) {
                $row->forceFill(['status' => 'reopened', 'reopened_by' => $owner->id, 'reopened_at' => now()])->save();
                $this->event($owner, $date, $row->scope, $row->user_id, 'reopen', null);
            }
        });
    }

    public function reopenEmployee(User $owner, string $date, string $employeeId): void
    {
        $this->assertOwner($owner);
        $row = DayClosure::query()->whereDate('business_date', $date)->where('scope_key', 'user:'.$employeeId)->where('status', 'closed')->first();
        if ($row === null) {
            throw new DomainRuleException('Aucune clôture à rouvrir pour cet employé.', 'not_closed', 409);
        }
        $row->forceFill(['status' => 'reopened', 'reopened_by' => $owner->id, 'reopened_at' => now()])->save();
        $this->event($owner, $date, 'employee', $employeeId, 'reopen', null);
    }

    /** @return array<string, mixed> */
    public function status(User $actor, string $date): array
    {
        $rows = DayClosure::query()->whereDate('business_date', $date)->get()->keyBy('scope_key');
        $shopRow = $rows->get('shop');
        $out = ['date' => $date, 'shop_closed' => $shopRow?->status === 'closed', 'shop_closed_at' => $shopRow?->closed_at];

        if ($actor->isOwner()) {
            $out['employees'] = User::query()->where('role', 'employee')->where('is_active', true)->orderBy('name')->get()
                ->map(fn (User $u) => [
                    'user_id' => $u->id, 'name' => $u->name,
                    'closed' => ($rows->get('user:'.$u->id)?->status === 'closed'),
                    'closed_at' => $rows->get('user:'.$u->id)?->closed_at,
                ])->all();
        } else {
            $mine = $rows->get('user:'.$actor->id);
            $out['closed'] = $mine?->status === 'closed';
            $out['closed_at'] = $mine?->closed_at;
            $out['locked'] = $out['shop_closed'] || $out['closed'];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function history(?string $userId = null, int $limit = 100): array
    {
        return ClosureEvent::query()->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->orderByDesc('created_at')->limit($limit)->get()
            ->map(fn (ClosureEvent $e) => [
                'id' => $e->id, 'date' => $e->business_date->toDateString(), 'scope' => $e->scope, 'user_id' => $e->user_id,
                'action' => $e->action, 'actor_id' => $e->actor_id, 'snapshot' => $e->snapshot, 'at' => $e->created_at,
            ])->all();
    }

    private function event(User $actor, string $date, string $scope, ?string $userId, string $action, ?array $snapshot): void
    {
        ClosureEvent::query()->forceCreate([
            'shop_id' => $actor->shop_id, 'business_date' => $date, 'scope' => $scope, 'user_id' => $userId,
            'action' => $action, 'actor_id' => $actor->id, 'snapshot' => $snapshot, 'created_at' => now(),
        ]);
        $this->audit->security('closure.'.$action, $actor, ['date' => $date, 'scope' => $scope, 'target' => $userId]);
    }

    private function assertOwner(User $u): void
    {
        if (! $u->isOwner()) {
            throw DomainRuleException::forbidden('Action réservée au propriétaire.');
        }
    }

    private function assertDate(User $actor, string $date): void
    {
        if ($this->clock->isFuture($actor->shop, $date)) {
            throw new DomainRuleException('Impossible de clôturer une journée future.', 'future_date');
        }
    }
}
