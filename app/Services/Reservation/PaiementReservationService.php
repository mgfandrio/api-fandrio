<?php

namespace App\Services\Reservation;

use App\Events\SiegeUpdated;
use App\Models\Paiements\TypePaiement;
use App\Models\Reservation\Reservation;
use App\Models\Utilisateurs\Utilisateur;
use App\Models\Voitures\SiegeReserve;
use App\Services\Notification\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Paiement d'un billet en ligne, vérifié par la compagnie (solution temporaire en
 * attendant l'accès aux API mobile money des opérateurs) :
 *
 *  1. Le client envoie l'argent (tout ou la moitié) sur le numéro mobile money de la
 *     compagnie, puis saisit la référence reçue par SMS → statut 3 « paiement à vérifier ».
 *     Ses sièges restent pris ; il n'attend pas dans l'application.
 *  2. Les admins de la compagnie reçoivent une alerte (rouge) avec le détail du voyage,
 *     comparent la référence avec le SMS reçu sur leur téléphone, puis :
 *       - « Confirmer le paiement » → statut 2 : le billet (QR code) est prêt, le client est prévenu ;
 *       - « Refuser » → statut 7 : les sièges sont libérés, le client est prévenu.
 *  3. Relances : 5 min sans réponse → tous les admins ; 10 min → « en retard » (visible
 *     aussi par FANDRIO), puis toutes les 15 min. Jamais de refus automatique : un client
 *     qui a vraiment payé ne perd pas sa place.
 *
 * Reste à payer (paiement de 50 %) : réglé au guichet le jour du voyage, « Marquer comme payé ».
 * Chaque encaissement est enregistré dans `paiements` (la caisse du soir compte l'argent reçu).
 */
class PaiementReservationService
{
    /** Relances après la 2e : toutes les 15 minutes. */
    private const MINUTES_ENTRE_RELANCES = 15;

    // ---------------------------------------------------------------------
    // Vérification du paiement par la compagnie
    // ---------------------------------------------------------------------

    /**
     * La compagnie a trouvé le paiement : billet confirmé.
     * @throws \RuntimeException si la réservation n'est plus à vérifier
     */
    public function confirmer(Reservation $reservation, Utilisateur $admin): Reservation
    {
        $sieges = DB::transaction(function () use ($reservation, $admin) {
            $r = Reservation::where('res_id', $reservation->res_id)->lockForUpdate()->firstOrFail();
            if ((int) $r->res_statut !== Reservation::PAIEMENT_A_VERIFIER) {
                throw new \RuntimeException($this->dejaTraite($r));
            }

            $paye = Reservation::montantAPayer((float) $r->montant_total, (int) $r->res_part_payee);
            $r->update([
                'res_statut'              => Reservation::CONFIRMEE,
                'montant_avance'          => $paye,
                'montant_restant'         => round((float) $r->montant_total - $paye, 2),
                'res_paiement_verifie_le' => now(),
                'res_paiement_verifie_par' => $admin->util_id,
            ]);

            $this->enregistrerEncaissement($r, $paye, 1, $r->type_paie_id, $r->numero_paiement, null, 'Paiement mobile money vérifié par la compagnie');

            // Sièges définitivement réservés
            SiegeReserve::where('res_id', $r->res_id)->update(['siege_statut' => 1, 'expire_lock' => null]);
            $reservation->setRawAttributes($r->getAttributes(), true);

            return SiegeReserve::where('res_id', $r->res_id)->pluck('siege_numero')->all();
        });

        $this->diffuser($reservation, $sieges, 'reserve');

        try {
            [$voyageInfo] = $this->infos($reservation);
            $reste = (float) $reservation->montant_restant;
            NotificationService::envoyer([
                'type'              => NotificationService::TYPE_PAIEMENT_CONFIRME,
                'destinataire_type' => 1,
                'destinataire_id'   => $reservation->util_id,
                'titre'             => 'Paiement confirmé — votre billet est prêt',
                'message'           => "La compagnie a confirmé votre paiement pour {$voyageInfo}. "
                    . ($reste > 0 ? 'Reste à payer au guichet le jour du voyage : ' . $this->ariary($reste) . '. ' : '')
                    . NotificationService::PHRASE_BILLET_HORS_LIGNE,
                'res_id'            => $reservation->res_id,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Notification paiement confirmé : ' . $e->getMessage());
        }

        return $reservation;
    }

    /**
     * La compagnie n'a pas trouvé le paiement : sièges libérés, client prévenu.
     */
    public function refuser(Reservation $reservation, Utilisateur $admin, ?string $motif): Reservation
    {
        $motif = trim((string) $motif) ?: 'Paiement introuvable avec cette référence.';

        $sieges = DB::transaction(function () use ($reservation, $admin, $motif) {
            $r = Reservation::where('res_id', $reservation->res_id)->lockForUpdate()->firstOrFail();
            if ((int) $r->res_statut !== Reservation::PAIEMENT_A_VERIFIER) {
                throw new \RuntimeException($this->dejaTraite($r));
            }
            // Le trigger SQL libère places_reservees (7 n'est pas un statut actif)
            $r->update([
                'res_statut'               => Reservation::PAIEMENT_REFUSE,
                'res_paiement_verifie_le'  => now(),
                'res_paiement_verifie_par' => $admin->util_id,
                'res_paiement_refus_motif' => mb_substr($motif, 0, 300),
            ]);
            $reservation->setRawAttributes($r->getAttributes(), true);

            return $this->libererSieges($r->res_id);
        });

        $this->diffuser($reservation, $sieges, 'libere');

        try {
            [$voyageInfo] = $this->infos($reservation);
            NotificationService::envoyer([
                'type'              => NotificationService::TYPE_PAIEMENT_REFUSE,
                'destinataire_type' => 1,
                'destinataire_id'   => $reservation->util_id,
                'titre'             => 'Paiement non confirmé',
                'message'           => "La compagnie n'a pas trouvé votre paiement (référence {$reservation->numero_paiement}) pour {$voyageInfo}. Motif : {$motif} "
                    . "Vos places ont été libérées. Si vous avez bien payé, appelez la compagnie avec votre référence.",
                'res_id'            => $reservation->res_id,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Notification paiement refusé : ' . $e->getMessage());
        }

        return $reservation;
    }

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
    // Relances des paiements non vérifiés (commande planifiée chaque minute)
    // ---------------------------------------------------------------------

    public function relancer(): int
    {
        $n = 0;
        $aVerifier = Reservation::with(['voyage.trajet.provinceDepart', 'voyage.trajet.provinceArrivee', 'utilisateur'])
            ->where('res_statut', Reservation::PAIEMENT_A_VERIFIER)
            ->whereNotNull('res_paiement_soumis_le')
            ->get();

        foreach ($aVerifier as $r) {
            $minutes = (int) $r->res_paiement_soumis_le->diffInMinutes(now());
            $relances = (int) $r->res_paiement_relances;
            $du = match (true) {
                $relances === 0 => $minutes >= Reservation::MINUTES_RELANCE_VERIFICATION,
                $relances === 1 => $minutes >= Reservation::MINUTES_RETARD_VERIFICATION,
                default => $r->res_paiement_relance_le === null || $r->res_paiement_relance_le->diffInMinutes(now()) >= self::MINUTES_ENTRE_RELANCES,
            };
            if (!$du) {
                continue;
            }
            // Une seule exécution relance (deux planificateurs en parallèle)
            $pris = Reservation::where('res_id', $r->res_id)->where('res_paiement_relances', $relances)
                ->update(['res_paiement_relances' => $relances + 1, 'res_paiement_relance_le' => now()]);
            if (!$pris) {
                continue;
            }
            try {
                [$voyageInfo, $clientNom] = $this->infos($r);
                $montant = $this->ariary(Reservation::montantAPayer((float) $r->montant_total, (int) $r->res_part_payee));
                $titre = $minutes >= Reservation::MINUTES_RETARD_VERIFICATION
                    ? "⚠️ Paiement en attente depuis {$minutes} min"
                    : '⚠️ Paiement à vérifier';
                NotificationService::notifierAdminsCompagnie(
                    (int) $r->voyage->trajet->comp_id,
                    NotificationService::TYPE_PAIEMENT_A_VERIFIER,
                    $titre,
                    "{$clientNom} attend la confirmation de son paiement de {$montant} (référence {$r->numero_paiement}) pour {$voyageInfo}. "
                        . 'Comparez avec le SMS reçu puis touchez « Confirmer le paiement » ou « Refuser ».',
                    ['res_id' => $r->res_id]
                );
                $n++;
            } catch (\Throwable $e) {
                Log::warning('Relance paiement à vérifier : ' . $e->getMessage());
            }
        }

        return $n;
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

    private function dejaTraite(Reservation $r): string
    {
        return match ((int) $r->res_statut) {
            Reservation::CONFIRMEE => 'Ce paiement est déjà confirmé.',
            Reservation::PAIEMENT_REFUSE => 'Ce paiement a déjà été refusé.',
            default => 'Ce paiement n\'est plus à vérifier.',
        };
    }
}
