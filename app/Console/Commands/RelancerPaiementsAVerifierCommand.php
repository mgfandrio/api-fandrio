<?php

namespace App\Console\Commands;

use App\Services\Reservation\PaiementReservationService;
use Illuminate\Console\Command;

/**
 * Paiements envoyés par les clients et pas encore vérifiés par la compagnie :
 * relance à 5 min, puis à 10 min (« en retard »), puis toutes les 15 min.
 */
class RelancerPaiementsAVerifierCommand extends Command
{
    protected $signature = 'paiements:relancer-verifications';
    protected $description = 'Relance les compagnies qui n\'ont pas encore vérifié un paiement client.';

    public function handle(PaiementReservationService $service): int
    {
        $n = $service->relancer();
        if ($n > 0) {
            $this->info("{$n} relance(s) envoyée(s).");
        }
        return self::SUCCESS;
    }
}
