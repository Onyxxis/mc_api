<?php

namespace App\Exceptions;

use RuntimeException;

/** Violation d'une règle métier, traduite en réponse JSON {message, code}. */
class DomainRuleException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'rule_violation',
        public readonly int $status = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public static function locked(string $message = 'Cette journée est clôturée : l\'opération ne peut pas être modifiée.'): self
    {
        return new self($message, 'day_locked', 423);
    }

    public static function conflict(string $message, string $code = 'conflict', array $extra = []): self
    {
        return new self($message, $code, 409, $extra);
    }

    public static function forbidden(string $message = 'Action non autorisée.'): self
    {
        return new self($message, 'forbidden', 403);
    }

    public static function notFound(string $message = 'Ressource introuvable.'): self
    {
        return new self($message, 'not_found', 404);
    }
}
