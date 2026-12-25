<?php

namespace App\Services\Paiement\Passerelle;

use App\Models\Paiements\PasserellePaiement;
use App\Models\Paiements\ReversementCompagnie;
use App\Models\Paiements\TransactionPaiement;
use App\Models\Paiements\TypePaiement;
use App\Models\Reservation\Reservation;
use App\Models\Utilisateurs\Utilisateur;
use App\Models\Voitures\SiegeReserve;
use App\Services\Notification\NotificationService;
use App\Services\Reservation\PaiementReservationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Passerelle de paiement mobile money : l'argent du client arrive sur le compte marchand
 * FANDRIO chez l'opérateur choisi, FANDRIO garde sa commission (5 % du prix du billet)
 * et reverse le reste au numéro de la compagnie CHEZ LE MÊME OPÉRATEUR.
 * C'est le seul moyen de payer un billet dans l'application : un opérateur désactivé
 * n'est simplement pas proposé au client.
 */
class PasserelleService
{
    public const TAUX_COMMISSION = 0.05;

    /** Attentes entre deux tentatives de reversement (minutes) ; au-delà : bloqué. */
    private const ATTENTES_REVERSEMENT = [1, 5, 15, 60, 240];

    /** @var array<int, PasserellePaiement>|null */
    /** Réglages lus en base, gardés quelques secondes seulement (processus Octane longs). */
    private ?array $reglages = null;
    private float $reglagesLusA = 0;

    public function __construct(private PaiementReservationService $paiements)
    {
    }

    // ---------------------------------------------------------------------------------
    // Réglages et pilotes
    // ---------------------------------------------------------------------------------

    /** @return array<int, PasserellePaiement> réglages par type_paie_id */
    public function reglages(): array
    {
        if ($this->reglages === null || microtime(true) - $this->reglagesLusA > 5) {
            $this->reglages = PasserellePaiement::all()->keyBy('type_paie_id')->all();
            $this->reglagesLusA = microtime(true);
        }
        return $this->reglages;
    }

    /** À appeler après une modification des réglages. */
    public function oublierReglages(): void
    {
        $this->reglages = null;
    }

    public function reglage(int $typePaieId): ?PasserellePaiement
    {
        return $this->reglages()[$typePaieId] ?? null;
    }

    /** Pilote à utiliser pour un opérateur (selon son réglage), ou null s'il est désactivé. */
    public function pilote(int $typePaieId): ?PiloteMobileMoney
    {
        $r = $this->reglage($typePaieId);
        if (!$r || !$r->estAutomatique()) {
            return null;
        }
        return $r->pp_pilote === PasserellePaiement::SIMULATION ? new PiloteSimulation() : $this->piloteApi($typePaieId);
    }

    /** Pilote d'API réelle d'un opérateur, d'après son nom (MVola, Orange Money, Airtel Money). */
    public function piloteApi(int $typePaieId): ?PiloteOperateur
    {
        $nom = mb_strtolower((string) TypePaiement::where('type_paie_id', $typePaieId)->value('type_paie_nom'));
        return match (true) {
            str_contains($nom, 'mvola') => new PiloteMVola(),
            str_contains($nom, 'orange') => new PiloteOrangeMoney(),
            str_contains($nom, 'airtel') => new PiloteAirtelMoney(),
            default => null,
        };
    }

    /** Pilote qui sait lire les notifications d'un opérateur (webhook), par sa clé (mvola, orange, airtel). */
    public function piloteParCle(string $cle): ?PiloteOperateur
    {
        return match ($cle) {
            'mvola' => new PiloteMVola(),
            'orange' => new PiloteOrangeMoney(),
            'airtel' => new PiloteAirtelMoney(),
            default => null,
        };
    }

    /**
     * Ce mode de paiement de la compagnie se règle automatiquement via FANDRIO :
     * opérateur activé (simulation ou API prête), compte marchand FANDRIO renseigné pour l'API,
     * numéro de la compagnie présent et — en API réelle — vérifié.
     */
    public function estAutomatique(int $compId, int $typePaieId): bool
    {
        $r = $this->reglage($typePaieId);
        if (!$r || !$r->estAutomatique()) {
            return false;
        }
        if ($r->pp_pilote === PasserellePaiement::API && (!filled($r->pp_marchand_numero) || !$this->pilote($typePaieId)?->estPret())) {
            return false;
        }
        $mode = DB::table('fandrio_app.compagnie_paiements')
            ->where('comp_id', $compId)->where('type_paie_id', $typePaieId)->where('comp_paie_statut', 1)
            ->first(['comp_paie_numero', 'comp_paie_verifie_le']);
        if (!$mode || !filled($mode->comp_paie_numero)) {
            return false;
        }
        return $r->pp_pilote === PasserellePaiement::SIMULATION || $mode->comp_paie_verifie_le !== null;
    }

    /**
     * Opérateurs proposés au client pour une compagnie (modes chargés avec `modesPaiement`) :
     * seulement ceux qui se paient dans l'application, sans le numéro de la compagnie
     * (l'argent arrive sur le compte marchand FANDRIO). Même règle que estAutomatique(),
     * sans requête supplémentaire.
     */
    public function modesClient(\App\Models\Compagnies\Compagnie $compagnie): array
    {
        return $compagnie->modesPaiement
            ->filter(function ($mode) {
                if ((int) $mode->type_paie_type !== 1 || !filled($mode->pivot->comp_paie_numero ?? null)) {
                    return false;
                }
                $r = $this->reglage((int) $mode->type_paie_id);
                if (!$r || !$r->estAutomatique()) {
                    return false;
                }
                if ($r->pp_pilote === PasserellePaiement::SIMULATION) {
                    return true;
                }
                return filled($r->pp_marchand_numero) && ($mode->pivot->comp_paie_verifie_le ?? null) !== null
                    && (bool) $this->pilote((int) $mode->type_paie_id)?->estPret();
            })
            ->values()
            ->map(fn($mode) => [
                'type_paie_id' => (int) $mode->type_paie_id,
                'nom_paie' => $mode->type_paie_nom,
                'type_paie' => 'mobile_money',
                'automatique' => true,
            ])
            ->all();
    }

    // ---------------------------------------------------------------------------------
    // 1. Le client paie
    // ---------------------------------------------------------------------------------

    /**
     * Envoie la demande de paiement au téléphone du client. La réservation (statut 1) et
     * ses sièges sont prolongés le temps que le client valide.
     * @throws \RuntimeException message lisible pour le client
     */
    public function initierPaiement(Reservation $reservation, int $typePaieId, string $numeroClient, int $partPayee): TransactionPaiement
    {
        $reservation->loadMissing('voyage.trajet');
        $compId = (int) $reservation->voyage->trajet->comp_id;
        if (!$this->estAutomatique($compId, $typePaieId)) {
            throw new \RuntimeException('Ce moyen de paiement se règle avec la référence du SMS.');
        }
        $reglage = $this->reglage($typePaieId);
        $pilote = $this->pilote($typePaieId);

        $transaction = DB::transaction(function () use ($reservation, $typePaieId, $numeroClient, $partPayee, $compId, $reglage) {
            $r = Reservation::where('res_id', $reservation->res_id)->lockForUpdate()->firstOrFail();
            if ((int) $r->res_statut !== Reservation::EN_ATTENTE || ($r->date_limite_paiement && now()->greaterThan($r->date_limite_paiement))) {
                throw new \RuntimeException('Le délai de paiement est dépassé. Recommencez la réservation.');
            }
            if (TransactionPaiement::where('res_id', $r->res_id)->where('tp_statut', TransactionPaiement::EN_ATTENTE)->exists()) {
                throw new \RuntimeException('Un paiement est déjà en cours : validez-le sur votre téléphone.');
            }

            $paye = Reservation::montantAPayer((float) $r->montant_total, $partPayee);
            $commission = round((float) $r->montant_total * self::TAUX_COMMISSION, 2);
            $commission = min($commission, $paye);
            $expire = now()->addMinutes($reglage->pp_delai_minutes ?: 5);

            // Le temps de valider sur le téléphone : la réservation et ses sièges sont prolongés
            $r->update(['date_limite_paiement' => $expire, 'res_part_payee' => $partPayee, 'type_paie_id' => $typePaieId]);
            SiegeReserve::where('res_id', $r->res_id)->where('siege_statut', 3)->update(['expire_lock' => $expire]);

            return TransactionPaiement::create([
                'tp_reference' => 'FDR-' . now()->format('ymd') . '-' . strtoupper(Str::random(8)),
                'res_id' => $r->res_id,
                'comp_id' => $compId,
                'util_id' => $r->util_id,
                'type_paie_id' => $typePaieId,
                'tp_pilote' => $reglage->pp_pilote,
                'tp_environnement' => $reglage->pp_environnement,
                'tp_numero_client' => $numeroClient,
                'tp_montant' => $paye,
                'tp_commission' => $commission,
                'tp_montant_compagnie' => round($paye - $commission, 2),
                'tp_part_payee' => $partPayee,
                'tp_statut' => TransactionPaiement::EN_ATTENTE,
                'tp_expire_le' => $expire,
            ]);
        });

        try {
            $resultat = $pilote->demanderPaiement($transaction);
        } catch (\Throwable $e) {
            Log::error('Passerelle : demande de paiement impossible', ['tp' => $transaction->tp_reference, 'erreur' => $e->getMessage()]);
            $resultat = ResultatOperateur::echouee("L'opérateur ne répond pas. Réessayez dans un instant.");
        }
        $this->appliquer($transaction, $resultat);

        return $transaction->fresh();
    }

    /** Où en est le paiement (appelé par l'application pendant que le client valide). */
    public function actualiser(TransactionPaiement $transaction): TransactionPaiement
    {
        if ($transaction->tp_statut !== TransactionPaiement::EN_ATTENTE) {
            return $transaction;
        }
        if ($transaction->tp_expire_le && now()->greaterThan($transaction->tp_expire_le)) {
            TransactionPaiement::where('tp_id', $transaction->tp_id)->where('tp_statut', TransactionPaiement::EN_ATTENTE)
                ->update(['tp_statut' => TransactionPaiement::EXPIREE, 'tp_message' => 'Le paiement n’a pas été validé à temps.', 'updated_at' => now()]);
            return $transaction->fresh();
        }
        $pilote = $this->pilote((int) $transaction->type_paie_id);
        if (!$pilote) {
            return $transaction;
        }
        try {
            $this->appliquer($transaction, $pilote->statutPaiement($transaction));
        } catch (\Throwable $e) {
            Log::warning('Passerelle : état du paiement indisponible', ['tp' => $transaction->tp_reference, 'erreur' => $e->getMessage()]);
        }
        return $transaction->fresh();
    }

    /** Notification de l'opérateur (webhook) : même traitement que l'actualisation. */
    public function traiterNotification(string $tpReference, ResultatOperateur $resultat): ?TransactionPaiement
    {
        $transaction = TransactionPaiement::where('tp_reference', $tpReference)->first();
        if (!$transaction) {
            return null;
        }
        $this->appliquer($transaction, $resultat);
        return $transaction->fresh();
    }

    /** Applique la réponse de l'opérateur (idempotent : un paiement n'est confirmé qu'une fois). */
    private function appliquer(TransactionPaiement $transaction, ResultatOperateur $resultat): void
    {
        $maj = array_filter([
            'tp_reference_operateur' => $resultat->referenceOperateur,
            'tp_message' => $resultat->message ? mb_substr($resultat->message, 0, 300) : null,
            'tp_donnees' => $resultat->donnees ?: null,
        ], fn($v) => $v !== null);

        if ($resultat->statut === ResultatOperateur::REUSSIE) {
            $this->confirmer($transaction, $maj);
        } elseif ($resultat->statut === ResultatOperateur::ECHOUEE) {
            TransactionPaiement::where('tp_id', $transaction->tp_id)->where('tp_statut', TransactionPaiement::EN_ATTENTE)
                ->update($maj + ['tp_statut' => TransactionPaiement::ECHOUEE, 'updated_at' => now()]);
            // La réservation reste en attente : le client peut réessayer tant que le délai court
        } elseif ($maj) {
            TransactionPaiement::where('tp_id', $transaction->tp_id)->where('tp_statut', TransactionPaiement::EN_ATTENTE)
                ->update($maj + ['updated_at' => now()]);
        }
    }

    // ---------------------------------------------------------------------------------
    // 2. Paiement réussi : billet confirmé, commission gardée, reversement préparé
    // ---------------------------------------------------------------------------------

    private function confirmer(TransactionPaiement $transaction, array $maj): void
    {
        $issue = DB::transaction(function () use ($transaction, $maj) {
            $t = TransactionPaiement::where('tp_id', $transaction->tp_id)->lockForUpdate()->first();
            if (!$t || $t->tp_statut !== TransactionPaiement::EN_ATTENTE) {
                return null; // déjà traité (notification et actualisation en même temps)
            }
            $r = Reservation::where('res_id', $t->res_id)->lockForUpdate()->first();
            $siegesLies = $r ? SiegeReserve::where('res_id', $r->res_id)->count() : 0;
            $valable = $r && (int) $r->res_statut === Reservation::EN_ATTENTE && $siegesLies >= (int) $r->nb_voyageurs;

            if (!$valable) {
                // Payé alors que la réservation avait expiré : l'argent est chez FANDRIO, à rendre au client
                $t->update($maj + ['tp_statut' => TransactionPaiement::A_REMBOURSER, 'tp_confirme_le' => now(),
                    'tp_message' => 'Paiement reçu après la fin de la réservation : à rembourser au client.']);
                return ['a_rembourser', $t, $r];
            }

            $t->update($maj + ['tp_statut' => TransactionPaiement::REUSSIE, 'tp_confirme_le' => now()]);
            $paye = (float) $t->tp_montant;
            $r->update([
                'res_statut' => Reservation::CONFIRMEE,
                'type_paie_id' => $t->type_paie_id,
                'numero_paiement' => mb_substr((string) ($t->tp_reference_operateur ?: $t->tp_reference), 0, 50),
                'res_part_payee' => $t->tp_part_payee,
                'montant_avance' => $paye,
                'montant_restant' => round((float) $r->montant_total - $paye, 2),
                'res_paiement_soumis_le' => $t->created_at,
                'res_paiement_verifie_le' => now(),
                'date_limite_paiement' => null,
                'res_commission_prelevee' => true,
            ]);
            SiegeReserve::where('res_id', $r->res_id)->update(['siege_statut' => 1, 'expire_lock' => null]);
            $this->paiements->enregistrerEncaissement($r, $paye, 1, $t->type_paie_id, $t->tp_reference_operateur ?: $t->tp_reference, null,
                'Paiement mobile money encaissé par FANDRIO (' . $t->tp_pilote . ')');

            // Reversement à la compagnie, chez le même opérateur
            $mode = DB::table('fandrio_app.compagnie_paiements')->where('comp_id', $t->comp_id)->where('type_paie_id', $t->type_paie_id)
                ->first(['comp_paie_numero', 'comp_paie_titulaire', 'comp_paie_titulaire_operateur']);
            $rv = ReversementCompagnie::create([
                'tp_id' => $t->tp_id,
                'rv_type' => ReversementCompagnie::TYPE_PART,
                'comp_id' => $t->comp_id,
                'type_paie_id' => $t->type_paie_id,
                'rv_numero' => (string) ($mode->comp_paie_numero ?? ''),
                'rv_titulaire' => $mode->comp_paie_titulaire_operateur ?? $mode->comp_paie_titulaire ?? null,
                'rv_montant' => $t->tp_montant_compagnie,
                'rv_statut' => ReversementCompagnie::A_ENVOYER,
                'rv_prochaine_tentative' => now(),
            ]);
            return ['confirmee', $t, $r, $rv];
        });

        if (!$issue) {
            return;
        }
        [$etat, $t, $r] = $issue;

        if ($etat === 'a_rembourser') {
            $this->alerterFandrio('⚠️ Paiement à rembourser',
                "Le paiement {$t->tp_reference} (" . $this->paiements->ariary((float) $t->tp_montant) . ") est arrivé après la fin de la réservation. "
                . 'Rendez l’argent au client depuis le compte marchand FANDRIO.', (int) $t->res_id);
            return;
        }

        // Après validation : sièges en direct, notifications, reversement
        $this->paiements->diffuser($r, SiegeReserve::where('res_id', $r->res_id)->pluck('siege_numero')->all(), 'reserve');
        try {
            [$voyageInfo, $client] = $this->paiements->infos($r);
            $reste = (float) $r->fresh()->montant_restant;
            NotificationService::envoyer([
                'type' => NotificationService::TYPE_PAIEMENT_CONFIRME,
                'destinataire_type' => 1,
                'destinataire_id' => $r->util_id,
                'titre' => 'Paiement reçu — votre billet est prêt',
                'message' => "Votre paiement pour {$voyageInfo} est confirmé. "
                    . ($reste > 0 ? 'Reste à payer au guichet le jour du voyage : ' . $this->paiements->ariary($reste) . '. ' : '')
                    . NotificationService::PHRASE_BILLET_HORS_LIGNE,
                'res_id' => $r->res_id,
            ]);
            NotificationService::notifierAdminReservation((int) $t->comp_id, (int) $r->res_id, $client, $voyageInfo);
        } catch (\Throwable $e) {
            Log::warning('Passerelle : notification après paiement', ['erreur' => $e->getMessage()]);
        }
        $this->envoyerReversement($issue[3]);
    }

    // ---------------------------------------------------------------------------------
    // 3. Reversement à la compagnie
    // ---------------------------------------------------------------------------------

    /** Tente l'envoi d'un reversement ; en cas d'échec, nouvelle tentative plus tard, puis blocage. */
    public function envoyerReversement(ReversementCompagnie $reversement): ReversementCompagnie
    {
        $rv = DB::transaction(function () use ($reversement) {
            $rv = ReversementCompagnie::where('rv_id', $reversement->rv_id)->lockForUpdate()->first();
            if (!$rv || !in_array($rv->rv_statut, [ReversementCompagnie::A_ENVOYER, ReversementCompagnie::ECHOUE], true)) {
                return null;
            }
            // Marque l'envoi en cours (une seule exécution envoie, même en parallèle)
            $rv->update(['rv_tentatives' => $rv->rv_tentatives + 1, 'rv_prochaine_tentative' => now()->addMinutes(30)]);
            return $rv;
        });
        if (!$rv) {
            return $reversement->fresh();
        }

        $pilote = $this->pilote((int) $rv->type_paie_id) ?? $this->piloteSimulationSiReglage((int) $rv->type_paie_id);
        if (!filled($rv->rv_numero)) {
            $resultat = ResultatOperateur::echouee('La compagnie n’a pas de numéro chez cet opérateur.');
        } elseif ((float) $rv->rv_montant <= 0) {
            $resultat = ResultatOperateur::reussie(null, 'Rien à reverser.');
        } elseif (!$pilote) {
            $resultat = ResultatOperateur::echouee('Opérateur désactivé : envoi impossible pour le moment.');
        } else {
            try {
                $resultat = $pilote->envoyerArgent($rv);
            } catch (\Throwable $e) {
                $resultat = ResultatOperateur::echouee('Erreur de l’opérateur : ' . mb_substr($e->getMessage(), 0, 200));
            }
        }

        if ($resultat->statut === ResultatOperateur::REUSSIE) {
            $rv->update(['rv_statut' => ReversementCompagnie::ENVOYE, 'rv_envoye_le' => now(), 'rv_prochaine_tentative' => null,
                'rv_reference_operateur' => $resultat->referenceOperateur, 'rv_message' => $resultat->message]);
            return $rv->fresh();
        }

        $tentatives = (int) $rv->rv_tentatives;
        if ($tentatives >= count(self::ATTENTES_REVERSEMENT)) {
            $rv->update(['rv_statut' => ReversementCompagnie::BLOQUE, 'rv_prochaine_tentative' => null, 'rv_message' => $resultat->message]);
            $this->alerterFandrio('⚠️ Reversement bloqué',
                "Le reversement de " . $this->paiements->ariary((float) $rv->rv_montant) . " vers {$rv->rv_numero} a échoué {$tentatives} fois : {$resultat->message} "
                . 'Vérifiez le numéro de la compagnie puis relancez-le.');
        } else {
            $rv->update(['rv_statut' => ReversementCompagnie::ECHOUE, 'rv_message' => $resultat->message,
                'rv_prochaine_tentative' => now()->addMinutes(self::ATTENTES_REVERSEMENT[$tentatives] ?? 240)]);
        }
        return $rv->fresh();
    }

    /**
     * Voyage annulé par la compagnie : elle a remboursé tout le client, FANDRIO lui rend
     * la commission gardée au paiement (sur son numéro du même opérateur).
     * Idempotent : une seule restitution par paiement. Renvoie les restitutions créées.
     * @return ReversementCompagnie[]
     */
    public function rendreCommission(Reservation $reservation): array
    {
        if (!$reservation->res_commission_prelevee) {
            return [];
        }
        $creees = DB::transaction(function () use ($reservation) {
            $liste = [];
            $paiements = TransactionPaiement::where('res_id', $reservation->res_id)
                ->where('tp_statut', TransactionPaiement::REUSSIE)->where('tp_commission', '>', 0)
                ->lockForUpdate()->get();
            foreach ($paiements as $t) {
                if (ReversementCompagnie::where('tp_id', $t->tp_id)->where('rv_type', ReversementCompagnie::TYPE_COMMISSION)->exists()) {
                    continue;
                }
                $mode = DB::table('fandrio_app.compagnie_paiements')->where('comp_id', $t->comp_id)->where('type_paie_id', $t->type_paie_id)
                    ->first(['comp_paie_numero', 'comp_paie_titulaire', 'comp_paie_titulaire_operateur']);
                $liste[] = ReversementCompagnie::create([
                    'tp_id' => $t->tp_id,
                    'rv_type' => ReversementCompagnie::TYPE_COMMISSION,
                    'comp_id' => $t->comp_id,
                    'type_paie_id' => $t->type_paie_id,
                    'rv_numero' => (string) ($mode->comp_paie_numero ?? ''),
                    'rv_titulaire' => $mode->comp_paie_titulaire_operateur ?? $mode->comp_paie_titulaire ?? null,
                    'rv_montant' => $t->tp_commission,
                    'rv_statut' => ReversementCompagnie::A_ENVOYER,
                    'rv_prochaine_tentative' => now(),
                ]);
            }
            return $liste;
        });
        foreach ($creees as $rv) {
            Log::info('Passerelle : commission rendue à la compagnie', ['rv_id' => $rv->rv_id, 'res_id' => $reservation->res_id, 'montant' => (float) $rv->rv_montant]);
            $this->envoyerReversement($rv);
        }
        return $creees;
    }

    /** Relance manuelle par l'admin système (après correction du numéro, par exemple). */
    public function relancerReversement(ReversementCompagnie $rv): ReversementCompagnie
    {
        if ($rv->rv_statut === ReversementCompagnie::ENVOYE) {
            throw new \RuntimeException('Ce reversement est déjà envoyé.');
        }
        // Le numéro actuel de la compagnie (il a pu être corrigé)
        $numero = DB::table('fandrio_app.compagnie_paiements')->where('comp_id', $rv->comp_id)->where('type_paie_id', $rv->type_paie_id)->value('comp_paie_numero');
        $rv->update(['rv_statut' => ReversementCompagnie::A_ENVOYER, 'rv_tentatives' => 0, 'rv_prochaine_tentative' => now(),
            'rv_numero' => $numero ?: $rv->rv_numero]);
        return $this->envoyerReversement($rv->fresh());
    }

    /** Un reversement créé en simulation se termine en simulation, même si l'opérateur a été désactivé. */
    private function piloteSimulationSiReglage(int $typePaieId): ?PiloteMobileMoney
    {
        return $this->reglage($typePaieId)?->pp_pilote === PasserellePaiement::SIMULATION ? new PiloteSimulation() : null;
    }

    // ---------------------------------------------------------------------------------
    // 4. Suivi régulier (commande planifiée chaque minute)
    // ---------------------------------------------------------------------------------

    /** @return array{actualises:int, reversements:int} */
    public function suivre(): array
    {
        $actualises = 0;
        foreach (TransactionPaiement::where('tp_statut', TransactionPaiement::EN_ATTENTE)->orderBy('tp_id')->limit(200)->get() as $t) {
            $this->actualiser($t);
            $actualises++;
        }
        $reversements = 0;
        foreach (ReversementCompagnie::whereIn('rv_statut', [ReversementCompagnie::A_ENVOYER, ReversementCompagnie::ECHOUE])
            ->where(fn($q) => $q->whereNull('rv_prochaine_tentative')->orWhere('rv_prochaine_tentative', '<=', now()))
            ->orderBy('rv_id')->limit(100)->get() as $rv) {
            $this->envoyerReversement($rv);
            $reversements++;
        }
        return ['actualises' => $actualises, 'reversements' => $reversements];
    }

    // ---------------------------------------------------------------------------------
    // Outils
    // ---------------------------------------------------------------------------------

    /** Vérifie le numéro de reversement d'une compagnie (nom du titulaire chez l'opérateur). */
    public function verifierNumero(int $compId, int $typePaieId, int $parUtilId): array
    {
        $mode = DB::table('fandrio_app.compagnie_paiements')->where('comp_id', $compId)->where('type_paie_id', $typePaieId)->first();
        if (!$mode || !filled($mode->comp_paie_numero)) {
            throw new \RuntimeException('Renseignez d’abord le numéro de la compagnie pour cet opérateur.');
        }
        $titulaire = null;
        $pilote = $this->piloteApi($typePaieId);
        if ($pilote && $pilote->estPret()) {
            $titulaire = $pilote->titulaire((string) $mode->comp_paie_numero);
            if ($titulaire === null) {
                throw new \RuntimeException('L’opérateur ne reconnaît pas ce numéro. Vérifiez-le.');
            }
        }
        DB::table('fandrio_app.compagnie_paiements')->where('comp_paie_id', $mode->comp_paie_id)->update([
            'comp_paie_verifie_le' => now(),
            'comp_paie_verifie_par' => $parUtilId,
            'comp_paie_titulaire_operateur' => $titulaire,
        ]);
        return ['numero' => $mode->comp_paie_numero, 'titulaire' => $titulaire ?? $mode->comp_paie_titulaire, 'verifie_par_operateur' => $titulaire !== null];
    }

    private function alerterFandrio(string $titre, string $message, ?int $resId = null): void
    {
        foreach (Utilisateur::where('util_role', 3)->where('util_statut', 1)->pluck('util_id') as $id) {
            try {
                NotificationService::envoyer([
                    'type' => NotificationService::TYPE_PASSERELLE_A_TRAITER,
                    'destinataire_type' => 3,
                    'destinataire_id' => $id,
                    'titre' => $titre,
                    'message' => $message,
                ] + ($resId ? ['res_id' => $resId] : []));
            } catch (\Throwable $e) {
                // best-effort
            }
        }
    }

    /** Format commun d'une transaction pour les écrans. */
    public function formaterTransaction(TransactionPaiement $t): array
    {
        $rv = $t->relationLoaded('reversement') ? $t->reversement : null;
        $rc = $t->relationLoaded('restitution') ? $t->restitution : null;
        return [
            'reference' => $t->tp_reference,
            'res_id' => $t->res_id,
            'comp_id' => $t->comp_id,
            'operateur' => $t->relationLoaded('typePaiement') ? $t->typePaiement?->type_paie_nom : null,
            'type_paie_id' => $t->type_paie_id,
            'pilote' => $t->tp_pilote,
            'environnement' => $t->tp_environnement,
            'numero_client' => $t->tp_numero_client,
            'montant' => (float) $t->tp_montant,
            'commission' => (float) $t->tp_commission,
            'montant_compagnie' => (float) $t->tp_montant_compagnie,
            'part_payee' => $t->tp_part_payee,
            'statut' => $t->tp_statut,
            'reference_operateur' => $t->tp_reference_operateur,
            'message' => $t->tp_message,
            'expire_le' => $t->tp_expire_le?->toIso8601String(),
            'confirme_le' => $t->tp_confirme_le?->format('d/m/Y H:i'),
            'cree_le' => $t->created_at?->format('d/m/Y H:i'),
            'reversement' => $rv ? [
                'id' => $rv->rv_id,
                'statut' => $rv->rv_statut,
                'montant' => (float) $rv->rv_montant,
                'numero' => $rv->rv_numero,
                'tentatives' => $rv->rv_tentatives,
                'reference_operateur' => $rv->rv_reference_operateur,
                'message' => $rv->rv_message,
                'envoye_le' => $rv->rv_envoye_le?->format('d/m/Y H:i'),
            ] : null,
            // Commission rendue à la compagnie (voyage annulé par elle)
            'commission_rendue' => $rc ? [
                'id' => $rc->rv_id,
                'statut' => $rc->rv_statut,
                'montant' => (float) $rc->rv_montant,
                'numero' => $rc->rv_numero,
                'tentatives' => $rc->rv_tentatives,
                'reference_operateur' => $rc->rv_reference_operateur,
                'envoye_le' => $rc->rv_envoye_le?->format('d/m/Y H:i'),
            ] : null,
        ];
    }
}
