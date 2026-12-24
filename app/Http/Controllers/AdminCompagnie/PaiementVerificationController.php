<?php

namespace App\Http\Controllers\AdminCompagnie;

use App\Http\Controllers\Controller;
use App\Models\Paiements\TypePaiement;
use App\Models\Reservation\Reservation;
use App\Services\Reservation\PaiementReservationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Paiements des clients à vérifier par la compagnie, et restes à payer au guichet.
 */
class PaiementVerificationController extends Controller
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
     * GET /adminCompagnie/paiements/a-verifier
     * Paiements envoyés par les clients, du plus ancien au plus récent.
     */
    public function index(): JsonResponse
    {
        try {
            $types = TypePaiement::pluck('type_paie_nom', 'type_paie_id');
            $liste = Reservation::with(['voyage.trajet.provinceDepart', 'voyage.trajet.provinceArrivee', 'utilisateur', 'voyageurs'])
                ->whereHas('voyage.trajet', fn($q) => $q->where('comp_id', $this->compagnieId()))
                ->where('res_statut', Reservation::PAIEMENT_A_VERIFIER)
                ->orderBy('res_paiement_soumis_le')
                ->get()
                ->map(fn(Reservation $r) => $this->formater($r, $types));

            // Numéros de la compagnie, pour rappeler où regarder
            $comptes = DB::table('fandrio_app.compagnie_paiements as cp')
                ->join('fandrio_app.types_paiement as tp', 'tp.type_paie_id', '=', 'cp.type_paie_id')
                ->where('cp.comp_id', $this->compagnieId())->where('cp.comp_paie_statut', 1)->where('tp.type_paie_type', 1)
                ->get(['tp.type_paie_nom', 'cp.comp_paie_numero'])
                ->map(fn($c) => ['operateur' => $c->type_paie_nom, 'numero' => $c->comp_paie_numero]);

            return response()->json(['statut' => true, 'data' => [
                'paiements' => $liste,
                'total' => $liste->count(),
                'en_retard' => $liste->where('en_retard', true)->count(),
                'comptes' => $comptes,
                'delai_minutes' => Reservation::MINUTES_RETARD_VERIFICATION,
            ]]);
        } catch (\Exception $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 500);
        }
    }

    /** GET /adminCompagnie/paiements/compteur : badge du menu */
    public function compteur(): JsonResponse
    {
        $base = Reservation::whereHas('voyage.trajet', fn($q) => $q->where('comp_id', $this->compagnieId()))
            ->where('res_statut', Reservation::PAIEMENT_A_VERIFIER);
        return response()->json(['statut' => true, 'data' => [
            'total' => (clone $base)->count(),
            'en_retard' => (clone $base)->where('res_paiement_soumis_le', '<=', now()->subMinutes(Reservation::MINUTES_RETARD_VERIFICATION))->count(),
        ]]);
    }

    /** POST /adminCompagnie/paiements/{resId}/confirmer */
    public function confirmer(int $resId): JsonResponse
    {
        try {
            $r = $this->service->confirmer($this->reservation($resId), Auth::user());
            $reste = (float) $r->montant_restant;
            return response()->json([
                'statut' => true,
                'message' => 'Paiement confirmé. Le client a reçu son billet.'
                    . ($reste > 0 ? ' Reste à payer au guichet : ' . $this->service->ariary($reste) . '.' : ''),
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 422);
        } catch (\Exception $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 500);
        }
    }

    /** POST /adminCompagnie/paiements/{resId}/refuser  { motif? } */
    public function refuser(Request $request, int $resId): JsonResponse
    {
        $request->validate(['motif' => 'nullable|string|max:300']);
        try {
            $this->service->refuser($this->reservation($resId), Auth::user(), $request->input('motif'));
            return response()->json(['statut' => true, 'message' => 'Paiement refusé. Les places sont de nouveau en vente et le client est prévenu.']);
        } catch (\RuntimeException $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 422);
        } catch (\Exception $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 500);
        }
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

    private function formater(Reservation $r, $types): array
    {
        [$voyageInfo, $client] = $this->service->infos($r);
        $montant = Reservation::montantAPayer((float) $r->montant_total, (int) $r->res_part_payee);
        $minutes = $r->res_paiement_soumis_le ? (int) $r->res_paiement_soumis_le->diffInMinutes(now()) : 0;
        return [
            'res_id' => $r->res_id,
            'billet' => $r->res_numero,
            'client' => $client,
            'telephone' => $r->utilisateur?->util_phone,
            'voyage' => $voyageInfo,
            'voyage_id' => $r->voyage_id,
            'nb_places' => (int) $r->nb_voyageurs,
            'sieges' => $r->voyageurs->pluck('pivot.place_numero')->values(),
            'voyageurs' => $r->voyageurs->map(fn($v) => trim($v->voya_prenom . ' ' . $v->voya_nom))->values(),
            'operateur' => $types[$r->type_paie_id] ?? null,
            'reference' => $r->numero_paiement,
            'part_payee' => (int) $r->res_part_payee,
            'montant_attendu' => $montant,
            'montant_total' => (float) $r->montant_total,
            'reste_au_guichet' => round((float) $r->montant_total - $montant, 2),
            'envoye_le' => $r->res_paiement_soumis_le?->format('d/m/Y H:i'),
            'minutes' => $minutes,
            'en_retard' => $minutes >= Reservation::MINUTES_RETARD_VERIFICATION,
        ];
    }
}
