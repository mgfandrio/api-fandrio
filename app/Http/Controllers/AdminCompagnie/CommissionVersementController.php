<?php

namespace App\Http\Controllers\AdminCompagnie;

use App\Http\Controllers\Controller;
use App\Models\Commissions\Collecte;
use App\Services\Commission\CommissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Versement de la commission FANDRIO par la compagnie : elle envoie l'argent par
 * mobile money sur un compte FANDRIO puis déclare la référence. FANDRIO vérifie
 * la référence sur son téléphone et confirme (ou refuse) depuis l'admin système.
 */
class CommissionVersementController extends Controller
{
    public function __construct(private CommissionService $commissions)
    {
    }

    /**
     * POST /adminCompagnie/commissions/collectes/{collecteId}/declarer
     * { type_paie_id, reference }
     */
    public function declarer(Request $request, int $collecteId): JsonResponse
    {
        $donnees = $request->validate([
            'type_paie_id' => 'required|integer',
            'reference'    => 'required|string|min:5|max:60',
        ], [], ['type_paie_id' => 'opérateur', 'reference' => 'référence']);

        try {
            $user = $request->user();
            $collecte = Collecte::findOrFail($collecteId);
            if ((int) $user->comp_id !== (int) $collecte->comp_id) {
                return response()->json(['statut' => false, 'message' => 'Accès refusé à cette commission.'], 403);
            }

            $compte = DB::table('fandrio_app.plateforme_comptes')
                ->where('type_paie_id', (int) $donnees['type_paie_id'])->where('pc_actif', true)->exists();
            if (!$compte) {
                return response()->json(['statut' => false, 'message' => 'Choisissez un des comptes FANDRIO affichés.'], 422);
            }

            $reference = strtoupper(preg_replace('/[^a-zA-Z0-9.\-]/', '', $donnees['reference']));
            if (strlen($reference) < 5) {
                return response()->json(['statut' => false, 'message' => 'La référence est trop courte (5 caractères au moins).'], 422);
            }

            $this->commissions->declarerVersement($collecte, (int) $donnees['type_paie_id'], $reference, (int) $user->util_id);

            return response()->json([
                'statut'  => true,
                'message' => 'Merci ! FANDRIO va vérifier votre versement et vous prévenir.',
                'data'    => $this->commissions->formater($collecte->fresh(['initiePar', 'confirmePar'])),
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['statut' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['statut' => false, 'message' => 'Erreur : ' . $this->messageErreur($e)], 500);
        }
    }
}
