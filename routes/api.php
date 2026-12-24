<?php

use App\Http\Controllers\Chauffeur\RecuperationListeChauffeurController;
use App\Http\Controllers\Chauffeur\ConsulterDetailsChauffeurController;
use App\Http\Controllers\Chauffeur\ChangementEtatChauffeurController;
use App\Http\Controllers\Voiture\RecuperationListeVoitureController;
use App\Http\Controllers\Chauffeur\ModificationChauffeurController;
use App\Http\Controllers\Voiture\ConsulterDetailsVoitureController;
use App\Http\Controllers\Chauffeur\SuppressionChauffeurController;
use App\Http\Controllers\Voiture\ModificationVoitureController;
use App\Http\Controllers\Chauffeur\AjoutChauffeurController;
use App\Http\Controllers\Voiture\AjoutVoitureController;
use App\Http\Controllers\Auth\AuthentificationController;
use App\Http\Controllers\Compagnies\CompagnieController;
use App\Http\Controllers\Provinces\ProvinceController;
use App\Http\Controllers\Admin\UtilisateurController;
use App\Http\Controllers\Admin\CommissionController;
use App\Http\Controllers\Voyageur\VoyageurController;
use App\Http\Controllers\Trajet\TrajetController;
use App\Http\Controllers\Voyage\VoyageController;
use App\Http\Controllers\Client\RechercheController;
use App\Http\Controllers\Client\AccueilController;
use App\Http\Controllers\Client\DisponibiliteController;
use App\Http\Controllers\Voiture\SiegeController;
use App\Http\Controllers\Voiture\PlanSiegeController;
use App\Http\Controllers\AdminCompagnie\ReservationAdminController;
use App\Http\Controllers\AdminCompagnie\SuiviVoyageController;
use App\Http\Controllers\AdminCompagnie\RemboursementController;
use App\Http\Controllers\AdminCompagnie\ChiffreAffairesController;
use App\Http\Controllers\AdminCompagnie\CaisseController;
use App\Http\Controllers\Admin\PlateformeController;
use App\Http\Controllers\Admin\AccesController;
use App\Http\Controllers\AdminCompagnie\EquipeController;
use App\Http\Controllers\AdminCompagnie\VersementController;
use App\Http\Controllers\AdminCompagnie\CommissionVersementController;
use App\Http\Controllers\AdminCompagnie\PaiementVerificationController;
use App\Http\Controllers\Paiement\PasserelleController;
use App\Http\Controllers\Admin\DemandePartenaireController;
use App\Http\Controllers\Notification\NotificationController;
use Illuminate\Support\Facades\Route;

// Notifications des opérateurs mobile money (serveur à serveur, hors clé API : signature vérifiée par le pilote)
Route::post('/paiements/notification/{operateur}', [PasserelleController::class, 'notification'])
    ->whereIn('operateur', ['mvola', 'orange', 'airtel'])->middleware('throttle:120,1');

// Routes publiques (nécessitent seulement la clé API)
Route::middleware(['api.key'])->group(function () {
    // Connexion pour tous les types d'utilisateurs
    Route::post('/connexion', [AuthentificationController::class, 'connexion']);

    // Inscription seulement pour les clients
    Route::post('/inscription', [AuthentificationController::class, 'inscription']);

    // Page d'accueil intelligente (avec géolocalisation optionnelle)
    Route::get('/accueil', [AccueilController::class, 'index']);

    // Routes publiques pour la recherche (accessibles sans authentification)
    Route::prefix('recherche')->group(function () {
        Route::get('/suggestions', [RechercheController::class, 'suggestions']);
        Route::get('/rapide', [RechercheController::class, 'rechercheRapide']);
        Route::post('/recherche', [RechercheController::class, 'rechercher']);
        Route::get('/voyages/{id}', [RechercheController::class, 'details']);
        Route::get('/a-venir', [RechercheController::class, 'upcoming']);
    });

    // Provinces (public)
    Route::get('/provinces', [ProvinceController::class, 'index']);

    // Demande « Devenir partenaire » depuis le site public (appelée par le serveur du site)
    Route::post('/partenaires/demande', [DemandePartenaireController::class, 'creer'])->middleware('throttle:30,10');

    // Compagnies (public - accessible sans authentification)
    Route::prefix('compagnies')->group(function () {
        Route::get('/', [CompagnieController::class, 'index']);
        Route::get('/{id}', [CompagnieController::class, 'show']);
    });

    // Rafraîchissement du token JWT (doit accepter les tokens expirés
    // dans la fenêtre refresh_ttl, donc PAS de middleware auth:api).
    Route::post('/rafraichir-token', [AuthentificationController::class, 'rafraichir']);
});



// Routes publiques pour la consultation des disponibilités (voyages avec places)
Route::middleware(['api.key', 'throttle.disponibilite:30,1'])->group(function() {
    // Consultation publique
    Route::prefix('disponibilites')->group(function () {
        Route::get('/voyages/{voyageId}', [DisponibiliteController::class, 'show']);
        Route::post('/voyages/multiple', [DisponibiliteController::class, 'showMultiple']);
        Route::get('/voyages/{voyageId}/sante', [DisponibiliteController::class, 'sante']);
    });
});
    


// Routes protégées (nécessitent token JWT + clé API) / pour tous les types utilisateurs
Route::middleware(['api.key', 'auth:api', 'compte'])->group(function () {
    // Routes d'authentification
    Route::post('/deconnexion', [AuthentificationController::class, 'deconnexion']);
    Route::get('/moi', [AuthentificationController::class, 'moi']);

    // Gestion du profil utilisateur
    Route::put('/profil', [AuthentificationController::class, 'updateProfil']);
    Route::put('/profil/mot-de-passe', [AuthentificationController::class, 'changerMotDePasse']);
    Route::post('/profil/photo', [AuthentificationController::class, 'uploadPhoto']);
    Route::delete('/profil/photo', [AuthentificationController::class, 'deletePhoto']);

    // Note: GET /compagnies est maintenant dans le groupe public (sans JWT)

    // Vérification pour réservation
    Route::post('/voyages/{voyageId}/verifierNbPlace', [DisponibiliteController::class, 'verifierNombrePlaces']);
    Route::post('/voyages/{voyageId}/rafraichir', [DisponibiliteController::class, 'rafraichir']);
    Route::get('/voyages/{voyageId}/historique', [DisponibiliteController::class, 'historique']);

    // Routes pour la gestion des sièges
    Route::prefix('sieges')->group(function () {
        Route::get('/voyages/{voyageId}/plan', [SiegeController::class, 'getPlanSieges']);
        Route::post('/voyages/{voyageId}/selectionner', [SiegeController::class, 'selectionnerSiege']);
        Route::post('/voyages/{voyageId}/liberer', [SiegeController::class, 'libererSiege']);
        Route::post('/voyages/{voyageId}/verifier', [SiegeController::class, 'verifierSieges']);
        Route::get('/voyages/{voyageId}/reserves', [SiegeController::class, 'getSiegesReserves']);
        Route::get('/voyages/{voyageId}/temporaires', [SiegeController::class, 'getSiegesTemporaires']);
        Route::get('/voyages/{voyageId}/websocket-config', [SiegeController::class, 'getWebSocketConfig']);
    });

    // Routes pour la gestion des voyageurs (CRUD)
    Route::prefix('voyageurs')->group(function () {
        Route::get('/', [VoyageurController::class, 'index']);                              // Liste des voyageurs de l'utilisateur
        Route::get('/{id}', [VoyageurController::class, 'show']);                           // Détails d'un voyageur
        Route::post('/', [VoyageurController::class, 'store']);                             // Ajouter un voyageur
        Route::post('/multiple', [VoyageurController::class, 'storeMultiple']);             // Ajouter plusieurs voyageurs
        Route::put('/{id}', [VoyageurController::class, 'update']);                         // Modifier un voyageur
        Route::patch('/{id}', [VoyageurController::class, 'update']);                       // Modifier un voyageur (PATCH)
        Route::delete('/{id}', [VoyageurController::class, 'destroy']);                     // Supprimer un voyageur
        Route::delete('/multiple', [VoyageurController::class, 'destroyMultiple']);         // Supprimer plusieurs voyageurs
        Route::get('/reservation/{resId}', [VoyageurController::class, 'parReservation']);  // Voyageurs d'une réservation
    });

    // Notifications (pour tous les utilisateurs authentifiés)
    Route::prefix('notifications')->group(function () {
        Route::get('/', [NotificationController::class, 'index']);
        Route::get('/unread-count', [NotificationController::class, 'unreadCount']);
        Route::patch('/{id}/read', [NotificationController::class, 'markAsRead']);
        Route::patch('/read-all', [NotificationController::class, 'markAllAsRead']);
        Route::post('/push-token', [NotificationController::class, 'registerPushToken']);
        Route::delete('/push-token', [NotificationController::class, 'unregisterPushToken']);
    });

    // Tableau de bord client (Statistiques et Historique)
    Route::prefix('client/reservation')->group(function () {
        Route::get('/', [\App\Http\Controllers\Client\ReservationController::class, 'index']);
        Route::get('/dashboard', [\App\Http\Controllers\Client\ReservationController::class, 'dashboard']);
        Route::post('/', [\App\Http\Controllers\Client\ReservationController::class, 'store']);
        Route::post('/{id}/confirm', [\App\Http\Controllers\Client\ReservationController::class, 'confirm']);
        // Paiement direct dans l'application (passerelle FANDRIO) quand l'opérateur est activé
        Route::post('/{id}/payer-mobile', [PasserelleController::class, 'payer'])->middleware('throttle:10,1');
        Route::post('/{id}/cancel', [\App\Http\Controllers\Client\ReservationController::class, 'cancel']);
        Route::post('/{id}/annuler-billet', [\App\Http\Controllers\Client\ReservationController::class, 'annulerBillet']);
        Route::get('/{id}/invoice', [\App\Http\Controllers\Client\ReservationController::class, 'getInvoice']);
    });

    // État d'un paiement mobile money (passerelle)
    Route::get('/client/paiements/{reference}', [PasserelleController::class, 'etat'])->middleware('throttle:60,1');

    // Suivi des remboursements côté client (voyage annulé par la compagnie)
    Route::prefix('client/remboursements')->group(function () {
        Route::get('/', [\App\Http\Controllers\Client\RemboursementClientController::class, 'index']);
        Route::post('/{resId}/confirmer', [\App\Http\Controllers\Client\RemboursementClientController::class, 'confirmer'])->whereNumber('resId');
    });
});



// Routes pour l'administrateur de la plateforme
Route::middleware(['api.key', 'auth:api', 'compte', 'role:3'])->prefix('admin')->group(function () {
    // Demandes de partenariat reçues depuis le site public
    Route::get('/partenaires', [DemandePartenaireController::class, 'index']);
    Route::patch('/partenaires/{id}', [DemandePartenaireController::class, 'mettreAJour']);

    // Gestion des utilisateurs
    Route::prefix('utilisateurs')->group(function () {
        Route::get('/recupListeUtilisateur', [UtilisateurController::class, 'index']);
        Route::get('/statistiques', [UtilisateurController::class, 'statistiques']);
        Route::get('/detailUtilisateur/{id}', [UtilisateurController::class, 'show']);
        Route::patch('/{id}/activer', [UtilisateurController::class, 'activer']);
        Route::patch('/{id}/desactiver', [UtilisateurController::class, 'desactiver']);
        Route::patch('/{id}/reactiver', [UtilisateurController::class, 'reactiver']);
        Route::patch('/{id}/statut', [UtilisateurController::class, 'changerStatut']);
        Route::delete('/delete/{id}', [UtilisateurController::class, 'supprimer']);
    });

    // Gestion des compagnies
    Route::prefix('compagnies')->group(function () {
        Route::get('/recupListecompagnie', [CompagnieController::class, 'index']);
        Route::get('/statistiques', [CompagnieController::class, 'statistiques']);
        Route::post('/creerCompagnie', [CompagnieController::class, 'store']);
        Route::get('/detailCompagnie/{id}', [CompagnieController::class, 'show']);
        Route::put('/updateCompagnie/{id}', [CompagnieController::class, 'update']);
        Route::patch('/{id}/statut', [CompagnieController::class, 'changerStatut']);
        Route::patch('/{id}/modes', [CompagnieController::class, 'mettreAJourModes']);
        Route::delete('/{id}', [CompagnieController::class, 'destroy']);
    });

    // Gestion des provinces
    Route::prefix('provinces')->group(function () {
        Route::get('/recuperListeProvince', [ProvinceController::class, 'index']);
        Route::get('/statistiques', [ProvinceController::class, 'statistiques']);
        Route::get('/orientations', [ProvinceController::class, 'orientations']);
        Route::post('/ajoutProvince', [ProvinceController::class, 'store']);
        Route::post('/AjoutPlusieursProvince', [ProvinceController::class, 'storeMultiple']);
        Route::get('/recupererProvince/{id}', [ProvinceController::class, 'show']);
        Route::put('/miseAjourProvince/{id}', [ProvinceController::class, 'update']);
        Route::delete('/supprimerProvince/{id}', [ProvinceController::class, 'destroy']);
        Route::delete('/supprimerPlusieursProvince', [ProvinceController::class, 'destroyMultiple']);
    });

    // Passerelle de paiement mobile money : réglage par opérateur, transactions, reversements
    Route::get('/passerelles', [PasserelleController::class, 'reglages']);
    Route::put('/passerelles/{typePaieId}', [PasserelleController::class, 'modifierReglage'])->whereNumber('typePaieId');
    Route::get('/transactions-paiement', [PasserelleController::class, 'transactions']);
    Route::post('/transactions-paiement/{id}/rembourse', [PasserelleController::class, 'marquerRembourse'])->whereNumber('id');
    Route::get('/passerelles/a-traiter', [PasserelleController::class, 'compteur']);
    Route::get('/reversements', [PasserelleController::class, 'reversements']);
    Route::post('/reversements/{id}/relancer', [PasserelleController::class, 'relancer'])->whereNumber('id');

    // Comptes mobile money de FANDRIO (réception des commissions)
    Route::get('/comptes-fandrio', [CommissionController::class, 'comptesFandrio']);
    Route::put('/comptes-fandrio', [CommissionController::class, 'enregistrerComptesFandrio']);

    // Accès des comptes : admin principal d'une compagnie, mot de passe provisoire
    Route::patch('/compagnies/{id}/admin-principal', [AccesController::class, 'designerPrincipal']);
    Route::post('/utilisateurs/{id}/mot-de-passe-provisoire', [AccesController::class, 'motDePasseProvisoire']);

    // Chiffre d'affaires de la plateforme et contrôle des paiements
    Route::get('/chiffre-affaires', [PlateformeController::class, 'chiffreAffaires']);
    Route::get('/chiffre-affaires/ventes', [PlateformeController::class, 'detail']);
    Route::get('/controle-paiements', [PlateformeController::class, 'controlePaiements']);

    Route::prefix('commissions')->group(function () {
        Route::get('/dashboard', [CommissionController::class, 'dashboard']);
        Route::get('/vue-globale', [CommissionController::class, 'vueGlobale']);
        Route::get('/evolution', [CommissionController::class, 'evolution']);
        Route::get('/compagnies', [CommissionController::class, 'listeCompagnies']);
        Route::get('/compagnies/{compagnieId}', [CommissionController::class, 'detailCompagnie']);
        Route::patch('/{commId}/statut', [CommissionController::class, 'confirmerReception']);
        Route::patch('/compagnies/{compagnieId}/versement', [CommissionController::class, 'updateVersement']);
        Route::patch('/compagnies/{compagnieId}/toggle', [CommissionController::class, 'toggleCommission']);

        // Collectes
        Route::get('/collectes', [CommissionController::class, 'listeCollectes']);
        Route::get('/collectes/dues', [CommissionController::class, 'collectesDues']);
        Route::get('/collectes/{collecteId}', [CommissionController::class, 'detailCollecte']);
        Route::post('/collectes/{collecteId}/confirmer', [CommissionController::class, 'confirmerCollecte']);
        Route::post('/collectes/{collecteId}/refuser', [CommissionController::class, 'refuserCollecte']);
        Route::post('/collectes/{collecteId}/relancer', [CommissionController::class, 'relancerCollecte']);
        Route::get('/collectes/compagnie/{compagnieId}', [CommissionController::class, 'historiqueCollectes']);
    });
});



Route::middleware(['api.key', 'auth:api', 'compte', 'role:2'])->prefix('adminCompagnie')->group(function () {
    // Routes pour la gestion des chauffeurs
    Route::prefix('chauffeur')->group(function () {
        Route::get('/liste', [RecuperationListeChauffeurController::class, 'listeChauffeurs']);                                   // liste des chauffeurs
        Route::get('/details/{id}', [ConsulterDetailsChauffeurController::class, 'detailChauffeur']);                             // details chauffeur

        Route::post('/ajout', [AjoutChauffeurController::class, 'ajouterChauffeur']);                                   // ajout nouveau chauffeur

        Route::put('/modification/{id}', [ModificationChauffeurController::class, 'modifierChauffeur']);                // modif chauffeur existant
        Route::patch('/modification/{id}', [ModificationChauffeurController::class, 'modifierChauffeur']);

        Route::put('/suppression/{id}', [SuppressionChauffeurController::class, 'supprimerChauffeur']);                 // Suppression chauffeur existant

        Route::put('changement_etat/{id}', [ChangementEtatChauffeurController::class, 'changerEtatChauffeur']);         // Activation chauffeur
    });

    // Routes pour la gestion des voitures
    Route::prefix('voiture')->group(function () {
        Route::get('/liste', [RecuperationListeVoitureController::class, 'listeVoitures']);                             // liste des voitures
        Route::get('/details/{id}', [ConsulterDetailsVoitureController::class, 'detailVoiture']);                       // details voiture

        Route::post('/ajout', [AjoutVoitureController::class, 'ajouterVoiture']);                                       // ajout nouvelle
        Route::put('/modification/{id}', [ModificationVoitureController::class, 'modifierVoiture']);                    // modification voiture
    });

    // Route pour la gestion des trajets
    Route::prefix('trajet')->group(function () {
        Route::get('/recupererListeTrajet', [TrajetController::class, 'index']);
        Route::get('/statistiques', [TrajetController::class, 'statistiques']);
        Route::post('/creerTrajet', [TrajetController::class, 'store']);
        Route::get('/detailTrajet/{id}', [TrajetController::class,  'show']);
        Route::put('/updateTrajet/{id}', [TrajetController::class, 'update']);
        Route::patch('/{id}/statut', [TrajetController::class, 'changerStatut']);
    });

    // Route pour la gestion des voyages
    Route::prefix('voyage')->group(function () {
        Route::get('/recupererListeVoyage', [VoyageController::class, 'index']);
        Route::get('/statistiques', [VoyageController::class, 'statistiques']);
        Route::get('/rappels-publication', [VoyageController::class, 'rappelsPublication']);
        Route::post('/programmerVoyage', [VoyageController::class, 'store']);
        Route::post('/programmerVoyagesMultiples', [VoyageController::class, 'storeMultiple']);
        Route::get('/detailVoyage/{id}', [VoyageController::class,  'show']);
        Route::put('/updateVoyage/{id}', [VoyageController::class, 'update']);
        Route::patch('/{id}/annuler', [VoyageController::class, 'annuler']);
        Route::patch('/{id}/publier', [VoyageController::class, 'publier']);
        Route::patch('/{id}/reactiver', [VoyageController::class, 'reactiver']);
        Route::patch('/{id}/toggler-activation', [VoyageController::class, 'togglerActivation']);
        Route::post('/{id}/reprogrammer', [VoyageController::class, 'reprogrammer']);
    });

    // Route pour le tableau de bord
    Route::get('/tableau-bord', [CompagnieController::class, 'tableauBord']);

    // Route pour la récupération et la gestion des provinces
    Route::prefix('provinces')->group(function () {
        Route::get('/recuperListeProvince', [ProvinceController::class, 'index']);
        Route::get('/recupererProvince/{id}', [ProvinceController::class, 'show']);
    });

    // Route pour la gestion des plans de sièges
    Route::prefix('plans-sieges')->group(function () {
        Route::get('/', [PlanSiegeController::class, 'index']);
        Route::post('/', [PlanSiegeController::class, 'store']);
        Route::get('/{id}', [PlanSiegeController::class, 'show']);
        Route::put('/{id}', [PlanSiegeController::class, 'update']);
        Route::delete('/{id}', [PlanSiegeController::class, 'destroy']);
        Route::get('/{id}/statistiques', [PlanSiegeController::class, 'statistiques']);
        Route::get('/voiture/{voitureId}', [PlanSiegeController::class, 'obtenirParVoiture']);
        Route::put('/voiture/{voitureId}/grille', [PlanSiegeController::class, 'enregistrerGrille']);
    });

    // Route pour la gestion des paiements de la compagnie
    Route::put('/update-paiements', [CompagnieController::class, 'updatePaiements']);

    // Informations publiques de sa compagnie (modifiables par l'admin compagnie)
    Route::get('/ma-compagnie', [CompagnieController::class, 'maCompagnie']);
    Route::put('/ma-compagnie', [CompagnieController::class, 'mettreAJourMaCompagnie']);

    // Route pour la gestion du logo de la compagnie
    Route::post('/logo', [CompagnieController::class, 'uploadLogo']);
    Route::delete('/logo', [CompagnieController::class, 'deleteLogo']);

    // Routes pour la gestion des réservations (admin compagnie)
    Route::prefix('reservations')->group(function () {
        Route::get('/voyages', [ReservationAdminController::class, 'voyagesAvecReservations']);
        Route::get('/voyages/{voyageId}/plan-sieges', [ReservationAdminController::class, 'planSieges']);
        Route::get('/voyages/{voyageId}/voyageurs', [ReservationAdminController::class, 'voyageurs']);
        Route::get('/voyages/{voyageId}/billets', [ReservationAdminController::class, 'billets']);
        Route::get('/statistiques', [ReservationAdminController::class, 'statistiques']);
        Route::get('/tableau-bord-financier', [ReservationAdminController::class, 'tableauBordFinancier']);
        Route::get('/factures', [ReservationAdminController::class, 'factures']);
        Route::post('/scanner-qr', [ReservationAdminController::class, 'scannerQR']);
        Route::post('/{resId}/embarquer', [ReservationAdminController::class, 'embarquer']);
        Route::post('/guichet', [ReservationAdminController::class, 'venteGuichet']);
        Route::get('/portefeuille', [ReservationAdminController::class, 'portefeuille']);
        Route::get('/ma-collecte', [ReservationAdminController::class, 'maCollecte']);
        // Reste à payer au guichet (billets payés à moitié)
        Route::get('/restes-a-payer', [PaiementVerificationController::class, 'restes']);
        Route::post('/{resId}/regler-reste', [PaiementVerificationController::class, 'reglerReste']);
    });

    // Passerelle : vérifier ses numéros de reversement, relevé des reversements reçus de FANDRIO
    Route::post('/modes-paiement/{typePaieId}/verifier', [PasserelleController::class, 'verifierNumero'])->whereNumber('typePaieId');
    Route::get('/reversements', [PasserelleController::class, 'releveCompagnie']);

    // Paiements envoyés par les clients, à vérifier avec le SMS reçu
    Route::prefix('paiements')->group(function () {
        Route::get('/a-verifier', [PaiementVerificationController::class, 'index']);
        Route::get('/compteur', [PaiementVerificationController::class, 'compteur']);
        Route::post('/{resId}/confirmer', [PaiementVerificationController::class, 'confirmer'])->whereNumber('resId');
        Route::post('/{resId}/refuser', [PaiementVerificationController::class, 'refuser'])->whereNumber('resId');
    });

    // Chiffre d'affaires sur période libre (+ détail pour l'export Excel)
    Route::get('/chiffre-affaires', [ChiffreAffairesController::class, 'resume']);
    Route::get('/chiffre-affaires/ventes', [ChiffreAffairesController::class, 'ventes']);

    // Équipe de la compagnie (gestion réservée à l'admin principal)
    Route::get('/equipe', [EquipeController::class, 'index']);
    Route::post('/equipe', [EquipeController::class, 'ajouter']);
    Route::patch('/equipe/{id}/desactiver', [EquipeController::class, 'desactiver']);
    Route::patch('/equipe/{id}/reactiver', [EquipeController::class, 'reactiver']);
    Route::post('/equipe/{id}/mot-de-passe', [EquipeController::class, 'nouveauMotDePasse']);
    Route::delete('/equipe/{id}', [EquipeController::class, 'retirer']);

    // Versements aux chauffeurs (voitures de particuliers)
    Route::get('/versements', [VersementController::class, 'index']);
    Route::get('/versements/compteur', [VersementController::class, 'compteur']);
    Route::post('/versements/{id}/regler', [VersementController::class, 'regler']);

    // Caisse du guichet : espèces par vendeur et clôture du soir
    Route::get('/caisse', [CaisseController::class, 'jour']);
    Route::get('/caisse/ventes', [CaisseController::class, 'ventes']);
    Route::post('/caisse/cloturer', [CaisseController::class, 'cloturer']);

    // Commission FANDRIO : la compagnie déclare son versement mobile money (référence)
    Route::prefix('commissions')->group(function () {
        Route::post('/collectes/{collecteId}/declarer', [CommissionVersementController::class, 'declarer']);
    });

    // Compagnies partenaires (réception des voitures à destination)
    Route::prefix('partenaires')->group(function () {
        Route::get('/', [SuiviVoyageController::class, 'partenaires']);
        Route::get('/disponibles', [SuiviVoyageController::class, 'disponibles']);
        Route::get('/destination/{provinceId}', [SuiviVoyageController::class, 'pourDestination'])->whereNumber('provinceId');
        Route::post('/', [SuiviVoyageController::class, 'ajouter']);
        Route::delete('/{compId}', [SuiviVoyageController::class, 'retirer'])->whereNumber('compId');
    });

    // Suivi des voitures en route
    Route::prefix('suivi')->group(function () {
        Route::get('/', [SuiviVoyageController::class, 'index']);
        Route::get('/compteurs', [SuiviVoyageController::class, 'compteurs']);
        Route::get('/{id}', [SuiviVoyageController::class, 'show'])->whereNumber('id');
        Route::post('/{id}/cloturer', [SuiviVoyageController::class, 'cloturer'])->whereNumber('id');
        Route::post('/{id}/arrive', [SuiviVoyageController::class, 'arrive'])->whereNumber('id');
    });

    // Gestion des remboursements clients
    Route::prefix('remboursements')->group(function () {
        Route::get('/', [RemboursementController::class, 'index']);
        Route::get('/statistiques', [RemboursementController::class, 'statistiques']);
        Route::post('/{resId}/marquer-traite', [RemboursementController::class, 'marquerTraite']);
    });
});
