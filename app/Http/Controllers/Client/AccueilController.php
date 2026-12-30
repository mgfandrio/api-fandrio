<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Services\Client\AccueilService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class AccueilController extends Controller
{
    private AccueilService $accueilService;

    public function __construct(AccueilService $accueilService)
    {
        $this->accueilService = $accueilService;
    }

    /**
     * Données de la page d'accueil client.
     * GET /api/accueil?lat=X&lng=Y&page=N&graine=G
     * (lat/lng optionnels ; page > 1 : suite du fil ; graine : identifiant aléatoire de l'appareil,
     *  qui donne à chaque client son propre ordre des compagnies)
     */
    public function index(Request $request): JsonResponse
    {
        try {
            [$latitude, $longitude] = $this->position($request);
            $page = max(1, (int) $request->query('page', 1));
            $data = $this->accueilService->getDonneesAccueil($latitude, $longitude, $page, $this->graine($request), $this->categories($request));

            return response()->json([
                'statut' => true,
                'data'   => $data,
            ]);
        } catch (\Exception $e) {
            Log::error('Accueil : ' . $e->getMessage(), ['exception' => $e]);
            return response()->json([
                'statut'  => false,
                'message' => 'Les départs n’ont pas pu être chargés. Tirez vers le bas pour réessayer.',
            ], 500);
        }
    }

    /**
     * Les autres voyages d'une compagnie (bouton « Voir les autres voyages » d'une carte de l'accueil).
     * GET /api/accueil/compagnies/{compId}/voyages?lat=X&lng=Y&page=N
     */
    public function voyagesCompagnie(Request $request, int $compId): JsonResponse
    {
        try {
            [$latitude, $longitude] = $this->position($request);
            $page = max(1, (int) $request->query('page', 1));
            $data = $this->accueilService->getAutresVoyagesCompagnie($latitude, $longitude, $compId, $page, 20, $this->categories($request));

            return response()->json([
                'statut' => true,
                'data'   => $data,
            ]);
        } catch (\Exception $e) {
            Log::error('Accueil (voyages compagnie) : ' . $e->getMessage(), ['exception' => $e]);
            return response()->json([
                'statut'  => false,
                'message' => 'Les voyages de cette compagnie n’ont pas pu être chargés. Réessayez.',
            ], 500);
        }
    }

    /** Position GPS facultative du client. */
    private function position(Request $request): array
    {
        if ($request->has('lat') && $request->has('lng')) {
            $validator = Validator::make($request->only(['lat', 'lng']), [
                'lat' => 'numeric|between:-90,90',
                'lng' => 'numeric|between:-180,180',
            ]);
            if ($validator->passes()) {
                return [(float) $request->input('lat'), (float) $request->input('lng')];
            }
        }
        return [null, null];
    }

    /**
     * Graine de l'ordre propre au client : celle envoyée par l'appareil,
     * sinon l'adresse IP (anciennes versions de l'application).
     */
    private function graine(Request $request): string
    {
        $graine = preg_replace('/[^A-Za-z0-9\-]/', '', (string) $request->query('graine', ''));
        return $graine !== '' ? substr($graine, 0, 40) : 'ip:' . $request->ip();
    }

    /** Catégories cochées : ?categories=premium,vip (valeurs inconnues ignorées ; vide = toutes). */
    private function categories(Request $request): array
    {
        $demandees = array_map('trim', explode(',', strtolower((string) $request->query('categories', ''))));
        return array_values(array_intersect(\App\Services\Client\AccueilService::CATEGORIES, $demandees));
    }
}
