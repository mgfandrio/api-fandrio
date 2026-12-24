-- =============================================================================
-- FANDRIO - SCRIPT SQL OFFICIEL v1.0
-- Base de données complète pour la plateforme FANDRIO (Taxi Brousse)
-- Compatible avec PostgreSQL / Supabase
-- SCHÉMA: fandrio_app
-- =============================================================================

-- Création du schéma fandrio_app s'il n'existe pas
CREATE SCHEMA IF NOT EXISTS fandrio_app;

-- Définir le search_path pour utiliser le schéma fandrio_app par défaut
SET search_path TO fandrio_app, public;

-- =============================================================================
-- SUPPRESSION DES TABLES EXISTANTES (ordre inverse des dépendances)
-- =============================================================================
DROP TABLE IF EXISTS fandrio_app.reversements_compagnie CASCADE;
DROP TABLE IF EXISTS fandrio_app.transactions_paiement CASCADE;
DROP TABLE IF EXISTS fandrio_app.passerelles_paiement CASCADE;
DROP TABLE IF EXISTS fandrio_app.failed_jobs CASCADE;
DROP TABLE IF EXISTS fandrio_app.sieges_reserves CASCADE;
DROP TABLE IF EXISTS fandrio_app.plan_sieges CASCADE;
DROP TABLE IF EXISTS fandrio_app.audit_places CASCADE;
DROP TABLE IF EXISTS fandrio_app.demandes_partenaires CASCADE;
DROP TABLE IF EXISTS fandrio_app.collecte_journal CASCADE;
DROP TABLE IF EXISTS fandrio_app.plateforme_comptes CASCADE;
DROP TABLE IF EXISTS fandrio_app.collectes CASCADE;
DROP TABLE IF EXISTS fandrio_app.commissions CASCADE;
DROP TABLE IF EXISTS fandrio_app.factures CASCADE;
DROP TABLE IF EXISTS fandrio_app.notifications CASCADE;
DROP TABLE IF EXISTS fandrio_app.paiements CASCADE;
DROP TABLE IF EXISTS fandrio_app.reservation_voyageurs CASCADE;
DROP TABLE IF EXISTS fandrio_app.reservations CASCADE;
DROP TABLE IF EXISTS fandrio_app.compagnie_paiements CASCADE;
DROP TABLE IF EXISTS fandrio_app.types_paiement CASCADE;
DROP TABLE IF EXISTS fandrio_app.voyages CASCADE;
DROP TABLE IF EXISTS fandrio_app.trajets CASCADE;
DROP TABLE IF EXISTS fandrio_app.compagnie_provinces CASCADE;
DROP TABLE IF EXISTS fandrio_app.voitures CASCADE;
DROP TABLE IF EXISTS fandrio_app.chauffeurs CASCADE;
DROP TABLE IF EXISTS fandrio_app.voyageurs CASCADE;
DROP TABLE IF EXISTS fandrio_app.compagnies CASCADE;
DROP TABLE IF EXISTS fandrio_app.utilisateurs CASCADE;
DROP TABLE IF EXISTS fandrio_app.provinces CASCADE;


-- =============================================================================
-- 1. TABLE PROVINCES
-- =============================================================================
CREATE TABLE fandrio_app.provinces (
    pro_id SERIAL PRIMARY KEY,
    pro_nom VARCHAR(100) NOT NULL UNIQUE,
    pro_orientation VARCHAR(20) CHECK (pro_orientation IN ('Nord', 'Sud', 'Est', 'Ouest', 'Centre')),
    pro_latitude DECIMAL(10,7),
    pro_longitude DECIMAL(10,7),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

COMMENT ON TABLE fandrio_app.provinces IS 'Table des provinces de Madagascar';
COMMENT ON COLUMN fandrio_app.provinces.pro_latitude IS 'Latitude GPS du chef-lieu de la province';
COMMENT ON COLUMN fandrio_app.provinces.pro_longitude IS 'Longitude GPS du chef-lieu de la province';


-- =============================================================================
-- 2. TABLE COMPAGNIES
-- =============================================================================
CREATE TABLE fandrio_app.compagnies (
    comp_id SERIAL PRIMARY KEY,
    comp_nom VARCHAR(200) NOT NULL,
    comp_statut INTEGER DEFAULT 1 CHECK (comp_statut IN (1, 2, 3)), -- 1: actif, 2: inactif, 3: supprimé
    comp_nif VARCHAR(50),
    comp_stat VARCHAR(50),
    comp_logo TEXT,
    comp_description TEXT,
    comp_phone VARCHAR(20),
    comp_email VARCHAR(100),
    comp_adresse TEXT,
    comp_localisation INTEGER REFERENCES fandrio_app.provinces(pro_id) ON DELETE SET NULL,
    comm_seuil_voyages INTEGER NOT NULL DEFAULT 5,
    comm_actif BOOLEAN DEFAULT TRUE,
    comp_mode_vip BOOLEAN DEFAULT FALSE,
    comp_mode_premium BOOLEAN DEFAULT FALSE,
    comp_suspendu_commission BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_seuil_voyages CHECK (comm_seuil_voyages BETWEEN 1 AND 100)
);

COMMENT ON TABLE fandrio_app.compagnies IS 'Table des compagnies de transport';
COMMENT ON COLUMN fandrio_app.compagnies.comp_localisation IS 'ID de la province qui sert de localisation principale à la compagnie';
COMMENT ON COLUMN fandrio_app.compagnies.comm_seuil_voyages IS 'Nombre de voyages terminés (avec ventes en ligne) par tranche de commission';
COMMENT ON COLUMN fandrio_app.compagnies.comm_actif IS 'Active/désactive le calcul de commission pour cette compagnie';
COMMENT ON COLUMN fandrio_app.compagnies.comp_mode_vip IS 'Autorise la compagnie à créer des trajets/voitures de catégorie VIP (activé par le super-admin)';
COMMENT ON COLUMN fandrio_app.compagnies.comp_mode_premium IS 'Autorise la compagnie à créer des trajets/voitures de catégorie Premium (activé par le super-admin)';
COMMENT ON COLUMN fandrio_app.compagnies.comp_suspendu_commission IS 'TRUE si la compagnie est suspendue pour commission impayée (voyages cachés de la recherche client)';


-- =============================================================================
-- 3. TABLE UTILISATEURS
-- =============================================================================
CREATE TABLE fandrio_app.utilisateurs (
    util_id SERIAL PRIMARY KEY,
    util_nom VARCHAR(100) NOT NULL,
    util_prenom VARCHAR(100) NOT NULL,
    util_anniv DATE,
    util_email VARCHAR(150) UNIQUE NOT NULL,
    util_phone VARCHAR(20) UNIQUE NOT NULL,
    util_role INTEGER DEFAULT 1 CHECK (util_role IN (1, 2, 3)), -- 1: client, 2: admin compagnie, 3: admin plateforme
    util_photo TEXT,
    util_password VARCHAR(255) NOT NULL,
    util_statut INTEGER DEFAULT 1 CHECK (util_statut IN (1, 2, 3)), -- 1: actif, 2: inactif, 3: supprimé
    comp_id INTEGER REFERENCES fandrio_app.compagnies(comp_id) ON DELETE SET NULL,
    push_token VARCHAR(255) NULL,
    -- Équipe des compagnies : l'admin principal (créé par FANDRIO) gère les autres admins
    util_admin_principal BOOLEAN NOT NULL DEFAULT FALSE,
    -- Mot de passe donné par un autre : à changer à la prochaine connexion
    util_mdp_provisoire BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

COMMENT ON TABLE fandrio_app.utilisateurs IS 'Table des utilisateurs de l''application (clients, admins compagnies, admin système)';
COMMENT ON COLUMN fandrio_app.utilisateurs.push_token IS 'Token Expo Push notification (ExponentPushToken[...])';
COMMENT ON COLUMN fandrio_app.utilisateurs.util_admin_principal IS 'Admin compagnie principal (créé par FANDRIO) : seul à gérer l''équipe. Un seul par compagnie.';
COMMENT ON COLUMN fandrio_app.utilisateurs.util_mdp_provisoire IS 'Mot de passe provisoire à changer à la prochaine connexion (l''API refuse le reste en attendant)';


-- =============================================================================
-- 4. TABLE VOYAGEURS
-- =============================================================================
CREATE TABLE fandrio_app.voyageurs (
    voya_id SERIAL PRIMARY KEY,
    voya_nom VARCHAR(100) NULL,
    voya_prenom VARCHAR(100) NULL,
    voya_age INTEGER CHECK (voya_age > 0 AND voya_age < 150),
    voya_cin VARCHAR(20), -- pas unique : une ligne par réservation, une personne voyage plusieurs fois
    voya_phone VARCHAR(20),
    voya_phone2 VARCHAR(20),
    util_id INTEGER NOT NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE CASCADE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    -- Nom OU prénom : un seul des deux suffit
    CONSTRAINT voyageurs_nom_ou_prenom_check CHECK (COALESCE(btrim(voya_nom), '') <> '' OR COALESCE(btrim(voya_prenom), '') <> '')
);

COMMENT ON TABLE fandrio_app.voyageurs IS 'Table des voyageurs (passagers des réservations)';


-- =============================================================================
-- 5. TABLE CHAUFFEURS
-- =============================================================================
CREATE TABLE fandrio_app.chauffeurs (
    chauff_id SERIAL PRIMARY KEY,
    chauff_nom VARCHAR(100) NOT NULL,
    chauff_prenom VARCHAR(100) NOT NULL,
    chauff_age INTEGER CHECK (chauff_age >= 18 AND chauff_age < 80),
    chauff_cin VARCHAR(20) UNIQUE NOT NULL,
    chauff_permis VARCHAR(10) CHECK (chauff_permis IN ('A', 'B', 'C', 'D')) NOT NULL,
    chauff_phone VARCHAR(20) NOT NULL,
    chauff_statut INTEGER DEFAULT 1 CHECK (chauff_statut IN (1, 2, 3)), -- 1: actif, 2: inactif, 3: supprimé
    chauff_photo TEXT,
    comp_id INTEGER NOT NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE CASCADE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

COMMENT ON TABLE fandrio_app.chauffeurs IS 'Table des chauffeurs des compagnies';


-- =============================================================================
-- 6. TABLE VOITURES
-- =============================================================================
CREATE TABLE fandrio_app.voitures (
    voit_id SERIAL PRIMARY KEY,
    voit_matricule VARCHAR(20) UNIQUE NOT NULL,
    voit_marque VARCHAR(50) NOT NULL,
    voit_modele VARCHAR(50),
    voit_places INTEGER NOT NULL CHECK (voit_places > 0 AND voit_places <= 100),
    voit_statut INTEGER DEFAULT 1 CHECK (voit_statut IN (1, 2, 3)), -- 1: actif, 2: inactif, 3: supprimé
    voit_categorie VARCHAR(20) DEFAULT 'classique' CHECK (voit_categorie IN ('classique', 'vip', 'premium')),
    comp_id INTEGER NOT NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE CASCADE,
    chauff_id INTEGER REFERENCES fandrio_app.chauffeurs(chauff_id) ON DELETE SET NULL,
    -- Propriétaire : 1 compagnie, 2 particulier (versement au chauffeur, la compagnie prend voit_taux_compagnie %)
    voit_proprietaire SMALLINT NOT NULL DEFAULT 1 CONSTRAINT voitures_proprietaire_check CHECK (voit_proprietaire IN (1, 2)),
    voit_taux_compagnie DECIMAL(5,2) NULL CONSTRAINT voitures_taux_compagnie_check
        CHECK (voit_taux_compagnie IS NULL OR (voit_taux_compagnie >= 0 AND voit_taux_compagnie <= 100)),
    -- Part de la compagnie (voiture de particulier) : 1 pourcentage par siège vendu, 2 montant fixe par voyage
    voit_mode_part SMALLINT NOT NULL DEFAULT 1 CONSTRAINT voitures_mode_part_check CHECK (voit_mode_part IN (1, 2)),
    voit_montant_compagnie DECIMAL(12,2) NULL CONSTRAINT voitures_montant_compagnie_check
        CHECK (voit_montant_compagnie IS NULL OR voit_montant_compagnie >= 0),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT voitures_particulier_taux_check CHECK (voit_proprietaire = 1
        OR (voit_mode_part = 1 AND voit_taux_compagnie IS NOT NULL)
        OR (voit_mode_part = 2 AND voit_montant_compagnie IS NOT NULL))
);

COMMENT ON TABLE fandrio_app.voitures IS 'Table des véhicules des compagnies';
COMMENT ON COLUMN fandrio_app.voitures.voit_montant_compagnie IS 'Montant fixe pris par la compagnie sur chaque voyage (mode 2) ; le reste revient à la voiture et au chauffeur';
COMMENT ON COLUMN fandrio_app.voitures.voit_categorie IS 'Catégorie du véhicule (classique, vip, premium). Nécessite le mode correspondant activé sur la compagnie.';


-- =============================================================================
-- 7. TABLE COMPAGNIE_PROVINCES (Liaison Many-to-Many)
-- =============================================================================
CREATE TABLE fandrio_app.compagnie_provinces (
    comp_pro_id SERIAL PRIMARY KEY,
    comp_id INTEGER NOT NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE CASCADE,
    pro_id INTEGER NOT NULL REFERENCES fandrio_app.provinces(pro_id) ON DELETE CASCADE,
    comp_pro_statut INTEGER DEFAULT 1 CHECK (comp_pro_statut IN (1, 2)), -- 1: actif, 2: inactif
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(comp_id, pro_id)
);


-- =============================================================================
-- 7bis. TABLE COMPAGNIE_PARTENAIRES (partenariats réciproques entre compagnies)
-- =============================================================================
-- Une ligne par paire (comp_a < comp_b). La compagnie partenaire située dans la
-- province d'arrivée d'un voyage reçoit le suivi de la voiture en route.
CREATE TABLE fandrio_app.compagnie_partenaires (
    cp_id SERIAL PRIMARY KEY,
    comp_a INTEGER NOT NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE CASCADE,
    comp_b INTEGER NOT NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE CASCADE,
    cp_cree_par INTEGER NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE SET NULL, -- NULL = admin système
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT compagnie_partenaires_ordre CHECK (comp_a < comp_b),
    CONSTRAINT compagnie_partenaires_unique UNIQUE (comp_a, comp_b)
);


-- =============================================================================
-- 8. TABLE TRAJETS
-- =============================================================================
CREATE TABLE fandrio_app.trajets (
    traj_id SERIAL PRIMARY KEY,
    traj_nom VARCHAR(200) NOT NULL,
    pro_depart INTEGER NOT NULL REFERENCES fandrio_app.provinces(pro_id),
    pro_arrivee INTEGER NOT NULL REFERENCES fandrio_app.provinces(pro_id),
    traj_tarif DECIMAL(10,2) NOT NULL CHECK (traj_tarif > 0),
    traj_km INTEGER CHECK (traj_km > 0),
    traj_duree INTERVAL,
    comp_id INTEGER NOT NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE CASCADE,
    traj_statut INTEGER DEFAULT 1 CHECK (traj_statut IN (1, 2)), -- 1: actif, 2: inactif
    traj_categorie VARCHAR(20) DEFAULT 'classique' CHECK (traj_categorie IN ('classique', 'vip', 'premium')),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CHECK (pro_depart != pro_arrivee)
);

COMMENT ON TABLE fandrio_app.trajets IS 'Table des trajets proposés par les compagnies';
COMMENT ON COLUMN fandrio_app.trajets.traj_categorie IS 'Catégorie du trajet (classique, vip, premium). Nécessite le mode correspondant activé sur la compagnie.';


-- =============================================================================
-- 9. TABLE VOYAGES (Planning des voyages)
-- =============================================================================
CREATE TABLE fandrio_app.voyages (
    voyage_id SERIAL PRIMARY KEY,
    voyage_date DATE NOT NULL,
    voyage_heure_depart TIME NOT NULL,
    voyage_type INTEGER DEFAULT 1 CHECK (voyage_type IN (1, 2)), -- 1: jour, 2: nuit
    traj_id INTEGER NOT NULL REFERENCES fandrio_app.trajets(traj_id) ON DELETE CASCADE,
    voit_id INTEGER NOT NULL REFERENCES fandrio_app.voitures(voit_id),
    voyage_statut INTEGER DEFAULT 1 CHECK (voyage_statut IN (1, 2, 3, 4)), -- 1: programmé, 2: en cours, 3: terminé, 4: annulé
    voyage_is_active BOOLEAN NOT NULL DEFAULT TRUE,
    -- Invariant : un voyage ne peut être actif (ouvert aux réservations) que s'il est
    -- programmé ou en cours. Terminé ou annulé ⇒ forcément is_active=false.
    CONSTRAINT voyages_active_statut_invariant
        CHECK (voyage_is_active = false OR voyage_statut IN (1, 2)),
    -- Publication : FALSE = planifié mais non publié (invisible des clients, donc toujours inactif).
    -- voyage_publication_prevue : instant (heure de Madagascar) de publication automatique, NULL = manuelle.
    voyage_publie BOOLEAN NOT NULL DEFAULT TRUE,
    voyage_publication_prevue TIMESTAMP NULL,
    CONSTRAINT voyages_non_publie_inactif
        CHECK (voyage_publie = true OR voyage_is_active = false),
    -- Suivi de la voiture : compagnie de réception (partenaire à destination, NULL = suivi interne),
    -- voyage_suivi NULL pas parti / 1 en route / 2 arrivé
    comp_reception INTEGER NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE SET NULL,
    voyage_suivi SMALLINT NULL,
    CONSTRAINT voyages_suivi_check CHECK (voyage_suivi IS NULL OR voyage_suivi IN (1, 2)),
    voyage_depart_le TIMESTAMP NULL,
    voyage_depart_auto BOOLEAN NOT NULL DEFAULT FALSE, -- embarquement non clôturé : en route automatique 1 h après le départ
    voyage_arrivee_le TIMESTAMP NULL,
    voyage_arrivee_par INTEGER NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE SET NULL,
    voyage_retard_notifie BOOLEAN NOT NULL DEFAULT FALSE,
    places_disponibles INTEGER NOT NULL,
    places_reservees INTEGER DEFAULT 0 CHECK (places_reservees >= 0),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CHECK (places_reservees <= places_disponibles)
);

COMMENT ON TABLE fandrio_app.voyages IS 'Table des voyages programmés (planning)';
COMMENT ON COLUMN fandrio_app.voyages.voyage_is_active IS 'Indique si le voyage est actif pour les réservations';


-- =============================================================================
-- 10. TABLE TYPES_PAIEMENT
-- =============================================================================
CREATE TABLE fandrio_app.types_paiement (
    type_paie_id SERIAL PRIMARY KEY,
    type_paie_nom VARCHAR(50) NOT NULL UNIQUE, -- Orange Money, MVola, Airtel Money, Cash
    type_paie_type INTEGER NOT NULL CHECK (type_paie_type IN (1, 2)), -- 1: mobile money, 2: cash
    type_paie_devise VARCHAR(5) DEFAULT 'AR',
    type_paie_statut INTEGER DEFAULT 1 CHECK (type_paie_statut IN (1, 2)), -- 1: actif, 2: inactif
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);


-- =============================================================================
-- 11. TABLE COMPAGNIE_PAIEMENTS (Liaison Many-to-Many)
-- =============================================================================
CREATE TABLE fandrio_app.compagnie_paiements (
    comp_paie_id SERIAL PRIMARY KEY,
    comp_id INTEGER NOT NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE CASCADE,
    type_paie_id INTEGER NOT NULL REFERENCES fandrio_app.types_paiement(type_paie_id) ON DELETE CASCADE,
    comp_paie_statut INTEGER DEFAULT 1 CHECK (comp_paie_statut IN (1, 2)), -- 1: actif, 2: inactif
    comp_paie_numero VARCHAR(20) DEFAULT NULL,
    comp_paie_titulaire VARCHAR(100) DEFAULT NULL,
    -- Numéro de reversement confirmé (titulaire vérifié), obligatoire pour l'API réelle
    comp_paie_verifie_le TIMESTAMP NULL,
    comp_paie_verifie_par INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    comp_paie_titulaire_operateur VARCHAR(100) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(comp_id, type_paie_id)
);

COMMENT ON COLUMN fandrio_app.compagnie_paiements.comp_paie_numero IS 'Numéro de compte/téléphone pour ce mode de paiement';
COMMENT ON COLUMN fandrio_app.compagnie_paiements.comp_paie_titulaire IS 'Nom du titulaire du compte de paiement';
COMMENT ON COLUMN fandrio_app.compagnie_paiements.comp_paie_verifie_le IS 'Numéro confirmé (titulaire vérifié) : obligatoire pour recevoir des reversements automatiques';


-- =============================================================================
-- 12. TABLE RESERVATIONS
-- =============================================================================
CREATE TABLE fandrio_app.reservations (
    res_id SERIAL PRIMARY KEY,
    res_numero VARCHAR(20) UNIQUE NOT NULL,
    util_id INTEGER NOT NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE CASCADE,
    voyage_id INTEGER NOT NULL REFERENCES fandrio_app.voyages(voyage_id) ON DELETE CASCADE,
    res_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    res_statut INTEGER DEFAULT 1 CONSTRAINT reservations_res_statut_check CHECK (res_statut IN (1, 2, 3, 4, 5, 6, 7)), -- 1: en attente, 2: confirmée (paiement vérifié), 3: paiement à vérifier par la compagnie, 4: annulée, 5: abandonnée, 6: annulée par le client (non remboursée, commission due), 7: paiement refusé
    nb_voyageurs INTEGER NOT NULL CHECK (nb_voyageurs > 0),
    montant_total DECIMAL(10,2) NOT NULL CHECK (montant_total > 0),
    montant_avance DECIMAL(10,2) DEFAULT 0 CHECK (montant_avance >= 0),
    montant_restant DECIMAL(10,2) DEFAULT 0 CHECK (montant_restant >= 0),
    type_paie_id INTEGER REFERENCES fandrio_app.types_paiement(type_paie_id),
    numero_paiement VARCHAR(50),
    date_limite_paiement TIMESTAMP,
    date_annulation_possible TIMESTAMP,
    -- Suivi des remboursements (cas voyage annulé par la compagnie ou auto)
    res_remb_statut INTEGER NOT NULL DEFAULT 0
        CONSTRAINT reservations_res_remb_statut_check CHECK (res_remb_statut IN (0, 1, 2, 3, 4)), -- 0: N/A, 1: à rembourser, 2: remboursé (le client doit confirmer), 3: refusé (ancien), 4: reçu
    res_remb_montant DECIMAL(10,2) NULL
        CHECK (res_remb_montant IS NULL OR res_remb_montant >= 0),
    res_remb_date TIMESTAMP NULL,
    res_remb_reference VARCHAR(100) NULL,
    res_remb_note TEXT NULL,
    -- Motif : 1 voyage annulé, 2 paiement arrivé trop tard (fixé à la création du remboursement)
    res_remb_motif SMALLINT NULL CONSTRAINT reservations_res_remb_motif_check CHECK (res_remb_motif IS NULL OR res_remb_motif IN (1, 2)),
    -- Commission FIGÉE par billet (au passage du voyage en "Terminé") + rattachement à la collecte
    res_commission DECIMAL(10,2) NULL,
    res_commission_taux DECIMAL(5,2) NULL,
    -- TRUE : payé par l'API d'un opérateur, FANDRIO a déjà gardé sa commission
    res_commission_prelevee BOOLEAN NOT NULL DEFAULT FALSE,
    coll_id INTEGER NULL, -- FK ajoutée après la création de la table collectes (voir plus bas)
    -- Canal de vente : 1 en ligne (application), 2 guichet (espèces, sans commission FANDRIO)
    res_canal SMALLINT NOT NULL DEFAULT 1 CONSTRAINT reservations_res_canal_check CHECK (res_canal IN (1, 2)),
    -- Part payée à la réservation : 100 (tout) ou 50 (moitié, le reste au guichet le jour du voyage)
    res_part_payee SMALLINT NOT NULL DEFAULT 100 CONSTRAINT reservations_res_part_payee_check CHECK (res_part_payee IN (50, 100)),
    -- Paiement vérifié par la compagnie (référence mobile money comparée au SMS reçu)
    res_paiement_soumis_le TIMESTAMP NULL,
    res_paiement_verifie_le TIMESTAMP NULL,
    res_paiement_verifie_par INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    res_paiement_refus_motif VARCHAR(300) NULL,
    res_paiement_relances SMALLINT NOT NULL DEFAULT 0,
    res_paiement_relance_le TIMESTAMP NULL,
    -- Reste payé au guichet (« Marquer comme payé »)
    res_reste_regle_le TIMESTAMP NULL,
    res_reste_regle_par INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    -- Remboursement : qui l'a fait, confirmation du client, « pas reçu », rappels
    res_remb_par INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    res_remb_confirme_le TIMESTAMP NULL,
    res_remb_contestations SMALLINT NOT NULL DEFAULT 0,
    res_remb_relance_le TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CHECK (montant_avance <= montant_total),
    CHECK (montant_restant = montant_total - montant_avance)
);

COMMENT ON TABLE fandrio_app.reservations IS 'Table des réservations effectuées';
COMMENT ON COLUMN fandrio_app.reservations.numero_paiement IS 'Numéro de téléphone ou référence de transaction mobile money';
COMMENT ON COLUMN fandrio_app.reservations.date_annulation_possible IS '3 jours avant le voyage';
COMMENT ON COLUMN fandrio_app.reservations.res_remb_statut IS '0 sans objet, 1 à rembourser, 2 remboursé (le client doit confirmer), 3 refusé (ancien), 4 reçu (confirmé par le client)';
COMMENT ON COLUMN fandrio_app.reservations.res_part_payee IS 'Part payée à la réservation : 100 (tout) ou 50 (moitié, le reste au guichet le jour du voyage)';
COMMENT ON COLUMN fandrio_app.reservations.res_remb_contestations IS 'Nombre de fois où le client a répondu « je n''ai rien reçu »';
COMMENT ON COLUMN fandrio_app.reservations.res_remb_montant IS 'Montant à rembourser (généralement égal à montant_avance payé)';
COMMENT ON COLUMN fandrio_app.reservations.res_remb_motif IS 'Motif du remboursement : 1=Voyage annulé, 2=Paiement arrivé trop tard (NULL si aucun remboursement)';
COMMENT ON COLUMN fandrio_app.reservations.res_remb_date IS 'Date de traitement effectif du remboursement par la compagnie';
COMMENT ON COLUMN fandrio_app.reservations.res_remb_reference IS 'Référence de la transaction de remboursement (numéro mobile money, etc.)';
COMMENT ON COLUMN fandrio_app.reservations.res_remb_note IS 'Note libre de la compagnie (ex: motif de refus)';
COMMENT ON COLUMN fandrio_app.reservations.res_commission IS 'Montant de commission FIGÉ pour ce billet, calculé au passage du voyage en "Terminé"';
COMMENT ON COLUMN fandrio_app.reservations.res_commission_prelevee IS 'TRUE : payé par l''API, FANDRIO a déjà gardé sa commission (pas de tranche à verser)';
COMMENT ON COLUMN fandrio_app.reservations.res_commission_taux IS 'Taux de commission (%) figé au moment du calcul';
COMMENT ON COLUMN fandrio_app.reservations.coll_id IS 'Collecte qui a facturé cette réservation (NULL = pas encore facturée). Fige la composition.';


-- =============================================================================
-- 13. TABLE RESERVATION_VOYAGEURS (Liaison avec détails des places)
-- =============================================================================
CREATE TABLE fandrio_app.reservation_voyageurs (
    res_voya_id SERIAL PRIMARY KEY,
    res_id INTEGER NOT NULL REFERENCES fandrio_app.reservations(res_id) ON DELETE CASCADE,
    voya_id INTEGER NOT NULL REFERENCES fandrio_app.voyageurs(voya_id) ON DELETE CASCADE,
    place_numero INTEGER NOT NULL CHECK (place_numero > 0),
    res_voya_statut INTEGER DEFAULT 1 CHECK (res_voya_statut IN (1, 2)), -- 1: pas encore à bord, 2: embarqué
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(res_id, place_numero)
);


-- =============================================================================
-- 14. TABLE PAIEMENTS (Historique des transactions)
-- =============================================================================
CREATE TABLE fandrio_app.paiements (
    paie_id SERIAL PRIMARY KEY,
    res_id INTEGER NOT NULL REFERENCES fandrio_app.reservations(res_id) ON DELETE CASCADE,
    paie_montant DECIMAL(10,2) NOT NULL CHECK (paie_montant > 0),
    paie_type INTEGER NOT NULL CHECK (paie_type IN (1, 2, 3)), -- 1: avance, 2: solde, 3: remboursement
    paie_statut INTEGER DEFAULT 1 CHECK (paie_statut IN (1, 2, 3)), -- 1: en attente, 2: validé, 3: échoué
    paie_reference VARCHAR(100),
    paie_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    type_paie_id INTEGER NOT NULL REFERENCES fandrio_app.types_paiement(type_paie_id),
    paie_commentaire TEXT,
    -- Admin compagnie qui a reçu l'argent au guichet (NULL : paiement mobile money en ligne)
    paie_encaisse_par INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    comp_id INTEGER NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE CASCADE
);

COMMENT ON TABLE fandrio_app.paiements IS 'Encaissements : paiement vérifié, vente au guichet (tout ou moitié), reste payé au guichet. La caisse du soir les additionne.';


-- =============================================================================
-- 15. TABLE FACTURES
-- =============================================================================
CREATE TABLE fandrio_app.factures (
    fact_id SERIAL PRIMARY KEY,
    fact_numero VARCHAR(20) UNIQUE NOT NULL,
    res_id INTEGER NOT NULL REFERENCES fandrio_app.reservations(res_id) ON DELETE CASCADE,
    fact_date_emission TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    fact_montant_ht DECIMAL(10,2) NOT NULL,
    fact_tva DECIMAL(10,2) DEFAULT 0,
    fact_montant_ttc DECIMAL(10,2) NOT NULL,
    fact_statut INTEGER DEFAULT 1 CHECK (fact_statut IN (1, 2, 3)), -- 1: émise, 2: payée, 3: annulée
    fact_contenu JSONB
);


-- =============================================================================
-- 16. TABLE NOTIFICATIONS
-- =============================================================================
CREATE TABLE fandrio_app.notifications (
    notif_id SERIAL PRIMARY KEY,
    notif_type INTEGER NOT NULL CONSTRAINT notifications_notif_type_check CHECK (notif_type IN (1, 2, 3, 4, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26)),
    -- 1: confirmation réservation client
    -- 2: rappel voyage (J-1, J-0)
    -- 3: annulation
    -- 4: nouvelle réservation (admin compagnie)
    -- 8: commission/collecte (admin compagnie)
    -- 9: voyage arrivé à échéance (admin compagnie)
    -- 10: voyage annulé automatiquement < 5 réservations (admin compagnie)
    -- 11: avertissement risque d'annulation J-1 (admin compagnie)
    -- 12: paiement validé par la compagnie (client)
    -- 13: voyage en route vers la compagnie de réception
    -- 14: voyage arrivé à destination (compagnie de départ)
    -- 15: retard d'un voyage en route (les deux compagnies)
    -- 16: départ automatique, embarquement non clôturé (compagnie de départ)
    -- 17: partenariat ajouté ou retiré
    -- 18: rappel de versement à régler au chauffeur (admin compagnie)
    -- 19: nouvelle demande de partenariat depuis le site public (admin système)
    -- 20: paiement client à vérifier (admin compagnie, urgent)
    -- 21: paiement non trouvé par la compagnie (client, urgent)
    -- 22: remboursement envoyé, à confirmer (client, urgent)
    -- 23: remboursement à faire / non reçu par le client (admin compagnie, urgent)
    -- 24: versement de commission déclaré, à vérifier (admin système)
    -- 25: versement de commission non trouvé (admin compagnie, urgent)
    -- 26: passerelle à traiter : paiement à rembourser ou reversement bloqué (admin système, urgent)
    notif_destinataire_type INTEGER NOT NULL CHECK (notif_destinataire_type IN (1, 2, 3)), -- 1: utilisateur, 2: compagnie, 3: admin
    notif_destinataire_id INTEGER NOT NULL,
    notif_titre VARCHAR(200) NOT NULL,
    notif_message TEXT NOT NULL,
    notif_date_envoi TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    notif_statut INTEGER DEFAULT 1 CHECK (notif_statut IN (1, 2, 3)), -- 1: en attente, 2: envoyée, 3: lue
    res_id INTEGER REFERENCES fandrio_app.reservations(res_id) ON DELETE SET NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

COMMENT ON TABLE fandrio_app.notifications IS 'Table des notifications système';


-- =============================================================================
-- 17. TABLE COMMISSIONS (Modèle économique)
-- =============================================================================
CREATE TABLE fandrio_app.commissions (
    comm_id SERIAL PRIMARY KEY,
    comp_id INTEGER NOT NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE CASCADE,
    comm_periode VARCHAR(7) NOT NULL, -- Format YYYY-MM
    nb_reservations INTEGER DEFAULT 0,
    nb_groupes_5 INTEGER DEFAULT 0,
    comm_taux DECIMAL(5,2) DEFAULT 5.00, -- 5% par défaut
    comm_montant DECIMAL(10,2) DEFAULT 0,
    comm_statut INTEGER DEFAULT 1 CHECK (comm_statut IN (1, 2, 3)), -- 1: calculée, 2: facturée, 3: payée
    date_calcul TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(comp_id, comm_periode)
);

COMMENT ON TABLE fandrio_app.commissions IS 'Table pour le calcul des commissions (modèle économique)';


-- =============================================================================
-- 18. TABLE COLLECTES (Historique des collectes de commissions)
-- =============================================================================
CREATE TABLE fandrio_app.collectes (
    coll_id SERIAL PRIMARY KEY,
    comp_id INTEGER NOT NULL REFERENCES fandrio_app.compagnies(comp_id),
    coll_periode_debut DATE NOT NULL,
    coll_periode_fin DATE NOT NULL,
    coll_montant_brut DECIMAL(12,2) NOT NULL DEFAULT 0,
    coll_montant_commission DECIMAL(12,2) NOT NULL DEFAULT 0,
    coll_taux DECIMAL(5,2) NOT NULL DEFAULT 5.00,
    coll_nb_reservations INTEGER NOT NULL DEFAULT 0,
    coll_nb_billets INTEGER NOT NULL DEFAULT 0,
    coll_statut INTEGER NOT NULL DEFAULT 1, -- 1: à verser, 2: versée (confirmée par FANDRIO), 3: versement déclaré, à vérifier
    coll_date_prevue DATE NOT NULL,
    coll_date_confirmation TIMESTAMP NULL,
    coll_confirme_par INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id),
    coll_paye_le TIMESTAMP NULL,
    -- manuel : confirmé directement par FANDRIO ; mobile_money : déclaré par la compagnie (référence) puis vérifié
    coll_mode VARCHAR(20) NOT NULL DEFAULT 'manuel' CONSTRAINT collectes_coll_mode_check CHECK (coll_mode IN ('manuel', 'mobile_money')),
    -- Tranche de voyages : nombre de voyages, motif (seuil atteint / 30 jours écoulés), relances
    coll_nb_voyages INTEGER NOT NULL DEFAULT 0,
    coll_motif VARCHAR(10) NOT NULL DEFAULT 'seuil',
    coll_derniere_relance DATE NULL,
    coll_avertie_le TIMESTAMP NULL,
    coll_initie_par INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id),
    -- Versement déclaré par la compagnie : opérateur, référence mobile money, motif si refusé
    coll_reference VARCHAR(60) NULL,
    coll_type_paie_id INTEGER NULL REFERENCES fandrio_app.types_paiement(type_paie_id),
    coll_declaree_le TIMESTAMP NULL,
    coll_refus_motif VARCHAR(300) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_coll_motif CHECK (coll_motif IN ('seuil', 'delai'))
);

COMMENT ON COLUMN fandrio_app.collectes.coll_nb_voyages IS 'Nombre de voyages compris dans la tranche';
COMMENT ON COLUMN fandrio_app.collectes.coll_motif IS 'seuil : tranche de N voyages atteinte ; delai : 30 jours écoulés avant le seuil';
COMMENT ON COLUMN fandrio_app.collectes.coll_initie_par IS 'Admin compagnie qui a déclaré le versement';
COMMENT ON COLUMN fandrio_app.collectes.coll_reference IS 'Référence mobile money saisie par la compagnie';

-- Comptes mobile money de FANDRIO sur lesquels les compagnies versent la commission
CREATE TABLE fandrio_app.plateforme_comptes (
    pc_id SERIAL PRIMARY KEY,
    type_paie_id INTEGER NOT NULL REFERENCES fandrio_app.types_paiement(type_paie_id),
    pc_numero VARCHAR(20) NOT NULL,
    pc_titulaire VARCHAR(100) NOT NULL,
    pc_actif BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (type_paie_id)
);
COMMENT ON TABLE fandrio_app.plateforme_comptes IS 'Comptes mobile money de FANDRIO sur lesquels les compagnies versent la commission';

-- FK reservations.coll_id → collectes (déclarée ici car collectes est créée après reservations)
ALTER TABLE fandrio_app.reservations
    ADD CONSTRAINT reservations_coll_id_fkey
    FOREIGN KEY (coll_id) REFERENCES fandrio_app.collectes(coll_id) ON DELETE SET NULL;
CREATE INDEX idx_reservations_coll_id ON fandrio_app.reservations(coll_id);

-- Voyage → tranche de commission qui l'a compté (NULL = pas encore compté)
ALTER TABLE fandrio_app.voyages ADD COLUMN coll_id INTEGER NULL;
ALTER TABLE fandrio_app.voyages
    ADD CONSTRAINT voyages_coll_id_fkey
    FOREIGN KEY (coll_id) REFERENCES fandrio_app.collectes(coll_id) ON DELETE SET NULL;
CREATE INDEX idx_voyages_coll_id ON fandrio_app.voyages(coll_id);
COMMENT ON COLUMN fandrio_app.voyages.coll_id IS 'Tranche de commission qui a compté ce voyage (NULL = pas encore compté)';

-- Journal des actions sur les commissions (qui a fait quoi, quand)
CREATE TABLE fandrio_app.collecte_journal (
    cj_id SERIAL PRIMARY KEY,
    comp_id INTEGER NOT NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE CASCADE,
    coll_id INTEGER NULL REFERENCES fandrio_app.collectes(coll_id) ON DELETE SET NULL,
    util_id INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    cj_acteur VARCHAR(20) NOT NULL DEFAULT 'systeme' CHECK (cj_acteur IN ('systeme', 'admin_compagnie', 'admin_systeme', 'paiement')),
    cj_action VARCHAR(40) NOT NULL,
    cj_message TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_collecte_journal_comp ON fandrio_app.collecte_journal(comp_id, created_at DESC);
CREATE INDEX idx_collecte_journal_coll ON fandrio_app.collecte_journal(coll_id);
COMMENT ON TABLE fandrio_app.collecte_journal IS 'Historique des actions sur les commissions FANDRIO (tranches, rappels, versements, paramètres)';

-- Demandes « Devenir partenaire » envoyées depuis le site public
CREATE TABLE fandrio_app.demandes_partenaires (
    dp_id SERIAL PRIMARY KEY,
    dp_compagnie VARCHAR(200) NOT NULL,
    dp_responsable VARCHAR(150) NOT NULL,
    dp_telephone VARCHAR(20) NOT NULL,
    dp_email VARCHAR(150) NULL,
    dp_ville VARCHAR(100) NOT NULL,
    dp_nb_voitures INTEGER NULL CHECK (dp_nb_voitures IS NULL OR dp_nb_voitures BETWEEN 1 AND 1000),
    dp_message TEXT NULL,
    dp_statut SMALLINT NOT NULL DEFAULT 1 CHECK (dp_statut IN (1, 2, 3, 4)), -- 1: nouvelle, 2: contactée, 3: devenue partenaire, 4: sans suite
    dp_note TEXT NULL,
    dp_traite_par INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    dp_traite_le TIMESTAMP NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_demandes_partenaires_statut ON fandrio_app.demandes_partenaires(dp_statut, created_at DESC);
COMMENT ON TABLE fandrio_app.demandes_partenaires IS 'Demandes de partenariat envoyées par les compagnies depuis le site public';


-- =============================================================================
-- 19. TABLE AUDIT_PLACES (Audit des modifications de places)
-- =============================================================================
CREATE TABLE fandrio_app.audit_places (
    audit_id SERIAL PRIMARY KEY,
    voyage_id INTEGER NOT NULL REFERENCES fandrio_app.voyages(voyage_id) ON DELETE CASCADE,
    anciennes_places INTEGER NOT NULL,
    nouvelles_places INTEGER NOT NULL,
    operation VARCHAR(50) NOT NULL CHECK (operation IN ('reservation', 'annulation', 'modification')),
    utilisateur_id INTEGER REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

COMMENT ON TABLE fandrio_app.audit_places IS 'Table d''audit pour tracer les modifications du nombre de places des voyages';


-- =============================================================================
-- 20. TABLE PLAN_SIEGES (Configuration des plans de sièges)
-- =============================================================================
CREATE TABLE fandrio_app.plan_sieges (
    plan_id SERIAL PRIMARY KEY,
    voit_id INTEGER NOT NULL REFERENCES fandrio_app.voitures(voit_id),
    config_sieges JSONB NOT NULL,
    plan_nom VARCHAR(100),
    plan_statut INTEGER DEFAULT 1, -- 1: actif, 2: inactif
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(voit_id)
);


-- =============================================================================
-- 21. TABLE SIEGES_RESERVES (Sièges réservés par voyage)
-- =============================================================================
CREATE TABLE fandrio_app.sieges_reserves (
    siege_id SERIAL PRIMARY KEY,
    voyage_id INTEGER NOT NULL REFERENCES fandrio_app.voyages(voyage_id),
    siege_numero VARCHAR(10) NOT NULL, -- Ex: "A1", "B3", "C12"
    res_id INTEGER REFERENCES fandrio_app.reservations(res_id) ON DELETE SET NULL,
    siege_statut INTEGER DEFAULT 1 CHECK (siege_statut IN (1, 2, 3)), -- 1: réservé, 2: disponible, 3: sélectionné temporairement
    utilisateur_id INTEGER,
    expire_lock TIMESTAMP,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(voyage_id, siege_numero)
);


-- =============================================================================
-- 22. TABLE FAILED_JOBS (Jobs de queue Laravel en échec)
-- =============================================================================
-- Utilisée par la queue Laravel (driver "database-uuids", config/queue.php) :
-- push notifications et broadcasts WebSocket ayant épuisé leurs tentatives.
-- Consultation : php artisan queue:failed / relance : php artisan queue:retry all
CREATE TABLE fandrio_app.failed_jobs (
    id BIGSERIAL PRIMARY KEY,
    uuid VARCHAR(255) NOT NULL UNIQUE,
    connection TEXT NOT NULL,
    queue TEXT NOT NULL,
    payload TEXT NOT NULL,
    exception TEXT NOT NULL,
    failed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);


-- =============================================================================
-- 23. TABLE CAISSE_CLOTURES (Clôture du soir de la caisse du guichet)
-- =============================================================================
-- Une ligne par vendeur et par jour. Une vente après la clôture rend la caisse
-- « à reclôturer » : la nouvelle clôture remplace la précédente.
CREATE TABLE fandrio_app.caisse_clotures (
    clot_id SERIAL PRIMARY KEY,
    comp_id INTEGER NOT NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE CASCADE,
    vendeur_id INTEGER NOT NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE CASCADE,
    clot_date DATE NOT NULL,
    clot_attendu DECIMAL(12,2) NOT NULL CHECK (clot_attendu >= 0),
    clot_compte DECIMAL(12,2) NOT NULL CHECK (clot_compte >= 0),
    clot_ecart DECIMAL(12,2) NOT NULL, -- compté − attendu (négatif = il manque de l'argent)
    clot_nb_ventes INTEGER NOT NULL DEFAULT 0,
    clot_nb_billets INTEGER NOT NULL DEFAULT 0,
    clot_billetage JSONB NULL, -- comptage facultatif : {"20000": 8, "10000": 6, ...}
    clot_note TEXT NULL,
    clot_par INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT caisse_clotures_unique UNIQUE (comp_id, vendeur_id, clot_date)
);

COMMENT ON TABLE fandrio_app.caisse_clotures IS 'Clôtures de caisse du guichet : une par vendeur et par jour (attendu, compté, écart)';


-- =============================================================================
-- 24. TABLE VERSEMENTS (Part des chauffeurs des voitures de particuliers)
-- =============================================================================
-- Un par voyage. Montants recalculés tant que la voiture n'est pas partie, puis
-- figés au départ avec la photo de l'instant (matricule, chauffeur, trajet,
-- pourcentage) ; le règlement garde qui et quand.
CREATE TABLE fandrio_app.versements (
    vers_id SERIAL PRIMARY KEY,
    comp_id INTEGER NOT NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE CASCADE,
    voyage_id INTEGER NOT NULL UNIQUE REFERENCES fandrio_app.voyages(voyage_id) ON DELETE CASCADE,
    voit_id INTEGER NULL REFERENCES fandrio_app.voitures(voit_id) ON DELETE SET NULL,
    voit_matricule VARCHAR(20) NOT NULL,
    chauff_id INTEGER NULL REFERENCES fandrio_app.chauffeurs(chauff_id) ON DELETE SET NULL,
    chauffeur_nom VARCHAR(200) NULL,
    chauffeur_phone VARCHAR(20) NULL,
    traj_id INTEGER NULL REFERENCES fandrio_app.trajets(traj_id) ON DELETE SET NULL,
    trajet_libelle VARCHAR(200) NOT NULL,
    voyage_date DATE NOT NULL,
    voyage_heure TIME NOT NULL,
    taux_compagnie DECIMAL(5,2) NULL,
    mode_part SMALLINT NOT NULL DEFAULT 1, -- 1 pourcentage par siège (taux_compagnie), 2 montant fixe par voyage
    montant_fixe_compagnie DECIMAL(12,2) NULL,
    nb_places INTEGER NOT NULL DEFAULT 0,
    nb_sieges INTEGER NOT NULL DEFAULT 0,
    montant_ventes DECIMAL(12,2) NOT NULL DEFAULT 0,
    commission_fandrio DECIMAL(12,2) NOT NULL DEFAULT 0,
    part_compagnie DECIMAL(12,2) NOT NULL DEFAULT 0,
    part_chauffeur DECIMAL(12,2) NOT NULL DEFAULT 0,
    vers_statut SMALLINT NOT NULL DEFAULT 1 CHECK (vers_statut IN (1, 2)), -- 1 à régler, 2 réglé
    vers_fige_le TIMESTAMP NULL,
    vers_regle_le TIMESTAMP NULL,
    vers_regle_par INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    vers_regle_par_nom VARCHAR(200) NULL,
    vers_rappel_le TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

COMMENT ON TABLE fandrio_app.versements IS 'Versements aux chauffeurs des voitures de particuliers : un par voyage, figé au départ, réglé par la compagnie';


-- =============================================================================
-- 25. PASSERELLE DE PAIEMENT MOBILE MONEY (API des opérateurs)
-- =============================================================================
-- L'argent du client arrive sur le compte marchand FANDRIO chez l'opérateur
-- choisi ; FANDRIO garde 5 % et reverse le reste au numéro de la compagnie chez
-- le même opérateur. Pilote « manuel » par défaut = référence vérifiée par la compagnie.
-- 1. RÉGLAGE PAR OPÉRATEUR -----------------------------------------------------
CREATE TABLE fandrio_app.passerelles_paiement (
    pp_id SERIAL PRIMARY KEY,
    type_paie_id INTEGER NOT NULL UNIQUE REFERENCES fandrio_app.types_paiement(type_paie_id),
    -- manuel : référence vérifiée par la compagnie (actuel) ; simulation : essais sans argent ;
    -- api : API réelle de l'opérateur (identifiants dans le .env)
    pp_pilote VARCHAR(20) NOT NULL DEFAULT 'manuel' CHECK (pp_pilote IN ('manuel', 'simulation', 'api')),
    -- test : environnement d'essai de l'opérateur ; reel : argent réel
    pp_environnement VARCHAR(10) NOT NULL DEFAULT 'test' CHECK (pp_environnement IN ('test', 'reel')),
    pp_actif BOOLEAN NOT NULL DEFAULT FALSE,
    pp_marchand_numero VARCHAR(20) NULL,     -- compte marchand FANDRIO chez l'opérateur
    pp_marchand_nom VARCHAR(100) NULL,       -- nom affiché au client par l'opérateur
    pp_delai_minutes SMALLINT NOT NULL DEFAULT 5 CHECK (pp_delai_minutes BETWEEN 1 AND 30), -- temps laissé au client pour valider
    pp_modifie_par INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
COMMENT ON TABLE fandrio_app.passerelles_paiement IS 'Réglage du paiement par opérateur mobile money : manuel (actuel), simulation ou API réelle';

-- 2. TRANSACTIONS (paiements client → FANDRIO) -------------------------------------
CREATE TABLE fandrio_app.transactions_paiement (
    tp_id SERIAL PRIMARY KEY,
    tp_reference VARCHAR(40) NOT NULL UNIQUE,          -- référence FANDRIO envoyée à l'opérateur
    res_id INTEGER NOT NULL REFERENCES fandrio_app.reservations(res_id) ON DELETE CASCADE,
    comp_id INTEGER NOT NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE CASCADE,
    util_id INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    type_paie_id INTEGER NOT NULL REFERENCES fandrio_app.types_paiement(type_paie_id),
    tp_pilote VARCHAR(20) NOT NULL,
    tp_environnement VARCHAR(10) NOT NULL,
    tp_numero_client VARCHAR(20) NOT NULL,
    tp_montant DECIMAL(12,2) NOT NULL CHECK (tp_montant > 0),            -- payé par le client
    tp_commission DECIMAL(12,2) NOT NULL CHECK (tp_commission >= 0),     -- gardé par FANDRIO
    tp_montant_compagnie DECIMAL(12,2) NOT NULL CHECK (tp_montant_compagnie >= 0), -- à reverser
    tp_part_payee SMALLINT NOT NULL DEFAULT 100 CHECK (tp_part_payee IN (50, 100)),
    -- en_attente : demande envoyée, le client doit valider ; reussie ; echouee ; expiree ;
    -- a_rembourser : payé alors que la réservation n'était plus valable (sièges libérés)
    tp_statut VARCHAR(15) NOT NULL DEFAULT 'en_attente'
        CHECK (tp_statut IN ('en_attente', 'reussie', 'echouee', 'expiree', 'a_rembourser', 'remboursee')),
    tp_reference_operateur VARCHAR(100) NULL,
    tp_message VARCHAR(300) NULL,
    tp_donnees JSONB NULL,                                -- réponses brutes de l'opérateur (sans secret)
    tp_expire_le TIMESTAMP NULL,
    tp_confirme_le TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CHECK (tp_commission + tp_montant_compagnie = tp_montant)
);
CREATE INDEX idx_transactions_res ON fandrio_app.transactions_paiement (res_id);
CREATE INDEX idx_transactions_comp ON fandrio_app.transactions_paiement (comp_id, created_at);
CREATE INDEX idx_transactions_attente ON fandrio_app.transactions_paiement (tp_expire_le) WHERE tp_statut = 'en_attente';
CREATE UNIQUE INDEX idx_transactions_ref_operateur
    ON fandrio_app.transactions_paiement (type_paie_id, tp_reference_operateur) WHERE tp_reference_operateur IS NOT NULL;
COMMENT ON TABLE fandrio_app.transactions_paiement IS 'Paiements des clients encaissés par FANDRIO via l''API d''un opérateur (ou en simulation)';

-- 3. REVERSEMENTS (FANDRIO → compagnie, même opérateur) -----------------------------
CREATE TABLE fandrio_app.reversements_compagnie (
    rv_id SERIAL PRIMARY KEY,
    tp_id INTEGER NOT NULL REFERENCES fandrio_app.transactions_paiement(tp_id) ON DELETE CASCADE,
    -- part : part de la compagnie sur le billet ; commission : commission rendue par FANDRIO (voyage annulé par la compagnie)
    rv_type VARCHAR(12) NOT NULL DEFAULT 'part' CONSTRAINT reversements_compagnie_rv_type_check CHECK (rv_type IN ('part', 'commission')),
    comp_id INTEGER NOT NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE CASCADE,
    type_paie_id INTEGER NOT NULL REFERENCES fandrio_app.types_paiement(type_paie_id),
    rv_numero VARCHAR(20) NOT NULL,                       -- numéro de la compagnie au moment de l'envoi
    rv_titulaire VARCHAR(100) NULL,
    rv_montant DECIMAL(12,2) NOT NULL CHECK (rv_montant >= 0),
    -- a_envoyer ; envoye ; echoue (nouvelle tentative prévue) ; bloque (trop d'échecs : FANDRIO doit agir)
    rv_statut VARCHAR(12) NOT NULL DEFAULT 'a_envoyer' CHECK (rv_statut IN ('a_envoyer', 'envoye', 'echoue', 'bloque')),
    rv_tentatives SMALLINT NOT NULL DEFAULT 0,
    rv_prochaine_tentative TIMESTAMP NULL,
    rv_reference_operateur VARCHAR(100) NULL,
    rv_message VARCHAR(300) NULL,
    rv_envoye_le TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT reversements_compagnie_tp_type_key UNIQUE (tp_id, rv_type) -- un envoi de chaque type par paiement
);
CREATE INDEX idx_reversements_a_faire ON fandrio_app.reversements_compagnie (rv_prochaine_tentative) WHERE rv_statut IN ('a_envoyer', 'echoue');
CREATE INDEX idx_reversements_comp ON fandrio_app.reversements_compagnie (comp_id, created_at);
COMMENT ON TABLE fandrio_app.reversements_compagnie IS 'Envois de FANDRIO vers la compagnie : montant payé moins la commission, chez le même opérateur';


-- =============================================================================
-- INDEX POUR OPTIMISER LES PERFORMANCES
-- =============================================================================

-- Provinces
CREATE INDEX idx_provinces_geolocation ON fandrio_app.provinces(pro_latitude, pro_longitude);

-- Compagnies
CREATE INDEX idx_compagnies_localisation ON fandrio_app.compagnies(comp_localisation);

-- Utilisateurs
CREATE INDEX idx_utilisateurs_email ON fandrio_app.utilisateurs(util_email);
CREATE INDEX idx_utilisateurs_role ON fandrio_app.utilisateurs(util_role);
CREATE INDEX idx_utilisateurs_push_token ON fandrio_app.utilisateurs(push_token) WHERE push_token IS NOT NULL;
-- Admins d'une compagnie (notifications à chaque réservation confirmée)
CREATE INDEX idx_utilisateurs_compagnie ON fandrio_app.utilisateurs(comp_id) WHERE comp_id IS NOT NULL;
-- Un seul admin principal par compagnie
CREATE UNIQUE INDEX idx_utilisateurs_admin_principal_unique ON fandrio_app.utilisateurs(comp_id) WHERE util_admin_principal;

-- Compagnie ↔ provinces (classement des compagnies par province sur l'accueil)
-- (comp_id est déjà couvert par UNIQUE(comp_id, pro_id))
CREATE INDEX idx_compagnie_provinces_province ON fandrio_app.compagnie_provinces(pro_id);

-- Voyageurs ("mes voyageurs" côté client)
CREATE INDEX idx_voyageurs_utilisateur ON fandrio_app.voyageurs(util_id);
CREATE INDEX idx_voyageurs_cin ON fandrio_app.voyageurs (voya_cin) WHERE voya_cin IS NOT NULL;
CREATE INDEX idx_reservation_voyageurs_voyageur ON fandrio_app.reservation_voyageurs(voya_id);

-- Réservations
CREATE INDEX idx_reservations_numero ON fandrio_app.reservations(res_numero);
CREATE INDEX idx_reservations_statut ON fandrio_app.reservations(res_statut);
CREATE INDEX idx_reservations_remb_statut
    ON fandrio_app.reservations(res_remb_statut)
    WHERE res_remb_statut > 0;
-- Une référence ne sert qu'une fois (sauf paiement refusé ou réservation abandonnée)
CREATE UNIQUE INDEX idx_reservations_numero_paiement_unique
    ON fandrio_app.reservations (numero_paiement)
    WHERE numero_paiement IS NOT NULL
      AND numero_paiement != 'N/A'
      AND numero_paiement != ''
      AND res_statut IN (2, 3, 4, 6);
-- Paiements à vérifier, restes à payer
CREATE INDEX idx_reservations_a_verifier ON fandrio_app.reservations (voyage_id) WHERE res_statut = 3;
CREATE INDEX idx_reservations_reste ON fandrio_app.reservations (voyage_id) WHERE montant_restant > 0;
-- Réservations d'un client (dashboard, historique, contrôles d'accès)
CREATE INDEX idx_reservations_utilisateur ON fandrio_app.reservations(util_id);
-- Ventes au guichet d'un vendeur sur une journée (caisse)
CREATE INDEX idx_reservations_guichet_vendeur ON fandrio_app.reservations(util_id, created_at) WHERE res_canal = 2;
CREATE INDEX idx_caisse_clotures_comp_date ON fandrio_app.caisse_clotures(comp_id, clot_date);
CREATE INDEX idx_versements_comp_statut ON fandrio_app.versements(comp_id, vers_statut);
CREATE INDEX idx_versements_comp_date ON fandrio_app.versements(comp_id, voyage_date);
CREATE INDEX idx_versements_voiture ON fandrio_app.versements(voit_id);
CREATE INDEX idx_versements_chauffeur ON fandrio_app.versements(chauff_id);
-- Réservations d'un voyage par statut (réservation, libération, stats, gestion statuts)
CREATE INDEX idx_reservations_voyage_statut ON fandrio_app.reservations(voyage_id, res_statut);
-- Réservations en attente à libérer (tâche planifiée chaque minute)
CREATE INDEX idx_reservations_expiration ON fandrio_app.reservations(date_limite_paiement) WHERE res_statut = 1;

-- Voyages
CREATE INDEX idx_voyages_date ON fandrio_app.voyages(voyage_date);
CREATE INDEX idx_voyages_statut ON fandrio_app.voyages(voyage_statut);
-- Recherche / accueil / tâche de gestion des statuts (statut + date)
CREATE INDEX idx_voyages_statut_date ON fandrio_app.voyages(voyage_statut, voyage_date);
-- Jointure voyages ↔ trajets (recherche, accueil, voyages d'une compagnie)
CREATE INDEX idx_voyages_trajet ON fandrio_app.voyages(traj_id);
-- Disponibilité d'un véhicule à une date
CREATE INDEX idx_voyages_voiture ON fandrio_app.voyages(voit_id);
CREATE INDEX idx_voyages_suivi ON fandrio_app.voyages(voyage_suivi) WHERE voyage_suivi IS NOT NULL;
CREATE INDEX idx_voyages_comp_reception ON fandrio_app.voyages(comp_reception) WHERE comp_reception IS NOT NULL;
CREATE INDEX idx_compagnie_partenaires_b ON fandrio_app.compagnie_partenaires(comp_b);
-- Voyages planifiés à publier automatiquement (tâche voyages:publier, chaque minute)
CREATE INDEX idx_voyages_publication_prevue ON fandrio_app.voyages(voyage_publication_prevue)
    WHERE voyage_publie = false AND voyage_publication_prevue IS NOT NULL;

-- Trajets
CREATE INDEX idx_trajets_compagnie ON fandrio_app.trajets(comp_id);
CREATE INDEX idx_trajets_provinces ON fandrio_app.trajets(pro_depart, pro_arrivee);
CREATE INDEX idx_trajets_categorie ON fandrio_app.trajets(traj_categorie);

-- Notifications
CREATE INDEX idx_notifications_destinataire ON fandrio_app.notifications(notif_destinataire_type, notif_destinataire_id);
-- Liste / compteur des notifications d'un utilisateur (filtre sur le seul
-- destinataire_id : l'index ci-dessus, qui commence par le type, n'est pas utilisable)
CREATE INDEX idx_notifications_destinataire_date ON fandrio_app.notifications(notif_destinataire_id, created_at DESC);

-- Paiements
CREATE INDEX idx_paiements_statut ON fandrio_app.paiements(paie_statut);
CREATE INDEX idx_paiements_caisse ON fandrio_app.paiements (comp_id, paie_encaisse_par, paie_date);
CREATE INDEX idx_paiements_res ON fandrio_app.paiements (res_id);

-- Voitures & Chauffeurs
CREATE INDEX idx_voitures_statut ON fandrio_app.voitures(voit_statut);
CREATE INDEX idx_voitures_categorie ON fandrio_app.voitures(voit_categorie);
CREATE INDEX idx_chauffeurs_statut ON fandrio_app.chauffeurs(chauff_statut);
CREATE INDEX idx_voitures_compagnie ON fandrio_app.voitures(comp_id);
CREATE INDEX idx_chauffeurs_compagnie ON fandrio_app.chauffeurs(comp_id);

-- Collectes
CREATE INDEX idx_collectes_comp_id ON fandrio_app.collectes(comp_id);
CREATE INDEX idx_collectes_statut ON fandrio_app.collectes(coll_statut);
CREATE INDEX idx_collectes_date_prevue ON fandrio_app.collectes(coll_date_prevue);

-- Audit places
CREATE INDEX idx_audit_places_voyage ON fandrio_app.audit_places(voyage_id);
CREATE INDEX idx_audit_places_created_at ON fandrio_app.audit_places(created_at);
CREATE INDEX idx_audit_places_utilisateur ON fandrio_app.audit_places(utilisateur_id);

-- Plan sièges
CREATE INDEX idx_plan_sieges_voiture ON fandrio_app.plan_sieges(voit_id);
CREATE INDEX idx_plan_sieges_config ON fandrio_app.plan_sieges USING GIN(config_sieges);

-- Sièges réservés
CREATE INDEX idx_sieges_voyage ON fandrio_app.sieges_reserves(voyage_id);
CREATE INDEX idx_sieges_reservation ON fandrio_app.sieges_reserves(res_id);
CREATE INDEX idx_sieges_lock ON fandrio_app.sieges_reserves(expire_lock) WHERE siege_statut = 3;


-- =============================================================================
-- TRIGGERS: MISE À JOUR AUTOMATIQUE DES TIMESTAMPS
-- =============================================================================

CREATE OR REPLACE FUNCTION fandrio_app.update_updated_at_column()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = CURRENT_TIMESTAMP;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER update_utilisateurs_updated_at BEFORE UPDATE ON fandrio_app.utilisateurs FOR EACH ROW EXECUTE FUNCTION fandrio_app.update_updated_at_column();
CREATE TRIGGER update_compagnies_updated_at BEFORE UPDATE ON fandrio_app.compagnies FOR EACH ROW EXECUTE FUNCTION fandrio_app.update_updated_at_column();
CREATE TRIGGER update_chauffeurs_updated_at BEFORE UPDATE ON fandrio_app.chauffeurs FOR EACH ROW EXECUTE FUNCTION fandrio_app.update_updated_at_column();
CREATE TRIGGER update_voitures_updated_at BEFORE UPDATE ON fandrio_app.voitures FOR EACH ROW EXECUTE FUNCTION fandrio_app.update_updated_at_column();
CREATE TRIGGER update_trajets_updated_at BEFORE UPDATE ON fandrio_app.trajets FOR EACH ROW EXECUTE FUNCTION fandrio_app.update_updated_at_column();
CREATE TRIGGER update_voyages_updated_at BEFORE UPDATE ON fandrio_app.voyages FOR EACH ROW EXECUTE FUNCTION fandrio_app.update_updated_at_column();
CREATE TRIGGER update_reservations_updated_at BEFORE UPDATE ON fandrio_app.reservations FOR EACH ROW EXECUTE FUNCTION fandrio_app.update_updated_at_column();
CREATE TRIGGER update_notifications_updated_at BEFORE UPDATE ON fandrio_app.notifications FOR EACH ROW EXECUTE FUNCTION fandrio_app.update_updated_at_column();
CREATE TRIGGER update_collectes_updated_at BEFORE UPDATE ON fandrio_app.collectes FOR EACH ROW EXECUTE FUNCTION fandrio_app.update_updated_at_column();
CREATE TRIGGER update_audit_places_updated_at BEFORE UPDATE ON fandrio_app.audit_places FOR EACH ROW EXECUTE FUNCTION fandrio_app.update_updated_at_column();
CREATE TRIGGER update_plan_sieges_updated_at BEFORE UPDATE ON fandrio_app.plan_sieges FOR EACH ROW EXECUTE FUNCTION fandrio_app.update_updated_at_column();
CREATE TRIGGER update_sieges_reserves_updated_at BEFORE UPDATE ON fandrio_app.sieges_reserves FOR EACH ROW EXECUTE FUNCTION fandrio_app.update_updated_at_column();
CREATE TRIGGER update_caisse_clotures_updated_at BEFORE UPDATE ON fandrio_app.caisse_clotures FOR EACH ROW EXECUTE FUNCTION fandrio_app.update_updated_at_column();
CREATE TRIGGER update_versements_updated_at BEFORE UPDATE ON fandrio_app.versements FOR EACH ROW EXECUTE FUNCTION fandrio_app.update_updated_at_column();


-- =============================================================================
-- TRIGGER: GÉNÉRATION AUTOMATIQUE DU NUMÉRO DE RÉSERVATION
-- =============================================================================

CREATE OR REPLACE FUNCTION fandrio_app.generate_reservation_number()
RETURNS TRIGGER AS $$
BEGIN
    -- LPAD complète à 4 chiffres mais NE DOIT PAS tronquer : LPAD('10001', 4) = '1000'
    -- donnait le même numéro à 10 réservations consécutives (violation UNIQUE).
    NEW.res_numero = 'FAN' || TO_CHAR(CURRENT_DATE, 'YYYYMMDD')
        || LPAD(NEW.res_id::text, GREATEST(4, LENGTH(NEW.res_id::text)), '0');
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trigger_generate_reservation_number
    BEFORE INSERT ON fandrio_app.reservations
    FOR EACH ROW EXECUTE FUNCTION fandrio_app.generate_reservation_number();


-- =============================================================================
-- TRIGGER: GÉNÉRATION AUTOMATIQUE DU NUMÉRO DE FACTURE
-- =============================================================================

CREATE OR REPLACE FUNCTION fandrio_app.generate_facture_number()
RETURNS TRIGGER AS $$
BEGIN
    -- Pas de troncature au-delà de 4 chiffres (cf. generate_reservation_number)
    NEW.fact_numero = 'FACT' || TO_CHAR(CURRENT_DATE, 'YYYYMMDD')
        || LPAD(NEW.fact_id::text, GREATEST(4, LENGTH(NEW.fact_id::text)), '0');
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trigger_generate_facture_number
    BEFORE INSERT ON fandrio_app.factures
    FOR EACH ROW EXECUTE FUNCTION fandrio_app.generate_facture_number();


-- =============================================================================
-- TRIGGER: MISE À JOUR DES PLACES DISPONIBLES LORS DES RÉSERVATIONS
-- =============================================================================

CREATE OR REPLACE FUNCTION fandrio_app.update_places_voyage()
RETURNS TRIGGER AS $$
DECLARE
    statuts_actifs INTEGER[] := ARRAY[1, 2, 3]; -- 1: en attente (lock sièges), 2: confirmée, 3: paiement à vérifier
    old_actif BOOLEAN;
    new_actif BOOLEAN;
BEGIN
    -- INSERT : compter uniquement si statut actif
    IF TG_OP = 'INSERT' THEN
        IF NEW.res_statut = ANY(statuts_actifs) THEN
            UPDATE fandrio_app.voyages
            SET places_reservees = places_reservees + NEW.nb_voyageurs
            WHERE voyage_id = NEW.voyage_id;
        END IF;
        RETURN NEW;

    -- UPDATE : gérer transitions de statut, changements de nb_voyageurs, transferts
    ELSIF TG_OP = 'UPDATE' THEN
        old_actif := OLD.res_statut = ANY(statuts_actifs);
        new_actif := NEW.res_statut = ANY(statuts_actifs);

        -- Transfert vers un autre voyage
        IF OLD.voyage_id != NEW.voyage_id THEN
            IF old_actif THEN
                UPDATE fandrio_app.voyages
                SET places_reservees = GREATEST(0, places_reservees - OLD.nb_voyageurs)
                WHERE voyage_id = OLD.voyage_id;
            END IF;
            IF new_actif THEN
                UPDATE fandrio_app.voyages
                SET places_reservees = places_reservees + NEW.nb_voyageurs
                WHERE voyage_id = NEW.voyage_id;
            END IF;
            RETURN NEW;
        END IF;

        -- Même voyage
        IF old_actif AND NOT new_actif THEN
            UPDATE fandrio_app.voyages
            SET places_reservees = GREATEST(0, places_reservees - OLD.nb_voyageurs)
            WHERE voyage_id = NEW.voyage_id;
        ELSIF NOT old_actif AND new_actif THEN
            UPDATE fandrio_app.voyages
            SET places_reservees = places_reservees + NEW.nb_voyageurs
            WHERE voyage_id = NEW.voyage_id;
        ELSIF old_actif AND new_actif AND OLD.nb_voyageurs != NEW.nb_voyageurs THEN
            UPDATE fandrio_app.voyages
            SET places_reservees = GREATEST(0, places_reservees + (NEW.nb_voyageurs - OLD.nb_voyageurs))
            WHERE voyage_id = NEW.voyage_id;
        END IF;
        RETURN NEW;

    -- DELETE : décrémenter uniquement si la réservation était active
    ELSIF TG_OP = 'DELETE' THEN
        IF OLD.res_statut = ANY(statuts_actifs) THEN
            UPDATE fandrio_app.voyages
            SET places_reservees = GREATEST(0, places_reservees - OLD.nb_voyageurs)
            WHERE voyage_id = OLD.voyage_id;
        END IF;
        RETURN OLD;
    END IF;
    RETURN NULL;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trigger_update_places_voyage
    AFTER INSERT OR UPDATE OR DELETE ON fandrio_app.reservations
    FOR EACH ROW EXECUTE FUNCTION fandrio_app.update_places_voyage();


-- =============================================================================
-- VUES UTILES POUR L'APPLICATION
-- =============================================================================

-- Vue des voyages avec informations complètes
CREATE VIEW fandrio_app.v_voyages_complets AS
SELECT
    v.voyage_id,
    v.voyage_date,
    v.voyage_heure_depart,
    v.voyage_type,
    v.voyage_is_active,
    v.places_disponibles,
    v.places_reservees,
    (v.places_disponibles - v.places_reservees) AS places_libres,
    t.traj_nom,
    t.traj_tarif,
    t.traj_km,
    t.traj_duree,
    pd.pro_nom AS province_depart,
    pa.pro_nom AS province_arrivee,
    c.comp_nom,
    c.comp_logo,
    vo.voit_matricule,
    vo.voit_places,
    ch.chauff_nom,
    ch.chauff_prenom
FROM fandrio_app.voyages v
JOIN fandrio_app.trajets t ON v.traj_id = t.traj_id
JOIN fandrio_app.provinces pd ON t.pro_depart = pd.pro_id
JOIN fandrio_app.provinces pa ON t.pro_arrivee = pa.pro_id
JOIN fandrio_app.compagnies c ON t.comp_id = c.comp_id
JOIN fandrio_app.voitures vo ON v.voit_id = vo.voit_id
LEFT JOIN fandrio_app.chauffeurs ch ON vo.chauff_id = ch.chauff_id
WHERE v.voyage_statut = 1 AND c.comp_statut = 1;

-- Vue des réservations avec détails
CREATE VIEW fandrio_app.v_reservations_details AS
SELECT
    r.res_id,
    r.res_numero,
    r.res_date,
    r.res_statut,
    r.nb_voyageurs,
    r.montant_total,
    r.montant_avance,
    r.montant_restant,
    u.util_nom,
    u.util_prenom,
    u.util_email,
    u.util_phone,
    v.voyage_date,
    v.voyage_heure_depart,
    t.traj_nom,
    c.comp_nom,
    tp.type_paie_nom
FROM fandrio_app.reservations r
JOIN fandrio_app.utilisateurs u ON r.util_id = u.util_id
JOIN fandrio_app.voyages v ON r.voyage_id = v.voyage_id
JOIN fandrio_app.trajets t ON v.traj_id = t.traj_id
JOIN fandrio_app.compagnies c ON t.comp_id = c.comp_id
JOIN fandrio_app.types_paiement tp ON r.type_paie_id = tp.type_paie_id;


-- =============================================================================
-- DONNÉES INITIALES
-- =============================================================================

-- Provinces de Madagascar (avec coordonnées GPS)
INSERT INTO fandrio_app.provinces (pro_nom, pro_orientation, pro_latitude, pro_longitude) VALUES
('Antananarivo', 'Centre', -18.9137000, 47.5361000),
('Fianarantsoa', 'Sud', -21.4426000, 47.0857000),
('Toamasina', 'Est', -18.1443000, 49.3958000),
('Mahajanga', 'Ouest', -15.7167000, 46.3167000),
('Toliara', 'Sud', -23.3516000, 43.6855000),
('Antsiranana', 'Nord', -12.2795000, 49.2913000),
('Antsirabe', 'Centre', -19.8659000, 47.0333000);

-- Types de paiement par défaut
INSERT INTO fandrio_app.types_paiement (type_paie_nom, type_paie_type) VALUES
('Orange Money', 1),
('MVola', 1),
('Airtel Money', 1),
('Cash', 2);

-- Une ligne par opérateur mobile money, en manuel (aucun changement de comportement)
INSERT INTO fandrio_app.passerelles_paiement (type_paie_id, pp_pilote, pp_actif)
SELECT tp.type_paie_id, 'manuel', FALSE
FROM fandrio_app.types_paiement tp
WHERE tp.type_paie_type = 1
  AND NOT EXISTS (SELECT 1 FROM fandrio_app.passerelles_paiement p WHERE p.type_paie_id = tp.type_paie_id);

-- Utilisateur administrateur par défaut
INSERT INTO fandrio_app.utilisateurs (util_nom, util_prenom, util_email, util_phone, util_role, util_password) VALUES
('Admin', 'System', 'admin@fandrio.mg', '+261340000000', 3, '$2y$12$rNwKb.KvoP/4N20XBQ4TzO2yZn1WD/zAcagiiJDmSJTgW3MxUrk1q');


-- =============================================================================
-- FIN DU SCRIPT - FANDRIO SQL v1.0
-- =============================================================================
