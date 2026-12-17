<?php

namespace App\Http\Controllers\Voyage;

use App\Http\Controllers\Controller;
use App\Services\Voyage\VoyageService;
use App\DTOs\VoyageDTO;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class VoyageController extends Controller
{
    public function __construct(private VoyageService $voyageService) {}

    /**
     * Récupère la liste des voyages de la compagnie
     */
    public function index(Request $request): JsonResponse
    {
         try {
            $filtres = $request->only(['date_debut', 'date_fin', 'statut', 'a_venir', 'passes', 'publie', 'traj_id', 'voit_id', 'chauff_id', 'categorie', 'per_page', 'sort_field', 'sort_direction']);
            $resultat = $this->voyageService->listerVoyages($filtres);

            return response()->json([
                'statut' => true,
                'data' => $resultat
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'statut' => false,
                'message' => $this->messageErreur($e)
            ], 500);
        }
    }


    /**
     * Récupère les statistiques des voyages
     */
    public function statistiques(): JsonResponse
    {
         try {
            $statistiques = $this->voyageService->getStatistiques();

            return response()->json([
                'statut' => true,
                'data' => $statistiques
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'statut' => false,
                'message' => $this->messageErreur($e)
            ], 500);
        }
    }


    /**
     * Programmé un nouveau voyage
     */
    public function store(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'voyage_date' => 'required|date|after:today',
                'voyage_heure_depart' => 'required|date_format:H:i',
                'traj_id' => 'required|integer|exists:trajets,traj_id',
                'voit_id' => 'required|integer|exists:voitures,voit_id',
                'voyage_type' => 'sometimes|integer|in:1,2',
                'places_disponibles' => 'required|integer|min:1',
                // Publication : maintenant (défaut), plus_tard (planifié, non publié) ou programmée à publication_date
                'publication' => 'sometimes|string|in:maintenant,plus_tard,programmee',
                'publication_date' => 'required_if:publication,programmee|nullable|date',
                // Compagnie partenaire de réception (située à destination) ; null = suivi interne
                'comp_reception' => 'sometimes|nullable|integer',
            ]);

            $voyageDTO = VoyageDTO::fromRequest($request->all());
            $voyage = $this->voyageService->programmerVoyage($voyageDTO, $this->publicationDemandee($request), $request->input('comp_reception'));

            return response()->json([
                'statut' => true,
                'message' => $this->messagePublication($request, 1),
                'data' => $voyage
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'statut' => false,
                'message' => 'Données invalides',
                'erreurs' => $e->errors()
            ], 422);

        } catch (\Exception $e) {
            return response()->json([
                'statut' => false,
                'message' => $this->messageErreur($e)
            ], 400);
        }
    }


    /**
     * Récupère un voyage spécifique
     */
    public function show(int $id): JsonResponse
    {
        try {
            $voyage = $this->voyageService->getVoyage($id);

            return response()->json([
                'statut' => true,
                'data' => $voyage
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'statut' => false,
                'message' => 'Voyage non trouvé'
            ], 404);
        }
    }


    /**
     * Met à jour un voyage
     */
    public function update(Request $request, int $id): JsonResponse
    {
        try {
            $request->validate([
                'voyage_date' => 'required|date|after:today',
                'voyage_heure_depart' => 'required|date_format:H:i',
                'traj_id' => 'required|integer|exists:trajets,traj_id',
                'voit_id' => 'required|integer|exists:voitures,voit_id',
                'voyage_type' => 'sometimes|integer|in:1,2',
                'places_disponibles' => 'required|integer|min:1',
                // Publication : maintenant (défaut), plus_tard (planifié, non publié) ou programmée à publication_date
                'publication' => 'sometimes|string|in:maintenant,plus_tard,programmee',
                'publication_date' => 'required_if:publication,programmee|nullable|date',
                // Compagnie partenaire de réception (située à destination) ; null = suivi interne
                'comp_reception' => 'sometimes|nullable|integer',
            ]);

            $voyageDTO = VoyageDTO::fromRequest($request->all());
            $voyage = $this->voyageService->mettreAJourVoyage(
                $id,
                $voyageDTO,
                $request->has('publication') ? $this->publicationDemandee($request) : null,
                $request->exists('comp_reception'),
                $request->input('comp_reception')
            );

            return response()->json([
                'statut' => true,
                'message' => 'Voyage mis à jour avec succès',
                'data' => $voyage
            ], 200);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'statut' => false,
                'message' => 'Données invalides',
                'erreurs' => $e->errors()
            ], 422);

        } catch (\Exception $e) {
            return response()->json([
                'statut' => false,
                'message' => $this->messageErreur($e)
            ], 400);
        }
    }


    /**
     * Programmer plusieurs voyages en une seule opération
     */
    public function storeMultiple(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'voyages' => 'required|array|min:1|max:20',
                'voyages.*.voyage_date' => 'required|date|after:today',
                'voyages.*.voyage_heure_depart' => 'required|date_format:H:i',
                'voyages.*.traj_id' => 'required|integer|exists:trajets,traj_id',
                'voyages.*.voit_id' => 'required|integer|exists:voitures,voit_id',
                'voyages.*.voyage_type' => 'sometimes|integer|in:1,2',
                'voyages.*.places_disponibles' => 'required|integer|min:1',
                // Publication propre à un voyage (prioritaire sur celle du lot)
                'voyages.*.publication' => 'sometimes|string|in:maintenant,plus_tard,programmee',
                'voyages.*.publication_date' => 'nullable|date',
                'voyages.*.comp_reception' => 'sometimes|nullable|integer',
                // Publication : maintenant (défaut), plus_tard (planifié, non publié) ou programmée à publication_date
                'publication' => 'sometimes|string|in:maintenant,plus_tard,programmee',
                'publication_date' => 'required_if:publication,programmee|nullable|date',
                // Compagnie partenaire de réception (située à destination) ; null = suivi interne
                'comp_reception' => 'sometimes|nullable|integer',
            ]);

            $resultat = $this->voyageService->programmerVoyagesMultiples($request->input('voyages'), $this->publicationDemandee($request), $request->input('comp_reception'));

            return response()->json([
                'statut' => true,
                'message' => empty($resultat['erreurs']) && $request->input('publication', 'maintenant') !== 'maintenant'
                    ? $this->messagePublication($request, (int) $resultat['total_crees'])
                    : $resultat['message'],
                'data' => $resultat
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'statut' => false,
                'message' => 'Données invalides',
                'erreurs' => $e->errors()
            ], 422);

        } catch (\Exception $e) {
            return response()->json([
                'statut' => false,
                'message' => $this->messageErreur($e)
            ], 400);
        }
    }


    /**
     * Annule un voyage
     */
    public function annuler(int $id): JsonResponse
    {
        try {
            $voyage = $this->voyageService->annulerVoyage($id);

            return response()->json([
                'statut' => true,
                'message' => 'Voyage annulé avec succès',
                'data' => $voyage
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'statut' => false,
                'message' => $this->messageErreur($e)
            ], 400);
        }
    }

    /**
     * Réactive un voyage annulé
     */
    public function reactiver(int $id): JsonResponse
    {
        try {
            $voyage = $this->voyageService->reactiverVoyage($id);

            return response()->json([
                'statut' => true,
                'message' => 'Voyage réactivé avec succès',
                'data' => $voyage
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'statut' => false,
                'message' => $this->messageErreur($e)
            ], 400);
        }
    }

    /**
     * Rappels de publication affichés dans l'onglet Planning.
     * GET /api/adminCompagnie/voyage/rappels-publication
     */
    public function rappelsPublication(): JsonResponse
    {
        try {
            return response()->json(['statut' => true, 'data' => $this->voyageService->rappelsPublication()]);
        } catch (\Exception $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 500);
        }
    }

    /**
     * Publie tout de suite un voyage planifié (non publié).
     * PATCH /api/adminCompagnie/voyage/{id}/publier
     */
    public function publier(int $id): JsonResponse
    {
        try {
            return response()->json([
                'statut' => true,
                'message' => 'Voyage publié : il est maintenant visible et ouvert aux réservations.',
                'data' => $this->voyageService->publierVoyage($id),
            ]);
        } catch (\Exception $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 400);
        }
    }

    /** Choix de publication transmis par l'app ({mode, date}). */
    private function publicationDemandee(Request $request): array
    {
        return [
            'mode' => $request->input('publication', 'maintenant'),
            'date' => $request->input('publication_date'),
        ];
    }

    private function messagePublication(Request $request, int $nb): string
    {
        $pluriel = $nb > 1;
        return match ($request->input('publication', 'maintenant')) {
            'plus_tard' => $pluriel ? 'Voyages planifiés : ils ne sont pas encore publiés, les clients ne les voient pas.' : 'Voyage planifié : il n\'est pas encore publié, les clients ne le voient pas.',
            'programmee' => $pluriel ? 'Voyages planifiés : ils seront publiés automatiquement à la date choisie.' : 'Voyage planifié : il sera publié automatiquement à la date choisie.',
            default => $pluriel ? 'Voyages programmés avec succès' : 'Voyage programmé avec succès',
        };
    }

    /**
     * Bascule la visibilité d'un voyage (mise en pause / reprise des réservations).
     * PATCH /api/voyages/{id}/toggler-activation
     */
    public function togglerActivation(int $id): JsonResponse
    {
        try {
            $voyage = $this->voyageService->togglerActivationVoyage($id);

            $message = $voyage['is_active']
                ? 'Voyage rouvert aux réservations'
                : 'Voyage mis en pause (caché de la recherche client)';

            return response()->json([
                'statut' => true,
                'message' => $message,
                'data' => $voyage,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'statut' => false,
                'message' => $this->messageErreur($e)
            ], 400);
        }
    }

    /**
     * Reprogramme un voyage existant en créant un nouveau voyage cloné à une autre date.
     * Le voyage source est inchangé (historique préservé).
     * POST /api/voyages/{id}/reprogrammer
     * Body : { voyage_date (req), voyage_heure_depart?, voit_id?, places_disponibles? }
     */
    public function reprogrammer(Request $request, int $id): JsonResponse
    {
        try {
            $request->validate([
                'voyage_date' => 'required|date|after_or_equal:today',
                'voyage_heure_depart' => 'nullable|string',
                'voit_id' => 'nullable|integer|exists:fandrio_app.voitures,voit_id',
                'places_disponibles' => 'nullable|integer|min:1',
            ]);

            $resultat = $this->voyageService->reprogrammerVoyage($id, $request->only([
                'voyage_date', 'voyage_heure_depart', 'voit_id', 'places_disponibles',
            ]));

            return response()->json([
                'statut' => true,
                'message' => 'Voyage reprogrammé avec succès',
                'data' => $resultat,
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'statut' => false,
                'message' => 'Données invalides',
                'erreurs' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'statut' => false,
                'message' => $this->messageErreur($e)
            ], 400);
        }
    }
}