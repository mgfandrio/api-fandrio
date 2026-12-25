<?php

namespace App\Services\Client;

use App\Models\Voyages\Voyage;
use App\Models\Provinces\Province;
use App\Helpers\DateFormatter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class RechercheService
{
    private const CACHE_DURATION = 300; // 5 minutes pour les résultats de recherche
    private const CACHE_KEY_PREFIX = 'recherche_voyages_';

    /**
     * Recherche des voyages disponibles
     */
    public function rechercherVoyages(array $criteres): array
    {
        $cacheKey = $this->genererCleCache($criteres);

        // Utiliser le cache pour les recherches fréquentes
        // Lecture unique (has() puis get() : null si invalidé entre les deux)
        if (is_array($enCache = Cache::get($cacheKey))) {
            return $enCache;
        }

        $query = Voyage::with([
            'trajet.provinceDepart',
            'trajet.provinceArrivee',
            'trajet.compagnie.modesPaiement',
            'voiture'
        ])
        ->where('voyage_statut', 1) // Programmé
        ->where('voyage_is_active', true) // Ouvert aux réservations (non mis en pause)
        ->where('voyage_date', '>=', now()->toDateString()) // Voyages à venir
        ->ouvertsEnLigne() // départ dans plus de 2 h (après : guichet uniquement)
        ->whereRaw('places_disponibles > places_reservees') // Places disponibles
        ->join('fandrio_app.trajets as t', 'voyages.traj_id', '=', 't.traj_id')
        ->join('fandrio_app.compagnies as c', 't.comp_id', '=', 'c.comp_id')
        ->where('c.comp_statut', 1) // Compagnies actives
        ->where('c.comp_suspendu_commission', false); // Exclure les compagnies suspendues (commission impayée)

        // Appliquer les filtres
        $this->appliquerFiltres($query, $criteres);

        // Tri par défaut : date la plus proche
        $query->orderBy('voyage_date', 'asc')
              ->orderBy('voyage_heure_depart', 'asc');

        // Pagination
        $perPage = $criteres['per_page'] ?? 15;
        $voyages = $query->paginate($perPage);

        $resultat = [
            'voyages'   => $voyages->map(function($voyage) {
                return $this->formaterVoyageRecherche($voyage);
            }),
            'pagination' => [
                'total' => $voyages->total(),
                'per_page' => $voyages->perPage(),
                'current_page' => $voyages->currentPage(),
                'last_page' => $voyages->lastPage(),
            ],
            'filtres_appliques' => $criteres
        ];

        // Mettre en cache seulement les recherches sans pagination spécifique
        if($perPage == 15 && count($criteres) <= 3) {
            Cache::put($cacheKey, $resultat, self::CACHE_DURATION);
        }

        return $resultat;
    }


    /**
     * Récupère les suggestions de recherche
     */
    public function getSuggestions(): array
    {
        $cacheKey = 'suggestions_recherche';

        // Lecture unique (has() puis get() : null si invalidé entre les deux)

        if (is_array($enCache = Cache::get($cacheKey))) {

            return $enCache;

        }

        // Destinations populaires (provinces avec le plus de trajets)
        $destinationsPopulaires = DB::table('fandrio_app.trajets as t')
            ->select('p.pro_id', 'p.pro_nom', DB::raw('COUNT(*) as nombre_trajets'))
            ->join('fandrio_app.provinces as p', 't.pro_arrivee', '=', 'p.pro_id')
            ->groupBy('p.pro_id', 'p.pro_nom')
            ->orderBy('nombre_trajets', 'desc')
            ->limit(10)
            ->get()
            ->map(function($item) {
                return [
                    'id' => $item->pro_id,
                    'nom' => $item->pro_nom,
                    'type' => 'destination'
                ];
            });
        
        // Compagnies populaires 
        $compagniesPopulaires = DB::table('fandrio_app.compagnies as c')
            ->select('c.comp_id', 'c.comp_nom', DB::raw('COUNT(DISTINCT t.traj_id) as nombre_trajets'))
            ->leftJoin('fandrio_app.trajets as t', 'c.comp_id', '=', 't.comp_id')
            ->where('c.comp_statut', 1)
            ->groupBy('c.comp_id', 'c.comp_nom')
            ->orderBy('nombre_trajets', 'desc')
            ->limit(10)
            ->get()
            ->map(function($item) {
                return [
                    'id' => $item->comp_id,
                    'nom' => $item->comp_nom,
                    'type' => 'compagnie'
                ];
            });
        
        // Dates avec des voyages disponibles (7 prochains jours)
        $datesDisponibles = [];
        for ($i = 0; $i < 7; $i++) {
            $date = now()->addDays($i)->format('Y-m-d');
            $count = Voyage::where('voyage_date', $date)
                ->where('voyage_statut', 1)
                ->whereRaw('places_disponibles > places_reservees')
                ->count();

            if ($count > 0) {
                $datesDisponibles[] = [
                    'date' => $date,
                    'jour' => now()->addDays($i)->locale('fr')->dayName,
                    'nombre_voyages' => $count
                ];
            }
        }

        $suggestions = [
            'destinations_populaires' => $destinationsPopulaires,
            'compagnies_populaires' => $compagniesPopulaires,
            'dates_disponibles' => $datesDisponibles
        ];

        Cache::put($cacheKey, $suggestions, 3600); // 1 heure

        return $suggestions;
    }



    /**
     * Recupère un voyage avec tous les détails pour la reservation
     */
    public function getVoyageDetail(int $voyageId): array
    {
        $voyage = Voyage::with([
            'trajet.provinceDepart',
            'trajet.provinceArrivee',
            'trajet.compagnie.modesPaiement',
            'voiture',
            'voiture.chauffeur'
        ])
        ->where('voyage_statut', 1)
        ->findOrFail($voyageId);

        // Vérifier qu'il y a des place disponibles
        if ($voyage->estComplet()) {
            throw new \Exception('Ce voyage est complet');
        }

        // Vérifier que le voyage est à venir
        if (!$voyage->estFutur()) {
            throw new \Exception('Ce voyage a déjà eu lieu');
        }
        if (!$voyage->estOuvertEnLigne()) {
            throw new \Exception('Les réservations en ligne ferment 2 h avant le départ. Adressez-vous au guichet de la compagnie.');
        }

        return $this->formaterVoyageDetail($voyage);
    }


    /**
     * Recherche rapise par destination
     */
    public function rechercheRapide(int $provinceArriveeId, ?string $date = null): array
    {
        $query = Voyage::with([
            'trajet.provinceDepart',
            'trajet.provinceArrivee',
            'trajet.compagnie.modesPaiement'
        ])
        ->where('voyage_statut', 1)
        ->whereHas('trajet', function($q) use ($provinceArriveeId) {
            $q->where('pro_arrivee', $provinceArriveeId);
        })
        ->whereHas('trajet.compagnie', function($q) {
            $q->where('comp_statut', 1)
              ->where('comp_suspendu_commission', false); // Exclure compagnies inactives/suspendues
        })
        ->where('voyage_date', '>=', now()->toDateString())
        ->ouvertsEnLigne()
        ->whereRaw('places_disponibles > places_reservees');

        if ($date) {
            $query->where('voyage_date', $date);
        } else {
            // Par défaut, les 3 prochains jours
            $query->where('voyage_date', '<=', now()->addDays(3)->format('Y-m-d'));
        }

        $query->orderBy('voyage_date', 'asc')
              ->orderBy('voyage_heure_depart', 'asc')
              ->limit(20);

        $voyages = $query->get();

        return [
            'voyages'   => $voyages->map(function($voyage) {
                return $this->formaterVoyageRecherche($voyage);
            }),
            'total' => $voyages->count()
        ];
    }


    /**
     * Appliquer les filtres de recherche
     */
    private function appliquerFiltres($query, array $criteres): void
    {
        // Filtre par province de départ
        if (isset($criteres['pro_depart'])) {
            $query->whereHas('trajet', function($q) use ($criteres) {
                $q->where('pro_depart', $criteres['pro_depart']);
            });
        }

        // Filtre par province d'arrivée
        if (isset($criteres['pro_arrivee'])) {
            $query->whereHas('trajet', function($q) use ($criteres) {
                $q->where('pro_arrivee', $criteres['pro_arrivee']);
            });
        }

        // Filtre par compagnie
        if(isset($criteres['compagnie_id'])) {
            $query->whereHas('trajet.compagnie', function($q) use ($criteres) {
                $q->where('comp_id', $criteres['compagnie_id']);
            });
        }

        // Filtre par date exacte
        if (isset($criteres['date_exacte'])) {
            $query->where('voyage_date', $criteres['date_exacte']);
        }

        // Filtre par plage de dates
        if (isset($criteres['date_debut'])) {
            $query->where('voyage_date', '>=', $criteres['date_debut']);
        }

        if (isset($criteres['date_fin'])) {
            $query->where('voyage_date', '<=', $criteres['date_fin']);
        }

        // Filtre par type de voyage (jour/nuit)
        if (isset($criteres['type_voyage'])) {
            $query->where('voyage_type', $criteres['type_voyage']);
        }

        // Filtre par catégorie (classique, premium, vip) : portée par le trajet
        if (!empty($criteres['categorie'])) {
            $query->whereHas('trajet', function($q) use ($criteres) {
                $q->where('traj_categorie', $criteres['categorie']);
            });
        }

        // Filtre par nombre de places minimum
        if (isset($criteres['places_min'])) {
            $query->whereRaw('(places_disponibles - places_reservees) >= ?', [$criteres['places_min']]);
        }

        // Filtre par prix maximum
        if (isset($criteres['prix_max'])) {
            $query->whereHas('trajet', function($q) use ($criteres) {
                $q->where('traj_tarif', '<=', $criteres['prix_max']);
            });
        }

        // Filtre par heure de départ
        if (isset($criteres['heure_depart_min'])) {
            $query->where('voyage_heure_depart', '>=', $criteres['heure_depart_min']);
        }

        if (isset($criteres['heure_depart_max'])) {
            $query->where('voyage_heure_depart', '<=', $criteres['heure_depart_max']);
        }
    }


    /**
     *  Formate un voyage pour la recherche
     */
    private ?\App\Services\Paiement\Passerelle\PasserelleService $passerelleService = null;

    /** Passerelle de paiement (réglages lus une fois par requête). */
    private function passerelle(): \App\Services\Paiement\Passerelle\PasserelleService
    {
        return $this->passerelleService ??= app(\App\Services\Paiement\Passerelle\PasserelleService::class);
    }

    private function formaterVoyageRecherche(Voyage $voyage): array
    {
        $passerelle = $this->passerelle();
        $trajet = $voyage->trajet;
        $compagnie = $trajet->compagnie;
        $voiture = $voyage->voiture;

        return [
            'voyage_id' => $voyage->voyage_id,
            'date' => DateFormatter::formatDate($voyage->voyage_date),
            'heure_depart' => $voyage->voyage_heure_depart,
            'type' => $voyage->voyage_type == 1 ? 'jour' : 'nuit',
            'places_disponibles' => $voyage->places_disponibles - $voyage->places_reservees,
            'est_complet' => $voyage->estComplet(),
            'trajet' => [
                'id' => $trajet->traj_id,
                'nom' => $trajet->traj_nom,
                'tarif' => (float) $trajet->traj_tarif,
                'distance_km' => $trajet->traj_km,
                'duree' => $trajet->getDureeFormatee(),
                'categorie' => $trajet->traj_categorie ?? 'classique',
                'province_depart' => [
                    'id' => $trajet->provinceDepart->pro_id,
                    'nom' => $trajet->provinceDepart->pro_nom
                ],
                'province_arrivee' => [
                    'id' => $trajet->provinceArrivee->pro_id,
                    'nom' => $trajet->provinceArrivee->pro_nom
                ]
            ],
            'compagnie' => [
                'id' => $compagnie->comp_id,
                'nom' => $compagnie->comp_nom,
                'logo' => $compagnie->comp_logo,
                'note' => null, // À implémenter avec un système de notation
                // Mobile money uniquement : le paiement en espèces n'est plus proposé dans l'application
                'modes_paiement' => $compagnie->modesPaiement->where('type_paie_type', 1)->values()->map(function($mode) use ($compagnie, $passerelle) {
                    return [
                        'type_paie_id' => $mode->type_paie_id,
                        'nom_paie' => $mode->type_paie_nom,
                        'type_paie' => $mode->type_paie_type == 1 ? 'mobile_money' : 'cash',
                        'numero' => $mode->pivot->comp_paie_numero ?? null,
                        'titulaire' => $mode->pivot->comp_paie_titulaire ?? null,
                        // true : paiement direct dans l'application (FANDRIO encaisse) ; false : référence du SMS
                        'automatique' => $passerelle->estAutomatique((int) $compagnie->comp_id, (int) $mode->type_paie_id),
                    ];
                }),
            ],
            'voiture' => [
                'matricule' => $voiture->voit_matricule,
                'marque' => $voiture->voit_marque,
                'modele' => $voiture->voit_modele,
                'capacite' => $voiture->voit_places
            ]
        ];
    }


    /***
     * Formate les détails d'un voyage
     */
    private function formaterVoyageDetail(Voyage $voyage): array
    {
        $trajet = $voyage->trajet;
        $compagnie = $trajet->compagnie;
        $voiture = $voyage->voiture;

        $formatted = $this->formaterVoyageRecherche($voyage);

        // Ajouter les informations supplémentaires
        $formatted['details'] = [
            'date_complete' => DateFormatter::formatDateFR($voyage->voyage_date),
            'jour_semaine' => $voyage->voyage_date->locale('fr')->dayName,
            'heure_depart_12h' => date('h:i A', strtotime($voyage->voyage_heure_depart)),
            'peut_etre_annule' => $voyage->peutEtreAnnule(),
            'delai_annulation' => '24h avant le départ'
        ];

        // Informations sur le chauffeur
        if ($voiture->chauffeur) {
            $formatted['chauffeur'] = [
                'nom'   => $voiture->chauffeur->chauff_nom . ' ' . $voiture->chauffeur->chauff_prenom,
                'permis'=> $voiture->chauffeur->chauff_permis,
                'experience' => null // À implémenter
            ];
        }

        // Modes de paiements acceptés par la compagnie
        $passerelle = $this->passerelle();
        $formatted['compagnie']['modes_paiement'] = $compagnie->modesPaiement->where('type_paie_type', 1)->values()->map(function($mode) use ($compagnie, $passerelle) {
            return [
                'type_paie_id' => $mode->type_paie_id,
                'nom_paie' => $mode->type_paie_nom,
                'type_paie' => $mode->type_paie_type == 1 ? 'mobile_money' : 'cash',
                'numero' => $mode->pivot->comp_paie_numero ?? null,
                'titulaire' => $mode->pivot->comp_paie_titulaire ?? null,
                'automatique' => $passerelle->estAutomatique((int) $compagnie->comp_id, (int) $mode->type_paie_id),
            ];
        });

        return $formatted;
    }


    /**
     * Génère une clé de cache basée sur les critères de recherche
     */
    private function genererCleCache(array $criteres): string
    {
        // Ne pas inclure la pagination dans la clé de cache
        unset($criteres['page'], $criteres['per_page']);
        ksort($criteres);

        return self::CACHE_KEY_PREFIX . md5(serialize($criteres));
    }
}
