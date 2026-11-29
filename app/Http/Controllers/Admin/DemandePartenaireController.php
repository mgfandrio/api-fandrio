<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Utilisateurs\Utilisateur;
use App\Rules\TelephoneMalgache;
use App\Services\Notification\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Demandes « Devenir partenaire » envoyées depuis le site public,
 * suivies par l'admin système dans le back-office.
 */
class DemandePartenaireController extends Controller
{
    private const TABLE = 'fandrio_app.demandes_partenaires';

    public const STATUTS = [1 => 'Nouvelle', 2 => 'Contactée', 3 => 'Devenue partenaire', 4 => 'Sans suite'];

    /**
     * POST /api/partenaires/demande (public, clé API) — appelée par le serveur du site.
     * Une même compagnie (même téléphone) qui renvoie le formulaire dans les 24 h n'ouvre pas de doublon.
     */
    public function creer(Request $request): JsonResponse
    {
        try {
            $d = $request->validate([
                'compagnie'   => 'required|string|min:2|max:200',
                'responsable' => 'required|string|min:2|max:150',
                'telephone'   => ['required', 'string', new TelephoneMalgache],
                'email'       => 'nullable|email|max:150',
                'ville'       => 'required|string|min:2|max:100',
                'nb_voitures' => 'nullable|integer|min:1|max:1000',
                'message'     => 'nullable|string|max:1000',
            ], [], ['compagnie' => 'nom de la compagnie', 'responsable' => 'nom', 'telephone' => 'téléphone', 'ville' => 'ville']);
        } catch (ValidationException $e) {
            return response()->json(['statut' => false, 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        $telephone = TelephoneMalgache::nettoyer($d['telephone']);

        $doublon = DB::table(self::TABLE)
            ->where('dp_telephone', $telephone)
            ->where('created_at', '>=', now()->subDay())
            ->exists();
        if ($doublon) {
            return response()->json(['statut' => true, 'message' => 'Demande déjà reçue.']);
        }

        DB::table(self::TABLE)->insert([
            'dp_compagnie'   => trim(strip_tags($d['compagnie'])),
            'dp_responsable' => trim(strip_tags($d['responsable'])),
            'dp_telephone'   => $telephone,
            'dp_email'       => isset($d['email']) ? mb_strtolower(trim($d['email'])) : null,
            'dp_ville'       => trim(strip_tags($d['ville'])),
            'dp_nb_voitures' => $d['nb_voitures'] ?? null,
            'dp_message'     => isset($d['message']) ? trim(strip_tags($d['message'])) : null,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        // Prévenir les administrateurs système (sans bloquer la demande)
        try {
            $admins = Utilisateur::where('util_role', 3)->where('util_statut', 1)->pluck('util_id');
            foreach ($admins as $id) {
                NotificationService::envoyer([
                    'type'              => 19,
                    'destinataire_type' => 3,
                    'destinataire_id'   => $id,
                    'titre'             => 'Nouvelle demande de partenariat',
                    'message'           => trim(strip_tags($d['compagnie'])) . ' (' . trim(strip_tags($d['ville'])) . ') souhaite rejoindre FANDRIO. Rappelez le ' . $telephone . '.',
                ]);
            }
        } catch (\Throwable $e) {
            // best-effort
        }

        return response()->json(['statut' => true, 'message' => 'Demande enregistrée.'], 201);
    }

    /** GET /api/admin/partenaires?statut=1 */
    public function index(Request $request): JsonResponse
    {
        $q = DB::table(self::TABLE . ' as d')
            ->leftJoin('fandrio_app.utilisateurs as u', 'u.util_id', '=', 'd.dp_traite_par')
            ->select('d.*', 'u.util_prenom', 'u.util_nom')
            ->orderByRaw('CASE WHEN d.dp_statut = 1 THEN 0 ELSE 1 END')
            ->orderByDesc('d.created_at');
        if ($request->filled('statut')) {
            $q->where('d.dp_statut', (int) $request->statut);
        }

        $demandes = $q->limit(200)->get()->map(fn ($d) => [
            'id'          => $d->dp_id,
            'compagnie'   => $d->dp_compagnie,
            'responsable' => $d->dp_responsable,
            'telephone'   => $d->dp_telephone,
            'email'       => $d->dp_email,
            'ville'       => $d->dp_ville,
            'nb_voitures' => $d->dp_nb_voitures,
            'message'     => $d->dp_message,
            'statut'      => (int) $d->dp_statut,
            'statut_label' => self::STATUTS[(int) $d->dp_statut] ?? '—',
            'note'        => $d->dp_note,
            'traite_par'  => $d->util_prenom ? trim($d->util_prenom . ' ' . $d->util_nom) : null,
            'traite_le'   => $d->dp_traite_le ? \Carbon\Carbon::parse($d->dp_traite_le)->format('d/m/Y H:i') : null,
            'recue_le'    => \Carbon\Carbon::parse($d->created_at)->format('d/m/Y H:i'),
        ]);

        return response()->json([
            'statut' => true,
            'data'   => [
                'demandes'  => $demandes,
                'nouvelles' => DB::table(self::TABLE)->where('dp_statut', 1)->count(),
            ],
        ]);
    }

    /** PATCH /api/admin/partenaires/{id} — changer le statut et/ou la note */
    public function mettreAJour(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'statut' => 'sometimes|integer|in:1,2,3,4',
            'note'   => 'sometimes|nullable|string|max:1000',
        ]);

        $maj = ['updated_at' => now(), 'dp_traite_par' => $request->user()->util_id, 'dp_traite_le' => now()];
        if (array_key_exists('statut', $d)) {
            $maj['dp_statut'] = $d['statut'];
        }
        if (array_key_exists('note', $d)) {
            $maj['dp_note'] = $d['note'] !== null ? trim(strip_tags($d['note'])) : null;
        }

        $n = DB::table(self::TABLE)->where('dp_id', $id)->update($maj);
        if (!$n) {
            return response()->json(['statut' => false, 'message' => 'Demande introuvable.'], 404);
        }

        return response()->json(['statut' => true, 'message' => 'Demande mise à jour.']);
    }
}
