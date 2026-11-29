<?php

namespace App\Services\Voiture;

use App\DTOs\PlanSiegeDTO;
use App\Models\Voitures\PlanSiege;
use App\Models\Voitures\Voitures;
use App\Helpers\DateFormatter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

class PlanSiegeService
{
    private const CACHE_DURATION = 60;
    private const CACHE_KEY_PREFIX = 'plan_siege_';

    /**
     * Crée un nouveau plan de sièges
     */
    public function creerPlan(PlanSiegeDTO $planSiegeDTO): array
    {
        return DB::transaction(function () use ($planSiegeDTO) {
            // Valider la structure
            $planSiegeDTO->validerConfigSieges();

            // Vérifier que la voiture existe et appartient à la compagnie
            $voiture = $this->verifierVoitureAppartientCompagnie($planSiegeDTO->voitId);

            // Vérifier si un plan existe déjà pour cette voiture
            $planExistant = PlanSiege::where('voit_id', $planSiegeDTO->voitId)->first();
            if ($planExistant) {
                throw new \Exception('Un plan de sièges existe déjà pour cette voiture. Veuillez le modifier ou le supprimer.');
            }

            // Créer le plan
            $donnees = $planSiegeDTO->convertionDonneesEnTableau();
            $plan = PlanSiege::create($donnees);

            // Invalider le cache
            $this->invaliderCacheVoiture($planSiegeDTO->voitId);

            return $this->formaterPlan($plan);
        });
    }

    /**
     * Génère automatiquement un plan de sièges pour une voiture
     * en tenant compte de la catégorie (classique, vip, premium).
     */
    public function genererPlanAutomatique(int $voitureId, int $nombrePlaces, string $categorie = 'classique'): array
    {
        return DB::transaction(function () use ($voitureId, $nombrePlaces, $categorie) {
            $config = $this->construireConfigParCategorie($nombrePlaces, $categorie);

            $plan = PlanSiege::updateOrCreate(
                ['voit_id' => $voitureId],
                [
                    'plan_nom' => 'Plan Automatique (' . ucfirst($categorie) . ')',
                    'config_sieges' => $config,
                    'plan_statut' => 1
                ]
            );

            $this->invaliderCacheVoiture($voitureId);

            return $this->formaterPlan($plan);
        });
    }

    /**
     * Construit la structure config_sieges selon la catégorie du véhicule.
     *  - classique : 2+2 (4 sièges / rangée)
     *  - vip       : 1+1 (2 sièges / rangée, larges)
     *  - premium   : 2+1 (3 sièges / rangée)
     */
    private function construireConfigParCategorie(int $nombrePlaces, string $categorie): array
    {
        $siegesParRangee = match ($categorie) {
            'vip'     => 2,
            'premium' => 3,
            default   => 4,
        };

        $lettres = range('A', chr(ord('A') + $siegesParRangee - 1));
        $rangees = [];
        $compteur = 0;
        $numeroRangee = 1;

        while ($compteur < $nombrePlaces) {
            $siegesRangee = [];
            for ($i = 0; $i < $siegesParRangee && $compteur < $nombrePlaces; $i++) {
                $compteur++;
                $siegesRangee[] = [
                    'numero' => $compteur,     // numéro de siège : entier de 1 à N
                    'lettre' => $lettres[$i],  // position dans la rangée (colonne)
                    'type'   => 'standard',
                ];
            }
            $rangees[] = [
                'numero' => $numeroRangee,
                'sieges' => $siegesRangee,
            ];
            $numeroRangee++;
        }

        return [
            'categorie'        => $categorie,
            'sieges_par_rangee'=> $siegesParRangee,
            'rangees'          => $rangees,
        ];
    }

    /**
     * Enregistre le plan dessiné par la compagnie (éditeur de plan).
     *
     * $grille : rangées de cases 'C' (chauffeur), 'S' (siège), '-' (vide/couloir).
     * Met à jour le nombre de places du véhicule et la capacité de ses voyages
     * à venir. Refusé si un siège déjà vendu ou en cours de paiement sur un
     * voyage programmé / en cours n'existe plus dans le nouveau plan.
     */
    public function enregistrerGrille(int $voitureId, array $grille): array
    {
        $voiture = $this->verifierVoitureAppartientCompagnie($voitureId);

        // ── Validation de la forme ──
        $nbRangees = count($grille);
        if ($nbRangees < 1 || $nbRangees > 25) {
            throw new \InvalidArgumentException('Le plan doit avoir entre 1 et 25 rangées.');
        }
        $largeur = count($grille[0] ?? []);
        if ($largeur < 2 || $largeur > 6) {
            throw new \InvalidArgumentException('Une rangée doit avoir entre 2 et 6 cases.');
        }
        $chauffeurs = 0;
        $places = 0;
        foreach ($grille as $rangee) {
            if (!is_array($rangee) || count($rangee) !== $largeur) {
                throw new \InvalidArgumentException('Toutes les rangées doivent avoir la même largeur.');
            }
            foreach ($rangee as $case) {
                if (!in_array($case, [PlanSiege::CASE_CHAUFFEUR, PlanSiege::CASE_SIEGE, PlanSiege::CASE_VIDE], true)) {
                    throw new \InvalidArgumentException('Case de plan invalide.');
                }
                $chauffeurs += $case === PlanSiege::CASE_CHAUFFEUR ? 1 : 0;
                $places += $case === PlanSiege::CASE_SIEGE ? 1 : 0;
            }
        }
        if ($chauffeurs > 1) {
            throw new \InvalidArgumentException('Le plan ne peut avoir qu\'un seul chauffeur.');
        }
        if ($places < 1 || $places > 80) {
            throw new \InvalidArgumentException('Le plan doit avoir entre 1 et 80 places.');
        }

        // Rangées vides en fin de plan : inutiles
        while (count($grille) > 1 && !in_array(PlanSiege::CASE_SIEGE, end($grille), true) && !in_array(PlanSiege::CASE_CHAUFFEUR, end($grille), true)) {
            array_pop($grille);
        }

        return DB::transaction(function () use ($voiture, $grille, $places) {
            // Voyages actifs de ce véhicule (programmés ou en cours)
            $voyages = DB::table('fandrio_app.voyages')
                ->where('voit_id', $voiture->voit_id)
                ->whereIn('voyage_statut', [1, 2])
                ->lockForUpdate()
                ->get(['voyage_id', 'voyage_date', 'places_reservees']);
            $voyageIds = $voyages->pluck('voyage_id');

            if ($voyageIds->isNotEmpty()) {
                // Plus grand numéro de siège vendu ou en cours de paiement
                $plusGrand = (int) DB::table('fandrio_app.reservation_voyageurs as rv')
                    ->join('fandrio_app.reservations as r', 'r.res_id', '=', 'rv.res_id')
                    ->whereIn('r.voyage_id', $voyageIds)
                    ->whereIn('r.res_statut', [1, 2, 3])
                    ->max('rv.place_numero');
                if ($plusGrand > $places) {
                    throw new \InvalidArgumentException(
                        "Le siège {$plusGrand} est déjà vendu sur un voyage à venir de ce véhicule : le plan doit garder au moins {$plusGrand} places."
                    );
                }
            }

            $plan = PlanSiege::where('voit_id', $voiture->voit_id)->first();
            $config = [
                'version' => 2,
                'grille' => array_values(array_map('array_values', $grille)),
            ];
            if ($plan) {
                $plan->update(['config_sieges' => $config, 'plan_nom' => 'Plan personnalisé', 'plan_statut' => 1]);
            } else {
                $plan = PlanSiege::create([
                    'voit_id' => $voiture->voit_id,
                    'config_sieges' => $config,
                    'plan_nom' => 'Plan personnalisé',
                    'plan_statut' => 1,
                ]);
            }

            // Capacité du véhicule et de ses voyages actifs
            $voiture->update(['voit_places' => $places]);
            if ($voyageIds->isNotEmpty()) {
                DB::table('fandrio_app.voyages')
                    ->whereIn('voyage_id', $voyageIds)
                    ->where('places_reservees', '<=', $places)
                    ->update(['places_disponibles' => $places]);
                foreach ($voyageIds as $id) {
                    Cache::forget('sieges_voyage_' . $id); // cache du plan d'un voyage (SiegeService)
                }
            }

            $this->invaliderCacheVoiture($voiture->voit_id);

            return $this->formaterPlan($plan->fresh('voiture'));
        });
    }

    /**
     * Met à jour un plan de sièges existant
     */
    public function mettreAJourPlan(int $planId, PlanSiegeDTO $planSiegeDTO): array
    {
        return DB::transaction(function () use ($planId, $planSiegeDTO) {
            $plan = PlanSiege::findOrFail($planId);

            // Vérifier que la voiture appartient à la compagnie
            $this->verifierVoitureAppartientCompagnie($plan->voit_id);

            // Valider la nouvelle configuration si elle est fournie
            if (!empty($planSiegeDTO->configSieges)) {
                $planSiegeDTO->validerConfigSieges();
            }

            // Préparer les données à mettre à jour
            $donneesUpdate = [];
            if ($planSiegeDTO->planNom) {
                $donneesUpdate['plan_nom'] = $planSiegeDTO->planNom;
            }
            if (!empty($planSiegeDTO->configSieges)) {
                $donneesUpdate['config_sieges'] = $planSiegeDTO->configSieges;
            }
            if ($planSiegeDTO->planStatut) {
                $donneesUpdate['plan_statut'] = $planSiegeDTO->planStatut;
            }

            $plan->update($donneesUpdate);

            // Invalider le cache
            $this->invaliderCacheVoiture($plan->voit_id);

            return $this->formaterPlan($plan);
        });
    }

    /**
     * Récupère un plan de sièges
     */
    public function obtenirPlan(int $planId): array
    {
        $cacheKey = self::CACHE_KEY_PREFIX . $planId;

        // Lecture unique (has() puis get() : null si invalidé entre les deux)

        if (is_array($enCache = Cache::get($cacheKey))) {
            // Même en cache, le plan n'est servi qu'à la compagnie du véhicule
            $this->verifierVoitureAppartientCompagnie((int) ($enCache['voiture']['id'] ?? 0));
            return $enCache;
        }

        $plan = PlanSiege::findOrFail($planId);

        // Vérifier que la voiture appartient à la compagnie
        $this->verifierVoitureAppartientCompagnie($plan->voit_id);

        $formatte = $this->formaterPlan($plan);
        Cache::put($cacheKey, $formatte, self::CACHE_DURATION);

        return $formatte;
    }

    /**
     * Récupère tous les plans d'une compagnie
     */
    public function obtenirPlansCompagnie(array $filtres = []): array
    {
        $compagnieId = $this->getCompagnieUtilisateur();

        $query = PlanSiege::whereHas('voiture', function ($q) use ($compagnieId) {
            $q->where('comp_id', $compagnieId);
        });

        // Filtrer par statut
        if (isset($filtres['statut'])) {
            $query->where('plan_statut', $filtres['statut']);
        }

        // Filtrer par voiture
        if (isset($filtres['voit_id'])) {
            $query->where('voit_id', $filtres['voit_id']);
        }

        $plans = $query->with('voiture')->paginate($filtres['per_page'] ?? 15);

        return [
            'plans' => $plans->getCollection()->map(function ($plan) {
                return $this->formaterPlan($plan);
            }),
            'pagination' => [
                'total' => $plans->total(),
                'per_page' => $plans->perPage(),
                'current_page' => $plans->currentPage(),
                'last_page' => $plans->lastPage()
            ]
        ];
    }

    /**
     * Récupère le plan d'une voiture spécifique
     */
    public function obtenirPlanParVoiture(int $voitureId): array
    {
        $voiture = $this->verifierVoitureAppartientCompagnie($voitureId);

        $plan = PlanSiege::where('voit_id', $voitureId)->first();

        if (!$plan) {
            throw new \Exception('Aucun plan de sièges configuré pour cette voiture');
        }

        return $this->formaterPlan($plan);
    }

    /**
     * Supprime un plan de sièges
     */
    public function supprimerPlan(int $planId): array
    {
        return DB::transaction(function () use ($planId) {
            $plan = PlanSiege::findOrFail($planId);

            // Vérifier que la voiture appartient à la compagnie
            $this->verifierVoitureAppartientCompagnie($plan->voit_id);

            // Vérifier qu'il n'y a pas de voyages associés
            $voyagesAssocies = DB::table('fandrio_app.voyages')
                ->where('voit_id', $plan->voit_id)
                ->where('voyage_statut', 1)
                ->count();

            if ($voyagesAssocies > 0) {
                throw new \Exception('Impossible de supprimer ce plan: il existe des voyages programmés avec ce véhicule');
            }

            $voitureId = $plan->voit_id;
            $plan->delete();

            // Invalider le cache
            $this->invaliderCacheVoiture($voitureId);

            return [
                'success' => true,
                'message' => 'Plan de sièges supprimé avec succès'
            ];
        });
    }

    /**
     * Obtient les statistiques d'un plan
     */
    public function obtenirStatistiquesPlan(int $planId): array
    {
        $plan = PlanSiege::findOrFail($planId);

        // Vérifier que la voiture appartient à la compagnie
        $this->verifierVoitureAppartientCompagnie($plan->voit_id);

        $totalSieges = $plan->getNombreTotalSieges();
        $siegesParses = $plan->getSiegesParses();

        // Compter par type
        $compteurTypes = [];
        foreach ($siegesParses as $siege) {
            $type = $siege['type'];
            $compteurTypes[$type] = ($compteurTypes[$type] ?? 0) + 1;
        }

        return [
            'plan_id' => $plan->plan_id,
            'plan_nom' => $plan->plan_nom,
            'total_sieges' => $totalSieges,
            'types_sieges' => $compteurTypes,
            'nombre_rangees' => count($plan->config_sieges['rangees'] ?? []),
            'statut' => $plan->plan_statut
        ];
    }

    /**
     * Formate les informations d'un plan
     */
    private function formaterPlan(PlanSiege $plan): array
    {
        return [
            'id' => $plan->plan_id,
            'nom' => $plan->plan_nom,
            'voiture' => [
                'id' => $plan->voiture->voit_id,
                'matricule' => $plan->voiture->voit_matricule,
                'marque' => $plan->voiture->voit_marque ?? 'Inconnue',
                'modele' => $plan->voiture->voit_modele ?? 'Inconnu'
            ],
            'config_sieges' => $plan->config_sieges,
            'grille' => $plan->getGrilleAvecNumeros(),
            'nombre_total_sieges' => $plan->getNombreTotalSieges(),
            'statut' => $plan->plan_statut,
            'date_creation' => DateFormatter::formatDateTime($plan->created_at),
            'date_modification' => DateFormatter::formatDateTime($plan->updated_at)
        ];
    }

    /**
     * Vérifie que la voiture appartient à la compagnie de l'utilisateur
     */
    private function verifierVoitureAppartientCompagnie(int $voitureId): Voitures
    {
        $compagnieId = $this->getCompagnieUtilisateur();

        $voiture = Voitures::where('voit_id', $voitureId)
            ->where('comp_id', $compagnieId)
            ->first();

        if (!$voiture) {
            throw new \Exception('Voiture non trouvée ou non autorisée');
        }

        return $voiture;
    }

    /**
     * Obtient la compagnie de l'utilisateur authentifié
     */
    private function getCompagnieUtilisateur()
    {
        $utilisateur = Auth::user();

        if (!$utilisateur || !$utilisateur->comp_id) {
            throw new \Exception('Utilisateur non associé à une compagnie');
        }

        return $utilisateur->comp_id;
    }

    /**
     * Invalide le cache pour une voiture
     */
    private function invaliderCacheVoiture(int $voitureId): void
    {
        $plansVoiture = PlanSiege::where('voit_id', $voitureId)->get();
        foreach ($plansVoiture as $plan) {
            Cache::forget(self::CACHE_KEY_PREFIX . $plan->plan_id);
        }
    }
}
