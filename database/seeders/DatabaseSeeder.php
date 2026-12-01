<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Operator;
use App\Models\TransferType;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->referenceLists();
        $this->superadmin();
        if (app()->environment('local')) {
            $this->call(DemoSeeder::class);
        }
    }

    private function referenceLists(): void
    {
        foreach ([['send', 'Envoi', 1], ['withdraw', 'Retrait', 2], ['deposit', 'Dépôt', 3]] as [$code, $label, $pos]) {
            TransferType::query()->firstOrCreate(['code' => $code], ['label' => $label, 'position' => $pos, 'is_active' => true]);
        }
        foreach ([['moov_money', 'Moov Money', 1], ['mixx_by_yas', 'Mixx by Yas', 2], ['other', 'Autre', 9]] as [$code, $label, $pos]) {
            Operator::query()->firstOrCreate(['code' => $code], ['label' => $label, 'position' => $pos, 'is_active' => true]);
        }
    }

    private function superadmin(): void
    {
        $cfg = config('mcom.superadmin');
        if (empty($cfg['email']) || empty($cfg['password'])) {
            $this->command?->warn('SUPERADMIN_EMAIL / SUPERADMIN_PASSWORD absents : aucun superadministrateur créé.');

            return;
        }
        if (strlen($cfg['password']) < 12) {
            throw new RuntimeException('SUPERADMIN_PASSWORD doit contenir au moins 12 caractères.');
        }
        if (User::query()->withoutGlobalScopes()->where('role', 'superadmin')->exists()) {
            return;
        }
        $u = new User();
        $u->forceFill([
            'role' => Role::Superadmin, 'name' => $cfg['name'], 'email' => mb_strtolower($cfg['email']),
            'password' => $cfg['password'], 'is_active' => true, 'must_change_password' => false,
        ])->save();
    }
}
