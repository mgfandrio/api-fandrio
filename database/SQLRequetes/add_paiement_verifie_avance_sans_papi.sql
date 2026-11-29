-- =============================================================================
-- PAIEMENT VÉRIFIÉ PAR LA COMPAGNIE, AVANCE 50 %, REMBOURSEMENT CONFIRMÉ PAR LE
-- CLIENT, PART FIXE DE LA COMPAGNIE PAR VOYAGE, SUPPRESSION DE PAPI
--
-- 1. Réservations
--    - Statut 3 « paiement à vérifier » : le client a envoyé sa référence mobile
--      money, la compagnie compare avec son téléphone. Les sièges restent pris.
--    - Statut 7 « paiement refusé » : la compagnie n'a pas trouvé le paiement,
--      les sièges sont libérés.
--    - res_part_payee : 100 (tout payé) ou 50 (moitié en ligne, reste au guichet).
--    - Reste à payer réglé au guichet : qui et quand.
--    - Remboursement (voyage annulé par la compagnie uniquement) :
--      1 à rembourser, 2 remboursé (le client doit confirmer), 3 refusé (ancien),
--      4 reçu (confirmé par le client). « Pas reçu » → retour à 1, compteur.
-- 2. paiements : chaque encaissement (avance, solde au guichet) avec qui l'a encaissé :
--    la caisse du soir compte l'argent réellement reçu.
-- 3. voyageurs : nom OU prénom suffit.
-- 4. Voitures de particuliers : la compagnie prend un pourcentage par siège vendu
--    OU un montant fixe par voyage.
-- 5. Commission FANDRIO : la compagnie déclare son versement mobile money (référence),
--    l'admin système le confirme ou le refuse. Comptes FANDRIO pour recevoir.
-- 6. PAPI supprimé : colonnes compagnies et collectes.
-- 7. Notifications 20 à 25.
-- Idempotent.
-- =============================================================================

BEGIN;

-- 1. RÉSERVATIONS -------------------------------------------------------------
ALTER TABLE fandrio_app.reservations DROP CONSTRAINT IF EXISTS reservations_res_statut_check;
ALTER TABLE fandrio_app.reservations
    ADD CONSTRAINT reservations_res_statut_check CHECK (res_statut IN (1, 2, 3, 4, 5, 6, 7));

ALTER TABLE fandrio_app.reservations
    ADD COLUMN IF NOT EXISTS res_part_payee SMALLINT NOT NULL DEFAULT 100,
    ADD COLUMN IF NOT EXISTS res_paiement_soumis_le TIMESTAMP NULL,
    ADD COLUMN IF NOT EXISTS res_paiement_verifie_le TIMESTAMP NULL,
    ADD COLUMN IF NOT EXISTS res_paiement_verifie_par INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS res_paiement_refus_motif VARCHAR(300) NULL,
    ADD COLUMN IF NOT EXISTS res_paiement_relances SMALLINT NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS res_paiement_relance_le TIMESTAMP NULL,
    ADD COLUMN IF NOT EXISTS res_reste_regle_le TIMESTAMP NULL,
    ADD COLUMN IF NOT EXISTS res_reste_regle_par INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS res_remb_par INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS res_remb_confirme_le TIMESTAMP NULL,
    ADD COLUMN IF NOT EXISTS res_remb_contestations SMALLINT NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS res_remb_relance_le TIMESTAMP NULL;

ALTER TABLE fandrio_app.reservations DROP CONSTRAINT IF EXISTS reservations_res_part_payee_check;
ALTER TABLE fandrio_app.reservations
    ADD CONSTRAINT reservations_res_part_payee_check CHECK (res_part_payee IN (50, 100));

-- Statut du remboursement : ajout de 4 (reçu, confirmé par le client)
DO $$
DECLARE c TEXT;
BEGIN
    FOR c IN SELECT conname FROM pg_constraint
             WHERE conrelid = 'fandrio_app.reservations'::regclass AND contype = 'c'
               AND pg_get_constraintdef(oid) ILIKE '%res_remb_statut%' LOOP
        EXECUTE format('ALTER TABLE fandrio_app.reservations DROP CONSTRAINT %I', c);
    END LOOP;
    ALTER TABLE fandrio_app.reservations
        ADD CONSTRAINT reservations_res_remb_statut_check CHECK (res_remb_statut IN (0, 1, 2, 3, 4));
END $$;

-- Une référence de paiement ne sert qu'une fois, sauf si le paiement a été refusé
-- (le client peut la renvoyer si la compagnie s'est trompée) ou la réservation abandonnée.
DROP INDEX IF EXISTS fandrio_app.idx_reservations_numero_paiement_unique;
CREATE UNIQUE INDEX idx_reservations_numero_paiement_unique
    ON fandrio_app.reservations (numero_paiement)
    WHERE numero_paiement IS NOT NULL
      AND numero_paiement != 'N/A'
      AND numero_paiement != ''
      AND res_statut IN (2, 3, 4, 6);

CREATE INDEX IF NOT EXISTS idx_reservations_a_verifier ON fandrio_app.reservations (voyage_id) WHERE res_statut = 3;
CREATE INDEX IF NOT EXISTS idx_reservations_reste ON fandrio_app.reservations (voyage_id) WHERE montant_restant > 0;

COMMENT ON COLUMN fandrio_app.reservations.res_statut IS '1 en attente de paiement, 2 confirmée (paiement vérifié), 3 paiement à vérifier par la compagnie, 4 annulée, 5 abandonnée, 6 annulée par le client (non remboursée), 7 paiement refusé par la compagnie';
COMMENT ON COLUMN fandrio_app.reservations.res_part_payee IS 'Part payée à la réservation : 100 (tout) ou 50 (moitié, le reste au guichet le jour du voyage)';
COMMENT ON COLUMN fandrio_app.reservations.res_remb_statut IS '0 sans objet, 1 à rembourser, 2 remboursé (le client doit confirmer), 3 refusé (ancien), 4 reçu (confirmé par le client)';
COMMENT ON COLUMN fandrio_app.reservations.res_remb_contestations IS 'Nombre de fois où le client a répondu « je n''ai rien reçu »';

-- Places occupées : 1 en attente, 2 confirmée, 3 paiement à vérifier
CREATE OR REPLACE FUNCTION fandrio_app.update_places_voyage()
RETURNS TRIGGER AS $$
DECLARE
    statuts_actifs INTEGER[] := ARRAY[1, 2, 3]; -- 1: en attente, 2: confirmée, 3: paiement à vérifier
    old_actif BOOLEAN;
    new_actif BOOLEAN;
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NEW.res_statut = ANY(statuts_actifs) THEN
            UPDATE fandrio_app.voyages
            SET places_reservees = places_reservees + NEW.nb_voyageurs
            WHERE voyage_id = NEW.voyage_id;
        END IF;
        RETURN NEW;

    ELSIF TG_OP = 'UPDATE' THEN
        old_actif := OLD.res_statut = ANY(statuts_actifs);
        new_actif := NEW.res_statut = ANY(statuts_actifs);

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

-- 2. ENCAISSEMENTS ------------------------------------------------------------
ALTER TABLE fandrio_app.paiements
    ADD COLUMN IF NOT EXISTS paie_encaisse_par INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS comp_id INTEGER NULL REFERENCES fandrio_app.compagnies(comp_id) ON DELETE CASCADE;
CREATE INDEX IF NOT EXISTS idx_paiements_caisse ON fandrio_app.paiements (comp_id, paie_encaisse_par, paie_date);
CREATE INDEX IF NOT EXISTS idx_paiements_res ON fandrio_app.paiements (res_id);
COMMENT ON COLUMN fandrio_app.paiements.paie_encaisse_par IS 'Admin compagnie qui a reçu l''argent au guichet (NULL : paiement mobile money en ligne)';

-- Ventes au guichet passées : une ligne d'encaissement chacune (caisse inchangée)
INSERT INTO fandrio_app.paiements (res_id, paie_montant, paie_type, paie_statut, paie_reference, paie_date, type_paie_id, paie_encaisse_par, comp_id, paie_commentaire)
SELECT r.res_id, r.montant_total, 1, 2, r.res_numero, r.created_at, r.type_paie_id, r.util_id, t.comp_id, 'Vente au guichet (reprise)'
FROM fandrio_app.reservations r
JOIN fandrio_app.voyages v ON v.voyage_id = r.voyage_id
JOIN fandrio_app.trajets t ON t.traj_id = v.traj_id
WHERE r.res_canal = 2 AND r.type_paie_id IS NOT NULL AND r.montant_total > 0
  AND NOT EXISTS (SELECT 1 FROM fandrio_app.paiements p WHERE p.res_id = r.res_id);

-- Billets en ligne confirmés avant ce changement : payés en entier
UPDATE fandrio_app.reservations
SET montant_avance = montant_total, montant_restant = 0
WHERE res_canal = 1 AND res_statut IN (2, 6) AND montant_avance = 0;

-- 3. VOYAGEURS : nom OU prénom ------------------------------------------------
ALTER TABLE fandrio_app.voyageurs ALTER COLUMN voya_nom DROP NOT NULL;
ALTER TABLE fandrio_app.voyageurs ALTER COLUMN voya_prenom DROP NOT NULL;
ALTER TABLE fandrio_app.voyageurs DROP CONSTRAINT IF EXISTS voyageurs_nom_ou_prenom_check;
ALTER TABLE fandrio_app.voyageurs ADD CONSTRAINT voyageurs_nom_ou_prenom_check
    CHECK (COALESCE(btrim(voya_nom), '') <> '' OR COALESCE(btrim(voya_prenom), '') <> '');

-- 4. PART DE LA COMPAGNIE SUR LES VOITURES DE PARTICULIERS --------------------
ALTER TABLE fandrio_app.voitures
    ADD COLUMN IF NOT EXISTS voit_mode_part SMALLINT NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS voit_montant_compagnie DECIMAL(12,2) NULL;
ALTER TABLE fandrio_app.voitures DROP CONSTRAINT IF EXISTS voitures_mode_part_check;
ALTER TABLE fandrio_app.voitures ADD CONSTRAINT voitures_mode_part_check CHECK (voit_mode_part IN (1, 2));
ALTER TABLE fandrio_app.voitures DROP CONSTRAINT IF EXISTS voitures_montant_compagnie_check;
ALTER TABLE fandrio_app.voitures ADD CONSTRAINT voitures_montant_compagnie_check
    CHECK (voit_montant_compagnie IS NULL OR voit_montant_compagnie >= 0);
ALTER TABLE fandrio_app.voitures DROP CONSTRAINT IF EXISTS voitures_particulier_taux_check;
ALTER TABLE fandrio_app.voitures ADD CONSTRAINT voitures_particulier_taux_check
    CHECK (voit_proprietaire = 1
        OR (voit_mode_part = 1 AND voit_taux_compagnie IS NOT NULL)
        OR (voit_mode_part = 2 AND voit_montant_compagnie IS NOT NULL));
COMMENT ON COLUMN fandrio_app.voitures.voit_mode_part IS 'Voiture de particulier : 1 la compagnie prend un pourcentage par siège vendu, 2 un montant fixe par voyage';
COMMENT ON COLUMN fandrio_app.voitures.voit_montant_compagnie IS 'Montant fixe pris par la compagnie sur chaque voyage (mode 2) ; le reste revient à la voiture et au chauffeur';

ALTER TABLE fandrio_app.versements
    ADD COLUMN IF NOT EXISTS mode_part SMALLINT NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS montant_fixe_compagnie DECIMAL(12,2) NULL;
ALTER TABLE fandrio_app.versements ALTER COLUMN taux_compagnie DROP NOT NULL;
COMMENT ON COLUMN fandrio_app.versements.mode_part IS '1 pourcentage par siège (taux_compagnie), 2 montant fixe par voyage (montant_fixe_compagnie)';

-- 5. COMMISSION : DÉCLARATION DU VERSEMENT -------------------------------------
CREATE TABLE IF NOT EXISTS fandrio_app.plateforme_comptes (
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

ALTER TABLE fandrio_app.collectes
    ADD COLUMN IF NOT EXISTS coll_reference VARCHAR(60) NULL,
    ADD COLUMN IF NOT EXISTS coll_type_paie_id INTEGER NULL REFERENCES fandrio_app.types_paiement(type_paie_id),
    ADD COLUMN IF NOT EXISTS coll_declaree_le TIMESTAMP NULL,
    ADD COLUMN IF NOT EXISTS coll_refus_motif VARCHAR(300) NULL;
COMMENT ON COLUMN fandrio_app.collectes.coll_statut IS '1 à verser, 2 versée (confirmée par FANDRIO), 3 versement déclaré par la compagnie, à vérifier';
COMMENT ON COLUMN fandrio_app.collectes.coll_reference IS 'Référence mobile money saisie par la compagnie';
COMMENT ON COLUMN fandrio_app.collectes.coll_initie_par IS 'Admin compagnie qui a déclaré le versement';

-- coll_mode : manuel (confirmé directement par FANDRIO) ou mobile_money (déclaré par la compagnie)
ALTER TABLE fandrio_app.collectes DROP CONSTRAINT IF EXISTS collectes_coll_mode_check;
UPDATE fandrio_app.collectes SET coll_mode = 'mobile_money' WHERE coll_mode = 'papi';
ALTER TABLE fandrio_app.collectes ADD CONSTRAINT collectes_coll_mode_check CHECK (coll_mode IN ('manuel', 'mobile_money'));

-- 6. SUPPRESSION DE PAPI -------------------------------------------------------
ALTER TABLE fandrio_app.collectes DROP COLUMN IF EXISTS coll_papi_transaction_id;
ALTER TABLE fandrio_app.collectes DROP COLUMN IF EXISTS coll_papi_url;
ALTER TABLE fandrio_app.compagnies DROP COLUMN IF EXISTS comp_papi_api_key;
ALTER TABLE fandrio_app.compagnies DROP COLUMN IF EXISTS comp_papi_webhook_secret;
ALTER TABLE fandrio_app.compagnies DROP COLUMN IF EXISTS comp_papi_actif;
ALTER TABLE fandrio_app.compagnies DROP CONSTRAINT IF EXISTS chk_mode_versement;
ALTER TABLE fandrio_app.compagnies DROP COLUMN IF EXISTS comm_mode_versement;

-- 7. NOTIFICATIONS -------------------------------------------------------------
DO $$
DECLARE c TEXT;
BEGIN
    FOR c IN SELECT conname FROM pg_constraint
             WHERE conrelid = 'fandrio_app.notifications'::regclass AND contype = 'c'
               AND pg_get_constraintdef(oid) ILIKE '%notif_type%' LOOP
        EXECUTE format('ALTER TABLE fandrio_app.notifications DROP CONSTRAINT %I', c);
    END LOOP;
    ALTER TABLE fandrio_app.notifications
        ADD CONSTRAINT notifications_notif_type_check
        CHECK (notif_type IN (1, 2, 3, 4, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25));
END $$;

COMMIT;
