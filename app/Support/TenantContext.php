<?php

namespace App\Support;

/**
 * Boutique « courante » de la requête. Posée uniquement par le middleware d'authentification
 * à partir de l'utilisateur connecté, jamais à partir d'un paramètre envoyé par le client.
 */
final class TenantContext
{
    private ?string $shopId = null;

    public function set(?string $shopId): void
    {
        $this->shopId = $shopId;
    }

    public function shopId(): ?string
    {
        return $this->shopId;
    }

    public function isSet(): bool
    {
        return $this->shopId !== null;
    }
}
