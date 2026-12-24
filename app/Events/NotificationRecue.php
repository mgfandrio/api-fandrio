<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

/**
 * Signal « nouvelle notification » envoyé en direct (Reverb) au destinataire.
 * Aucun contenu (ni nom, ni montant) : le back-office relit ses notifications
 * par l'API, avec son jeton. Le canal porte un code secret propre à chaque
 * utilisateur (NotificationService::canalDe), impossible à deviner.
 */
class NotificationRecue implements ShouldBroadcast
{
    public $afterCommit = true;

    public $tries = 2;

    public function __construct(public string $canal, public int $type, public bool $urgente)
    {
    }

    public function broadcastOn(): Channel
    {
        return new Channel($this->canal);
    }

    public function broadcastAs(): string
    {
        return 'notification.recue';
    }

    public function broadcastWith(): array
    {
        return ['type' => $this->type, 'urgente' => $this->urgente];
    }
}
