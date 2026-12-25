<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Compagnies\Compagnie;
use App\Models\Reservation\Reservation;
use App\Models\Voyages\Voyage;
use App\Models\Paiements\TypePaiement;
use App\Models\Utilisateurs\Utilisateur;
use App\Services\Notification\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CommissionController extends Controller
{
    private float $tauxCommission = 0.05; // 5%

    /**
     * Évolution mois par mois de la plateforme (graphiques de l'accueil admin système).
     *
     * Pour chaque mois des N derniers (défaut 12, mois en cours compris) :
     *   - commission, brut, billets       : réservations EN LIGNE confirmées (res_statut 2, et 6 : annulées par le client sans remboursement) du mois ; le guichet (res_canal 2) est exclu
     *   - clients_nouveaux                : comptes clients créés dans le mois
     *   - clients_actifs                  : clients distincts ayant payé au moins un billet dans le mois
     *   - clients_perdus                  : clients sans achat depuis 3 mois, comptés le mois où ils
     *                                       atteignent ces 3 mois (dernier achat en M-3, rien en M-2, M-1, M)
     *   - compagnies_nouvelles            : compagnies créées dans le mois
     *   - compagnies_actives              : compagnies distinctes ayant vendu au moins un billet dans le mois
     *
     * GET /admin/commissions/evolution?mois=12 — mis en cache 10 minutes.
     */
    public function evolution(Request $request): JsonResponse
    {
        try {
            $nbMois = max(3, min(24, (int) $request->query('mois', 12)));

            $donnees = Cache::remember("admin:evolution:v2:{$nbMois}", 600, function () use ($nbMois) {
                $debut = now()->startOfMonth()->subMonths($nbMois);
                // 3 mois de plus en amont pour les clients perdus des premiers mois affichés
                $debutAchats = $debut->copy()->subMonths(3);
                $res = (new Reservation)->getTable();
                $voy = (new Voyage)->getTable();
                $traj = (new \App\Models\Trajet\Trajet)->getTable();
                $util = (new Utilisateur)->getTable();
                $comp = (new Compagnie)->getTable();
                $mois = "TO_CHAR(%s, 'YYYY-MM')";

                $ventes = DB::table($res)
                    ->whereIn('res_statut', [2, 6])->where('res_canal', 1)->where('created_at', '>=', $debut)
                    ->selectRaw(sprintf($mois, 'created_at') . ' as mois, SUM(montant_total) as brut, SUM(nb_voyageurs) as billets')
                    ->groupBy('mois')->get()->keyBy('mois');

                // Paires (client, mois) d'achat : sert aux actifs et aux perdus
                $achats = DB::table($res)
                    ->whereIn('res_statut', [2, 6])->where('res_canal', 1)->where('created_at', '>=', $debutAchats)
                    ->selectRaw(sprintf($mois, 'created_at') . ' as mois, util_id')
                    ->distinct()->get()
                    ->groupBy('mois')->map(fn($l) => $l->pluck('util_id')->all());

                $nouveauxClients = DB::table($util)
                    ->where('util_role', 1)->where('created_at', '>=', $debut)
                    ->selectRaw(sprintf($mois, 'created_at') . ' as mois, COUNT(*) as n')
                    ->groupBy('mois')->pluck('n', 'mois');

                $nouvellesCompagnies = DB::table($comp)
                    ->where('created_at', '>=', $debut)
                    ->selectRaw(sprintf($mois, 'created_at') . ' as mois, COUNT(*) as n')
                    ->groupBy('mois')->pluck('n', 'mois');

                $compagniesActives = DB::table("{$res} as r")
                    ->join("{$voy} as v", 'v.voyage_id', '=', 'r.voyage_id')
                    ->join("{$traj} as t", 't.traj_id', '=', 'v.traj_id')
                    ->whereIn('r.res_statut', [2, 6])->where('r.res_canal', 1)->where('r.created_at', '>=', $debut)
                    ->selectRaw(sprintf($mois, 'r.created_at') . ' as mois, COUNT(DISTINCT t.comp_id) as n')
                    ->groupBy('mois')->pluck('n', 'mois');

                $resultat = [];
                for ($i = $nbMois - 1; $i >= 0; $i--) {
                    $m = now()->startOfMonth()->subMonths($i);
                    $cle = $m->format('Y-m');
                    $actifs = $achats->get($cle, []);
                    // Perdus : achat en M-3, puis plus rien en M-2, M-1 et M
                    $actifsM3 = $achats->get($m->copy()->subMonths(3)->format('Y-m'), []);
                    $depuis = array_merge(
                        $achats->get($m->copy()->subMonths(2)->format('Y-m'), []),
                        $achats->get($m->copy()->subMonth()->format('Y-m'), []),
                        $actifs
                    );
                    $brut = (float) ($ventes[$cle]->brut ?? 0);
                    $resultat[] = [
                        'mois'                 => $cle,
                        'brut'                 => $brut,
                        'commission'           => round($brut * $this->tauxCommission, 2),
                        'billets'              => (int) ($ventes[$cle]->billets ?? 0),
                        'clients_nouveaux'     => (int) ($nouveauxClients[$cle] ?? 0),
                        'clients_actifs'       => count($actifs),
                        'clients_perdus'       => count(array_diff($actifsM3, $depuis)),
                        'compagnies_nouvelles' => (int) ($nouvellesCompagnies[$cle] ?? 0),
                        'compagnies_actives'   => (int) ($compagniesActives[$cle] ?? 0),
                    ];
                }
                return $resultat;
            });

            return response()->json([
                'statut' => true,
                'data'   => ['taux_commission' => $this->tauxCommission * 100, 'mois' => $donnees],
            ]);
        } catch (\Exception $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 500);
        }
    }

    /**
     * Tableau de bord global des commissions (vue d'ensemble)
     */
    public function dashboard(Request $request): JsonResponse
    {
        try {
            // ── Toutes les réservations confirmées (statut 2) ──
            $reservationsBase = Reservation::whereIn('res_statut', [2, 6])->where('res_canal', 1);

            // ── Totaux globaux ──
            $revenuBrut     = (float)(clone $reservationsBase)->sum('montant_total');
            $totalBillets   = (int)(clone $reservationsBase)->sum('nb_voyageurs');
            $nbReservations = (int)(clone $reservationsBase)->count();
            $commissionTotale = round($revenuBrut * $this->tauxCommission, 2);

            // ── Solde par période ──
            $periodes = [
                'aujourdhui'    => (clone $reservationsBase)->whereDate('created_at', today()),
                'cette_semaine' => (clone $reservationsBase)->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]),
                'ce_mois'       => (clone $reservationsBase)->whereMonth('created_at', now()->month)->whereYear('created_at', now()->year),
                'cette_annee'   => (clone $reservationsBase)->whereYear('created_at', now()->year),
            ];

            $parPeriode = [];
            foreach ($periodes as $key => $query) {
                $brut = (float)(clone $query)->sum('montant_total');
                $parPeriode[$key] = [
                    'brut'       => $brut,
                    'commission' => round($brut * $this->tauxCommission, 2),
                    'billets'    => (int)(clone $query)->sum('nb_voyageurs'),
                    'reservations' => (int)(clone $query)->count(),
                ];
            }

            // ── Évolution mensuelle (12 derniers mois) ──
            $evolutionMensuelle = (clone $reservationsBase)
                ->where('created_at', '>=', now()->subMonths(12))
                ->select(
                    DB::raw("TO_CHAR(created_at, 'YYYY-MM') as mois"),
                    DB::raw('SUM(montant_total) as brut'),
                    DB::raw('SUM(nb_voyageurs) as billets'),
                    DB::raw('COUNT(*) as nb_reservations')
                )
                ->groupBy('mois')
                ->orderBy('mois')
                ->get()
                ->map(fn($item) => [
                    'mois'            => $item->mois,
                    'brut'            => (float)$item->brut,
                    'commission'      => round((float)$item->brut * $this->tauxCommission, 2),
                    'billets'         => (int)$item->billets,
                    'nb_reservations' => (int)$item->nb_reservations,
                ]);

            // ── Top compagnies par commission ──
            $topCompagnies = DB::table('fandrio_app.reservations as r')
                ->join('fandrio_app.voyages as v', 'r.voyage_id', '=', 'v.voyage_id')
                ->join('fandrio_app.trajets as t', 'v.traj_id', '=', 't.traj_id')
                ->join('fandrio_app.compagnies as c', 't.comp_id', '=', 'c.comp_id')
                ->whereIn('r.res_statut', [2, 6])->where('r.res_canal', 1)
                ->select(
                    'c.comp_id',
                    'c.comp_nom',
                    DB::raw('SUM(r.montant_total) as brut'),
                    DB::raw('COUNT(r.res_id) as nb_reservations'),
                    DB::raw('SUM(r.nb_voyageurs) as billets')
                )
                ->groupBy('c.comp_id', 'c.comp_nom')
                ->orderByDesc('brut')
                ->limit(10)
                ->get()
                ->map(fn($item) => [
                    'comp_id'              => $item->comp_id,
                    'comp_nom'             => $item->comp_nom,
                    'brut'                 => (float)$item->brut,
                    'commission'           => round((float)$item->brut * $this->tauxCommission, 2),
                    'nb_reservations'      => (int)$item->nb_reservations,
                    'billets'              => (int)$item->billets,
                ]);

            // ── Répartition par opérateur ──
            $typesPaiement = TypePaiement::pluck('type_paie_nom', 'type_paie_id');
            $repartitionOperateur = (clone $reservationsBase)
                ->select('type_paie_id', DB::raw('SUM(montant_total) as brut'), DB::raw('COUNT(*) as nb'))
                ->groupBy('type_paie_id')
                ->get()
                ->map(fn($item) => [
                    'operateur'  => $typesPaiement[$item->type_paie_id] ?? 'Non défini',
                    'type_id'    => $item->type_paie_id,
                    'brut'       => (float)$item->brut,
                    'commission' => round((float)$item->brut * $this->tauxCommission, 2),
                    'nb'         => (int)$item->nb,
                ]);

            return response()->json([
                'statut' => true,
                'data'   => [
                    'taux_commission' => $this->tauxCommission * 100,
                    'totaux' => [
                        'brut'            => $revenuBrut,
                        'commission'      => $commissionTotale,
                        'total_billets'   => $totalBillets,
                        'nb_reservations' => $nbReservations,
                        'nb_compagnies'   => Compagnie::active()->count(),
                    ],
                    'par_periode'          => $parPeriode,
                    'evolution_mensuelle'  => $evolutionMensuelle,
                    'top_compagnies'       => $topCompagnies,
                    'repartition_operateur' => $repartitionOperateur,
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 500);
        }
    }

    /**
     * Détail des commissions pour une compagnie donnée
     */
    public function detailCompagnie(Request $request, int $compagnieId): JsonResponse
    {
        try {
            $compagnie = Compagnie::findOrFail($compagnieId);

            $voyageIds = Voyage::whereHas('trajet', fn($q) => $q->where('comp_id', $compagnieId))
                ->pluck('voyage_id');

            $reservationsBase = Reservation::whereIn('voyage_id', $voyageIds)->whereIn('res_statut', [2, 6])->where('res_canal', 1);

            $revenuBrut     = (float)(clone $reservationsBase)->sum('montant_total');
            $totalBillets   = (int)(clone $reservationsBase)->sum('nb_voyageurs');
            $nbReservations = (int)(clone $reservationsBase)->count();
            $commissionTotale = round($revenuBrut * $this->tauxCommission, 2);

            // ── Évolution mensuelle ──
            $evolutionMensuelle = (clone $reservationsBase)
                ->where('created_at', '>=', now()->subMonths(12))
                ->select(
                    DB::raw("TO_CHAR(created_at, 'YYYY-MM') as mois"),
                    DB::raw('SUM(montant_total) as brut'),
                    DB::raw('COUNT(*) as nb_reservations')
                )
                ->groupBy('mois')
                ->orderBy('mois')
                ->get()
                ->map(fn($item) => [
                    'mois'            => $item->mois,
                    'brut'            => (float)$item->brut,
                    'commission'      => round((float)$item->brut * $this->tauxCommission, 2),
                    'nb_reservations' => (int)$item->nb_reservations,
                ]);

            return response()->json([
                'statut' => true,
                'data'   => [
                    'compagnie' => [
                        'comp_id'            => $compagnie->comp_id,
                        'comp_nom'           => $compagnie->comp_nom,
                    ],
                    'totaux' => [
                        'brut'            => $revenuBrut,
                        'commission'      => $commissionTotale,
                        'total_billets'   => $totalBillets,
                        'nb_reservations' => $nbReservations,
                    ],
                    'evolution_mensuelle' => $evolutionMensuelle,
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 500);
        }
    }

    /**
     * Liste de toutes les compagnies avec leur résumé de commissions
     */
    public function listeCompagnies(Request $request): JsonResponse
    {
        try {
            $query = DB::table('fandrio_app.reservations as r')
                ->join('fandrio_app.voyages as v', 'r.voyage_id', '=', 'v.voyage_id')
                ->join('fandrio_app.trajets as t', 'v.traj_id', '=', 't.traj_id')
                ->join('fandrio_app.compagnies as c', 't.comp_id', '=', 'c.comp_id')
                ->whereIn('r.res_statut', [2, 6])->where('r.res_canal', 1)
                ->select(
                    'c.comp_id',
                    'c.comp_nom',
                    'c.comp_statut',
                    DB::raw('SUM(r.montant_total) as brut'),
                    DB::raw('COUNT(r.res_id) as nb_reservations'),
                    DB::raw('SUM(r.nb_voyageurs) as billets')
                )
                ->groupBy('c.comp_id', 'c.comp_nom', 'c.comp_statut');

            // Filtres
            if ($request->filled('recherche')) {
                $query->where('c.comp_nom', 'ILIKE', '%' . $request->recherche . '%');
            }

            $compagnies = $query->orderByDesc('brut')->get()->map(fn($item) => [
                'comp_id'            => $item->comp_id,
                'comp_nom'           => $item->comp_nom,
                'comp_statut'        => $item->comp_statut,
                'brut'               => (float)$item->brut,
                'commission'         => round((float)$item->brut * $this->tauxCommission, 2),
                'nb_reservations'    => (int)$item->nb_reservations,
                'billets'            => (int)$item->billets,
            ]);

            return response()->json([
                'statut' => true,
                'data'   => ['compagnies' => $compagnies]
            ]);
        } catch (\Exception $e) {
            return response()->json(['statut' => false, 'message' => $this->messageErreur($e)], 500);
        }
    }
}
