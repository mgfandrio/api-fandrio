<?php

namespace App\Services\Commission;

use App\Models\Commissions\Collecte;
use App\Models\Commissions\CollecteJournal;
use App\Models\Compagnies\Compagnie;
use App\Models\Reservation\Reservation;
use App\Models\Utilisateurs\Utilisateur;
use App\Services\Notification\NotificationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Commission FANDRIO versée par tranche de voyages.
 *
 * - La commission (5 %) est figée sur chaque billet vendu en ligne quand le voyage est terminé.
 * - Un voyage « compte » quand il est terminé et porte au moins un billet en ligne non encore facturé.
 * - Dès que la compagnie atteint N voyages (comm_seuil_voyages, 5 par défaut), la commission
 *   cumulée de ces N voyages devient une tranche « à verser » ; la tranche suivante démarre aussitôt.
 * - Si N n'est pas atteint, la tranche est due 30 jours après son premier voyage.
 * - Non versée : rappel chaque jour, avertissement à 7 jours, suspension à 14 jours.
 *
 * - Versement : la compagnie envoie la commission par mobile money sur un compte FANDRIO et
 *   déclare la référence ; l'admin système vérifie puis confirme (ou refuse) le versement.
 *
 * Source unique de vérité, utilisée par les commandes planifiées et les écrans.
 */
class CommissionService
{
    /** Jours après la tranche avant l'avertissement. */
    public const AVERTISSEMENT_JOURS = 7;

    /** Jours après la tranche avant la suspension (voyages masqués des clients). */
    public const GRACE_DAYS = 14;

    /** Une tranche incomplète est due au bout de ce nombre de jours après son 1er voyage. */
    public const DELAI_MAX_JOURS = 30;

    public const SEUIL_DEFAUT = 5;

    // ---------------------------------------------------------------------
    // Journal
    // ---------------------------------------------------------------------

    public function journaliser(int $compId, string $action, string $message, ?int $collId = null, ?int $utilId = null, string $acteur = CollecteJournal::ACTEUR_SYSTEME): void
    {
        try {
            CollecteJournal::create([
                'comp_id'    => $compId,
                'coll_id'    => $collId,
                'util_id'    => $utilId,
                'cj_acteur'  => $acteur,
                'cj_action'  => $action,
                'cj_message' => $message,
            ]);
        } catch (\Throwable $e) {
            // Le journal ne doit jamais bloquer une opération financière
            Log::error('Journal commission : écriture impossible', ['erreur' => $e->getMessage()]);
        }
    }

    public function journal(int $compId, int $limite = 50): array
    {
        return CollecteJournal::with('utilisateur:util_id,util_nom,util_prenom')
            ->where('comp_id', $compId)
            ->orderByDesc('created_at')->orderByDesc('cj_id')
            ->limit($limite)
            ->get()
            ->map(fn (CollecteJournal $j) => $j->enTableau())
            ->all();
    }

    // ---------------------------------------------------------------------
    // Tranches
    // ---------------------------------------------------------------------

    /**
     * Voyages terminés de la compagnie, pas encore comptés, avec au moins un billet en ligne
     * dont la commission est figée et pas encore facturée. Triés du plus ancien au plus récent.
     */
    private function voyagesACompter(int $compId)
    {
        return DB::table('fandrio_app.voyages as v')
            ->join('fandrio_app.trajets as t', 't.traj_id', '=', 'v.traj_id')
            ->where('t.comp_id', $compId)
            ->where('v.voyage_statut', 3)
            ->whereNull('v.coll_id')
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('fandrio_app.reservations as r')
                    ->whereColumn('r.voyage_id', 'v.voyage_id')
                    ->whereIn('r.res_statut', [2, 6])
                    ->where('r.res_canal', 1)
                    ->whereNull('r.coll_id')
                    ->whereNotNull('r.res_commission')->where('r.res_commission_prelevee', false);
            })
            ->orderBy('v.voyage_date')->orderBy('v.voyage_heure_depart')->orderBy('v.voyage_id')
            ->get(['v.voyage_id', 'v.voyage_date']);
    }

    /** Tranche en cours (pas encore à verser) : voyages comptés, commission cumulée, échéance. */
    public function trancheEnCours(Compagnie $compagnie): array
    {
        $voyages = $this->voyagesACompter($compagnie->comp_id);
        $seuil = (int) ($compagnie->comm_seuil_voyages ?: self::SEUIL_DEFAUT);

        $commission = $voyages->isEmpty() ? 0.0 : (float) Reservation::whereIn('voyage_id', $voyages->pluck('voyage_id'))
            ->whereIn('res_statut', [2, 6])->where('res_canal', 1)
            ->whereNull('coll_id')->whereNotNull('res_commission')->where('res_commission_prelevee', false)
            ->sum('res_commission');

        $premier = $voyages->first()?->voyage_date;
        $limite = $premier ? Carbon::parse($premier)->addDays(self::DELAI_MAX_JOURS) : null;

        return [
            'nb_voyages'          => min($voyages->count(), $seuil),
            'seuil'               => $seuil,
            'commission_cumulee'  => round($commission, 2),
            'premier_voyage'      => $premier ? Carbon::parse($premier)->format('d/m/Y') : null,
            'date_limite'         => $limite?->format('d/m/Y'),
        ];
    }

    /**
     * Crée les tranches dues pour une compagnie (idempotent). Retourne les tranches créées.
     * @return Collecte[]
     */
    public function genererTranches(Compagnie $compagnie): array
    {
        if (!$compagnie->comm_actif) {
            return [];
        }

        $seuil = (int) ($compagnie->comm_seuil_voyages ?: self::SEUIL_DEFAUT);
        $creees = [];

        // Verrou par compagnie : deux exécutions simultanées ne facturent jamais deux fois
        DB::transaction(function () use ($compagnie, $seuil, &$creees) {
            DB::select('SELECT pg_advisory_xact_lock(?, ?)', [4242, $compagnie->comp_id]);

            $voyages = $this->voyagesACompter($compagnie->comp_id);

            // 1. Tranches complètes de N voyages (rattrape aussi un éventuel retard)
            while ($voyages->count() >= $seuil) {
                $creees[] = $this->creerTranche($compagnie, $voyages->take($seuil), Collecte::MOTIF_SEUIL);
                $voyages = $voyages->slice($seuil)->values();
            }

            // 2. Tranche incomplète dont le 1er voyage date de 30 jours ou plus
            if ($voyages->isNotEmpty()
                && Carbon::parse($voyages->first()->voyage_date)->addDays(self::DELAI_MAX_JOURS)->lte(today())) {
                $creees[] = $this->creerTranche($compagnie, $voyages, Collecte::MOTIF_DELAI);
            }
        });

        // Notifications et lien de paiement après validation de la transaction
        foreach ($creees as $collecte) {
            $this->apresCreation($compagnie, $collecte);
        }

        return $creees;
    }

    private function creerTranche(Compagnie $compagnie, $voyages, string $motif): Collecte
    {
        $ids = $voyages->pluck('voyage_id')->all();

        $billets = Reservation::whereIn('voyage_id', $ids)
            ->whereIn('res_statut', [2, 6])->where('res_canal', 1)
            ->whereNull('coll_id')->whereNotNull('res_commission')->where('res_commission_prelevee', false)
            ->get(['res_id', 'montant_total', 'nb_voyageurs', 'res_commission']);

        $collecte = Collecte::create([
            'comp_id'                 => $compagnie->comp_id,
            'coll_periode_debut'      => $voyages->first()->voyage_date,
            'coll_periode_fin'        => $voyages->last()->voyage_date,
            'coll_montant_brut'       => round($billets->sum(fn ($r) => (float) $r->montant_total), 2),
            'coll_montant_commission' => round($billets->sum(fn ($r) => (float) $r->res_commission), 2),
            'coll_taux'               => 5,
            'coll_nb_reservations'    => $billets->count(),
            'coll_nb_billets'         => (int) $billets->sum(fn ($r) => (int) $r->nb_voyageurs),
            'coll_nb_voyages'         => count($ids),
            'coll_motif'              => $motif,
            'coll_statut'             => Collecte::EN_ATTENTE,
            'coll_date_prevue'        => today()->toDateString(),
            'coll_mode'               => Collecte::MODE_MANUEL,
        ]);

        // Composition figée : voyages et billets rattachés à la tranche
        DB::table('fandrio_app.voyages')->whereIn('voyage_id', $ids)->update(['coll_id' => $collecte->coll_id]);
        Reservation::whereIn('res_id', $billets->pluck('res_id'))->update(['coll_id' => $collecte->coll_id]);

        $raison = $motif === Collecte::MOTIF_SEUIL
            ? count($ids) . ' voyages atteints'
            : self::DELAI_MAX_JOURS . ' jours écoulés (' . count($ids) . ' voyage' . (count($ids) > 1 ? 's' : '') . ')';
        $this->journaliser($compagnie->comp_id, 'tranche_creee',
            "Commission à verser : {$this->ariary($collecte->coll_montant_commission)} — {$raison}.", $collecte->coll_id);

        return $collecte;
    }

    private function apresCreation(Compagnie $compagnie, Collecte $collecte): void
    {
        $montant = $this->ariary($collecte->coll_montant_commission);
        $nb = $collecte->coll_nb_voyages;

        $this->notifierAdmins($compagnie->comp_id,
            'Commission FANDRIO à verser',
            "Vos {$nb} dernier" . ($nb > 1 ? 's' : '') . " voyage" . ($nb > 1 ? 's' : '') . " sont terminés : la commission de {$montant} est à verser. "
            . "Envoyez-la par mobile money sur un compte FANDRIO, puis saisissez la référence dans Portefeuille › « J'ai versé ».");
    }

    // ---------------------------------------------------------------------
    // Versement déclaré par la compagnie, vérifié par FANDRIO
    // ---------------------------------------------------------------------

    /** Comptes mobile money de FANDRIO où verser la commission. */
    public function comptesFandrio(bool $actifsSeulement = true): array
    {
        return DB::table('fandrio_app.plateforme_comptes as pc')
            ->join('fandrio_app.types_paiement as tp', 'tp.type_paie_id', '=', 'pc.type_paie_id')
            ->when($actifsSeulement, fn ($q) => $q->where('pc.pc_actif', true))
            ->orderBy('tp.type_paie_nom')
            ->get(['pc.pc_id', 'pc.type_paie_id', 'tp.type_paie_nom', 'pc.pc_numero', 'pc.pc_titulaire', 'pc.pc_actif'])
            ->map(fn ($c) => [
                'id'           => (int) $c->pc_id,
                'type_paie_id' => (int) $c->type_paie_id,
                'operateur'    => $c->type_paie_nom,
                'numero'       => $c->pc_numero,
                'titulaire'    => $c->pc_titulaire,
                'actif'        => (bool) $c->pc_actif,
            ])->all();
    }

    /**
     * La compagnie déclare avoir envoyé la commission (référence mobile money).
     * La tranche passe « à vérifier » ; les admins système sont prévenus.
     */
    public function declarerVersement(Collecte $collecte, int $typePaieId, string $reference, int $utilId): void
    {
        DB::transaction(function () use ($collecte, $typePaieId, $reference, $utilId) {
            $c = Collecte::where('coll_id', $collecte->coll_id)->lockForUpdate()->firstOrFail();
            if ((int) $c->coll_statut !== Collecte::EN_ATTENTE) {
                throw new \RuntimeException((int) $c->coll_statut === Collecte::CONFIRMEE
                    ? 'Cette commission est déjà versée.'
                    : 'Ce versement est déjà déclaré : FANDRIO est en train de le vérifier.');
            }
            $dejaUtilisee = Collecte::where('coll_reference', $reference)->where('coll_id', '!=', $c->coll_id)
                ->whereIn('coll_statut', [Collecte::CONFIRMEE, Collecte::DECLAREE])->exists();
            if ($dejaUtilisee) {
                throw new \RuntimeException('Cette référence a déjà été utilisée pour un autre versement.');
            }
            $c->update([
                'coll_statut'       => Collecte::DECLAREE,
                'coll_reference'    => $reference,
                'coll_type_paie_id' => $typePaieId,
                'coll_declaree_le'  => now(),
                'coll_initie_par'   => $utilId,
                'coll_refus_motif'  => null,
            ]);
        });
        $collecte->refresh();

        $montant = $this->ariary($collecte->coll_montant_commission);
        $operateur = DB::table('fandrio_app.types_paiement')->where('type_paie_id', $typePaieId)->value('type_paie_nom');
        $this->journaliser($collecte->comp_id, 'versement_declare',
            "Versement de {$montant} déclaré ({$operateur}, référence {$reference}) : en attente de vérification par FANDRIO.",
            $collecte->coll_id, $utilId, CollecteJournal::ACTEUR_COMPAGNIE);

        $compNom = Compagnie::where('comp_id', $collecte->comp_id)->value('comp_nom');
        $admins = Utilisateur::where('util_role', 3)->where('util_statut', 1)->pluck('util_id');
        foreach ($admins as $id) {
            try {
                NotificationService::envoyer([
                    'type'              => NotificationService::TYPE_COMMISSION_DECLAREE,
                    'destinataire_type' => 3,
                    'destinataire_id'   => $id,
                    'titre'             => 'Commission versée à vérifier',
                    'message'           => "{$compNom} déclare avoir versé {$montant} ({$operateur}, référence {$reference}). Vérifiez la référence sur le téléphone FANDRIO puis confirmez dans Collectes.",
                ]);
            } catch (\Throwable $e) {
                // best-effort
            }
        }
    }

    /** FANDRIO ne trouve pas le versement : la tranche redevient « à verser ». */
    public function refuserVersement(Collecte $collecte, string $motif, int $adminId): void
    {
        $n = Collecte::where('coll_id', $collecte->coll_id)->where('coll_statut', Collecte::DECLAREE)
            ->update(['coll_statut' => Collecte::EN_ATTENTE, 'coll_refus_motif' => $motif, 'updated_at' => now()]);
        if (!$n) {
            throw new \RuntimeException("Ce versement n'est pas en attente de vérification.");
        }
        $collecte->refresh();
        $montant = $this->ariary($collecte->coll_montant_commission);
        $this->journaliser($collecte->comp_id, 'versement_refuse',
            "Versement de {$montant} (référence {$collecte->coll_reference}) refusé par FANDRIO : {$motif}",
            $collecte->coll_id, $adminId, CollecteJournal::ACTEUR_ADMIN);
        $this->notifierAdmins($collecte->comp_id, 'Versement de commission non trouvé',
            "FANDRIO n'a pas trouvé votre versement de {$montant} (référence {$collecte->coll_reference}). Motif : {$motif}. Vérifiez la référence et déclarez à nouveau dans Portefeuille.",
            NotificationService::TYPE_COMMISSION_REFUSEE);
    }

    // ---------------------------------------------------------------------
    // Rappels, avertissement, suspension
    // ---------------------------------------------------------------------

    /** Jours écoulés depuis que la tranche est à verser. */
    public static function joursEcoules(Collecte $c): int
    {
        return (int) $c->coll_date_prevue->copy()->startOfDay()->diffInDays(today());
    }

    /** État lisible d'une tranche non versée : a_verser | averti | suspendu. */
    public static function etat(Collecte $c): string
    {
        if ((int) $c->coll_statut === Collecte::CONFIRMEE) {
            return 'verse';
        }
        if ((int) $c->coll_statut === Collecte::DECLAREE) {
            return 'declare';
        }
        $jours = self::joursEcoules($c);
        return $jours > self::GRACE_DAYS ? 'suspendu' : ($jours >= self::AVERTISSEMENT_JOURS ? 'averti' : 'a_verser');
    }

    /**
     * Rappel quotidien de chaque tranche non versée, avertissement à 7 jours.
     * Une seule relance par jour et par tranche.
     */
    public function envoyerRappels(): array
    {
        $bilan = ['rappels' => 0, 'avertissements' => 0];

        $collectes = Collecte::with('compagnie')->where('coll_statut', Collecte::EN_ATTENTE)->get();
        foreach ($collectes as $c) {
            $jours = self::joursEcoules($c);
            if ($jours < 1) {
                continue; // la notification du jour de création suffit
            }
            $montant = $this->ariary($c->coll_montant_commission);
            $suspension = $c->coll_date_prevue->copy()->addDays(self::GRACE_DAYS + 1)->format('d/m/Y');

            if ($jours >= self::AVERTISSEMENT_JOURS && !$c->coll_avertie_le) {
                $this->notifierAdmins($c->comp_id, 'Avertissement : commission non versée',
                    "La commission de {$montant} n'est toujours pas versée depuis {$jours} jours. Sans versement, vos voyages seront masqués aux clients à partir du {$suspension}.");
                $c->update(['coll_avertie_le' => now(), 'coll_derniere_relance' => today()]);
                $this->journaliser($c->comp_id, 'avertissement', "Avertissement envoyé : {$montant} non versés depuis {$jours} jours (suspension prévue le {$suspension}).", $c->coll_id);
                $bilan['avertissements']++;
                continue;
            }

            if ($c->coll_derniere_relance && $c->coll_derniere_relance->isToday()) {
                continue;
            }
            $this->notifierAdmins($c->comp_id, 'Rappel : commission à verser',
                "La commission FANDRIO de {$montant} est à verser depuis {$jours} jour" . ($jours > 1 ? 's' : '') . ". Versez-la depuis Portefeuille.");
            $c->update(['coll_derniere_relance' => today()]);
            $this->journaliser($c->comp_id, 'rappel', "Rappel envoyé : {$montant} à verser depuis {$jours} jour" . ($jours > 1 ? 's' : '') . '.', $c->coll_id);
            $bilan['rappels']++;
        }

        return $bilan;
    }

    /** Compagnies ayant une tranche non versée depuis plus de 14 jours. */
    public function compagniesEnRetard(): array
    {
        return Collecte::where('coll_statut', Collecte::EN_ATTENTE)
            ->whereDate('coll_date_prevue', '<', now()->subDays(self::GRACE_DAYS)->toDateString())
            ->distinct()->pluck('comp_id')->all();
    }

    /** Réactive la compagnie si elle n'a plus aucune tranche en retard. */
    public function reactiverCompagnieSiAJour(int $compId): void
    {
        $encoreEnRetard = Collecte::where('comp_id', $compId)
            ->where('coll_statut', Collecte::EN_ATTENTE)
            ->whereDate('coll_date_prevue', '<', now()->subDays(self::GRACE_DAYS)->toDateString())
            ->exists();

        if (!$encoreEnRetard) {
            $n = Compagnie::where('comp_id', $compId)
                ->where('comp_suspendu_commission', true)
                ->update(['comp_suspendu_commission' => false]);
            if ($n) {
                $this->journaliser($compId, 'reactivation', 'Compagnie réactivée : ses voyages sont de nouveau visibles des clients.');
            }
        }
    }

    /**
     * Marque une tranche comme versée (confirmée par un admin système) et réactive
     * la compagnie si elle est à jour. Idempotent.
     */
    public function marquerCollecteReglee(Collecte $collecte, int $confirmePar): bool
    {
        $declaree = (int) $collecte->coll_statut === Collecte::DECLAREE;
        $n = Collecte::where('coll_id', $collecte->coll_id)
            ->whereIn('coll_statut', [Collecte::EN_ATTENTE, Collecte::DECLAREE])
            ->update([
                'coll_statut'            => Collecte::CONFIRMEE,
                'coll_date_confirmation' => now(),
                'coll_paye_le'           => $declaree ? $collecte->coll_declaree_le : now(),
                'coll_mode'              => $declaree ? Collecte::MODE_MOBILE_MONEY : Collecte::MODE_MANUEL,
                'coll_confirme_par'      => $confirmePar,
                'coll_refus_motif'       => null,
                'updated_at'             => now(),
            ]);
        if (!$n) {
            return false;
        }
        $collecte->refresh();

        $montant = $this->ariary($collecte->coll_montant_commission);
        $this->journaliser($collecte->comp_id, 'versement_confirme',
            $declaree
                ? "Versement de {$montant} (référence {$collecte->coll_reference}) vérifié et confirmé par FANDRIO."
                : "Versement de {$montant} confirmé par FANDRIO (reçu en dehors de l'application).",
            $collecte->coll_id, $confirmePar, CollecteJournal::ACTEUR_ADMIN);

        $this->notifierAdmins($collecte->comp_id, 'Commission versée — merci',
            "Votre versement de {$montant} a bien été reçu par FANDRIO.");

        $this->reactiverCompagnieSiAJour($collecte->comp_id);

        return true;
    }

    // ---------------------------------------------------------------------
    // Vue globale (admin système)
    // ---------------------------------------------------------------------

    /**
     * Où en est la commission :
     *  - a_venir     : billets en ligne vendus pour des voyages pas encore terminés (pas encore dû) ;
     *  - non_reclame : voyages terminés, commission due, tranche pas encore atteinte ;
     *  - a_verser    : tranches à verser par les compagnies (dont en_retard : 7 jours ou plus) ;
     *  - a_verifier  : versements déclarés par les compagnies, à vérifier par FANDRIO ;
     *  - encaisse    : versements confirmés, dans le portefeuille FANDRIO.
     */
    public function vueGlobale(): array
    {
        $taux = 0.05;
        $vide = ['a_venir' => 0.0, 'non_reclame' => 0.0, 'a_verser' => 0.0, 'en_retard' => 0.0, 'a_verifier' => 0.0, 'encaisse' => 0.0];
        $parCompagnie = [];

        $base = fn () => DB::table('fandrio_app.reservations as r')
            ->join('fandrio_app.voyages as v', 'v.voyage_id', '=', 'r.voyage_id')
            ->join('fandrio_app.trajets as t', 't.traj_id', '=', 'v.traj_id')
            ->whereIn('r.res_statut', [2, 6])->where('r.res_canal', 1)
            ->groupBy('t.comp_id');

        // Pas encore dû : voyages programmés ou en cours
        foreach ($base()->whereIn('v.voyage_statut', [1, 2])->selectRaw('t.comp_id, SUM(r.montant_total) AS m')->get() as $l) {
            $parCompagnie[(int) $l->comp_id] ??= $vide;
            $parCompagnie[(int) $l->comp_id]['a_venir'] = round((float) $l->m * $taux, 2);
        }
        // Dû, tranche pas encore atteinte : commission figée, pas encore dans une tranche
        foreach ($base()->whereNull('r.coll_id')->whereNotNull('r.res_commission')->where('r.res_commission_prelevee', false)->selectRaw('t.comp_id, SUM(r.res_commission) AS m')->get() as $l) {
            $parCompagnie[(int) $l->comp_id] ??= $vide;
            $parCompagnie[(int) $l->comp_id]['non_reclame'] = round((float) $l->m, 2);
        }

        $limiteRetard = now()->subDays(self::AVERTISSEMENT_JOURS)->toDateString();
        $collectes = Collecte::selectRaw('comp_id, coll_statut, SUM(coll_montant_commission) AS m, '
                . 'SUM(CASE WHEN coll_statut = 1 AND coll_date_prevue <= ? THEN coll_montant_commission ELSE 0 END) AS retard', [$limiteRetard])
            ->groupBy('comp_id', 'coll_statut')->get();
        foreach ($collectes as $c) {
            $id = (int) $c->comp_id;
            $parCompagnie[$id] ??= $vide;
            $cle = match ((int) $c->coll_statut) {
                Collecte::EN_ATTENTE => 'a_verser',
                Collecte::DECLAREE   => 'a_verifier',
                default              => 'encaisse',
            };
            $parCompagnie[$id][$cle] = round($parCompagnie[$id][$cle] + (float) $c->m, 2);
            $parCompagnie[$id]['en_retard'] = round($parCompagnie[$id]['en_retard'] + (float) $c->retard, 2);
        }

        // Commission gardée au moment du paiement (passerelle) : déjà dans le portefeuille FANDRIO
        $preleve = DB::table('fandrio_app.transactions_paiement')->where('tp_statut', 'reussie')
            ->groupBy('comp_id')->selectRaw('comp_id, SUM(tp_commission) AS m')->get();
        // ... moins la commission rendue aux compagnies (voyages annulés par elles)
        $rendue = DB::table('fandrio_app.reversements_compagnie')->where('rv_type', 'commission')
            ->groupBy('comp_id')->selectRaw('comp_id, SUM(rv_montant) AS m')->pluck('m', 'comp_id');
        foreach ($preleve as $l) {
            $id = (int) $l->comp_id;
            $parCompagnie[$id] ??= $vide;
            $parCompagnie[$id]['encaisse'] = round($parCompagnie[$id]['encaisse'] + (float) $l->m - (float) ($rendue[$id] ?? 0), 2);
        }

        $infos = Compagnie::whereIn('comp_id', array_keys($parCompagnie))
            ->get(['comp_id', 'comp_nom', 'comp_suspendu_commission', 'comm_seuil_voyages'])->keyBy('comp_id');
        $compagnies = collect($parCompagnie)->map(fn ($v, $id) => [
            'comp_id'   => (int) $id,
            'comp_nom'  => $infos[$id]->comp_nom ?? 'Compagnie supprimée',
            'suspendue' => (bool) ($infos[$id]->comp_suspendu_commission ?? false),
            'seuil'     => (int) ($infos[$id]->comm_seuil_voyages ?? self::SEUIL_DEFAUT),
            'du'        => round($v['non_reclame'] + $v['a_verser'] + $v['a_verifier'], 2),
        ] + $v)->sortByDesc('du')->values();

        $somme = fn (string $k) => round((float) $compagnies->sum($k), 2);

        return [
            'totaux' => [
                'a_venir'       => $somme('a_venir'),
                'non_reclame'   => $somme('non_reclame'),
                'a_verser'      => $somme('a_verser'),
                'en_retard'     => $somme('en_retard'),
                'a_verifier'    => $somme('a_verifier'),
                'du'            => $somme('du'),
                'encaisse'      => $somme('encaisse'),
                'encaisse_mois' => round((float) Collecte::where('coll_statut', Collecte::CONFIRMEE)
                    ->where('coll_date_confirmation', '>=', now()->startOfMonth())->sum('coll_montant_commission'), 2),
                'nb_a_verifier' => Collecte::where('coll_statut', Collecte::DECLAREE)->count(),
            ],
            'compagnies' => $compagnies,
        ];
    }

    // ---------------------------------------------------------------------
    // Outils
    // ---------------------------------------------------------------------

    public function notifierAdmins(int $compId, string $titre, string $message, int $type = 8): int
    {
        $admins = Utilisateur::where('comp_id', $compId)->where('util_role', 2)->where('util_statut', 1)->pluck('util_id');
        foreach ($admins as $id) {
            try {
                NotificationService::envoyer([
                    'type'              => $type, // 8 commission
                    'destinataire_type' => 2, // compagnie
                    'destinataire_id'   => $id,
                    'titre'             => $titre,
                    'message'           => $message,
                ]);
            } catch (\Throwable $e) {
                // best-effort
            }
        }
        return $admins->count();
    }

    public function ariary($montant): string
    {
        return number_format((float) $montant, 0, ',', ' ') . ' Ar';
    }

    /** Format commun d'une tranche pour les écrans. */
    public function formater(Collecte $c): array
    {
        $jours = (int) $c->coll_statut === Collecte::EN_ATTENTE ? self::joursEcoules($c) : 0;
        $initie = $c->relationLoaded('initiePar') ? $c->initiePar : null;
        $confirme = $c->relationLoaded('confirmePar') ? $c->confirmePar : null;

        return [
            'coll_id'            => $c->coll_id,
            'comp_id'            => $c->comp_id,
            'comp_nom'           => $c->relationLoaded('compagnie') ? $c->compagnie?->comp_nom : null,
            'periode_debut'      => $c->coll_periode_debut->format('d/m/Y'),
            'periode_fin'        => $c->coll_periode_fin->format('d/m/Y'),
            'periode_debut_raw'  => $c->coll_periode_debut->toDateString(),
            'periode_fin_raw'    => $c->coll_periode_fin->toDateString(),
            'nb_voyages'         => (int) $c->coll_nb_voyages,
            'motif'              => $c->coll_motif,
            'montant_brut'       => (float) $c->coll_montant_brut,
            'montant_commission' => (float) $c->coll_montant_commission,
            'taux'               => (float) $c->coll_taux,
            'nb_reservations'    => $c->coll_nb_reservations,
            'nb_billets'         => $c->coll_nb_billets,
            'statut'             => $c->coll_statut,
            'statut_label'       => match ((int) $c->coll_statut) { Collecte::CONFIRMEE => 'Versée', Collecte::DECLAREE => 'Versement à vérifier', default => 'À verser' },
            'etat'               => self::etat($c),
            'jours_ecoules'      => $jours,
            'date_prevue'        => $c->coll_date_prevue->format('d/m/Y'),
            'avertissement_le'   => $c->coll_date_prevue->copy()->addDays(self::AVERTISSEMENT_JOURS)->format('d/m/Y'),
            'suspension_le'      => $c->coll_date_prevue->copy()->addDays(self::GRACE_DAYS + 1)->format('d/m/Y'),
            'date_confirmation'  => $c->coll_date_confirmation?->format('d/m/Y H:i'),
            'mode'               => $c->coll_mode,
            'reference'          => $c->coll_reference,
            'operateur'          => $c->coll_type_paie_id ? DB::table('fandrio_app.types_paiement')->where('type_paie_id', $c->coll_type_paie_id)->value('type_paie_nom') : null,
            'declaree_le'        => $c->coll_declaree_le?->format('d/m/Y H:i'),
            'refus_motif'        => $c->coll_refus_motif,
            'initie_par'         => $initie ? trim($initie->util_prenom . ' ' . $initie->util_nom) : null,
            'confirme_par'       => $confirme ? trim($confirme->util_prenom . ' ' . $confirme->util_nom) : null,
            'payable'            => (int) $c->coll_statut === Collecte::EN_ATTENTE,
            'en_retard'          => (int) $c->coll_statut === Collecte::EN_ATTENTE && $jours >= self::AVERTISSEMENT_JOURS,
            'created_at'         => $c->created_at?->format('d/m/Y H:i'),
        ];
    }
}
