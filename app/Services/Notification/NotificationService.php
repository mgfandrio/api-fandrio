<?php

namespace App\Services\Notification;

use App\Jobs\EnvoyerPushNotification;
use App\Models\Notifications\Notification;
use App\Models\Reservation\Reservation;
use App\Models\Utilisateurs\Utilisateur;

class NotificationService
{
    /** Types de notification (notif_type) ajoutés avec le paiement vérifié */
    public const TYPE_PAIEMENT_CONFIRME = 12;          // client : paiement confirmé, billet prêt
    public const TYPE_PAIEMENT_A_VERIFIER = 20;        // compagnie : paiement à vérifier (urgent)
    public const TYPE_PAIEMENT_REFUSE = 21;            // client : paiement non trouvé (urgent)
    public const TYPE_REMBOURSEMENT_A_CONFIRMER = 22;  // client : remboursement effectué, à confirmer (urgent)
    public const TYPE_REMBOURSEMENT_A_FAIRE = 23;      // compagnie : remboursement à faire / non reçu (urgent)
    public const TYPE_COMMISSION_DECLAREE = 24;        // admin système : versement de commission à vérifier
    public const TYPE_COMMISSION_REFUSEE = 25;         // compagnie : versement de commission non trouvé (urgent)
    public const TYPE_PASSERELLE_A_TRAITER = 26;       // admin système : paiement à rembourser, reversement bloqué (urgent)

    /** Notifications à afficher en rouge (téléphone et écrans) : une action est attendue. */
    public const TYPES_URGENTS = [20, 21, 22, 23, 24, 25, 26];

    public static function estUrgent(int $type): bool
    {
        return in_array($type, self::TYPES_URGENTS, true);
    }

    /**
     * Créer et envoyer une notification
     */
    public static function envoyer(array $data): ?Notification
    {
        // Billet vendu au guichet : le « client » enregistré est l'admin compagnie
        // qui a fait la vente ; il ne doit pas recevoir les notifications client.
        if ((int) ($data['destinataire_type'] ?? 0) === 1 && !empty($data['res_id'])
            && Reservation::where('res_id', $data['res_id'])->where('res_canal', Reservation::CANAL_GUICHET)->exists()) {
            return null;
        }

        $notification = Notification::create([
            'notif_type' => $data['type'],
            'notif_destinataire_type' => $data['destinataire_type'],
            'notif_destinataire_id' => $data['destinataire_id'],
            'notif_titre' => $data['titre'],
            'notif_message' => $data['message'],
            'notif_statut' => 1,
            'res_id' => $data['res_id'] ?? null,
        ]);

        // Envoyer la push notification en arrière-plan (queue), une fois la
        // transaction en cours validée : jamais d'appel Expo pendant la requête.
        EnvoyerPushNotification::dispatch(
            $notification->notif_id,
            $data['destinataire_id'],
            $data['titre'],
            $data['message'],
            $data
        )->afterCommit();

        // Signal en direct au back-office (sans contenu) : la cloche se met à jour aussitôt
        try {
            event(new \App\Events\NotificationRecue(
                self::canalDe((int) $data['destinataire_id']),
                (int) $data['type'],
                in_array((int) $data['type'], self::TYPES_URGENTS, true)
            ));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Signal de notification non envoyé', ['erreur' => $e->getMessage()]);
        }

        return $notification;
    }

    /** Canal temps réel des notifications d'un utilisateur : code secret dérivé de la clé de l'application. */
    public static function canalDe(int $utilId): string
    {
        return 'notifications.' . substr(hash_hmac('sha256', 'notifications:' . $utilId, (string) config('app.key')), 0, 40);
    }

    /**
     * Notifier l'admin compagnie d'une nouvelle réservation confirmée
     */
    public static function notifierAdminReservation(int $compId, int $resId, string $clientNom, string $voyageInfo): void
    {
        // Trouver les admins de la compagnie (role = 2)
        $admins = Utilisateur::where('comp_id', $compId)
            ->where('util_role', 2)
            ->where('util_statut', 1)
            ->get();

        foreach ($admins as $admin) {
            self::envoyer([
                'type' => 4, // nouvelle réservation
                'destinataire_type' => 2, // compagnie
                'destinataire_id' => $admin->util_id,
                'titre' => 'Nouvelle réservation confirmée',
                'message' => "{$clientNom} a confirmé une réservation pour {$voyageInfo}.",
                'res_id' => $resId,
            ]);
        }
    }

    /**
     * Notifier tous les admins actifs d'une compagnie (suivi des voyages, partenariats…).
     */
    public static function notifierAdminsCompagnie(int $compId, int $type, string $titre, string $message, array $extra = []): void
    {
        $admins = Utilisateur::where('comp_id', $compId)
            ->where('util_role', 2)
            ->where('util_statut', 1)
            ->pluck('util_id');

        foreach ($admins as $utilId) {
            self::envoyer([
                'type' => $type,
                'destinataire_type' => 2,
                'destinataire_id' => $utilId,
                'titre' => $titre,
                'message' => $message,
            ] + $extra);
        }
    }

    /** Rappel, répété dans les notifications client : le billet fonctionne sans internet. */
    public const PHRASE_BILLET_HORS_LIGNE = "Le jour du départ, montrez le QR code (FANDRIO > Billets) à l'agent de la compagnie : il fonctionne même sans internet.";

    /**
     * Confirmer au client que sa réservation est payée et son billet prêt
     */
    public static function notifierClientReservationConfirmee(int $utilId, int $resId, string $voyageInfo): void
    {
        self::envoyer([
            'type' => 1, // confirmation
            'destinataire_type' => 1, // utilisateur
            'destinataire_id' => $utilId,
            'titre' => '✅ Réservation confirmée',
            'message' => "Votre billet pour {$voyageInfo} est confirmé. " . self::PHRASE_BILLET_HORS_LIGNE,
            'res_id' => $resId,
        ]);
    }

    /**
     * Envoyer un rappel de voyage au client
     */
    public static function envoyerRappelVoyage(int $utilId, int $resId, string $voyageInfo, int $joursRestants): void
    {
        $titre = $joursRestants === 0
            ? 'Votre voyage est aujourd\'hui !'
            : "Rappel : voyage dans {$joursRestants} jour" . ($joursRestants > 1 ? 's' : '');

        $message = $joursRestants === 0
            ? "Votre voyage {$voyageInfo} est aujourd'hui. Montrez le QR code (FANDRIO > Billets) à l'agent de la compagnie : il fonctionne même sans internet. Bon voyage !"
            : "Votre voyage {$voyageInfo} est prévu dans {$joursRestants} jour" . ($joursRestants > 1 ? 's' : '') . ". Préparez-vous !";

        self::envoyer([
            'type' => 2, // rappel
            'destinataire_type' => 1, // utilisateur
            'destinataire_id' => $utilId,
            'titre' => $titre,
            'message' => $message,
            'res_id' => $resId,
        ]);
    }
    /**
     * Notifier les admins compagnie qu'un voyage est terminé et prêt pour le contrôle
     */
    public static function notifierVoyageTermine(int $compId, string $voyageInfo, int $nbReservations): void
    {
        $admins = Utilisateur::where('comp_id', $compId)
            ->where('util_role', 2)
            ->where('util_statut', 1)
            ->get();

        foreach ($admins as $admin) {
            self::envoyer([
                'type' => 9,
                'destinataire_type' => 2,
                'destinataire_id' => $admin->util_id,
                'titre' => 'Voyage arrivé à échéance',
                'message' => "Le voyage {$voyageInfo} ({$nbReservations} réservation(s)) est arrivé à échéance. Il est temps de procéder au contrôle des voyageurs.",
            ]);
        }
    }

    /**
     * Notifier les admins compagnie qu'un voyage a été annulé (< 5 réservations)
     */
    public static function notifierVoyageAnnule(int $compId, string $voyageInfo, int $nbReservations): void
    {
        $admins = Utilisateur::where('comp_id', $compId)
            ->where('util_role', 2)
            ->where('util_statut', 1)
            ->get();

        foreach ($admins as $admin) {
            self::envoyer([
                'type' => 10,
                'destinataire_type' => 2,
                'destinataire_id' => $admin->util_id,
                'titre' => 'Voyage annulé automatiquement',
                'message' => "Le voyage {$voyageInfo} a été annulé car il n'a que {$nbReservations} réservation(s) (minimum requis : 5). Veuillez procéder au remboursement des clients concernés.",
            ]);
        }
    }

    /**
     * Notifier un client que son voyage réservé a été annulé par la compagnie
     * (annulation manuelle ou automatique). La réservation est aussi passée à statut 4
     * et un remboursement sera effectué par la compagnie.
     */
    public static function notifierClientVoyageAnnule(int $utilId, int $resId, string $voyageInfo): void
    {
        self::envoyer([
            'type' => 3, // annulation
            'destinataire_type' => 1, // utilisateur
            'destinataire_id' => $utilId,
            'titre' => 'Voyage annulé',
            'message' => "Votre voyage {$voyageInfo} a été annulé par la compagnie. Si vous aviez payé, la compagnie doit vous rembourser : vous serez prévenu dès que c'est fait.",
            'res_id' => $resId,
        ]);
    }

    /**
     * La compagnie a annulé un voyage : elle doit rembourser ses clients (obligatoire).
     */
    public static function notifierRemboursementsAFaire(int $compId, int $nb, float $montant, string $voyageInfo): void
    {
        $montantFormate = number_format($montant, 0, ',', ' ');
        self::notifierAdminsCompagnie($compId, self::TYPE_REMBOURSEMENT_A_FAIRE,
            '⚠️ Clients à rembourser',
            "Voyage annulé {$voyageInfo} : {$nb} client" . ($nb > 1 ? 's' : '') . " à rembourser ({$montantFormate} Ar au total). "
                . "Envoyez l'argent sur leur numéro, puis saisissez la référence dans Remboursements.");
    }

    /**
     * Avertissement J-1 : voyage risque d'être annulé (< 5 réservations)
     */
    public static function notifierAvertissementAnnulation(int $compId, string $voyageInfo, int $nbReservations): void
    {
        $admins = Utilisateur::where('comp_id', $compId)
            ->where('util_role', 2)
            ->where('util_statut', 1)
            ->get();

        foreach ($admins as $admin) {
            self::envoyer([
                'type' => 11,
                'destinataire_type' => 2,
                'destinataire_id' => $admin->util_id,
                'titre' => '⚠️ Voyage en risque d\'annulation',
                'message' => "Le voyage {$voyageInfo} n'a que {$nbReservations} réservation(s). Si le nombre reste inférieur à 5 demain, le voyage sera automatiquement annulé et les clients devront être remboursés.",
            ]);
        }
    }

    /**
     * Prévenir un client à l'avance (8h avant le départ) que son voyage risque d'être
     * annulé faute de réservations suffisantes (< 5). Lui suggérer de chercher un autre voyage.
     */
    public static function notifierClientRisqueAnnulation(int $utilId, int $resId, string $voyageInfo, int $heuresRestantes): void
    {
        self::envoyer([
            'type' => 3, // annulation (catégorie)
            'destinataire_type' => 1,
            'destinataire_id' => $utilId,
            'titre' => '⚠️ Votre voyage risque d\'être annulé',
            'message' => "Votre voyage {$voyageInfo} pourrait être annulé dans environ {$heuresRestantes}h faute de réservations suffisantes. Nous vous conseillons de chercher dès maintenant un voyage alternatif. Si l'annulation est confirmée, vous serez intégralement remboursé.",
            'res_id' => $resId,
        ]);
    }

    /**
    * Notifier un client que la compagnie l'a remboursé : il doit confirmer la réception.
     */
    public static function notifierClientRemboursementTraite(int $utilId, int $resId, float $montant, string $voyageInfo, ?string $reference = null, bool $rappel = false): void
    {
        $montantFormate = number_format($montant, 0, ',', ' ');
        $refTxt = $reference ? " (référence {$reference})" : '';
        self::envoyer([
            'type' => self::TYPE_REMBOURSEMENT_A_CONFIRMER,
            'destinataire_type' => 1,
            'destinataire_id' => $utilId,
            'titre' => $rappel ? 'Rappel : avez-vous reçu votre remboursement ?' : 'Remboursement envoyé — confirmez la réception',
            'message' => "La compagnie indique vous avoir remboursé {$montantFormate} Ar{$refTxt} pour le voyage annulé {$voyageInfo}. "
                . "Ouvrez Mes remboursements et touchez « Oui, reçu » ou « Non, rien reçu ».",
            'res_id' => $resId,
        ]);
    }

    /**
     * Prévenir la compagnie qu'un client a annulé son billet (sans remboursement).
     */
    public static function notifierAdminAnnulationClient(int $compId, int $resId, string $clientNom, int $nbPlaces, string $voyageInfo): void
    {
        $admins = Utilisateur::where('comp_id', $compId)
            ->where('util_role', 2)
            ->where('util_statut', 1)
            ->get();

        $places = $nbPlaces > 1 ? "{$nbPlaces} places libérées" : '1 place libérée';
        foreach ($admins as $admin) {
            self::envoyer([
                'type' => 3, // annulation
                'destinataire_type' => 2,
                'destinataire_id' => $admin->util_id,
                'titre' => 'Billet annulé par le client',
                'message' => "{$clientNom} a annulé son billet pour {$voyageInfo} : {$places}, de nouveau en vente. Pas de remboursement à effectuer.",
                'res_id' => $resId,
            ]);
        }
    }

}
