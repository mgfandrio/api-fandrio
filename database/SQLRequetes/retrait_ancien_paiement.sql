-- =============================================================================
-- Paiement par le compte marchand FANDRIO seulement (décision du 25/12/2026)
-- =============================================================================
-- L'ancien paiement est retiré : le client n'envoie plus l'argent au numéro de la
-- compagnie (référence vérifiée par la compagnie, statuts 3 et 7), et les compagnies
-- ne versent plus de commission après N voyages (collectes, comptes FANDRIO,
-- suspension pour commission impayée). FANDRIO garde ses 5 % au moment du paiement.
--
-- À lancer après une sauvegarde de la base. Idempotent (IF EXISTS).
-- =============================================================================
BEGIN;

SET search_path TO fandrio_app;

-- 1. Réservations encore « paiement à vérifier » (3) ou « refusé » (7) : abandonnées,
--    sièges libérés (le trigger recompte les places).
UPDATE fandrio_app.sieges_reserves SET siege_statut = 2, expire_lock = NULL
 WHERE res_id IN (SELECT res_id FROM fandrio_app.reservations WHERE res_statut IN (3, 7));
UPDATE fandrio_app.reservations SET res_statut = 5, date_limite_paiement = NULL WHERE res_statut IN (3, 7);

-- 2. Statuts de réservation : plus de 3 ni de 7
ALTER TABLE fandrio_app.reservations DROP CONSTRAINT IF EXISTS reservations_res_statut_check;
ALTER TABLE fandrio_app.reservations ADD CONSTRAINT reservations_res_statut_check CHECK (res_statut IN (1, 2, 4, 5, 6));
DROP INDEX IF EXISTS fandrio_app.idx_reservations_a_verifier;
DROP INDEX IF EXISTS fandrio_app.idx_reservations_numero_paiement_unique;
CREATE UNIQUE INDEX idx_reservations_numero_paiement_unique
    ON fandrio_app.reservations (numero_paiement)
    WHERE numero_paiement IS NOT NULL
      AND numero_paiement != 'N/A'
      AND numero_paiement != ''
      AND res_statut IN (2, 4, 6);

-- 3. Places : seules les réservations 1 (en attente de paiement) et 2 (payées) comptent
CREATE OR REPLACE FUNCTION fandrio_app.update_places_voyage()
RETURNS TRIGGER AS $$
DECLARE
    statuts_actifs INTEGER[] := ARRAY[1, 2]; -- 1: en attente de paiement (lock sièges), 2: confirmée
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

-- 4. Collectes, commissions, comptes FANDRIO : supprimés
ALTER TABLE fandrio_app.reservations DROP COLUMN IF EXISTS coll_id;
ALTER TABLE fandrio_app.voyages DROP COLUMN IF EXISTS coll_id;
DROP TABLE IF EXISTS fandrio_app.collecte_journal;
DROP TABLE IF EXISTS fandrio_app.plateforme_comptes;
DROP TABLE IF EXISTS fandrio_app.collectes;
DROP TABLE IF EXISTS fandrio_app.commissions;

ALTER TABLE fandrio_app.reservations DROP COLUMN IF EXISTS res_commission;
ALTER TABLE fandrio_app.reservations DROP COLUMN IF EXISTS res_commission_taux;
ALTER TABLE fandrio_app.reservations DROP COLUMN IF EXISTS res_paiement_verifie_par;
ALTER TABLE fandrio_app.reservations DROP COLUMN IF EXISTS res_paiement_refus_motif;
ALTER TABLE fandrio_app.reservations DROP COLUMN IF EXISTS res_paiement_relances;
ALTER TABLE fandrio_app.reservations DROP COLUMN IF EXISTS res_paiement_relance_le;
COMMENT ON COLUMN fandrio_app.reservations.res_commission_prelevee IS 'TRUE : payé sur le compte marchand FANDRIO, qui a gardé sa commission de 5 %';

ALTER TABLE fandrio_app.compagnies DROP CONSTRAINT IF EXISTS chk_seuil_voyages;
ALTER TABLE fandrio_app.compagnies DROP COLUMN IF EXISTS comm_seuil_voyages;
ALTER TABLE fandrio_app.compagnies DROP COLUMN IF EXISTS comm_actif;
ALTER TABLE fandrio_app.compagnies DROP COLUMN IF EXISTS comp_suspendu_commission;

-- 5. Notifications de l'ancien paiement (8, 20, 21, 24, 25)
DELETE FROM fandrio_app.notifications WHERE notif_type IN (8, 20, 21, 24, 25);
ALTER TABLE fandrio_app.notifications DROP CONSTRAINT IF EXISTS notifications_notif_type_check;
ALTER TABLE fandrio_app.notifications ADD CONSTRAINT notifications_notif_type_check
    CHECK (notif_type IN (1, 2, 3, 4, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 22, 23, 26));

-- 6. Passerelle : plus de pilote « manuel ». En préproduction, tous les opérateurs
--    passent en simulation (aucun argent réel tant qu'une API n'est pas branchée).
UPDATE fandrio_app.passerelles_paiement SET pp_pilote = 'simulation', pp_actif = TRUE WHERE pp_pilote = 'manuel';
ALTER TABLE fandrio_app.passerelles_paiement DROP CONSTRAINT IF EXISTS passerelles_paiement_pp_pilote_check;
ALTER TABLE fandrio_app.passerelles_paiement ALTER COLUMN pp_pilote SET DEFAULT 'simulation';
ALTER TABLE fandrio_app.passerelles_paiement ADD CONSTRAINT passerelles_paiement_pp_pilote_check CHECK (pp_pilote IN ('simulation', 'api'));

COMMIT;
