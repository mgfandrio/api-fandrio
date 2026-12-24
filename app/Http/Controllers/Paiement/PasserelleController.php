<?php

namespace App\Http\Controllers\Paiement;

use App\Http\Controllers\Controller;
use App\Models\Paiements\PasserellePaiement;
use App\Models\Paiements\ReversementCompagnie;
use App\Models\Paiements\TransactionPaiement;
use App\Models\Reservation\Reservation;
use App\Rules\TelephoneMalgache;
use App\Services\Paiement\Passerelle\PasserelleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Passerelle de paiement mobile money :
 *  - client : payer directement dans l'application, suivre son paiement ;
 *  - admin système : réglage de chaque opérateur, transactions, reversements ;
 *  - admin compagnie : vérifier ses numéros, relevé de ses reversements ;
 *  - opérateurs : notifications (webhook).
 */
class PasserelleController extends Controller
{
    public function __construct(private PasserelleService $passerelle)
    {
    }

    // ---------------- Client ----------------

    /**
     * POST /api/client/reservation/{id}/payer-mobile  { type_paie_id, numero, part_payee? }
     * Envoie la demande de paiement au téléphone du client.
     */
    public function payer(Request $request, int $id): JsonResponse
    {
        $donnees = $request->validate([
            'type_paie_id' => 'required|integer',
            'numero' => ['required', 'string', new TelephoneMalgache],
            'part_payee' => 'sometimes|integer|in:50,100',
        ], [], ['numero' => 'numéro qui paie']);

        try {
            $reservation = Reservation::where('util_id', Auth::id())->findOrFail($id);
            $transaction = $this->passerelle->initierPaiement(
                $reservation,
                (int) $donnees['type_paie_id'],
                TelephoneMalgache::nettoyer($donnees['numero']),
                (int) ($donnees['part_payee'] ?? $reservation->res_part_payee ?? 100)
            );
            return response()->json([
                'statut' => true,
                'message' => $transaction->tp_statut === TransactionPaiement::ECHOUEE
                    ? ($transaction->tp_message ?: 'Le paiement n’a pas pu être lancé.')
                    : 'Validez le paiement sur votre téléphone avec votre code secret.',
                'data' => $this->pourClient($transaction),
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 422);
        } catch (\Throwable $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 400);
        }
    }

    /** GET /api/client/paiements/{reference} : état du paiement (l'application le demande pendant la validation). */
    public function etat(string $reference): JsonResponse
    {
        $transaction = TransactionPaiement::where('tp_reference', $reference)->where('util_id', Auth::id())->first();
        if (!$transaction) {
            return response()->json(['statut' => false, 'message' => 'Paiement introuvable.'], 404);
        }
        return response()->json(['statut' => true, 'data' => $this->pourClient($this->passerelle->actualiser($transaction))]);
    }

    private function pourClient(TransactionPaiement $t): array
    {
        return [
            'reference' => $t->tp_reference,
            'res_id' => $t->res_id,
            'statut' => $t->tp_statut,
            'statut_label' => match ($t->tp_statut) {
                TransactionPaiement::EN_ATTENTE => 'Validez sur votre téléphone',
                TransactionPaiement::REUSSIE => 'Paiement reçu',
                TransactionPaiement::ECHOUEE => 'Paiement refusé',
                TransactionPaiement::EXPIREE => 'Temps dépassé',
                default => 'À rembourser',
            },
            'montant' => (float) $t->tp_montant,
            'message' => $t->tp_message,
            'expire_le' => $t->tp_expire_le?->toIso8601String(),
        ];
    }

    // ---------------- Admin système ----------------

    /** GET /api/admin/passerelles : réglage de chaque opérateur. */
    public function reglages(): JsonResponse
    {
        $liste = PasserellePaiement::with('typePaiement')->orderBy('type_paie_id')->get()->map(function (PasserellePaiement $p) {
            $api = $this->passerelle->piloteApi((int) $p->type_paie_id);
            return [
                'type_paie_id' => $p->type_paie_id,
                'operateur' => $p->typePaiement?->type_paie_nom,
                'pilote' => $p->pp_pilote,
                'environnement' => $p->pp_environnement,
                'actif' => $p->pp_actif,
                'marchand_numero' => $p->pp_marchand_numero,
                'marchand_nom' => $p->pp_marchand_nom,
                'delai_minutes' => $p->pp_delai_minutes,
                // L'API réelle est-elle prête (identifiants dans le .env et appels écrits) ?
                'api_prete' => (bool) $api?->estPret(),
                'automatique' => $p->estAutomatique(),
            ];
        });
        return response()->json(['statut' => true, 'data' => ['passerelles' => $liste]]);
    }

    /** PUT /api/admin/passerelles/{typePaieId}  { pilote, environnement?, actif, marchand_numero?, marchand_nom?, delai_minutes? } */
    public function modifierReglage(Request $request, int $typePaieId): JsonResponse
    {
        $d = $request->validate([
            'pilote' => 'required|in:manuel,simulation,api',
            'environnement' => 'sometimes|in:test,reel',
            'actif' => 'required|boolean',
            'marchand_numero' => ['nullable', 'string', new TelephoneMalgache],
            'marchand_nom' => 'nullable|string|max:100',
            'delai_minutes' => 'sometimes|integer|min:1|max:30',
        ]);
        $p = PasserellePaiement::where('type_paie_id', $typePaieId)->firstOrFail();

        if ($d['pilote'] === PasserellePaiement::API && $d['actif']) {
            if (!$this->passerelle->piloteApi($typePaieId)?->estPret()) {
                return response()->json(['statut' => false, 'message' => 'L’API de cet opérateur n’est pas encore branchée : utilisez la simulation en attendant.'], 422);
            }
            if (!filled($d['marchand_numero'] ?? $p->pp_marchand_numero)) {
                return response()->json(['statut' => false, 'message' => 'Indiquez le numéro du compte marchand FANDRIO chez cet opérateur.'], 422);
            }
        }
        if (($d['environnement'] ?? $p->pp_environnement) === 'reel' && $d['pilote'] !== PasserellePaiement::API) {
            return response()->json(['statut' => false, 'message' => 'Le mode « argent réel » n’existe qu’avec l’API de l’opérateur.'], 422);
        }

        $p->update([
            'pp_pilote' => $d['pilote'],
            'pp_environnement' => $d['environnement'] ?? $p->pp_environnement,
            'pp_actif' => $d['actif'],
            'pp_marchand_numero' => array_key_exists('marchand_numero', $d) ? ($d['marchand_numero'] ? TelephoneMalgache::nettoyer($d['marchand_numero']) : null) : $p->pp_marchand_numero,
            'pp_marchand_nom' => array_key_exists('marchand_nom', $d) ? $d['marchand_nom'] : $p->pp_marchand_nom,
            'pp_delai_minutes' => $d['delai_minutes'] ?? $p->pp_delai_minutes,
            'pp_modifie_par' => Auth::id(),
        ]);
        $this->passerelle->oublierReglages();
        Log::info('Passerelle : réglage modifié', ['type_paie_id' => $typePaieId, 'pilote' => $d['pilote'], 'actif' => $d['actif'], 'par' => Auth::id()]);

        return response()->json(['statut' => true, 'message' => 'Réglage enregistré.']);
    }

    /** GET /api/admin/transactions-paiement?statut=&comp_id=&per_page= */
    public function transactions(Request $request): JsonResponse
    {
        $q = TransactionPaiement::with(['typePaiement', 'reversement', 'restitution'])->orderByDesc('tp_id');
        if ($request->filled('statut')) {
            $q->where('tp_statut', $request->statut);
        }
        if ($request->filled('comp_id')) {
            $q->where('comp_id', (int) $request->comp_id);
        }
        if ($request->filled('reversement')) {
            $q->whereExists(fn($r) => $r->from('fandrio_app.reversements_compagnie as rvf')
                ->whereColumn('rvf.tp_id', 'fandrio_app.transactions_paiement.tp_id')->where('rvf.rv_statut', $request->reversement));
        }
        $page = $q->paginate(min((int) $request->get('per_page', 30), 100));
        $rendue = (float) ReversementCompagnie::where('rv_type', ReversementCompagnie::TYPE_COMMISSION)
            ->when($request->filled('comp_id'), fn($r) => $r->where('comp_id', (int) $request->comp_id))->sum('rv_montant');
        $noms = DB::table('fandrio_app.compagnies')->whereIn('comp_id', $page->getCollection()->pluck('comp_id'))->pluck('comp_nom', 'comp_id');
        $billets = DB::table('fandrio_app.reservations')->whereIn('res_id', $page->getCollection()->pluck('res_id'))->pluck('res_numero', 'res_id');
        $totaux = TransactionPaiement::where('tp_statut', TransactionPaiement::REUSSIE)
            ->when($request->filled('comp_id'), fn($t) => $t->where('comp_id', (int) $request->comp_id))
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(tp_montant),0) AS encaisse, COALESCE(SUM(tp_commission),0) AS commission')->first();

        return response()->json(['statut' => true, 'data' => [
            'transactions' => $page->getCollection()->map(fn($t) => $this->passerelle->formaterTransaction($t) + [
                'id' => $t->tp_id,
                'compagnie' => $noms[$t->comp_id] ?? null,
                'res_numero' => $billets[$t->res_id] ?? null,
            ]),
            'totaux' => [
                'nombre' => (int) $totaux->n,
                'encaisse' => (float) $totaux->encaisse,
                // Commission nette : moins celle rendue aux compagnies (voyages annulés par elles)
                'commission' => round((float) $totaux->commission - $rendue, 2),
                'commission_rendue' => $rendue,
            ],
            'a_traiter' => $this->aTraiter(),
            'pagination' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]]);
    }

    /** Cas que FANDRIO doit régler à la main : paiements à rembourser, reversements bloqués. */
    private function aTraiter(): array
    {
        $rembourser = TransactionPaiement::where('tp_statut', TransactionPaiement::A_REMBOURSER)->count();
        $bloques = ReversementCompagnie::where('rv_statut', ReversementCompagnie::BLOQUE)->count();
        return ['a_rembourser' => $rembourser, 'reversements_bloques' => $bloques, 'total' => $rembourser + $bloques];
    }

    /** GET /api/admin/passerelles/a-traiter : pastille du menu. */
    public function compteur(): JsonResponse
    {
        return response()->json(['statut' => true, 'data' => $this->aTraiter()]);
    }

    /**
     * POST /api/admin/transactions-paiement/{id}/rembourse  { reference }
     * FANDRIO a renvoyé l'argent au client (paiement arrivé après la libération des sièges).
     */
    public function marquerRembourse(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['reference' => 'required|string|min:3|max:100'], [], ['reference' => 'référence du remboursement']);
        $t = TransactionPaiement::findOrFail($id);
        if ($t->tp_statut !== TransactionPaiement::A_REMBOURSER) {
            return response()->json(['statut' => false, 'message' => 'Ce paiement n’est pas à rembourser.'], 422);
        }
        $t->update([
            'tp_statut' => TransactionPaiement::REMBOURSEE,
            'tp_message' => 'Remboursé au client, référence ' . trim($d['reference']),
            'tp_donnees' => array_merge((array) $t->tp_donnees, ['remboursement' => ['reference' => trim($d['reference']), 'par' => Auth::id(), 'le' => now()->toIso8601String()]]),
        ]);
        Log::info('Passerelle : paiement remboursé', ['tp_id' => $t->tp_id, 'par' => Auth::id()]);
        return response()->json(['statut' => true, 'message' => 'Remboursement enregistré.']);
    }

    /** GET /api/admin/reversements?statut= */
    public function reversements(Request $request): JsonResponse
    {
        $q = ReversementCompagnie::query()->orderByDesc('rv_id');
        if ($request->filled('statut')) {
            $q->where('rv_statut', $request->statut);
        }
        $page = $q->paginate(min((int) $request->get('per_page', 30), 100));
        $noms = DB::table('fandrio_app.compagnies')->whereIn('comp_id', $page->getCollection()->pluck('comp_id'))->pluck('comp_nom', 'comp_id');
        return response()->json(['statut' => true, 'data' => [
            'reversements' => $page->getCollection()->map(fn(ReversementCompagnie $r) => $this->formaterReversement($r) + ['compagnie' => $noms[$r->comp_id] ?? null]),
            'a_traiter' => ReversementCompagnie::where('rv_statut', ReversementCompagnie::BLOQUE)->count(),
            'pagination' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]]);
    }

    /** POST /api/admin/reversements/{id}/relancer */
    public function relancer(int $id): JsonResponse
    {
        try {
            $rv = $this->passerelle->relancerReversement(ReversementCompagnie::findOrFail($id));
            return response()->json([
                'statut' => $rv->rv_statut === ReversementCompagnie::ENVOYE,
                'message' => $rv->rv_statut === ReversementCompagnie::ENVOYE ? 'Reversement envoyé.' : ('Échec : ' . ($rv->rv_message ?: 'nouvel essai prévu.')),
                'data' => $this->formaterReversement($rv),
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 422);
        }
    }

    // ---------------- Admin compagnie ----------------

    /** POST /api/adminCompagnie/modes-paiement/{typePaieId}/verifier : confirme le numéro de reversement. */
    public function verifierNumero(int $typePaieId): JsonResponse
    {
        try {
            $r = $this->passerelle->verifierNumero((int) Auth::user()->comp_id, $typePaieId, (int) Auth::id());
            return response()->json(['statut' => true, 'message' => 'Numéro confirmé : ' . $r['numero'] . ($r['titulaire'] ? ' (' . $r['titulaire'] . ')' : '') . '.', 'data' => $r]);
        } catch (\RuntimeException $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 422);
        }
    }

    /** GET /api/adminCompagnie/reversements : ce que FANDRIO a encaissé, gardé et envoyé à la compagnie. */
    public function releveCompagnie(Request $request): JsonResponse
    {
        $compId = (int) Auth::user()->comp_id;
        $page = TransactionPaiement::with(['typePaiement', 'reversement', 'restitution'])
            ->where('comp_id', $compId)->whereIn('tp_statut', [TransactionPaiement::REUSSIE])
            ->orderByDesc('tp_id')->paginate(min((int) $request->get('per_page', 30), 100));
        $tot = TransactionPaiement::where('comp_id', $compId)->where('tp_statut', TransactionPaiement::REUSSIE)
            ->selectRaw('COALESCE(SUM(tp_montant),0) AS encaisse, COALESCE(SUM(tp_commission),0) AS commission, COALESCE(SUM(tp_montant_compagnie),0) AS du')->first();
        $recu = (float) ReversementCompagnie::where('comp_id', $compId)->where('rv_statut', ReversementCompagnie::ENVOYE)->sum('rv_montant');
        // Commission rendue par FANDRIO après une annulation : due à la compagnie, plus gardée par FANDRIO
        $rendue = (float) ReversementCompagnie::where('comp_id', $compId)->where('rv_type', ReversementCompagnie::TYPE_COMMISSION)->sum('rv_montant');

        $operateurs = DB::table('fandrio_app.compagnie_paiements as cp')
            ->join('fandrio_app.types_paiement as t', 't.type_paie_id', '=', 'cp.type_paie_id')
            ->where('cp.comp_id', $compId)->where('t.type_paie_type', 1)->orderBy('cp.type_paie_id')
            ->get(['cp.type_paie_id', 't.type_paie_nom', 'cp.comp_paie_numero', 'cp.comp_paie_titulaire', 'cp.comp_paie_verifie_le'])
            ->map(function ($m) use ($compId) {
                $r = $this->passerelle->reglage((int) $m->type_paie_id);
                return [
                    'type_paie_id' => (int) $m->type_paie_id,
                    'operateur' => $m->type_paie_nom,
                    'numero' => $m->comp_paie_numero,
                    'titulaire' => $m->comp_paie_titulaire,
                    'verifie_le' => $m->comp_paie_verifie_le ? \Carbon\Carbon::parse($m->comp_paie_verifie_le)->format('d/m/Y H:i') : null,
                    // FANDRIO encaisse pour cet opérateur (simulation ou API) / paiement direct effectivement proposé aux clients
                    'passerelle_active' => (bool) $r?->estAutomatique(),
                    'reel' => $r?->pp_pilote === PasserellePaiement::API,
                    'automatique' => $this->passerelle->estAutomatique($compId, (int) $m->type_paie_id),
                ];
            });

        return response()->json(['statut' => true, 'data' => [
            'operateurs' => $operateurs,
            'totaux' => [
                'encaisse' => (float) $tot->encaisse,
                'commission' => round((float) $tot->commission - $rendue, 2),
                'commission_rendue' => $rendue,
                'du' => round((float) $tot->du + $rendue, 2),
                'recu' => $recu,
                'en_cours' => round((float) $tot->du + $rendue - $recu, 2),
            ],
            'ventes' => $page->getCollection()->map(fn($t) => $this->passerelle->formaterTransaction($t)),
            'pagination' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]]);
    }

    private function formaterReversement(ReversementCompagnie $r): array
    {
        return [
            'id' => $r->rv_id,
            'comp_id' => $r->comp_id,
            'type_paie_id' => $r->type_paie_id,
            'numero' => $r->rv_numero,
            'titulaire' => $r->rv_titulaire,
            'montant' => (float) $r->rv_montant,
            'statut' => $r->rv_statut,
            'tentatives' => $r->rv_tentatives,
            'prochaine_tentative' => $r->rv_prochaine_tentative?->format('d/m/Y H:i'),
            'reference_operateur' => $r->rv_reference_operateur,
            'message' => $r->rv_message,
            'envoye_le' => $r->rv_envoye_le?->format('d/m/Y H:i'),
            'cree_le' => $r->created_at?->format('d/m/Y H:i'),
        ];
    }

    // ---------------- Opérateurs (webhook) ----------------

    /**
     * POST /api/paiements/notification/{operateur}  (mvola | orange | airtel)
     * Hors clé API et hors connexion : c'est la signature, vérifiée par le pilote, qui fait foi.
     */
    public function notification(Request $request, string $operateur): JsonResponse
    {
        $pilote = $this->passerelle->piloteParCle($operateur);
        $lu = $pilote?->lireNotification($request);
        if (!$lu) {
            Log::warning('Passerelle : notification refusée', ['operateur' => $operateur, 'ip' => $request->ip()]);
            return response()->json(['statut' => false], 400);
        }
        $this->passerelle->traiterNotification((string) $lu['reference'], $lu['resultat']);
        return response()->json(['statut' => true]);
    }
}
