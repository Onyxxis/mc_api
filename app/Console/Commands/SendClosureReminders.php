<?php

namespace App\Console\Commands;

use App\Models\DayClosure;
use App\Models\NotificationSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Rappel de clôture (planifié chaque minute). Le canal d'envoi (push FCM/APNs) est à brancher :
 * par défaut le rappel est écrit dans le journal, sans donnée sensible (cahier des charges §15).
 */
class SendClosureReminders extends Command
{
    protected $signature = 'closures:remind';

    protected $description = 'Envoie les rappels de clôture de journée';

    public function handle(): int
    {
        $settings = NotificationSetting::query()->where('closure_reminder', true)->get();
        foreach ($settings as $s) {
            $user = User::query()->withoutGlobalScopes()->with('shop')->find($s->user_id);
            if ($user === null || ! $user->is_active || $user->shop === null || ! $user->shop->isActive()) {
                continue;
            }
            $now = CarbonImmutable::now($user->shop->timezone);
            if ($now->format('H:i') !== $s->reminder_time) {
                continue;
            }
            $closed = DayClosure::query()->withoutGlobalScopes()->where('shop_id', $user->shop_id)
                ->whereDate('business_date', $now->toDateString())->where('status', 'closed')
                ->whereIn('scope_key', ['shop', 'user:'.$user->id])->exists();
            if (! $closed) {
                Log::info('Rappel de clôture', ['user_id' => $user->id]);   // brancher ici le service de notification
            }
        }

        return self::SUCCESS;
    }
}
