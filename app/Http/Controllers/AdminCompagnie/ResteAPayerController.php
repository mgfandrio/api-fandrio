<?php

namespace App\Http\Controllers\AdminCompagnie;

use App\Http\Controllers\Controller;
use App\Models\Reservation\Reservation;
use App\Services\Reservation\PaiementReservationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Restes à payer au guichet : billets payés à 50 % dans l'application, dont le reste
 * est encaissé par la compagnie au départ.
 */
class ResteAPayerController extends Controller
{
    public function __construct(private PaiementReservationService $service)
    {
    }

    private function compagnieId(): int
    {
        return (int) Auth::user()->comp_id;
    }

    /** Réservation de la compagnie connectée (404 sinon). */
    private function reservation(int $resId): Reservation
    {
        return Reservation::with(['voyage.trajet.provinceDepart', 'voyage.trajet.provinceArrivee', 'utilisateur', 'voyageurs'])
            ->whereHas('voyage.trajet', fn($q) => $q->where('comp_id', $this->compagnieId()))
            ->findOrFail($resId);
    }

    /**
     * GET /adminCompagnie/reservations/restes-a-payer?voyage_id=
     * Billets confirmés dont il reste une partie à encaisser au guichet.
     */
    public function restes(Request $request): JsonResponse
    {
        try {
            $liste = Reservation::with(['voyage.trajet.provinceDepart', 'voyage.trajet.provinceArrivee', 'utilisateur', 'voyageurs'])
                ->whereHas('voyage', function ($q) use ($request) {
                    $q->whereIn('voyage_statut', [1, 2])
                        ->where('voyage_date', '>=', today()->toDateString())
                        ->whereHas('trajet', fn($t) => $t->where('comp_id', $this->compagnieId()));
                    if ($request->filled('voyage_id')) {
                        $q->where('voyage_id', (int) $request->voyage_id);
                    }
                })
                ->where('res_statut', Reservation::CONFIRMEE)
                ->where('montant_restant', '>', 0)
                ->get()
                ->sortBy(fn($r) => $r->voyage->voyage_date->format('Y-m-d') . ' ' . $r->voyage->voyage_heure_depart)
                ->values()
                ->map(function (Reservation $r) {
                    [$voyageInfo, $client] = $this->service->infos($r);
                    return [
                        'res_id' => $r->res_id,
                        'billet' => $r->res_numero,
                        'client' => $r->res_canal === Reservation::CANAL_GUICHET ? $this->nomsVoyageurs($r) : $client,
                        'telephone' => $r->res_canal === Reservation::CANAL_GUICHET ? ($r->voyageurs->first()?->voya_phone) : $r->utilisateur?->util_phone,
                        'voyage' => $voyageInfo,
                        'voyage_id' => $r->voyage_id,
                        'aujourdhui' => $r->voyage->voyage_date->isToday(),
                        'sieges' => $r->voyageurs->pluck('pivot.place_numero')->values(),
                        'canal' => $r->res_canal === Reservation::CANAL_GUICHET ? 'guichet' : 'en_ligne',
                        'montant_total' => (float) $r->montant_total,
                        'deja_paye' => (float) $r->montant_avance,
                        'reste_a_payer' => (float) $r->montant_restant,
                    ];
                });

            return response()->json(['statut' => true, 'data' => [
                'restes' => $liste,
                'total' => $liste->count(),
                'montant' => (float) $liste->sum('reste_a_payer'),
            ]]);
        } catch (\Exception $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 500);
        }
    }

    /** POST /adminCompagnie/reservations/{resId}/regler-reste : « Marquer comme payé » */
    public function reglerReste(int $resId): JsonResponse
    {
        try {
            $montant = $this->service->reglerReste($this->reservation($resId), Auth::user());
            return response()->json(['statut' => true, 'message' => 'Reste de ' . $this->service->ariary($montant) . ' encaissé. Le billet est entièrement payé.']);
        } catch (\RuntimeException $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 422);
        } catch (\Exception $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 500);
        }
    }

    private function nomsVoyageurs(Reservation $r): string
    {
        return $r->voyageurs->map(fn($v) => trim($v->voya_prenom . ' ' . $v->voya_nom))->filter()->implode(', ') ?: 'Client du guichet';
    }
}
