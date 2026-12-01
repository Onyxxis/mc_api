<?php

namespace App\Services;

use App\Domain\PhoneNormalizer;
use App\Enums\Role;
use App\Enums\ShopStatus;
use App\Exceptions\DomainRuleException;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\Transfer;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Administration de la plateforme. Le superadministrateur n'accède qu'à des données agrégées :
 * jamais au détail des ventes, transferts ou bénéficiaires d'une boutique.
 */
class AdminService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array{shop: Shop, owner: User, temporary_password: string} */
    public function createShop(User $admin, array $data): array
    {
        $phone = ! empty($data['owner_phone']) ? PhoneNormalizer::normalize((string) $data['owner_phone'], (string) config('mcom.default_country_code')) : null;
        $email = ! empty($data['owner_email']) ? mb_strtolower(trim($data['owner_email'])) : null;
        if (($phone === null && $email === null) || (! empty($data['owner_phone']) && $phone === null)) {
            throw new DomainRuleException('Un numéro de téléphone valide ou un e-mail est obligatoire pour le propriétaire.', 'identifier_required');
        }
        $taken = User::query()->withoutGlobalScopes()->where(fn ($q) => $q->when($phone, fn ($q) => $q->orWhere('phone', $phone))->when($email, fn ($q) => $q->orWhere('email', $email)))->exists();
        if ($taken) {
            throw DomainRuleException::conflict('Ce numéro ou cet e-mail est déjà utilisé.', 'identifier_taken');
        }
        $temp = AuthService::randomPassword();

        return DB::transaction(function () use ($admin, $data, $phone, $email, $temp) {
            $shop = new Shop();
            $shop->forceFill([
                'name' => $data['shop_name'], 'status' => ShopStatus::Active,
                'currency' => $data['currency'] ?? 'XOF', 'timezone' => $data['timezone'] ?? config('mcom.default_timezone'),
            ])->save();
            $owner = new User();
            $owner->forceFill([
                'shop_id' => $shop->id, 'role' => Role::Owner, 'name' => $data['owner_name'],
                'phone' => $phone, 'email' => $email, 'password' => $temp, 'is_active' => true, 'must_change_password' => true,
            ])->save();
            $this->audit->admin($admin, 'shop.create', 'shop', $shop->id, null, ['owner_id' => $owner->id]);

            return ['shop' => $shop, 'owner' => $owner, 'temporary_password' => $temp];
        });
    }

    public function setShopStatus(User $admin, Shop $shop, ShopStatus $status, ?string $reason): Shop
    {
        if ($status !== ShopStatus::Active && ($reason === null || trim($reason) === '')) {
            throw new DomainRuleException('Un motif est obligatoire.', 'reason_required');
        }
        DB::transaction(function () use ($admin, $shop, $status, $reason) {
            $old = $shop->status->value;
            $shop->forceFill(['status' => $status, 'status_reason' => $status === ShopStatus::Active ? null : $reason])->save();
            if ($status !== ShopStatus::Active) {
                // Coupe immédiatement toutes les sessions de la boutique.
                $ids = User::query()->withoutGlobalScopes()->where('shop_id', $shop->id)->pluck('id');
                DB::table('personal_access_tokens')->where('tokenable_type', (new User())->getMorphClass())->whereIn('tokenable_id', $ids)->delete();
            }
            $this->audit->admin($admin, 'shop.status', 'shop', $shop->id, $reason, ['from' => $old, 'to' => $status->value]);
        });

        return $shop->refresh();
    }

    public function setOwnerActive(User $admin, User $owner, bool $active, ?string $reason): User
    {
        if ($owner->role !== Role::Owner) {
            throw DomainRuleException::notFound();
        }
        if (! $active && ($reason === null || trim($reason) === '')) {
            throw new DomainRuleException('Un motif est obligatoire.', 'reason_required');
        }
        $owner->forceFill(['is_active' => $active])->save();
        if (! $active) {
            $owner->tokens()->delete();
        }
        $this->audit->admin($admin, $active ? 'owner.activate' : 'owner.deactivate', 'user', $owner->id, $reason);

        return $owner;
    }

    /** Réinitialisation du mot de passe d'un propriétaire : un mot de passe temporaire est généré (affiché une fois). */
    public function resetOwnerPassword(User $admin, User $owner, ?string $reason): string
    {
        if ($owner->role !== Role::Owner) {
            throw DomainRuleException::notFound();
        }
        $temp = AuthService::randomPassword();
        $owner->forceFill(['password' => $temp, 'must_change_password' => true, 'failed_logins' => 0, 'locked_until' => null])->save();
        $owner->tokens()->delete();
        $this->audit->admin($admin, 'owner.password_reset', 'user', $owner->id, $reason);

        return $temp;
    }

    /**
     * Indicateurs globaux : uniquement des compteurs, aucun montant ni détail d'opération.
     *
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $since = now()->subDays(6)->toDateString();
        $perDay = fn (string $model, string $col) => $model::query()->withoutGlobalScopes()->where('status', 'valid')
            ->where($col, '>=', $since)->selectRaw("$col as d, count(*) as c")->groupBy($col)->orderBy($col)->get()
            ->map(fn ($r) => ['date' => substr((string) $r->d, 0, 10), 'count' => (int) $r->c])->all();

        return [
            'shops' => [
                'total' => Shop::query()->count(),
                'active' => Shop::query()->where('status', 'active')->count(),
                'suspended' => Shop::query()->where('status', 'suspended')->count(),
                'disabled' => Shop::query()->where('status', 'disabled')->count(),
            ],
            'users' => [
                'owners' => User::query()->withoutGlobalScopes()->where('role', 'owner')->count(),
                'employees' => User::query()->withoutGlobalScopes()->where('role', 'employee')->count(),
            ],
            'activity_last_7_days' => [
                'sales_records_per_day' => $perDay(Sale::class, 'sale_date'),
                'transfer_records_per_day' => $perDay(Transfer::class, 'business_date'),
            ],
        ];
    }
}
