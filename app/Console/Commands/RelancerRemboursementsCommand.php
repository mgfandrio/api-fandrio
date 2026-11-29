<?php

namespace App\Console\Commands;

use App\Models\Reservation\Reservation;
use App\Services\Notification\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Chaque matin :
 *  - aux compagnies : clients encore à rembourser (voyage annulé par la compagnie) ;
 *  - aux clients : remboursement envoyé mais pas encore confirmé (« Oui, reçu » / « Non »).
 *    Le client est relancé chaque jour tant qu'il n'a pas répondu.
 */
class RelancerRemboursementsCommand extends Command
{
    protected $signature = 'remboursements:relancer';
    protected $description = 'Rappelle les remboursements à faire (compagnies) et à confirmer (clients).';

    public function handle(): int
    {
        $aujourdhui = today();

        // Compagnies : un rappel par compagnie et par jour
        $aFaire = Reservation::with('voyage.trajet')
            ->where('res_remb_statut', Reservation::REMB_A_FAIRE)
            ->where('updated_at', '<', now()->subHours(12))
            ->get()
            ->groupBy(fn($r) => (int) $r->voyage?->trajet?->comp_id);
        foreach ($aFaire as $compId => $liste) {
            if (!$compId) {
                continue;
            }
            $nb = $liste->count();
            $montant = number_format((float) $liste->sum('res_remb_montant'), 0, ',', ' ');
            try {
                NotificationService::notifierAdminsCompagnie($compId, NotificationService::TYPE_REMBOURSEMENT_A_FAIRE,
                    '⚠️ Rappel : clients à rembourser',
                    "{$nb} client" . ($nb > 1 ? 's attendent' : ' attend') . " un remboursement ({$montant} Ar au total) pour un voyage que vous avez annulé. "
                        . "Le remboursement est obligatoire : envoyez l'argent puis saisissez la référence dans Remboursements.");
            } catch (\Throwable $e) {
                Log::warning('Rappel remboursements compagnie : ' . $e->getMessage());
            }
        }

        // Clients : remboursement envoyé, réception pas encore confirmée
        $aConfirmer = Reservation::with(['voyage.trajet.provinceDepart', 'voyage.trajet.provinceArrivee'])
            ->where('res_remb_statut', Reservation::REMB_FAIT)
            ->where(fn($q) => $q->whereNull('res_remb_relance_le')->orWhere('res_remb_relance_le', '<', $aujourdhui))
            ->get();
        foreach ($aConfirmer as $r) {
            $v = $r->voyage;
            $voyageInfo = ($v->trajet->provinceDepart->pro_nom ?? '') . ' → ' . ($v->trajet->provinceArrivee->pro_nom ?? '') . ' le ' . $v->voyage_date->format('d/m/Y');
            try {
                NotificationService::notifierClientRemboursementTraite((int) $r->util_id, (int) $r->res_id,
                    (float) $r->res_remb_montant, $voyageInfo, $r->res_remb_reference, true);
                $r->update(['res_remb_relance_le' => now()]);
            } catch (\Throwable $e) {
                Log::warning('Rappel remboursement client : ' . $e->getMessage());
            }
        }

        $this->info($aFaire->count() . ' compagnie(s) et ' . $aConfirmer->count() . ' client(s) relancé(s).');
        return self::SUCCESS;
    }
}
