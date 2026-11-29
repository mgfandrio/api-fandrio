<?php

namespace App\DTOs;

class VoitureDTO
{
    public const CATEGORIES = ['classique', 'vip', 'premium'];

    public function __construct(
        public string $voit_matricule,
        public string $voit_marque,
        public string $voit_modele,
        public int $voit_places,
        public int $voit_statut,
        public int $comp_id,
        public int $chauff_id,
        public string $voit_categorie = 'classique',
        // Propriétaire : 1 compagnie, 2 particulier (versement au chauffeur)
        public int $voit_proprietaire = 1,
        public ?float $voit_taux_compagnie = null,
        // Voiture de particulier : 1 pourcentage par siège vendu, 2 montant fixe par voyage
        public int $voit_mode_part = 1,
        public ?float $voit_montant_compagnie = null
    ) {}


    # Creation du DTO a partir d' une requete
    public static function creationObjet(array $donnees): self
    {
        return new self(
            voit_matricule: $donnees['voit_matricule'],
            voit_marque: $donnees['voit_marque'],
            voit_modele: $donnees['voit_modele'],
            voit_places: (int) $donnees['voit_places'],
            voit_statut: (int) $donnees['voit_statut'],
            comp_id: (int) $donnees['comp_id'],
            chauff_id: (int) $donnees['chauff_id'],
            voit_categorie: $donnees['voit_categorie'] ?? 'classique',
            voit_proprietaire: (int) ($donnees['voit_proprietaire'] ?? 1),
            voit_taux_compagnie: self::particulier($donnees, 1) && isset($donnees['voit_taux_compagnie']) ? (float) $donnees['voit_taux_compagnie'] : null,
            voit_mode_part: (int) ($donnees['voit_mode_part'] ?? 1),
            voit_montant_compagnie: self::particulier($donnees, 2) && isset($donnees['voit_montant_compagnie']) ? (float) $donnees['voit_montant_compagnie'] : null,
        );
    }

    /** Voiture de particulier avec le mode de partage donné ? */
    private static function particulier(array $d, int $mode): bool
    {
        return (int) ($d['voit_proprietaire'] ?? 1) === 2 && (int) ($d['voit_mode_part'] ?? 1) === $mode;
    }


    # Creation du DTO a partir d' une requete de modification
    public static function creationObjetAmodifier(array $donnees): self
    {
        return new self(
            voit_matricule: $donnees['voit_matricule'] ?? '',
            voit_marque: $donnees['voit_marque'] ?? '',
            voit_modele: $donnees['voit_modele'] ?? '',
            voit_places: isset($donnees['voit_places']) ? (int) $donnees['voit_places'] : 0,
            voit_statut: isset($donnees['voit_statut']) ? (int) $donnees['voit_statut'] : 1,
            comp_id: isset($donnees['comp_id']) ? (int) $donnees['comp_id'] : 0,
            chauff_id: isset($donnees['chauff_id']) ? (int) $donnees['chauff_id'] : 0,
            voit_categorie: $donnees['voit_categorie'] ?? 'classique'
        );
    }


    # Regle de validation des donnees
    public static function validationDonnees(): array
    {
        return [
            'voit_matricule'    => 'required|string|max:100',
            'voit_marque' => 'required|string|max:100',
            'voit_modele' => 'required|string|max:100',
            'voit_places'    => 'required|integer',
            'voit_statut' => 'required|integer|in:1,2', // 1 disponible, 2 indisponible (3 = supprimé, via la suppression)
            'comp_id'       => 'required|integer|exists:compagnies,comp_id',
            'chauff_id'       => 'required|integer|exists:chauffeurs,chauff_id',
            'voit_categorie' => 'sometimes|string|in:classique,vip,premium',
            'voit_proprietaire' => 'sometimes|integer|in:1,2',
            'voit_mode_part' => 'sometimes|integer|in:1,2',
            // Pourcentage par siège (mode 1) ou montant fixe par voyage (mode 2) : vérifiés par le service
            'voit_taux_compagnie' => 'nullable|numeric|min:0|max:100',
            'voit_montant_compagnie' => 'nullable|numeric|min:0|max:100000000',
        ];
    }


    # Regle de validation des donnees a modifier
    public static function validationDonneesAmodifier(int $idVoiture): array
    {
        return [
            'voit_matricule'    => 'sometimes|required|string|max:100',
            'voit_marque' => 'sometimes|required|string|max:100',
            'voit_modele' => 'sometimes|required|string|max:100',
            'voit_places'    => 'sometimes|required|integer',
            'voit_statut' => 'sometimes|required|integer|in:1,2',
            'comp_id'       => 'sometimes|required|integer|exists:compagnies,comp_id',
            'chauff_id'       => 'sometimes|required|integer|exists:chauffeurs,chauff_id',
            'voit_categorie' => 'sometimes|string|in:classique,vip,premium',
            'voit_proprietaire' => 'sometimes|integer|in:1,2',
            'voit_mode_part' => 'sometimes|integer|in:1,2',
            // Pourcentage par siège (mode 1) ou montant fixe par voyage (mode 2) : vérifiés par le service
            'voit_taux_compagnie' => 'nullable|numeric|min:0|max:100',
            'voit_montant_compagnie' => 'nullable|numeric|min:0|max:100000000',
        ];
    }


    # Convertion du DTO en tableau pour l' ajout|modification d' un chauffeur
    public function convertionDonneesEnTableau(): array
    {
        return array_filter([
            'voit_matricule'    => $this->voit_matricule,
            'voit_marque' => $this->voit_marque,
            'voit_modele' => $this->voit_modele,
            'voit_places'    => $this->voit_places,
            'voit_statut' => $this->voit_statut,
            'comp_id'       => $this->comp_id,
            'chauff_id'       => $this->chauff_id,
            'voit_categorie' => $this->voit_categorie,
            'voit_proprietaire' => $this->voit_proprietaire,
            'voit_taux_compagnie' => $this->voit_taux_compagnie,
            'voit_mode_part' => $this->voit_mode_part,
            'voit_montant_compagnie' => $this->voit_montant_compagnie,
        ], function ($valeur) {
            return $valeur !== null && $valeur !== '';
        });
    }
}
