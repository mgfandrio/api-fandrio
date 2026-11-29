<?php

namespace App\Console\Commands;

use App\Models\Notifications\Notification;
use App\Models\Reservation\Reservation;
use App\Models\Voyages\Voyage;
use App\Services\Notification\NotificationService;
use Illuminate\Console\Command;

class GestionStatutVoyagesCommand extends Command
{
    protected $signature = 'voyages:gestion-statuts';
    protected $description = 'Met à jour automatiquement les statuts des voyages : en cours, terminé, annulé avec notifications';

    private const SEUIL_RESERVATIONS = 5;
    private const TAUX_COMMISSION = 0.05; // 5%

    public function handle(): int
    {
        $now = now();
        $today = $now->toDateString();
        $currentTime = $now->format('H:i:s');

        // Places occupées par des réservations CONFIRMÉES (payées) uniquement.
        // places_reservees inclut aussi les réservations en attente (statut 1),
        // qui peuvent encore expirer et libérer leurs places.
        $placesConfirmeesSql = '(SELECT COALESCE(SUM(r.nb_voyageurs), 0)
            FROM fandrio_app.reservations r
            WHERE r.voyage_id = voyages.voyage_id AND r.res_statut = 2)';

        // 0. Réparation : En cours → Programmé pour les voyages passés "en cours"
        //    parce que pleins de réservations EN ATTENTE ensuite expirées.
        //    Départ pas encore atteint + pas plein de réservations confirmées.
        //    (Le statut 2 n'est posé que par cette commande : retour sans risque.)
        $repares = Voyage::where('voyage_statut', 2)
            ->where(function ($q) use ($today, $currentTime) {
                $q->where('voyage_date', '>', $today)
                  ->orWhere(function ($q2) use ($today, $currentTime) {
                      $q2->where('voyage_date', $today)
                         ->where('voyage_heure_depart', '>', $currentTime);
                  });
            })
            ->whereRaw("{$placesConfirmeesSql} < places_disponibles")
            ->update(['voyage_statut' => 1]);

        if ($repares > 0) {
            $this->info("→ {$repares} voyage(s) remis en programmé (places libérées par des réservations expirées)");
        }

        // 1. Programmé → En cours : places toutes réservées par des réservations confirmées
        $complets = Voyage::where('voyage_statut', 1)
            ->whereRaw("{$placesConfirmeesSql} >= places_disponibles")
            ->update(['voyage_statut' => 2]);

        if ($complets > 0) {
            $this->info("→ {$complets} voyage(s) complet(s) passé(s) en cours");
        }

        // 2. Programmé → En cours : heure de départ atteinte aujourd'hui
        $enCours = Voyage::where('voyage_statut', 1)
            ->where('voyage_date', $today)
            ->where('voyage_heure_depart', '<=', $currentTime)
            ->update(['voyage_statut' => 2]);

        if ($enCours > 0) {
            $this->info("→ {$enCours} voyage(s) démarré(s) passé(s) en cours");
        }

        // 3. Programmé/En cours → Terminé : échéance atteinte ET >= 5 réservations
        $voyagesTermines = Voyage::with(['trajet.provinceDepart', 'trajet.provinceArrivee'])
            ->whereIn('voyage_statut', [1, 2])
            ->where(function ($q) use ($today, $currentTime) {
                $q->where('voyage_date', '<', $today)
                  ->orWhere(function ($q2) use ($today, $currentTime) {
                      $q2->where('voyage_date', $today)
                         ->where('voyage_heure_depart', '<=', $currentTime);
                  });
            })
            // Assez de réservations, ou voiture déjà partie (embarquement clôturé)
            ->where(fn($q) => $q->where('places_reservees', '>=', self::SEUIL_RESERVATIONS)
                ->orWhereNotNull('voyage_suivi'))
            ->get();

        foreach ($voyagesTermines as $voyage) {
            $voyage->update([
                'voyage_statut' => 3,
                'voyage_is_active' => false,
            ]);

            // Notifier la compagnie
            $compId = $voyage->trajet->comp_id ?? null;
            if ($compId) {
                $voyageInfo = $this->formaterVoyageInfo($voyage);

                // Vérifier qu'on n'a pas déjà envoyé cette notification
                $dejaNotifie = Notification::where('notif_type', 9)
                    ->where('notif_titre', 'Voyage arrivé à échéance')
                    ->where('notif_message', 'LIKE', "%{$voyage->voyage_id}%")
                    ->whereDate('created_at', $today)
                    ->exists();

                if (!$dejaNotifie) {
                    NotificationService::notifierVoyageTermine($compId, $voyageInfo, (int)$voyage->places_reservees);
                }
            }
        }

        if ($voyagesTermines->count() > 0) {
            $this->info("→ {$voyagesTermines->count()} voyage(s) terminé(s) (≥ " . self::SEUIL_RESERVATIONS . " réservations)");
        }

        // 3bis. Gel de la commission : chaque billet payé d'un voyage Terminé, pas encore figé.
        // Étape idempotente et auto-réparatrice (whereNull) : couvre les voyages qui
        // viennent de passer Terminé ET ceux déjà terminés sans commission figée.
        $billetsAFiger = Reservation::whereIn('res_statut', [2, 6])->where('res_canal', 1) // confirmée, ou annulée par le client sans remboursement
            ->whereNull('res_commission')
            ->whereHas('voyage', fn($q) => $q->where('voyage_statut', 3)) // voyage terminé
            ->get();

        foreach ($billetsAFiger as $res) {
            $res->update([
                'res_commission'      => round((float) $res->montant_total * self::TAUX_COMMISSION, 2),
                'res_commission_taux' => self::TAUX_COMMISSION * 100, // stocké en % (5.00)
            ]);
        }

        if ($billetsAFiger->count() > 0) {
            $this->info("→ {$billetsAFiger->count()} commission(s) de billet figée(s)");
        }

        // 4. Programmé/En cours → Annulé : échéance atteinte ET < 5 réservations (mais > 0)
        $voyagesAnnulesPeuRes = Voyage::with(['trajet.provinceDepart', 'trajet.provinceArrivee'])
            ->whereIn('voyage_statut', [1, 2])
            ->where(function ($q) use ($today, $currentTime) {
                $q->where('voyage_date', '<', $today)
                  ->orWhere(function ($q2) use ($today, $currentTime) {
                      $q2->where('voyage_date', $today)
                         ->where('voyage_heure_depart', '<=', $currentTime);
                  });
            })
            ->where('places_reservees', '>', 0)
            ->where('places_reservees', '<', self::SEUIL_RESERVATIONS)
            ->whereNull('voyage_suivi') // une voiture partie n'est jamais annulée
            ->get();

        $clientsNotifies = 0;

        foreach ($voyagesAnnulesPeuRes as $voyage) {
            $voyage->update([
                'voyage_statut' => 4,
                'voyage_is_active' => false,
            ]);

            $voyageInfo = $this->formaterVoyageInfo($voyage);

            // Notifier la compagnie
            $compId = $voyage->trajet->comp_id ?? null;
            if ($compId) {
                NotificationService::notifierVoyageAnnule($compId, $voyageInfo, (int)$voyage->places_reservees);
            }

            // Notifier chaque client de l'annulation + passer leur réservation à statut 4
            // + Marquer le remboursement en attente (uniquement si paiement reçu)
            $reservations = Reservation::where('voyage_id', $voyage->voyage_id)
                ->whereIn('res_statut', [1, 2, 3])
                ->get();

            $aRembourser = 0.0;
            $nbARembourser = 0;
            foreach ($reservations as $reservation) {
                $valeurs = $reservation->valeursAnnulationCompagnie();
                if ($valeurs['res_remb_statut'] > 0) {
                    $aRembourser += (float) $valeurs['res_remb_montant'];
                    $nbARembourser++;
                }
                $reservation->update($valeurs);
                NotificationService::notifierClientVoyageAnnule(
                    $reservation->util_id,
                    $reservation->res_id,
                    $voyageInfo
                );
                $clientsNotifies++;
            }
            if ($compId && $nbARembourser > 0) {
                NotificationService::notifierRemboursementsAFaire((int) $compId, $nbARembourser, $aRembourser, $voyageInfo);
            }
        }

        if ($clientsNotifies > 0) {
            $this->info("→ {$clientsNotifies} client(s) notifié(s) de l'annulation (réservations passées à statut 4)");
        }

        if ($voyagesAnnulesPeuRes->count() > 0) {
            $this->info("→ {$voyagesAnnulesPeuRes->count()} voyage(s) annulé(s) (< " . self::SEUIL_RESERVATIONS . " réservations, remboursement requis)");
        }

        // 5. Programmé → Annulé : date+heure passée ET aucune réservation
        $annules = Voyage::where('voyage_statut', 1)
            ->where(function ($q) use ($today, $currentTime) {
                $q->where('voyage_date', '<', $today)
                  ->orWhere(function ($q2) use ($today, $currentTime) {
                      $q2->where('voyage_date', $today)
                         ->where('voyage_heure_depart', '<=', $currentTime);
                  });
            })
            ->where('places_reservees', 0)
            ->whereNull('voyage_suivi')
            ->update([
                'voyage_statut' => 4,
                'voyage_is_active' => false,
            ]);

        if ($annules > 0) {
            $this->info("→ {$annules} voyage(s) sans réservation annulé(s)");
        }

        $total = $repares + $complets + $enCours + $voyagesTermines->count() + $voyagesAnnulesPeuRes->count() + $annules;
        $this->info("Gestion statuts terminée : {$total} voyage(s) mis à jour.");

        return Command::SUCCESS;
    }

    /**
     * Formate les infos d'un voyage pour les notifications
     */
    private function formaterVoyageInfo(Voyage $voyage): string
    {
        $depart = $voyage->trajet?->provinceDepart?->pro_nom ?? 'N/A';
        $arrivee = $voyage->trajet?->provinceArrivee?->pro_nom ?? 'N/A';
        $date = $voyage->voyage_date?->format('d/m/Y') ?? '';
        $heure = $voyage->voyage_heure_depart ?? '';

        return "{$depart} → {$arrivee} le {$date}" . ($heure ? " à {$heure}" : '');
    }
}
