<?php

namespace App\Services\Client;

use App\Models\Compagnies\Compagnie;
use App\Models\Provinces\Province;
use App\Models\Voyages\Voyage;
use App\Helpers\DateFormatter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AccueilService
{
    private ?\App\Services\Paiement\Passerelle\PasserelleService $passerelleService = null;

    private function passerelle(): \App\Services\Paiement\Passerelle\PasserelleService
    {
        return $this->passerelleService ??= app(\App\Services\Paiement\Passerelle\PasserelleService::class);
    }

    /**
     * Durée du cache : 15 minutes
     */
    private const CACHE_DURATION = 900;

    /**
     * Récupère les données de la page d'accueil client.
     * Priorise le contenu selon la géolocalisation du client.
     * Rotation toutes les 2h si pas de géolocalisation.
     */
    public function getDonneesAccueil(?float $latitude = null, ?float $longitude = null, int $page = 1, string $graine = '', array $categories = []): array
    {
        $provinceProche = null;

        if ($latitude !== null && $longitude !== null) {
            $provinceProche = $this->trouverProvinceProche($latitude, $longitude);
        }

        $fil = $this->getVoyagesPage($provinceProche, max(1, $page), 10, $graine, $categories);

        // Pages suivantes : seulement la suite du fil
        if ($page > 1) {
            return $fil;
        }

        $cleCompagnies = 'accueil_compagnies:' . self::version() . ':' . ($provinceProche?->pro_id ?? 'aucune');
        $compagnies = Cache::remember($cleCompagnies, self::CACHE_DURATION, fn () => $this->getCompagnies($provinceProche));
        // Ordre propre au client : par palier (province), puis tirage qui lui est propre
        usort($compagnies, fn($a, $b) => [$a['palier'], $this->tirage($a['id'], $graine)] <=> [$b['palier'], $this->tirage($b['id'], $graine)]);
        $compagnies = array_map(function ($c) { unset($c['palier']); return $c; }, array_slice($compagnies, 0, 10));

        return [
            'compagnies' => $compagnies,
            'voyages'    => $fil['voyages'],
            'pagination' => $fil['pagination'],
            'categories' => $fil['categories'],
            'province_detectee' => $provinceProche ? [
                'id'  => $provinceProche->pro_id,
                'nom' => $provinceProche->pro_nom,
            ] : null,
        ];
    }

    /**
     * Trouve la province la plus proche des coordonnées GPS.
     * Calcul euclidien simple — suffisant pour 6 provinces.
     */
    private function trouverProvinceProche(float $lat, float $lng): ?Province
    {
        $provinces = Cache::remember('provinces_avec_coords', 3600, function () {
            return Province::whereNotNull('pro_latitude')
                ->whereNotNull('pro_longitude')
                ->get();
        });

        if ($provinces->isEmpty()) {
            return null;
        }

        $plusProche = null;
        $distanceMin = PHP_FLOAT_MAX;

        foreach ($provinces as $province) {
            // Distance euclidienne simple (pas Haversine — overkill pour 6 points)
            $dLat = $lat - $province->pro_latitude;
            $dLng = $lng - $province->pro_longitude;
            $distance = ($dLat * $dLat) + ($dLng * $dLng);

            if ($distance < $distanceMin) {
                $distanceMin = $distance;
                $plusProche = $province;
            }
        }

        return $plusProche;
    }

    /**
     * Slot de rotation toutes les 2 heures.
     * Garantit un ordre stable pendant 2h, puis change.
     */
    private function getRotationSlot(): int
    {
        return intdiv(time(), 7200); // 7200 secondes = 2 heures
    }

    /**
     * Rang tiré au sort d'une compagnie pour un client donné.
     * Chaque client a son propre ordre (graine de son appareil), qui change toutes les 2 h :
     * à tout moment, chaque compagnie est en tête chez une part égale des clients.
     */
    private function tirage(int $compId, string $graine): int
    {
        return (int) hexdec(substr(md5($this->getRotationSlot() . ':' . $graine . ':' . $compId), 0, 12));
    }

    /**
     * Récupère les compagnies pour l'accueil.
     * - Si province connue : compagnies de cette province en premier (palier 0), puis celles
     *   qui la desservent (1), puis les autres (2)
     * - L'ordre à l'intérieur d'un palier est tiré pour chaque client (voir tirage())
     */
    private function getCompagnies(?Province $provinceProche): array
    {
        $query = Compagnie::with(['localisation'])
            ->where('comp_statut', 1);

        if ($provinceProche) {
            $query->select('*')->selectRaw("
                CASE
                    WHEN comp_localisation = ? THEN 0
                    WHEN comp_id IN (
                        SELECT comp_id FROM fandrio_app.compagnie_provinces
                        WHERE pro_id = ? AND comp_pro_statut = 1
                    ) THEN 1
                    ELSE 2
                END AS palier
            ", [$provinceProche->pro_id, $provinceProche->pro_id]);
        }

        return $query->get()->map(function (Compagnie $compagnie) {
            return [
                'palier'       => (int) ($compagnie->palier ?? 0),
                'id'           => $compagnie->comp_id,
                'nom'          => $compagnie->comp_nom,
                'logo'         => $compagnie->comp_logo,
                'description'  => $compagnie->comp_description,
                'telephone'    => $compagnie->comp_phone,
                'localisation' => $compagnie->localisation ? [
                    'id'  => $compagnie->localisation->pro_id,
                    'nom' => $compagnie->localisation->pro_nom,
                ] : null,
            ];
        })->toArray();
    }

    /**
     * Fil des voyages de l'accueil, paginé (défilement infini côté app).
     *
     * Une carte = un trajet à une date (plusieurs départs le même jour sont
     * regroupés dans `departs`, le client choisit son heure).
     *
     * UNE SEULE CARTE PAR COMPAGNIE, pour ne pas encombrer l'accueil :
     *  - la carte montrée est le voyage le plus pertinent de la compagnie :
     *    départ de la province du client, puis arrivée vers elle, puis le reste ;
     *    à pertinence égale, le plus proche dans le temps ;
     *  - `autres_voyages` compte ses autres cartes (bouton « Voir les autres voyages ») ;
     *  - les compagnies sont classées par pertinence, puis dans un ordre tiré
     *    au sort pour chaque client (tirage()) : toutes ont la même visibilité.
     *
     * Seule la liste des cartes est mise en cache (5 min au plus, invalidée dès
     * qu'un voyage ou une compagnie change) ; le détail est lu en direct.
     */
    public function getVoyagesPage(?Province $provinceProche, int $page = 1, int $parPage = 10, string $graine = '', array $categories = []): array
    {
        $parPage = max(1, min($parPage, 30));
        $fil = $this->filParCompagnie($provinceProche, $graine, $categories);
        $total = count($fil);
        $tranche = array_slice($fil, ($page - 1) * $parPage, $parPage);
        $autres = array_column($tranche, 'autres', 'cle');
        $cartes = array_map(function ($carte) use ($autres) {
            $carte['autres_voyages'] = $autres[$carte['cle']] ?? 0;
            unset($carte['cle']);
            return $carte;
        }, $this->chargerCartes(array_column($tranche, 'cle')));

        return [
            'voyages' => $cartes,
            'pagination' => [
                'page' => $page,
                'par_page' => $parPage,
                'total' => $total,
                'a_suivre' => $page * $parPage < $total,
            ],
            // Catégories présentes dans tout le fil (cases à cocher de l'accueil)
            'categories' => self::categoriesPresentes($this->getGroupesVoyages($provinceProche)),
        ];
    }

    /** Ordre d'affichage des catégories. */
    public const CATEGORIES = ['classique', 'premium', 'vip'];

    /** Catégories présentes parmi des groupes de voyages, dans l'ordre classique, premium, vip. */
    private static function categoriesPresentes(array $groupes): array
    {
        $presentes = array_unique(array_column($groupes, 'cat'));
        return array_values(array_filter(self::CATEGORIES, fn($c) => in_array($c, $presentes, true)));
    }

    /** Groupes de voyages, limités aux catégories cochées (aucune cochée = toutes). */
    private function groupes(?Province $provinceProche, array $categories): array
    {
        $groupes = $this->getGroupesVoyages($provinceProche);
        return $categories ? array_values(array_filter($groupes, fn($g) => in_array($g['cat'], $categories, true))) : $groupes;
    }

    /**
     * Les autres voyages d'une compagnie (tous sauf la carte montrée dans le fil),
     * du plus pertinent au moins pertinent.
     */
    public function getAutresVoyagesCompagnie(?float $latitude, ?float $longitude, int $compId, int $page = 1, int $parPage = 20, array $categories = []): array
    {
        $provinceProche = ($latitude !== null && $longitude !== null) ? $this->trouverProvinceProche($latitude, $longitude) : null;
        $groupes = array_values(array_filter($this->groupes($provinceProche, $categories), fn($g) => $g['comp'] === $compId));
        usort($groupes, fn($a, $b) => self::comparerPertinence($a, $b));
        $autres = array_slice($groupes, 1); // la première est déjà la carte du fil
        $total = count($autres);
        $tranche = array_slice($autres, ($page - 1) * $parPage, $parPage);
        $cartes = array_map(function ($carte) { unset($carte['cle']); return $carte; }, $this->chargerCartes(array_column($tranche, 'cle')));

        return [
            'compagnie' => Compagnie::where('comp_id', $compId)->value('comp_nom'),
            'voyages' => $cartes,
            'pagination' => [
                'page' => $page,
                'par_page' => $parPage,
                'total' => $total,
                'a_suivre' => $page * $parPage < $total,
            ],
        ];
    }

    /** Pertinence d'une carte : palier (province du client), puis date, puis premier départ. */
    private static function comparerPertinence(array $a, array $b): int
    {
        return [$a['palier'], $a['date'], $a['heure']] <=> [$b['palier'], $b['date'], $b['heure']];
    }

    /**
     * Fil de l'accueil : la meilleure carte de chaque compagnie, compagnies classées
     * par pertinence puis dans l'ordre tiré pour ce client.
     *
     * @return array<int, array{cle: string, comp: int, autres: int}>
     */
    private function filParCompagnie(?Province $provinceProche, string $graine, array $categories = []): array
    {
        $parCompagnie = [];
        foreach ($this->groupes($provinceProche, $categories) as $g) {
            $parCompagnie[$g['comp']][] = $g;
        }

        $fil = [];
        foreach ($parCompagnie as $comp => $groupes) {
            usort($groupes, fn($a, $b) => self::comparerPertinence($a, $b));
            $fil[] = ['cle' => $groupes[0]['cle'], 'comp' => $comp, 'palier' => $groupes[0]['palier'], 'autres' => count($groupes) - 1];
        }
        usort($fil, fn($a, $b) => [$a['palier'], $this->tirage($a['comp'], $graine)] <=> [$b['palier'], $this->tirage($b['comp'], $graine)]);

        return $fil;
    }

    /**
     * Charge les cartes « traj_id|date » demandées, dans cet ordre, avec places et état actuels.
     * Une carte dont tous les départs sont devenus complets / en pause entre-temps est omise.
     */
    private function chargerCartes(array $tranche): array
    {
        $cartes = [];
        if (!empty($tranche)) {
            $paires = array_map(fn($g) => explode('|', $g), $tranche);
            $voyages = $this->voyagesVisibles()
                ->with(['trajet.provinceDepart', 'trajet.provinceArrivee', 'trajet.compagnie.modesPaiement', 'voiture'])
                ->where(function ($q) use ($paires) {
                    foreach ($paires as [$trajId, $date]) {
                        $q->orWhere(fn($q) => $q->where('voyages.traj_id', (int) $trajId)->where('voyages.voyage_date', $date));
                    }
                })
                ->orderBy('voyages.voyage_heure_depart')
                ->get()
                ->groupBy(fn($v) => $v->traj_id . '|' . $v->voyage_date->toDateString());

            // Garder l'ordre du fil ; une carte dont tous les départs sont devenus
            // complets / en pause entre-temps est omise
            foreach ($tranche as $cle) {
                $departs = $voyages[$cle] ?? null;
                if (!$departs || $departs->isEmpty()) {
                    continue;
                }
                $carte = $this->formaterVoyage($departs->first());
                $carte['departs'] = $departs->map(fn(Voyage $v) => $this->formaterDepart($v))->values()->all();
                $carte['cle'] = $cle;
                $cartes[] = $carte;
            }
        }

        return $cartes;
    }

    /** Un départ d'une carte du fil (ce qui change d'une heure à l'autre). */
    private function formaterDepart(Voyage $voyage): array
    {
        $voiture = $voyage->voiture;
        return [
            'voyage_id'          => $voyage->voyage_id,
            'heure_depart'       => $voyage->voyage_heure_depart,
            'type'               => $voyage->voyage_type == 1 ? 'jour' : 'nuit',
            'places_disponibles' => max(0, $voyage->places_disponibles - $voyage->places_reservees),
            'est_complet'        => $voyage->estComplet(),
            'voiture' => $voiture ? [
                'matricule' => $voiture->voit_matricule,
                'marque'    => $voiture->voit_marque,
                'modele'    => $voiture->voit_modele,
                'capacite'  => $voiture->voit_places,
            ] : null,
        ];
    }

    /** Voyages réservables maintenant : programmés, actifs, pas encore partis, avec des places. */
    private function voyagesVisibles()
    {
        // Réservable en ligne jusqu'à 2 h avant le départ (ensuite : guichet uniquement)
        $maintenant = now()->addHours(\App\Models\Reservation\Reservation::HEURES_FERMETURE_EN_LIGNE);
        return Voyage::query()
            ->join('fandrio_app.trajets as t', 'voyages.traj_id', '=', 't.traj_id')
            ->join('fandrio_app.compagnies as c', 't.comp_id', '=', 'c.comp_id')
            ->where('voyages.voyage_statut', 1)
            ->where('voyages.voyage_is_active', true)
            ->where(function ($q) use ($maintenant) {
                $q->where('voyages.voyage_date', '>', $maintenant->toDateString())
                    ->orWhere(function ($q) use ($maintenant) {
                        $q->where('voyages.voyage_date', $maintenant->toDateString())
                            ->where('voyages.voyage_heure_depart', '>', $maintenant->format('H:i:s'));
                    });
            })
            ->whereRaw('voyages.places_disponibles > voyages.places_reservees')
            ->where('c.comp_statut', 1)
            ->select('voyages.*');
    }

    /**
     * Toutes les cartes réservables (une par trajet et par date), avec leur compagnie,
     * leur palier de pertinence pour la province du client, la date et le premier départ.
     * Mise en cache 5 min (invalidée dès qu'un voyage ou une compagnie change).
     *
     * @return array<int, array{cle: string, comp: int, cat: string, palier: int, date: string, heure: string}>
     */
    private function getGroupesVoyages(?Province $provinceProche): array
    {
        $cle = 'accueil_groupes2:' . self::version() . ':' . ($provinceProche?->pro_id ?? 'aucune');

        return Cache::remember($cle, 300, function () use ($provinceProche) {
            $pro = $provinceProche?->pro_id ?? 0;
            return $this->voyagesVisibles()
                ->reorder()
                ->select('voyages.traj_id', 'voyages.voyage_date', 't.comp_id', 't.traj_categorie')
                ->selectRaw('MIN(voyages.voyage_heure_depart) AS heure')
                ->selectRaw('CASE WHEN t.pro_depart = ? THEN 0 WHEN t.pro_arrivee = ? THEN 1 ELSE 2 END AS palier', [$pro, $pro])
                ->groupBy('voyages.traj_id', 'voyages.voyage_date', 't.comp_id', 't.traj_categorie', 't.pro_depart', 't.pro_arrivee')
                ->limit(5000)
                ->get()
                ->map(fn($g) => [
                    'cle' => (int) $g->traj_id . '|' . substr((string) $g->voyage_date, 0, 10),
                    'comp' => (int) $g->comp_id,
                    'cat' => $g->traj_categorie ?: 'classique',
                    'palier' => $provinceProche ? (int) $g->palier : 0,
                    'date' => substr((string) $g->voyage_date, 0, 10),
                    'heure' => (string) $g->heure,
                ])
                ->all();
        });
    }

    /** Version du fil : change dès qu'un voyage ou une compagnie est modifié. */
    private static function version(): string
    {
        return (string) Cache::rememberForever('accueil_version', fn() => (string) now()->getTimestampMs());
    }

    /** À appeler quand un voyage ou une compagnie change : le fil est recalculé. */
    public static function invalider(): void
    {
        Cache::forever('accueil_version', (string) now()->getTimestampMs() . random_int(0, 999));
    }

    /**
     * Formate un voyage pour la réponse API.
     */
    private function formaterVoyage(Voyage $voyage): array
    {
        $trajet = $voyage->trajet;
        $compagnie = $trajet->compagnie;
        $voiture = $voyage->voiture;

        return [
            'voyage_id'          => $voyage->voyage_id,
            'date'               => DateFormatter::formatDate($voyage->voyage_date),
            'heure_depart'       => $voyage->voyage_heure_depart,
            'type'               => $voyage->voyage_type == 1 ? 'jour' : 'nuit',
            'places_disponibles' => $voyage->places_disponibles - $voyage->places_reservees,
            'est_complet'        => $voyage->estComplet(),
            'trajet' => [
                'id'              => $trajet->traj_id,
                'nom'             => $trajet->traj_nom,
                'tarif'           => (float) $trajet->traj_tarif,
                'distance_km'     => $trajet->traj_km,
                'duree'           => $trajet->getDureeFormatee(),
                'categorie'       => $trajet->traj_categorie ?? 'classique',
                'province_depart' => [
                    'id'  => $trajet->provinceDepart->pro_id,
                    'nom' => $trajet->provinceDepart->pro_nom,
                ],
                'province_arrivee' => [
                    'id'  => $trajet->provinceArrivee->pro_id,
                    'nom' => $trajet->provinceArrivee->pro_nom,
                ],
            ],
            'compagnie' => [
                'id'   => $compagnie->comp_id,
                'nom'  => $compagnie->comp_nom,
                'logo' => $compagnie->comp_logo,
                // Opérateurs payables dans l'application (compte marchand FANDRIO)
                'modes_paiement' => $this->passerelle()->modesClient($compagnie),
            ],
            'voiture' => $voiture ? [
                'matricule' => $voiture->voit_matricule,
                'marque'    => $voiture->voit_marque,
                'modele'    => $voiture->voit_modele,
                'capacite'  => $voiture->voit_places,
            ] : null,
        ];
    }
}
