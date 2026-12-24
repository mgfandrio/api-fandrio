<?php

namespace App\Services\Trajet;

use App\Models\Trajet\Trajet;
use App\Models\Compagnies\Compagnie;
use App\DTOs\TrajetDTO;
use App\Helpers\DateFormatter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;

class TrajetService
{
    /**
     *  Récupérer la compagnie de l'utilisateur authentifié
     */
    private function getCompagnieUtilisateur(): Compagnie
    {
        $utilisateur = Auth::user();

        if (!$utilisateur || !$utilisateur->comp_id) {
            throw new \Exception('Utilisateur non associé à une compagnie');
        }

        $compagnie = Compagnie::find($utilisateur->comp_id);

        if (!$compagnie) {
            throw new \Exception('Compagnie non trouvée');
        }

        return $compagnie;
    }

    /**
     * Créer un nouveau trajet pour la compagnie
     */
    public function creerTrajet(TrajetDTO $trajetDTO): array
    {
        return DB::transaction(function () use ($trajetDTO) {
            $compagnie = $this->getCompagnieUtilisateur();

            // Valider le DTO
            $trajetDTO->validate();

            // Garde-fou catégorie : la compagnie doit avoir le mode activé
            $this->assertCategorieAutorisee($compagnie, $trajetDTO->trajCategorie);

            // Garde-fou localisation : le départ doit être la ville de la compagnie
            $this->assertDepartLocalisation($compagnie, $trajetDTO->proDepart);

            // Garde-fou desserte : l'arrivée doit faire partie des provinces desservies
            $this->assertArriveeDesservie($compagnie, $trajetDTO->proArrivee);

            // Vérifier si un trajet similaire existe déjà pour la compagnie
            if ($this->trajetExiste($compagnie->comp_id, $trajetDTO->proDepart, $trajetDTO->proArrivee )) {
                throw new \Exception('Un trajet avec le même départ et arrivée existe déjà pour votre compagnie');
            }

            $trajet = Trajet::create([
                'traj_nom'  => $trajetDTO->trajNom,
                'pro_depart'=> $trajetDTO->proDepart,
                'pro_arrivee'=> $trajetDTO->proArrivee,
                'traj_tarif' => $trajetDTO->trajTarif,
                'traj_km'    => $trajetDTO->trajKm,
                'traj_duree'  => $trajetDTO->trajDuree,
                'comp_id'    => $compagnie->comp_id,
                'traj_statut' => 1, // Actif par défaut
                'traj_categorie' => $trajetDTO->trajCategorie
            ]);

            return $this->formaterTrajet($trajet);
        });
    }


    /**
     *  Récupère la liste des trajets de la compagnie
     */
    public function listerTrajets(array $filtres = []): array 
    {
        $compagnie = $this->getCompagnieUtilisateur();

        $query = Trajet::with(['provinceDepart', 'provinceArrivee', 'voyages'])
            ->where('comp_id', $compagnie->comp_id);
        
        // Filtrage par statut
        if (isset($filtres['statut'])) {
            $query->where('traj_statut', $filtres['statut']);
        }

        // Filtrage par province de départ
        if (isset($filtres['pro_depart'])) {
            $query->where('pro_depart', $filtres['pro_depart']);
        }

        // Filtrage par province d'arrivée
        if (isset($filtres['pro_arrivee'])) {
            $query->where('pro_arrivee', $filtres['pro_arrivee']);
        }

        // Tri
        $sortField = $filtres['sort_field'] ?? 'created_at';
        $sortDirection = $filtres['sort_direction'] ?? 'desc';
        $query->orderBy($sortField, $sortDirection);

        $trajets = $query->paginate($filtres['per_page'] ?? 15);

        return [
            'trajets' => $trajets->map(function($trajet) {
                return $this->formaterTrajetComplet($trajet);
            }),
            'pagination' => [
                'total' => $trajets->total(),
                'per_page' => $trajets->perPage(),
                'current_page' => $trajets->currentPage(),
                'last_page' => $trajets->lastPage()
            ]
        ];
    }

    /**
     * Récupère un trajet spécifique de la compagnie
     */
    public function getTrajet(int $trajetId): array
    {
        $compagnie = $this->getCompagnieUtilisateur();

        $trajet = Trajet::with(['provinceDepart', 'provinceArrivee', 'voyages.voiture'])
            ->where('comp_id', $compagnie->comp_id)
            ->findOrFail($trajetId);

        return $this->formaterTrajetComplet($trajet);
    }


    /**
     * Met à jour un trajet
     */
    public function mettreAJourTrajet(int $trajetId, TrajetDTO $trajetDTO): array
    {
        return DB::transaction(function () use ($trajetId, $trajetDTO) {
            
            $compagnie = $this->getCompagnieUtilisateur();

            $trajet = Trajet::where('comp_id', $compagnie->comp_id)
                ->findOrFail($trajetId);

            // Valider le DTO
            $trajetDTO->validate();

            // Garde-fou catégorie
            $this->assertCategorieAutorisee($compagnie, $trajetDTO->trajCategorie);

            // Garde-fou localisation : le départ doit être la ville de la compagnie
            $this->assertDepartLocalisation($compagnie, $trajetDTO->proDepart);

            // Garde-fou desserte : l'arrivée doit faire partie des provinces desservies
            $this->assertArriveeDesservie($compagnie, $trajetDTO->proArrivee);

            // Si la catégorie change alors que des voyages existent, on bloque
            // pour éviter une incohérence avec les voitures déjà liées.
            if ($trajet->traj_categorie !== $trajetDTO->trajCategorie
                && $trajet->voyages()->exists()) {
                throw new \Exception(
                    'Impossible de changer la catégorie d\'un trajet ayant déjà des voyages programmés.'
                );
            }

            // Vérifier les doublons (exclure le trajet actuel)
            if ($this->trajetExiste($compagnie->comp_id, $trajetDTO->proDepart, $trajetDTO->proArrivee, $trajetId)) {
                throw new \Exception('Un autre trajet avec le même départ et arrivée existe déjà');
            }

            $trajet->update([
                'traj_nom'  => $trajetDTO->trajNom,
                'pro_depart'=> $trajetDTO->proDepart,
                'pro_arrivee'=> $trajetDTO->proArrivee,
                'traj_tarif' => $trajetDTO->trajTarif,
                'traj_km'    => $trajetDTO->trajKm,
                'traj_duree'  => $trajetDTO->trajDuree,
                'traj_categorie' => $trajetDTO->trajCategorie,
            ]);

            return $this->formaterTrajet($trajet->fresh());
        });
    }


    /**
     * Active / désactive un trajet
     */
    public function changerStatutTrajet(int $trajetId, int $statut): array
    {
        $compagnie = $this->getCompagnieUtilisateur();

        $trajet = Trajet::where('comp_id', $compagnie->comp_id)
            ->findOrFail($trajetId);
        
        if (!in_array($statut, [1, 2])) {
            throw new \Exception('Ce changement d\'état n\'est pas possible. Actualisez la page et réessayez.');
        }

        $trajet->update(['traj_statut' => $statut]);

        return $this->formaterTrajet($trajet);
    }


    /**
     * Récupère les statistiques des trajets
     */
    public function getStatistiques(): array 
    {
        $compagnie = $this->getCompagnieUtilisateur();

        $totalTrajets = Trajet::where('comp_id', $compagnie->comp_id)->count();
        $trajetsActifs = Trajet::where('comp_id', $compagnie->comp_id)->where('traj_statut', 1)->count();
        $trajetsInactifs = Trajet::where('comp_id', $compagnie->comp_id)->where('traj_statut', 2)->count();

        // Trajets avec le plus de voyages
        $trajetsPopulaires = Trajet::where('comp_id', $compagnie->comp_id)
            ->withCount('voyages')
            ->orderBy('voyages_count', 'desc')
            ->limit(5)
            ->get()
            ->map(function($trajet) {
                return [
                    'id_trajet' => $trajet->traj_id,
                    'nom_trajet' => $trajet->traj_nom,
                    'nombre_voyages' => $trajet->voyages_count
                ];
            });
        
        return [
            'total_trajets' => $totalTrajets,
            'trajets_actifs' => $trajetsActifs,
            'trajets_inactifs' => $trajetsInactifs,
            'trajets_populaires' => $trajetsPopulaires->toArray()
        ];
    }


    /**
     *  Vérifie si un trajet existe déjà
     */
    private function trajetExiste(int $compagnieId, int $proDepart, int $proArrivee, ?int $excludeId = null): bool 
    {
        $query = Trajet::where('comp_id', $compagnieId)
            ->where('pro_depart', $proDepart)
            ->where('pro_arrivee', $proArrivee);

        if ($excludeId) {
            $query->where('traj_id', '!=', $excludeId);
        }

        return $query->exists();
    }

    /**
     * Vérifie que la compagnie peut utiliser la catégorie demandée.
     */
    private function assertCategorieAutorisee(Compagnie $compagnie, string $categorie): void
    {
        if ($categorie === 'vip' && !$compagnie->comp_mode_vip) {
            throw new \Exception('Le mode VIP n\'est pas activé pour votre compagnie.');
        }
        if ($categorie === 'premium' && !$compagnie->comp_mode_premium) {
            throw new \Exception('Le mode Premium n\'est pas activé pour votre compagnie.');
        }
    }

    /**
     * Vérifie que la province de départ correspond à la localisation de la compagnie.
     * Une compagnie ne peut créer que des trajets partant de sa propre ville.
     */
    private function assertDepartLocalisation(Compagnie $compagnie, int $proDepart): void
    {
        if ($compagnie->comp_localisation && (int) $compagnie->comp_localisation !== (int) $proDepart) {
            throw new \Exception('La province de départ doit correspondre à la localisation de votre compagnie.');
        }
    }

    /**
     * Vérifie que la province d'arrivée fait partie des provinces desservies par la compagnie.
     * Ne s'applique que si la compagnie a configuré au moins une province desservie.
     */
    private function assertArriveeDesservie(Compagnie $compagnie, int $proArrivee): void
    {
        $desservies = $compagnie->provincesDesservies->pluck('pro_id')->map(fn($id) => (int) $id)->all();

        if (!empty($desservies) && !in_array((int) $proArrivee, $desservies, true)) {
            throw new \Exception("La province d'arrivée doit faire partie des provinces desservies par votre compagnie.");
        }
    }


    /**
     * Formate les informations d'un trajet
     */
    private function formaterTrajet(Trajet $trajet): array 
    {
        return [
            'id_trajet' => $trajet->traj_id,
            'nom_trajet' => $trajet->traj_nom,
            'tarif' => $trajet->traj_tarif,
            'distance_km' => $trajet->traj_km,
            'duree' => $trajet->traj_duree,
            'duree_formatee' => $trajet->getDureeFormatee(),
            'statut' => $trajet->traj_statut,
            'categorie' => $trajet->traj_categorie ?? 'classique',
            'date_creation' => DateFormatter::formatDateTime($trajet->created_at)
        ];
    }


    /**
     * Formate les informations complètes d'un trajet
     */
    private function formaterTrajetComplet(Trajet $trajet): array
    {
        $formatted = $this->formaterTrajet($trajet);

        $formatted['province_depart'] = [
            'id_province' => $trajet->provinceDepart->pro_id,
            'nom_province' => $trajet->provinceDepart->pro_nom,
            'orientation' => $trajet->provinceDepart->pro_orientation
        ];

        $formatted['province_arrivee'] = [
            'id_province' => $trajet->provinceArrivee->pro_id,
            'nom_province' => $trajet->provinceArrivee->pro_nom,
            'orientation' => $trajet->provinceArrivee->pro_orientation
        ];

        // Statistiques des voyages
        $voygesFuturs = $trajet->voyages->where('voyage_date', '>=', now()->toDateString())->count();
        $voygesPasses = $trajet->voyages->where('voyage_date', '<', now()->toDateString())->count();

        $formatted['statistiques'] = [
            'total_voyages' => $trajet->voyages->count(),
            'voyages_futurs' => $voygesFuturs,
            'voyages_passes' => $voygesPasses
        ];

        return $formatted;

    }

}