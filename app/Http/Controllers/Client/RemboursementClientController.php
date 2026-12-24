<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Models\Reservation\Reservation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Services\Notification\NotificationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Remboursements du client (voyage annulé par la compagnie) : suivi et confirmation
 * de la réception (« Oui, reçu » / « Non, rien reçu »).
 */
class RemboursementClientController extends Controller
{
    /**
     * GET /client/remboursements
     * Liste paginée des remboursements (en attente, traités, refusés) du client connecté.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $utilId = (int) Auth::id();
            $perPage = (int) $request->query('per_page', 15);

            $page = Reservation::with([
                'voyage.trajet.provinceDepart:pro_id,pro_nom',
                'voyage.trajet.provinceArrivee:pro_id,pro_nom',
                'voyage.trajet.compagnie:comp_id,comp_nom',
            ])
                ->where('util_id', $utilId)
                ->where('res_remb_statut', '>', 0)
                ->orderByRaw('CASE WHEN res_remb_statut = 2 THEN 0 WHEN res_remb_statut = 1 THEN 1 ELSE 2 END')
                ->orderBy('updated_at', 'desc')
                ->paginate($perPage);

            $items = $page->getCollection()->map(function (Reservation $r) {
                $depart = $r->voyage?->trajet?->provinceDepart?->pro_nom ?? 'N/A';
                $arrivee = $r->voyage?->trajet?->provinceArrivee?->pro_nom ?? 'N/A';

                return [
                    'res_id' => $r->res_id,
                    'res_numero' => $r->res_numero,
                    'voyage' => [
                        'trajet' => "{$depart} → {$arrivee}",
                        'date' => $r->voyage?->voyage_date?->format('d/m/Y'),
                        'heure' => $r->voyage?->voyage_heure_depart,
                        'compagnie' => $r->voyage?->trajet?->compagnie?->comp_nom,
                    ],
                    'montant' => (float) ($r->res_remb_montant ?? $r->montant_avance),
                    'statut' => $r->res_remb_statut, // 1 à faire, 2 à confirmer par vous, 4 reçu
                    'statut_label' => match ((int) $r->res_remb_statut) {
                        1 => 'En attente de la compagnie',
                        2 => 'Envoyé — confirmez la réception',
                        4 => 'Reçu',
                        3 => 'Refusé',
                        default => 'Inconnu',
                    },
                    'a_confirmer' => (int) $r->res_remb_statut === Reservation::REMB_FAIT,
                    'confirme_le' => $r->res_remb_confirme_le?->format('d/m/Y H:i'),
                    'date_traitement' => $r->res_remb_date?->format('d/m/Y H:i'),
                    'reference' => $r->res_remb_reference,
                    'note' => $r->res_remb_note,
                    'date_annulation' => $r->updated_at?->format('d/m/Y H:i'),
                ];
            });

            // Statistiques rapides
            $base = Reservation::where('util_id', $utilId)->where('res_remb_statut', '>', 0);
            $stats = [
                'en_attente' => (clone $base)->where('res_remb_statut', 1)->count(),
                'a_confirmer' => (clone $base)->where('res_remb_statut', 2)->count(),
                'total_a_recevoir' => (float) (clone $base)->whereIn('res_remb_statut', [1, 2])->sum('res_remb_montant'),
                'total_recu' => (float) (clone $base)->where('res_remb_statut', 4)->sum('res_remb_montant'),
            ];

            return response()->json([
                'statut' => true,
                'data' => [
                    'items' => $items,
                    'stats' => $stats,
                    'pagination' => [
                        'total' => $page->total(),
                        'current_page' => $page->currentPage(),
                        'last_page' => $page->lastPage(),
                        'per_page' => $page->perPage(),
                    ],
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Client remboursements index error: ' . $e->getMessage());
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 500);
        }
    }

    /**
     * POST /client/remboursements/{resId}/confirmer  { recu: bool }
     * Reçu → terminé. Pas reçu → la compagnie doit recommencer (elle est alertée).
     */
    public function confirmer(Request $request, int $resId): JsonResponse
    {
        $request->validate(['recu' => 'required|boolean']);
        try {
            $recu = $request->boolean('recu');
            $reservation = DB::transaction(function () use ($resId, $recu) {
                $r = Reservation::where('util_id', Auth::id())->where('res_id', $resId)->lockForUpdate()->firstOrFail();
                if ((int) $r->res_remb_statut !== Reservation::REMB_FAIT) {
                    throw new \RuntimeException('Ce remboursement n\'attend pas votre confirmation.');
                }
                $r->update($recu
                    ? ['res_remb_statut' => Reservation::REMB_RECU, 'res_remb_confirme_le' => now()]
                    : ['res_remb_statut' => Reservation::REMB_A_FAIRE, 'res_remb_contestations' => (int) $r->res_remb_contestations + 1]);
                return $r;
            });

            if (!$recu) {
                try {
                    $reservation->load(['voyage.trajet.provinceDepart', 'voyage.trajet.provinceArrivee', 'utilisateur']);
                    $v = $reservation->voyage;
                    $client = trim(($reservation->utilisateur->util_prenom ?? '') . ' ' . ($reservation->utilisateur->util_nom ?? ''));
                    NotificationService::notifierAdminsCompagnie((int) $v->trajet->comp_id, NotificationService::TYPE_REMBOURSEMENT_A_FAIRE,
                        '⚠️ Remboursement non reçu',
                        "{$client} dit ne pas avoir reçu le remboursement de " . number_format((float) $reservation->res_remb_montant, 0, ',', ' ')
                            . " Ar (référence {$reservation->res_remb_reference}) pour " . ($v->trajet->provinceDepart->pro_nom ?? '') . ' → ' . ($v->trajet->provinceArrivee->pro_nom ?? '')
                            . ' du ' . $v->voyage_date->format('d/m/Y') . '. Vérifiez puis renvoyez-le dans Remboursements.',
                        ['res_id' => $reservation->res_id]);
                } catch (\Throwable $e) {
                    Log::warning('Notification remboursement non reçu : ' . $e->getMessage());
                }
            }

            return response()->json([
                'statut' => true,
                'message' => $recu
                    ? 'Merci ! Le remboursement est terminé.'
                    : 'C\'est noté : la compagnie est prévenue et doit vous renvoyer le remboursement.',
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 422);
        } catch (\Exception $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 500);
        }
    }
}
