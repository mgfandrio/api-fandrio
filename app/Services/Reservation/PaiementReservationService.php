<?php

namespace App\Services\Reservation;

use App\Events\SiegeUpdated;
use App\Models\Paiements\TypePaiement;
use App\Models\Reservation\Reservation;
use App\Models\Utilisateurs\Utilisateur;
use App\Models\Voitures\SiegeReserve;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Outils communs aux paiements des billets.
 *
 * Les billets achetés dans l'application sont payés sur le compte marchand FANDRIO
 * (voir PasserelleService) : aucune vérification manuelle par la compagnie.
 * Reste à payer (paiement de 50 %) : réglé au guichet le jour du voyage, « Marquer comme payé ».
 * Chaque encaissement est enregistré dans `paiements` (la caisse du soir compte l'argent reçu).
 */
class PaiementReservationService
{
    /**
     * Le voyageur règle le reste au guichet (billet payé à moitié, en ligne ou au guichet).
     */
    public function reglerReste(Reservation $reservation, Utilisateur $admin): float
    {
        return DB::transaction(function () use ($reservation, $admin) {
            $r = Reservation::where('res_id', $reservation->res_id)->lockForUpdate()->firstOrFail();
            if ((int) $r->res_statut !== Reservation::CONFIRMEE) {
                throw new \RuntimeException('Ce billet n\'est pas confirmé.');
            }
            $reste = round((float) $r->montant_restant, 2);
            if ($reste <= 0) {
                throw new \RuntimeException('Ce billet est déjà entièrement payé.');
            }
            $r->update([
                'montant_avance'      => $r->montant_total,
                'montant_restant'     => 0,
                'res_reste_regle_le'  => now(),
                'res_reste_regle_par' => $admin->util_id,
            ]);
            $this->enregistrerEncaissement($r, $reste, 2, $this->typeEspeces(), $r->res_numero, $admin->util_id, 'Reste payé au guichet');
            $reservation->setRawAttributes($r->getAttributes(), true);

            return $reste;
        });
    }

    // ---------------------------------------------------------------------
    // Outils
    // ---------------------------------------------------------------------

    /** Libère les sièges d'une réservation ; renvoie leurs numéros (pour la diffusion). */
    public function libererSieges(int $resId): array
    {
        $numeros = SiegeReserve::where('res_id', $resId)->pluck('siege_numero')->all();
        SiegeReserve::where('res_id', $resId)->update([
            'siege_statut'   => 2,
            'utilisateur_id' => null,
            'res_id'         => null,
            'expire_lock'    => null,
        ]);
        return $numeros;
    }

    /** Diffusion temps réel du plan de sièges : best-effort, hors transaction. */
    public function diffuser(Reservation $reservation, array $sieges, string $action): void
    {
        foreach ($sieges as $numero) {
            try {
                $libre = $action === 'libere';
                broadcast(new SiegeUpdated(
                    $reservation->voyage_id,
                    $numero,
                    $action,
                    $libre ? null : $reservation->util_id,
                    ['siege' => $numero, 'statut' => $libre ? 2 : 1, 'disponible' => $libre, 'utilisateur_id' => $libre ? null : $reservation->util_id, 'expire_lock' => null]
                ))->toOthers();
            } catch (\Throwable $e) {
                Log::warning('Diffusion siège échouée : ' . $e->getMessage());
            }
        }
    }

    /** Enregistre un encaissement (avance, solde) pour l'historique et la caisse. */
    public function enregistrerEncaissement(Reservation $r, float $montant, int $type, ?int $typePaieId, ?string $reference, ?int $encaissePar, string $commentaire): void
    {
        if ($montant <= 0) {
            return;
        }
        $compId = DB::table('fandrio_app.voyages as v')->join('fandrio_app.trajets as t', 't.traj_id', '=', 'v.traj_id')
            ->where('v.voyage_id', $r->voyage_id)->value('t.comp_id');
        DB::table('fandrio_app.paiements')->insert([
            'res_id'            => $r->res_id,
            'paie_montant'      => round($montant, 2),
            'paie_type'         => $type, // 1 avance (ou totalité), 2 solde
            'paie_statut'       => 2,     // validé
            'paie_reference'    => $reference ? mb_substr($reference, 0, 100) : null,
            'paie_date'         => now(),
            'type_paie_id'      => $typePaieId ?? $this->typeEspeces(),
            'paie_encaisse_par' => $encaissePar,
            'comp_id'           => $compId,
            'paie_commentaire'  => $commentaire,
        ]);
    }

    public function typeEspeces(): ?int
    {
        return TypePaiement::whereIn('type_paie_nom', ['Cash', 'Espèces'])->value('type_paie_id')
            ?? TypePaiement::where('type_paie_type', 2)->value('type_paie_id');
    }

    /** [« Départ → Arrivée (jj/mm/aaaa à hh:mm) », nom du client] */
    public function infos(Reservation $r): array
    {
        $r->loadMissing(['voyage.trajet.provinceDepart', 'voyage.trajet.provinceArrivee', 'utilisateur']);
        $v = $r->voyage;
        $voyageInfo = ($v->trajet->provinceDepart->pro_nom ?? '?') . ' → ' . ($v->trajet->provinceArrivee->pro_nom ?? '?')
            . ' (' . $v->voyage_date->format('d/m/Y') . ' à ' . substr((string) $v->voyage_heure_depart, 0, 5) . ')';
        $client = trim(($r->utilisateur->util_prenom ?? '') . ' ' . ($r->utilisateur->util_nom ?? '')) ?: 'Un client';
        return [$voyageInfo, $client];
    }

    public function ariary(float $montant): string
    {
        return number_format($montant, 0, ',', ' ') . ' Ar';
    }
}
