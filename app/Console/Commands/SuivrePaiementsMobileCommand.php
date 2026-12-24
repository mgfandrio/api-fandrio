<?php

namespace App\Console\Commands;

use App\Services\Paiement\Passerelle\PasserelleService;
use Illuminate\Console\Command;

/**
 * Passerelle de paiement : chaque minute, demande l'état des paiements en attente
 * (si l'opérateur n'a pas notifié), clôt ceux qui ont expiré, et envoie ou relance
 * les reversements aux compagnies.
 */
class SuivrePaiementsMobileCommand extends Command
{
    protected $signature = 'paiements:suivre-passerelle';
    protected $description = 'Suit les paiements mobile money en attente et envoie les reversements aux compagnies.';

    public function handle(PasserelleService $passerelle): int
    {
        $bilan = $passerelle->suivre();
        if ($bilan['actualises'] || $bilan['reversements']) {
            $this->info("{$bilan['actualises']} paiement(s) suivi(s), {$bilan['reversements']} reversement(s) traité(s).");
        }
        return self::SUCCESS;
    }
}
