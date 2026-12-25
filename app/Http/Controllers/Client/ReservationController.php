<?php

namespace App\Http\Controllers\Client;


use App\Rules\TelephoneMalgache;
use App\Http\Controllers\Controller;
use App\Models\Reservation\Reservation;
use App\Events\SiegeUpdated;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use App\Helpers\DateFormatter;
use App\Models\Reservation\ReservationVoyageur;
use App\Models\Voitures\SiegeReserve;
use App\Models\Voyageur\Voyageur;
use App\Models\Voyages\Voyage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use App\Services\Notification\NotificationService;
use App\Services\Reservation\ReservationExpireeService;
use App\Services\Reservation\PaiementReservationService;

use Illuminate\Support\Facades\Log;

class ReservationController extends Controller
{
    public function __construct(private ReservationExpireeService $reservationExpireeService) {}

    /**
     * Récupère les données du tableau de bord de réservation pour l'utilisateur connecté
     * GET /api/client/reservation/dashboard
     */
    public function dashboard(): JsonResponse
    {
        try {
            // Les réservations expirées sont libérées par la tâche planifiée
            // `reservations:liberer-expirees` (plus d'écriture à chaque lecture).
            $utilisateur = Auth::user();

            // Compteurs par statut en une requête agrégée (sans charger les réservations).
            // Statuts : 1 en attente, 2 confirmée, 4 annulée, 5 abandonnée (ignorée),
            // 6 annulée par le client (non remboursée).
            $parStatut = Reservation::where('util_id', $utilisateur->util_id)
                ->whereIn('res_statut', [1, 2, 3, 4, 6, 7])
                ->selectRaw('res_statut, COUNT(*) AS n')
                ->groupBy('res_statut')
                ->pluck('n', 'res_statut');
            $n = fn(int $statut) => (int) ($parStatut[$statut] ?? 0);

            //  - total_reservations      : confirmées + annulées (exclut « en attente »)
            //  - reservations_confirmees : payées, en attente d'embarquement
            //  - reservations_annulees   : annulées par le client ou la compagnie
            $stats = [
                'total_reservations'      => $n(2) + $n(3) + $n(4) + $n(6) + $n(7),
                'reservations_confirmees' => $n(2),
                'paiements_a_verifier'    => $n(3),
                'reservations_annulees'   => $n(4) + $n(6) + $n(7),
                // Alias rétrocompatibilité (à retirer une fois le frontend migré)
                'voyages_en_cours'        => $n(2),
                'voyages_annules'         => $n(4) + $n(6),
            ];

            // Seules les 2 dernières réservations sont chargées avec leur voyage
            $reservations = Reservation::with(['voyage.trajet.provinceDepart', 'voyage.trajet.provinceArrivee'])
                ->where('util_id', $utilisateur->util_id)
                ->whereIn('res_statut', [1, 2, 3, 4, 6, 7])
                ->orderBy('created_at', 'desc')
                ->limit(2)
                ->get();

            // Historique récent (2 derniers)
            $historique = $reservations->map(function($res) {
                return [
                    'id' => $res->res_id,
                    'numero' => $res->res_numero,
                    'trajet' => ($res->voyage && $res->voyage->trajet) ? 
                        ($res->voyage->trajet->provinceDepart->pro_nom . ' → ' . $res->voyage->trajet->provinceArrivee->pro_nom) : 'Trajet inconnu',
                    'date' => $res->voyage ? $res->voyage->voyage_date->format('d/m/Y') : 'N/A',
                    'heure' => $res->voyage ? $res->voyage->voyage_heure_depart : 'N/A',
                    'date_reservation' => $res->created_at ? $res->created_at->format('d/m/Y H:i') : 'N/A',
                    'montant' => $res->montant_total,
                    // res_statut : 1 en attente, 2 confirmée, 3 paiement à vérifier, 4 annulée, 6 annulée par vous, 7 paiement refusé
                    'statut' => $res->res_statut,
                    'nb_voyageurs' => $res->nb_voyageurs,
                ] + $this->resumePaiement($res);
            });

            return response()->json([
                'statut' => true,
                'message' => 'Dashboard de réservation récupéré avec succès',
                'data' => [
                    'stats' => $stats,
                    'historique' => $historique
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'statut' => false,
                'message' => $this->messageErreur($e)
            ], 500);
        }
    }

    /**
     * Liste toutes les réservations de l'utilisateur
     * GET /api/client/reservation
     */
    public function index(): JsonResponse
    {
        try {
            $utilisateur = Auth::user();
            $reservations = Reservation::with(['voyage.trajet.provinceDepart', 'voyage.trajet.provinceArrivee'])
                ->where('util_id', $utilisateur->util_id)
                ->whereIn('res_statut', [1, 2, 3, 4, 6, 7]) // 5 (abandonnée) exclue
                ->orderBy('created_at', 'desc')
                ->paginate(15);

            $data = [
                'items' => collect($reservations->items())->map(function($res) {
                    return [
                        'id' => $res->res_id,
                        'numero' => $res->res_numero,
                        'trajet' => ($res->voyage && $res->voyage->trajet) ? 
                            ($res->voyage->trajet->provinceDepart->pro_nom . ' → ' . $res->voyage->trajet->provinceArrivee->pro_nom) : 'Trajet inconnu',
                        'date' => $res->voyage ? $res->voyage->voyage_date->format('d/m/Y') : 'N/A',
                        'heure' => $res->voyage ? $res->voyage->voyage_heure_depart : 'N/A',
                        'date_reservation' => $res->created_at ? $res->created_at->format('d/m/Y H:i') : 'N/A',
                        'montant' => $res->montant_total,
                        'statut' => $res->res_statut,
                        'nb_voyageurs' => $res->nb_voyageurs,
                    ] + $this->resumePaiement($res);
                }),
                'pagination' => [
                    'total' => $reservations->total(),
                    'current_page' => $reservations->currentPage(),
                    'last_page' => $reservations->lastPage(),
                    'per_page' => $reservations->perPage(),
                ]
            ];

            return response()->json([
                'statut' => true,
                'message' => 'Historique des réservations récupéré avec succès',
                'data' => $data
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'statut' => false,
                'message' => $this->messageErreur($e)
            ], 500);
        }
    }

    /**
     * Crée une nouvelle réservation (Étape 1-4 du Wizard)
     * POST /api/client/reservation
     */
    public function store(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'voyage_id' => 'required|integer|exists:voyages,voyage_id',
                'nb_voyageurs' => 'required|integer|min:1',
                // Ignoré : le montant est recalculé côté serveur (tarif × sièges).
                // Toujours accepté pour compatibilité avec les versions de l'app.
                'montant_total' => 'nullable|numeric|min:0',
                'sieges' => 'required|array|min:1',
                'sieges.*' => 'required|string|max:10|distinct',
                'voyageurs' => 'required|array|min:1',
                // Nom OU prénom : un seul des deux suffit
                'voyageurs.*.nom' => 'nullable|string|max:100',
                'voyageurs.*.prenom' => 'nullable|string|max:100',
                'voyageurs.*.phone' => ['required', 'string', new TelephoneMalgache],
                'voyageurs.*.phone2' => ['required', 'string', new TelephoneMalgache],
                'voyageurs.*.cin' => 'nullable|string',
                'voyageurs.*.age' => 'nullable|integer',
                'voyageurs.*.siege_numero' => 'required|string|distinct',
                // Payer tout (100) ou la moitié (50) maintenant ; le reste au guichet le jour du voyage
                'part_payee' => 'sometimes|integer|in:50,100',
            ]);

            foreach ($request->voyageurs as $i => $v) {
                if (trim((string) ($v['nom'] ?? '')) === '' && trim((string) ($v['prenom'] ?? '')) === '') {
                    return response()->json([
                        'statut' => false,
                        'message' => 'Voyageur ' . ($i + 1) . ' : indiquez au moins le nom ou le prénom.',
                    ], 422);
                }
            }

            // Cohérence : un voyageur par siège, et exactement les sièges demandés
            $siegesNumeros = array_map('strval', $request->sieges);
            $siegesVoyageurs = array_map(fn($v) => (string) $v['siege_numero'], $request->voyageurs);
            $siegesTries = $siegesNumeros;
            sort($siegesTries);
            sort($siegesVoyageurs);

            if ((int) $request->nb_voyageurs !== count($siegesNumeros)
                || $siegesTries !== $siegesVoyageurs) {
                return response()->json([
                    'statut' => false,
                    'message' => 'Le nombre de voyageurs doit correspondre aux sièges sélectionnés (un voyageur par siège).'
                ], 422);
            }

            // Libérer d'abord les réservations expirées de CE voyage : sans cela,
            // elles occupent encore places_reservees jusqu'au passage de la tâche
            // planifiée (≤ 1 min) et pourraient faire refuser cette réservation.
            $this->reservationExpireeService->liberer((int) $request->voyage_id);

            return DB::transaction(function () use ($request, $siegesNumeros, $siegesTries) {
                $utilisateur = Auth::user();
                $voyageId = (int) $request->voyage_id;

                // 1. Verrouiller le voyage : les réservations d'un même voyage sont
                //    traitées l'une après l'autre (pas de double attribution de siège).
                $voyage = Voyage::with(['trajet.compagnie', 'voiture.planSiege'])
                    ->where('voyage_id', $voyageId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $compagnie = $voyage->trajet?->compagnie;
                if ((int) $voyage->voyage_statut !== 1
                    || !$voyage->voyage_is_active
                    || !$compagnie
                    || (int) $compagnie->comp_statut !== 1
                    || $compagnie->comp_suspendu_commission) {
                    throw new \Exception('Ce voyage n\'est plus ouvert aux réservations.');
                }
                if (!$voyage->estOuvertEnLigne()) {
                    throw new \Exception('Les réservations en ligne ferment 2 h avant le départ. Adressez-vous au guichet de la compagnie.');
                }

                // 2. Les sièges doivent exister dans le plan du véhicule
                $planSiege = $voyage->voiture?->planSiege;
                if (!$planSiege) {
                    throw new \Exception('Aucun plan de sièges configuré pour ce véhicule.');
                }
                $codesPlan = array_map(fn($s) => (string) $s['code'], $planSiege->getSiegesParses());
                $inconnus = array_diff($siegesNumeros, $codesPlan);
                if (!empty($inconnus)) {
                    throw new \Exception('Siège(s) inexistant(s) : ' . implode(', ', $inconnus) . '.');
                }

                // 3. Verrouiller les sièges demandés (création si première réservation),
                //    dans un ordre stable pour éviter les interblocages.
                $maintenant = now();
                SiegeReserve::insertOrIgnore(array_map(fn($numero) => [
                    'voyage_id' => $voyageId,
                    'siege_numero' => $numero,
                    'siege_statut' => 2,
                    'created_at' => $maintenant,
                    'updated_at' => $maintenant,
                ], $siegesTries));

                $sieges = SiegeReserve::where('voyage_id', $voyageId)
                    ->whereIn('siege_numero', $siegesTries)
                    ->orderBy('siege_numero')
                    ->lockForUpdate()
                    ->get();

                foreach ($sieges as $siege) {
                    if (!$siege->estDisponible()) {
                        throw new \Exception("Le siège {$siege->siege_numero} n'est plus disponible.");
                    }
                }

                // 4. Montant calculé côté serveur (le prix VIP/premium est déjà dans le tarif du trajet)
                $montantTotal = round((float) $voyage->trajet->traj_tarif * count($siegesNumeros), 2);

                // 5. Créer la réservation (Statut 1: En attente)
                $reservation = Reservation::create([
                    'res_numero' => 'RES-' . strtoupper(substr(uniqid(), -8)),
                    'util_id' => $utilisateur->util_id,
                    'voyage_id' => $voyageId,
                    'res_statut' => 1,
                    'nb_voyageurs' => count($siegesNumeros),
                    'montant_total' => $montantTotal,
                    'montant_avance' => 0,
                    'montant_restant' => $montantTotal,
                    'res_part_payee' => (int) $request->input('part_payee', 100),
                    'date_limite_paiement' => now()->addMinutes(2),
                ]);

                // 3. Associer les voyageurs
                foreach ($request->voyageurs as $vData) {
                    $voyageur = Voyageur::create([
                        'voya_nom' => trim((string) ($vData['nom'] ?? '')) ?: null,
                        'voya_prenom' => trim((string) ($vData['prenom'] ?? '')) ?: null,
                        'voya_age' => $vData['age'] ?? null,
                        'voya_cin' => $vData['cin'] ?? null,
                        'voya_phone' => $vData['phone'] ?? null,
                        'voya_phone2' => $vData['phone2'] ?? null,
                        'util_id' => $utilisateur->util_id
                    ]);

                    ReservationVoyageur::create([
                        'res_id' => $reservation->res_id,
                        'voya_id' => $voyageur->voya_id,
                        'place_numero' => $vData['siege_numero'],
                        'res_voya_statut' => 1
                    ]);

                    // 4. Verrouiller le siège (Statut 3: Sélectionné/En attente)
                    SiegeReserve::where('voyage_id', $voyageId)
                        ->where('siege_numero', $vData['siege_numero'])
                        ->update([
                            'siege_statut' => 3,
                            'res_id' => $reservation->res_id,
                            'utilisateur_id' => $utilisateur->util_id,
                            'expire_lock' => $reservation->date_limite_paiement
                        ]);

                    // Diffuser la mise à jour en temps réel
                    broadcast(new SiegeUpdated(
                        $voyageId,
                        $vData['siege_numero'],
                        'selectionne',
                        $utilisateur->util_id,
                        ['siege' => $vData['siege_numero'], 'statut' => 3, 'disponible' => false, 'utilisateur_id' => $utilisateur->util_id, 'expire_lock' => DateFormatter::formatDateTime($reservation->date_limite_paiement)]
                    ))->toOthers();
                }

                // Mise à jour du nombre de places réservées dans le voyage (optionnel, selon la logique métier)
                // Voyage::where('voyage_id', $voyageId)->increment('places_reservees', $request->nb_voyageurs);

                return response()->json([
                    'statut' => true,
                    'message' => 'Réservation créée avec succès. Vous avez 2 minutes pour confirmer.',
                    'data' => [
                        'res_id' => $reservation->res_id,
                        'res_numero' => $reservation->res_numero,
                        'montant_total' => (float) $reservation->montant_total,
                        'part_payee' => (int) $reservation->res_part_payee,
                        'montant_a_payer' => Reservation::montantAPayer((float) $reservation->montant_total, (int) $reservation->res_part_payee),
                        'reste_au_guichet' => round((float) $reservation->montant_total - Reservation::montantAPayer((float) $reservation->montant_total, (int) $reservation->res_part_payee), 2),
                        'date_limite_paiement' => $reservation->date_limite_paiement->toIso8601String()
                    ]
                ]);
            });

        } catch (\Exception $e) {
            return response()->json([
                'statut' => false,
                'message' => $this->messageErreur($e)
            ], 400);
        }
    }

    /**
     * Le client a payé et envoie sa référence (Étape 5) : la réservation passe
     * « paiement à vérifier » (sièges gardés) et la compagnie est alertée.
     * Le client n'attend pas : il sera notifié de la confirmation (ou du refus).
     * POST /api/client/reservation/{id}/confirm  { type_paie_id, numero_paiement, part_payee? }
     */
    public function confirm(Request $request, int $id): JsonResponse
    {
        try {
            // Seul le propriétaire peut confirmer sa réservation
            $reservation = Reservation::where('util_id', Auth::id())->findOrFail($id);

            if ($reservation->res_statut != 1) {
                return response()->json(['statut' => false, 'message' => 'Cette réservation ne peut plus être confirmée.'], 400);
            }

            if (now()->greaterThan($reservation->date_limite_paiement)) {
                return response()->json(['statut' => false, 'message' => 'Le délai de 2 minutes est dépassé : vos sièges ont été libérés. Recommencez la réservation.'], 400);
            }

            $request->validate([
                'type_paie_id' => 'required|integer|exists:types_paiement,type_paie_id',
                'numero_paiement' => 'required|string|min:5|max:50',
                'part_payee' => 'sometimes|integer|in:50,100',
            ]);

            // Le moyen choisi doit être un compte mobile money actif de la compagnie
            $compId = $reservation->voyage->trajet->comp_id;
            $moyenValide = DB::table('fandrio_app.compagnie_paiements as cp')
                ->join('fandrio_app.types_paiement as tp', 'tp.type_paie_id', '=', 'cp.type_paie_id')
                ->where('cp.comp_id', $compId)
                ->where('cp.type_paie_id', (int) $request->type_paie_id)
                ->where('cp.comp_paie_statut', 1)
                ->where('tp.type_paie_type', 1) // mobile money seulement : plus d'espèces dans l'application
                ->exists();
            if (!$moyenValide) {
                return response()->json(['statut' => false, 'message' => 'Choisissez un opérateur mobile money proposé par la compagnie.'], 422);
            }
            if (app(\App\Services\Paiement\Passerelle\PasserelleService::class)->estAutomatique((int) $compId, (int) $request->type_paie_id)) {
                return response()->json(['statut' => false, 'message' => 'Ce moyen de paiement se règle directement dans l’application : touchez « Payer ».', 'code' => 'paiement_automatique'], 422);
            }

            // Sanitisation : supprimer tout caractère non alphanumérique (sauf tirets et points)
            $numeroPaiement = strtoupper(preg_replace('/[^a-zA-Z0-9.\-]/', '', $request->numero_paiement));

            if (strlen($numeroPaiement) < 5) {
                return response()->json([
                    'statut' => false,
                    'message' => 'Le numéro de référence est trop court (minimum 5 caractères).'
                ], 422);
            }

            // Une référence ne sert qu'une fois (billets confirmés ou en vérification)
            $existe = Reservation::where('numero_paiement', $numeroPaiement)
                ->whereIn('res_statut', [Reservation::CONFIRMEE, Reservation::PAIEMENT_A_VERIFIER])
                ->where('res_id', '!=', $reservation->res_id)
                ->exists();

            if ($existe) {
                return response()->json([
                    'statut' => false,
                    'message' => 'Ce numéro de référence a déjà été utilisé pour une autre réservation.'
                ], 422);
            }

            DB::transaction(function() use ($reservation, $request, $numeroPaiement) {
                // Re-vérifier sous verrou : la tâche de libération des réservations
                // expirées a pu passer entre les contrôles ci-dessus et maintenant.
                $verrouillee = Reservation::where('res_id', $reservation->res_id)
                    ->lockForUpdate()
                    ->first();

                if (!$verrouillee
                    || $verrouillee->res_statut != 1
                    || ($verrouillee->date_limite_paiement && now()->greaterThan($verrouillee->date_limite_paiement))) {
                    throw new \Exception('Le délai de confirmation est dépassé.');
                }

                $reservation->update([
                    'res_statut' => Reservation::PAIEMENT_A_VERIFIER,
                    'type_paie_id' => $request->type_paie_id,
                    'numero_paiement' => $numeroPaiement,
                    'res_part_payee' => (int) $request->input('part_payee', $verrouillee->res_part_payee ?: 100),
                    'res_paiement_soumis_le' => now(),
                    'date_limite_paiement' => null, // plus d'expiration : la compagnie vérifie
                ]);

                // Sièges gardés pendant la vérification (non sélectionnables par les autres)
                SiegeReserve::where('res_id', $reservation->res_id)->update(['siege_statut' => 1, 'expire_lock' => null]);
            });

            $service = app(PaiementReservationService::class);
            $service->diffuser($reservation, SiegeReserve::where('res_id', $reservation->res_id)->pluck('siege_numero')->all(), 'reserve');

            // Alerter tout de suite les admins de la compagnie (notification rouge)
            try {
                [$voyageInfo, $clientNom] = $service->infos($reservation);
                $montant = Reservation::montantAPayer((float) $reservation->montant_total, (int) $reservation->res_part_payee);
                $operateur = \App\Models\Paiements\TypePaiement::where('type_paie_id', $reservation->type_paie_id)->value('type_paie_nom');
                $places = (int) $reservation->nb_voyageurs > 1 ? "{$reservation->nb_voyageurs} places" : '1 place';
                NotificationService::notifierAdminsCompagnie(
                    (int) $reservation->voyage->trajet->comp_id,
                    NotificationService::TYPE_PAIEMENT_A_VERIFIER,
                    '⚠️ Paiement à vérifier',
                    "{$clientNom} a payé {$service->ariary($montant)} par {$operateur} (référence {$numeroPaiement}) pour {$places} : {$voyageInfo}. "
                        . 'Comparez avec le SMS reçu puis touchez « Confirmer le paiement ».',
                    ['res_id' => $reservation->res_id]
                );
            } catch (\Exception $notifError) {
                Log::warning('Notification paiement à vérifier : ' . $notifError->getMessage());
            }

            return response()->json([
                'statut' => true,
                'message' => 'Paiement envoyé. La compagnie le vérifie : vous recevrez une notification dès que votre billet est prêt.',
                'data' => ['statut' => Reservation::PAIEMENT_A_VERIFIER] + $this->resumePaiement($reservation->fresh()),
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json([
                'statut' => false,
                'message' => $this->messageErreur($e)
            ], 400);
        }
    }

    /** Résumé du paiement d'une réservation pour les écrans du client. */
    private function resumePaiement(Reservation $res): array
    {
        $aPayer = Reservation::montantAPayer((float) $res->montant_total, (int) ($res->res_part_payee ?: 100));
        return [
            'part_payee' => (int) ($res->res_part_payee ?: 100),
            'montant_paye' => (int) $res->res_statut === Reservation::CONFIRMEE ? (float) $res->montant_avance : $aPayer,
            'reste_a_payer' => (int) $res->res_statut === Reservation::CONFIRMEE
                ? (float) $res->montant_restant
                : round((float) $res->montant_total - $aPayer, 2),
            'reference_paiement' => $res->numero_paiement,
            'motif_refus' => (int) $res->res_statut === Reservation::PAIEMENT_REFUSE ? $res->res_paiement_refus_motif : null,
            'statut_label' => match ((int) $res->res_statut) {
                1 => 'En attente de paiement',
                2 => 'Confirmé',
                3 => 'Paiement en vérification',
                4 => 'Annulé',
                6 => 'Annulé par vous',
                7 => 'Paiement non confirmé',
                default => 'Abandonné',
            },
        ];
    }

    /**
     * Annule explicitement une réservation en cours (avant paiement)
     * POST /api/client/reservation/{id}/cancel
     */
    public function cancel(int $id): JsonResponse
    {
        try {
            $reservation = Reservation::findOrFail($id);

            // Seul le propriétaire peut annuler
            if ($reservation->util_id !== Auth::id()) {
                return response()->json(['statut' => false, 'message' => 'Action non autorisée.'], 403);
            }

            if ($reservation->res_statut != 1) {
                return response()->json(['statut' => false, 'message' => 'Cette réservation ne peut plus être annulée via ce processus.'], 400);
            }

            DB::transaction(function() use ($reservation) {
                // On marque comme "Abandonnée" (5) pour ne pas polluer les stats "Annulées" (4)
                $reservation->update(['res_statut' => 5]);

                // Libérer les sièges associés immédiatement
                $sieges = SiegeReserve::where('res_id', $reservation->res_id)->get();
                foreach ($sieges as $siege) {
                    $siegeNumero = $siege->siege_numero;
                    $siege->update([
                        'siege_statut' => 2,
                        'utilisateur_id' => null,
                        'res_id' => null,
                        'expire_lock' => null
                    ]);

                    broadcast(new SiegeUpdated(
                        $reservation->voyage_id,
                        $siegeNumero,
                        'libere',
                        null,
                        ['siege' => $siegeNumero, 'statut' => 2, 'disponible' => true, 'utilisateur_id' => null, 'expire_lock' => null]
                    ))->toOthers();
                }
            });

            return response()->json([
                'statut' => true,
                'message' => 'Réservation annulée avec succès.'
            ]);

        } catch (\Exception $e) {
            Log::error('Erreur annulerReservation detaillee:', [
                'message' => $this->messageErreur($e),
                'reservation_id' => $id,
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]);
            return response()->json([
                'statut' => false,
                'message' => $this->messageErreur($e)
            ], 400);
        }
    }

    /**
     * Le client annule lui-même un billet PAYÉ, au plus tard 24 h avant le départ.
     * Pas de remboursement : la compagnie garde le paiement et la commission FANDRIO
     * reste due (statut 6, compté comme encaissé). Les sièges sont libérés et
     * peuvent être revendus.
     * POST /api/client/reservation/{id}/annuler-billet
     */
    public function annulerBillet(int $id): JsonResponse
    {
        try {
            $reservation = Reservation::with('voyage.trajet.provinceDepart', 'voyage.trajet.provinceArrivee', 'utilisateur')
                ->where('util_id', Auth::id())
                ->findOrFail($id);

            if ((int) $reservation->res_statut !== 2) {
                return response()->json(['statut' => false, 'message' => 'Seul un billet payé peut être annulé.'], 400);
            }

            $voyage = $reservation->voyage;
            if (!$voyage || (int) $voyage->voyage_statut !== 1 || !$voyage->peutEtreAnnule()) {
                return response()->json([
                    'statut' => false,
                    'message' => "Ce billet ne peut plus être annulé : l'annulation est possible jusqu'à 24 h avant le départ.",
                ], 400);
            }

            DB::transaction(function () use ($reservation) {
                // Re-vérifier sous verrou (double appui, embarquement en parallèle...)
                $verrouillee = Reservation::where('res_id', $reservation->res_id)->lockForUpdate()->first();
                if (!$verrouillee || (int) $verrouillee->res_statut !== 2) {
                    throw new \Exception('Ce billet a déjà été annulé.');
                }

                // Le trigger update_places_voyage libère places_reservees (6 n'est pas un statut actif)
                $verrouillee->update(['res_statut' => 6]);

                foreach (SiegeReserve::where('res_id', $reservation->res_id)->get() as $siege) {
                    $numero = $siege->siege_numero;
                    $siege->update(['siege_statut' => 2, 'utilisateur_id' => null, 'res_id' => null, 'expire_lock' => null]);
                    broadcast(new SiegeUpdated(
                        $reservation->voyage_id,
                        $numero,
                        'libere',
                        null,
                        ['siege' => $numero, 'statut' => 2, 'disponible' => true, 'utilisateur_id' => null, 'expire_lock' => null]
                    ))->toOthers();
                }
            });

            try {
                $client = $reservation->utilisateur;
                $depart = $voyage->trajet->provinceDepart->pro_nom ?? 'N/A';
                $arrivee = $voyage->trajet->provinceArrivee->pro_nom ?? 'N/A';
                NotificationService::notifierAdminAnnulationClient(
                    $voyage->trajet->comp_id,
                    $reservation->res_id,
                    trim(($client->util_prenom ?? '') . ' ' . ($client->util_nom ?? '')),
                    (int) $reservation->nb_voyageurs,
                    "{$depart} → {$arrivee} ({$voyage->voyage_date->format('d/m/Y')})"
                );
            } catch (\Exception $notifError) {
                Log::warning('Notification annulation client failed: ' . $notifError->getMessage());
            }

            return response()->json([
                'statut' => true,
                'message' => "Billet annulé. Les sièges sont libérés ; le paiement n'est pas remboursé.",
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'statut' => false,
                'message' => $this->messageErreur($e),
            ], 400);
        }
    }

    /**
     * Récupère les données de la facture / Ticket (Étape 6)
     * GET /api/client/reservation/{id}/invoice
     */
    public function getInvoice(int $id): JsonResponse
    {
        try {
            $reservation = Reservation::with([
                'voyage.trajet.provinceDepart',
                'voyage.trajet.provinceArrivee',
                'voyage.trajet.compagnie',
                'voyage.voiture.chauffeur',
                'voyageurs',
                'utilisateur'
            ])
                // Seul le propriétaire peut consulter son billet (QR code, données personnelles)
                ->where('util_id', Auth::id())
                ->findOrFail($id);

            $typePaiement = null;
            if ($reservation->type_paie_id) {
                $typePaiement = \App\Models\Paiements\TypePaiement::find($reservation->type_paie_id);
            }

            // Données complètes pour le QR Code (scannable par la compagnie)
            $qrData = json_encode([
                'app' => 'FANDRIO',
                'res_numero' => $reservation->res_numero,
                'res_id' => $reservation->res_id,
                'sig' => $reservation->signatureQr(), // authenticité du billet
                'client' => [
                    'nom' => ($reservation->utilisateur->util_prenom ?? '') . ' ' . ($reservation->utilisateur->util_nom ?? ''),
                    'telephone' => $reservation->utilisateur->util_telephone ?? '',
                ],
                'voyage_id' => $reservation->voyage_id,
                'trajet' => ($reservation->voyage->trajet->provinceDepart->pro_nom ?? '') . ' → ' . ($reservation->voyage->trajet->provinceArrivee->pro_nom ?? ''),
                'date' => $reservation->voyage->voyage_date->format('Y-m-d'),
                'heure' => $reservation->voyage->voyage_heure_depart,
                'compagnie' => $reservation->voyage->trajet->compagnie->comp_nom ?? '',
                'nb_voyageurs' => $reservation->nb_voyageurs,
                'montant_total' => (float) $reservation->montant_total,
                'reste_a_payer' => (float) $reservation->montant_restant,
                'paiement' => $typePaiement ? $typePaiement->type_paie_nom : null,
                'sieges' => $reservation->voyageurs->pluck('pivot.place_numero')->values()->toArray(),
                'confirme_le' => $reservation->updated_at->format('Y-m-d H:i:s'),
            ]);

            $confirme = (int) $reservation->res_statut === Reservation::CONFIRMEE;

            return response()->json([
                'statut' => true,
                'data' => [
                    'reservation' => [
                        'id' => $reservation->res_id,
                        'numero' => $reservation->res_numero,
                        'statut' => $reservation->res_statut,
                        'billet_pret' => $confirme,
                        'montant' => $reservation->montant_total,
                        'nb_voyageurs' => $reservation->nb_voyageurs,
                        'date_reservation' => $reservation->created_at->format('d/m/Y H:i'),
                        'paiement' => $typePaiement ? [
                            'type' => $typePaiement->type_paie_nom,
                            'numero' => $reservation->numero_paiement,
                        ] : null,
                        // Le QR code n'existe qu'une fois le paiement vérifié par la compagnie
                        'qr_data' => $confirme ? base64_encode($qrData) : null,
                    ] + $this->resumePaiement($reservation),
                    'voyage' => [
                        'depart' => $reservation->voyage->trajet->provinceDepart->pro_nom,
                        'arrivee' => $reservation->voyage->trajet->provinceArrivee->pro_nom,
                        'date' => $reservation->voyage->voyage_date->format('d/m/Y'),
                        'heure' => $reservation->voyage->voyage_heure_depart,
                        'compagnie' => $reservation->voyage->trajet->compagnie->comp_nom,
                        'matricule' => $reservation->voyage->voiture->voit_matricule,
                    ],
                    'voyageurs' => $reservation->voyageurs->map(function($v) {
                        return [
                            'nom' => trim($v->voya_prenom . ' ' . $v->voya_nom),
                            'siege' => $v->pivot->place_numero,
                        ];
                    }),
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'statut' => false,
                'message' => $this->messageErreur($e)
            ], 404);
        }
    }
}
