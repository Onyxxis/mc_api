<?php

namespace App\Services\Contracts;

/** Canal d'envoi des codes à usage unique (SMS ou e-mail). Le fournisseur réel reste interchangeable. */
interface OtpSender
{
    public function send(string $channel, string $destination, string $message): void;
}
