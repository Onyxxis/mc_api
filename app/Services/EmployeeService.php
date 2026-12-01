<?php

namespace App\Services;

use App\Domain\PhoneNormalizer;
use App\Enums\Permission;
use App\Enums\Role;
use App\Exceptions\DomainRuleException;
use App\Models\EmployeePermission;
use App\Models\NotificationSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class EmployeeService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array{user: User, temporary_password: string} */
    public function create(User $owner, array $data): array
    {
        $this->assertOwner($owner);
        [$phone, $email] = $this->contact($data);
        $this->assertUnique($phone, $email, null);
        $perms = $this->permissions($data['permissions'] ?? array_map(fn ($p) => $p->value, Permission::defaults()));
        $temp = AuthService::randomPassword();

        $user = DB::transaction(function () use ($owner, $data, $phone, $email, $perms, $temp) {
            $u = new User();
            $u->forceFill([
                'shop_id' => $owner->shop_id, 'role' => Role::Employee, 'name' => $data['name'],
                'phone' => $phone, 'email' => $email, 'password' => $temp,
                'is_active' => true, 'must_change_password' => true,
            ])->save();
            $this->writePermissions($u, $perms);
            NotificationSetting::query()->forceCreate(['user_id' => $u->id]);

            return $u;
        });
        $this->audit->change('employee', $user->id, 'create', $owner->shop_id, $owner, null, ['name' => $user->name, 'permissions' => $perms]);

        return ['user' => $user, 'temporary_password' => $temp];
    }

    public function update(User $owner, User $employee, array $data): User
    {
        $this->assertOwner($owner);
        $this->assertEmployee($employee);
        $merged = [
            'phone' => array_key_exists('phone', $data) ? $data['phone'] : $employee->phone,
            'email' => array_key_exists('email', $data) ? $data['email'] : $employee->email,
        ];
        [$phone, $email] = $this->contact($merged);
        $this->assertUnique($phone, $email, $employee->id);
        $before = $employee->only(['name', 'phone', 'email']);
        $employee->forceFill(['name' => $data['name'] ?? $employee->name, 'phone' => $phone, 'email' => $email])->save();
        $this->audit->change('employee', $employee->id, 'update', $owner->shop_id, $owner, $before, $employee->only(['name', 'phone', 'email']));

        return $employee;
    }

    /** @param list<string> $permissions */
    public function setPermissions(User $owner, User $employee, array $permissions): void
    {
        $this->assertOwner($owner);
        $this->assertEmployee($employee);
        $perms = $this->permissions($permissions);
        $before = $employee->permissionList();
        $this->writePermissions($employee, $perms);
        $this->audit->change('employee', $employee->id, 'permissions', $owner->shop_id, $owner, ['permissions' => $before], ['permissions' => $perms]);
        $this->audit->security('permissions.changed', $owner, ['employee' => $employee->id]);
    }

    public function setActive(User $owner, User $employee, bool $active): void
    {
        $this->assertOwner($owner);
        $this->assertEmployee($employee);
        $employee->forceFill(['is_active' => $active])->save();
        if (! $active) {
            $employee->tokens()->delete();   // l'historique est conservé, seules les sessions sont coupées
        }
        $this->audit->change('employee', $employee->id, $active ? 'activate' : 'deactivate', $owner->shop_id, $owner);
    }

    /** @return string mot de passe temporaire (affiché une seule fois) */
    public function resetPassword(User $owner, User $employee): string
    {
        $this->assertOwner($owner);
        $this->assertEmployee($employee);
        $temp = AuthService::randomPassword();
        $employee->forceFill(['password' => $temp, 'must_change_password' => true, 'failed_logins' => 0, 'locked_until' => null])->save();
        $employee->tokens()->delete();
        $this->audit->change('employee', $employee->id, 'password_reset', $owner->shop_id, $owner);

        return $temp;
    }

    /** @param list<string> $perms */
    private function writePermissions(User $employee, array $perms): void
    {
        EmployeePermission::query()->where('user_id', $employee->id)->delete();
        foreach ($perms as $p) {
            EmployeePermission::query()->forceCreate(['user_id' => $employee->id, 'permission' => $p]);
        }
    }

    /** @return list<string> */
    private function permissions(array $input): array
    {
        $valid = Permission::values();
        $clean = array_values(array_unique(array_map('strval', $input)));
        foreach ($clean as $p) {
            if (! in_array($p, $valid, true)) {
                throw new DomainRuleException('Permission inconnue : '.$p, 'invalid_permission');
            }
        }

        return $clean;
    }

    /** @return array{0: ?string, 1: ?string} */
    private function contact(array $data): array
    {
        $phone = ! empty($data['phone']) ? PhoneNormalizer::normalize((string) $data['phone'], (string) config('mcom.default_country_code')) : null;
        $email = ! empty($data['email']) ? mb_strtolower(trim((string) $data['email'])) : null;
        if (! empty($data['phone']) && $phone === null) {
            throw new DomainRuleException('Numéro de téléphone invalide.', 'invalid_phone');
        }
        if ($phone === null && $email === null) {
            throw new DomainRuleException('Un numéro de téléphone ou un e-mail est obligatoire.', 'identifier_required');
        }

        return [$phone, $email];
    }

    private function assertUnique(?string $phone, ?string $email, ?string $ignoreId): void
    {
        $exists = User::query()->withoutGlobalScopes()->where('id', '!=', $ignoreId ?? '')
            ->where(fn ($q) => $q->when($phone, fn ($q) => $q->orWhere('phone', $phone))->when($email, fn ($q) => $q->orWhere('email', $email)))
            ->exists();
        if ($exists) {
            throw DomainRuleException::conflict('Ce numéro ou cet e-mail est déjà utilisé.', 'identifier_taken');
        }
    }

    private function assertOwner(User $u): void
    {
        if (! $u->isOwner()) {
            throw DomainRuleException::forbidden('Action réservée au propriétaire.');
        }
    }

    private function assertEmployee(User $u): void
    {
        if (! $u->isEmployee()) {
            throw DomainRuleException::forbidden();
        }
    }
}
