<?php

namespace App\Services;

use App\Models\AdminAuditLog;
use App\Models\ChangeLog;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Support\Str;

/** Journalisation centralisée. Les champs sensibles sont retirés avant toute écriture. */
class AuditLogger
{
    private const SENSITIVE = ['password', 'token', 'secret', 'code', 'otp', 'authorization'];

    public function security(string $event, ?User $user = null, array $meta = [], ?string $shopId = null): void
    {
        $request = request();
        SecurityEvent::query()->forceCreate([
            'user_id' => $user?->id,
            'shop_id' => $shopId ?? $user?->shop_id,
            'event' => $event,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? Str::limit((string) $request->userAgent(), 250, '') : null,
            'meta' => $this->clean($meta),
            'created_at' => now(),
        ]);
    }

    public function change(
        string $entityType,
        string $entityId,
        string $action,
        ?string $shopId,
        ?User $actor,
        ?array $before = null,
        ?array $after = null,
        ?string $reason = null,
    ): void {
        ChangeLog::query()->forceCreate([
            'shop_id' => $shopId,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'action' => $action,
            'actor_id' => $actor?->id,
            'before' => $before === null ? null : $this->clean($before),
            'after' => $after === null ? null : $this->clean($after),
            'reason' => $reason,
            'created_at' => now(),
        ]);
    }

    public function admin(User $actor, string $action, ?string $targetType = null, ?string $targetId = null, ?string $reason = null, array $meta = []): void
    {
        AdminAuditLog::query()->forceCreate([
            'actor_id' => $actor->id,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'reason' => $reason,
            'meta' => $this->clean($meta),
            'ip_address' => request()?->ip(),
            'created_at' => now(),
        ]);
    }

    private function clean(array $data): array
    {
        foreach ($data as $key => $value) {
            foreach (self::SENSITIVE as $needle) {
                if (is_string($key) && str_contains(strtolower($key), $needle)) {
                    $data[$key] = '[masqué]';
                    continue 2;
                }
            }
            if (is_array($value)) {
                $data[$key] = $this->clean($value);
            }
        }

        return $data;
    }
}
