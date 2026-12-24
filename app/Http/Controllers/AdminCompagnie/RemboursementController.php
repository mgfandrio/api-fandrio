<?php

namespace App\Http\Controllers\AdminCompagnie;

use App\Http\Controllers\Controller;
use App\Models\Reservation\Reservation;
use App\Services\Notification\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Remboursements des clients quand la COMPAGNIE annule un voyage (obligatoire).
 * Un client qui annule lui-même n'est pas remboursé.
 *
 * Cycle de vie (res_remb_statut) :
 *   1 : à rembourser — la compagnie envoie l'argent puis saisit la référence ;
 *   2 : remboursé — le client doit confirmer « reçu » (rappel chaque jour) ;
 *       « pas reçu » → retour à 1 (la compagnie est alertée, FANDRIO voit le litige) ;
 *   4 : reçu — confirmé par le client (ou billet du guichet remboursé en main propre) ;
 *   3 : refusé — ancien statut, n'est plus possible.
 */
class RemboursementController extends Controller
{
    /**
     * Récupère l'identifiant de la compagnie de l'utilisateur connecté.
     */
    private function getCompagnieUtilisateur(): int
    {
        return (int) Auth::user()->comp_id;
    }

    /**
     * GET /adminCompagnie/remboursements
     * Liste paginée des remboursements de la compagnie, avec filtres.
     *
     * Query params :
     *   - statut : 'en_attente' (à rembourser) | 'traites' (attente du client) | 'recus' | 'all'  (défaut : en_attente)
     *   - search : recherche sur res_numero ou nom client
     *   - per_page : défaut 15
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $compagnieId = $this->getCompagnieUtilisateur();
            $statut = $request->query('statut', 'en_attente');
            $search = trim((string) $request->query('search', ''));
            $perPage = (int) $request->query('per_page', 15);

            $query = Reservation::with([
                'utilisateur:util_id,util_nom,util_prenom,util_email,util_phone',
                'voyage.trajet.provinceDepart:pro_id,pro_nom',
                'voyage.trajet.provinceArrivee:pro_id,pro_nom',
            ])
                ->whereHas('voyage.trajet', fn($q) => $q->where('comp_id', $compagnieId))
                ->where('res_remb_statut', '>', 0);

            if ($statut === 'en_attente') {
                $query->where('res_remb_statut', Reservation::REMB_A_FAIRE);
            } elseif ($statut === 'traites') {
                $query->where('res_remb_statut', Reservation::REMB_FAIT);
            } elseif ($statut === 'recus') {
                $query->whereIn('res_remb_statut', [Reservation::REMB_RECU, Reservation::REMB_REFUSE]);
            }

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('res_numero', 'ILIKE', "%{$search}%")
                      ->orWhereHas('utilisateur', function ($q2) use ($search) {
                          $q2->where('util_nom', 'ILIKE', "%{$search}%")
                             ->orWhere('util_prenom', 'ILIKE', "%{$search}%")
                             ->orWhere('util_email', 'ILIKE', "%{$search}%");
                      });
                });
            }

            $page = $query->orderByRaw('CASE WHEN res_remb_statut = 1 THEN 0 ELSE 1 END')
                ->orderBy('updated_at', 'desc')
                ->paginate($perPage);

            $typesPaiement = \App\Models\Paiements\TypePaiement::pluck('type_paie_nom', 'type_paie_id');
            $items = $page->getCollection()->map(function (Reservation $r) use ($typesPaiement) {
                $depart = $r->voyage?->trajet?->provinceDepart?->pro_nom ?? 'N/A';
                $arrivee = $r->voyage?->trajet?->provinceArrivee?->pro_nom ?? 'N/A';
                return [
                    'res_id' => $r->res_id,
                    'res_numero' => $r->res_numero,
                    'client' => [
                        'util_id' => $r->utilisateur?->util_id,
                        'nom' => trim(($r->utilisateur?->util_prenom ?? '') . ' ' . ($r->utilisateur?->util_nom ?? '')),
                        'email' => $r->utilisateur?->util_email,
                        'telephone' => $r->utilisateur?->util_phone,
                    ],
                    'voyage' => [
                        'trajet' => "{$depart} → {$arrivee}",
                        'date' => $r->voyage?->voyage_date?->format('d/m/Y'),
                        'heure' => $r->voyage?->voyage_heure_depart,
                    ],
                    'montant' => (float) ($r->res_remb_montant ?? $r->montant_avance),
                    // Payé en direct (FANDRIO a gardé sa commission) : rendue à la compagnie une fois le client remboursé
                    'commission_fandrio_rendue' => (int) $r->res_remb_motif === 1 && $r->res_commission_prelevee
                        ? (float) \App\Models\Paiements\TransactionPaiement::where('res_id', $r->res_id)->where('tp_statut', 'reussie')->sum('tp_commission')
                        : 0,
                    'statut' => $r->res_remb_statut,
                    'statut_label' => match ((int) $r->res_remb_statut) {
                        1 => (int) $r->res_remb_contestations > 0 ? 'Le client n\'a rien reçu' : 'À rembourser',
                        2 => 'En attente de confirmation du client',
                        4 => 'Reçu par le client',
                        default => 'Refusé (ancien)',
                    },
                    'contestations' => (int) $r->res_remb_contestations,
                    'confirme_le' => $r->res_remb_confirme_le?->format('d/m/Y H:i'),
                    'canal' => (int) $r->res_canal === Reservation::CANAL_GUICHET ? 'guichet' : 'en_ligne',
                    'date_traitement' => $r->res_remb_date?->format('d/m/Y H:i'),
                    'reference' => $r->res_remb_reference,
                    'note' => $r->res_remb_note,
                    // Pourquoi rembourser : voyage annulé par la compagnie, ou paiement arrivé après le délai
                    // (motif enregistré à la création ; repli sur l'état du voyage pour les anciennes lignes)
                    'motif' => (int) $r->res_remb_motif === Reservation::REMB_PAIEMENT_TARDIF ? 'paiement_tardif' : 'voyage_annule',
                    // Où renvoyer l'argent : moyen et numéro utilisés pour payer
                    'paiement' => [
                        'type' => $r->type_paie_id ? ($typesPaiement[$r->type_paie_id] ?? null) : null,
                        'numero' => $r->numero_paiement,
                    ],
                    'date_annulation' => $r->updated_at?->format('d/m/Y H:i'),
                ];
            });

            return response()->json([
                'statut' => true,
                'data' => [
                    'items' => $items,
                    'pagination' => [
                        'total' => $page->total(),
                        'current_page' => $page->currentPage(),
                        'last_page' => $page->lastPage(),
                        'per_page' => $page->perPage(),
                    ],
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Remboursements index error: ' . $e->getMessage());
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 500);
        }
    }

    /**
     * GET /adminCompagnie/remboursements/statistiques
     * Compteurs et totaux à afficher en haut de l'écran.
     */
    public function statistiques(): JsonResponse
    {
        try {
            $compagnieId = $this->getCompagnieUtilisateur();

            $base = Reservation::whereHas('voyage.trajet', fn($q) => $q->where('comp_id', $compagnieId))
                ->where('res_remb_statut', '>', 0);

            $bloc = fn(array $statuts) => [
                'nombre' => (clone $base)->whereIn('res_remb_statut', $statuts)->count(),
                'montant' => (float) (clone $base)->whereIn('res_remb_statut', $statuts)->sum('res_remb_montant'),
            ];
            $stats = [
                'en_attente' => $bloc([Reservation::REMB_A_FAIRE]),
                'non_recus' => (clone $base)->where('res_remb_statut', Reservation::REMB_A_FAIRE)->where('res_remb_contestations', '>', 0)->count(),
                'traites' => $bloc([Reservation::REMB_FAIT]),
                'recus' => $bloc([Reservation::REMB_RECU, Reservation::REMB_REFUSE]),
            ];

            return response()->json(['statut' => true, 'data' => $stats]);
        } catch (\Exception $e) {
            Log::error('Remboursements stats error: ' . $e->getMessage());
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 500);
        }
    }

    /**
     * POST /adminCompagnie/remboursements/{resId}/marquer-traite
     * Body : { reference: string, note?: string }
     * Le client doit ensuite confirmer la réception (billet en ligne). Billet vendu au
     * guichet : remboursé en main propre, considéré comme reçu.
     */
    public function marquerTraite(Request $request, int $resId): JsonResponse
    {
        $request->validate([
            'reference' => 'required|string|max:100',
            'note' => 'nullable|string|max:500',
        ]);

        try {
            $compagnieId = $this->getCompagnieUtilisateur();

            $aRendre = null; // réservation dont FANDRIO doit rendre la commission, après l'enregistrement
            $reponse = DB::transaction(function () use ($request, $resId, $compagnieId, &$aRendre) {
                $reservation = Reservation::with(['utilisateur', 'voyage.trajet.provinceDepart', 'voyage.trajet.provinceArrivee'])
                    ->whereHas('voyage.trajet', fn($q) => $q->where('comp_id', $compagnieId))
                    ->where('res_id', $resId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($reservation->res_remb_statut !== 1) {
                    return response()->json([
                        'statut' => false,
                        'message' => 'Ce remboursement n\'est pas à faire (déjà enregistré).',
                    ], 422);
                }

                $guichet = (int) $reservation->res_canal === Reservation::CANAL_GUICHET;
                $reservation->update([
                    'res_remb_statut' => $guichet ? Reservation::REMB_RECU : Reservation::REMB_FAIT,
                    'res_remb_date' => now(),
                    'res_remb_reference' => trim((string) $request->input('reference')),
                    'res_remb_note' => $request->input('note'),
                    'res_remb_par' => Auth::id(),
                    'res_remb_confirme_le' => $guichet ? now() : null,
                    'res_remb_relance_le' => now(),
                ]);
                // Voyage annulé par la compagnie, payé en direct : FANDRIO lui rend sa commission
                if ((int) $reservation->res_remb_motif === 1 && $reservation->res_commission_prelevee) {
                    $aRendre = $reservation;
                }
                if ($guichet) {
                    return response()->json(['statut' => true, 'message' => 'Remboursement enregistré.']);
                }

                // Notifier le client : il doit confirmer la réception
                try {
                    $depart = $reservation->voyage?->trajet?->provinceDepart?->pro_nom ?? 'N/A';
                    $arrivee = $reservation->voyage?->trajet?->provinceArrivee?->pro_nom ?? 'N/A';
                    $voyageInfo = "{$depart} → {$arrivee} le " . ($reservation->voyage?->voyage_date?->format('d/m/Y') ?? '');

                    NotificationService::notifierClientRemboursementTraite(
                        (int) $reservation->util_id,
                        (int) $reservation->res_id,
                        (float) $reservation->res_remb_montant,
                        $voyageInfo,
                        $request->input('reference')
                    );
                } catch (\Exception $notifError) {
                    Log::warning('Notif remboursement traité failed: ' . $notifError->getMessage());
                }

                return response()->json([
                    'statut' => true,
                    'message' => 'Remboursement enregistré. Le client va confirmer qu\'il l\'a bien reçu.',
                ]);
            });

            if ($aRendre) {
                try {
                    app(\App\Services\Paiement\Passerelle\PasserelleService::class)->rendreCommission($aRendre->fresh());
                } catch (\Throwable $e) {
                    // Le suivi planifié ne la recrée pas : on alerte dans les journaux pour une relance manuelle
                    Log::error('Restitution de commission impossible', ['res_id' => $aRendre->res_id, 'erreur' => $e->getMessage()]);
                }
            }
            return $reponse;
        } catch (\Exception $e) {
            Log::error('marquerTraite error: ' . $e->getMessage());
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 500);
        }
    }
}
