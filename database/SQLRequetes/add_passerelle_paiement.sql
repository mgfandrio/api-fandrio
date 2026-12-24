-- =============================================================================
-- PASSERELLE DE PAIEMENT MOBILE MONEY (préparation des API des opérateurs)
--
-- Cible : l'argent du client arrive sur le compte marchand de FANDRIO chez
-- l'opérateur choisi (MVola, Orange Money, Airtel Money), FANDRIO garde sa
-- commission de 5 % et reverse le reste au numéro de la compagnie CHEZ LE MÊME
-- OPÉRATEUR. Le client choisit toujours parmi les modes de paiement de la compagnie.
--
-- 1. passerelles_paiement : un réglage par opérateur (pilote, mode, compte marchand).
--    Pilote « manuel » par défaut = fonctionnement actuel (référence vérifiée
--    par la compagnie) : rien ne change tant qu'un opérateur n'est pas activé.
-- 2. transactions_paiement : chaque demande de paiement envoyée à un opérateur.
-- 3. reversements_compagnie : chaque envoi de FANDRIO vers la compagnie.
-- 4. compagnie_paiements : vérification du numéro de reversement (titulaire).
-- 5. reservations : commission prélevée au paiement (exclue des tranches à verser).
-- Idempotent. Aucune clé secrète en base : elles restent dans le .env du serveur.
-- =============================================================================

BEGIN;

-- 1. RÉGLAGE PAR OPÉRATEUR -----------------------------------------------------
CREATE TABLE IF NOT EXISTS fandrio_app.passerelles_paiement (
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

-- Une ligne par opérateur mobile money, en manuel (aucun changement de comportement)
INSERT INTO fandrio_app.passerelles_paiement (type_paie_id, pp_pilote, pp_actif)
SELECT tp.type_paie_id, 'manuel', FALSE
FROM fandrio_app.types_paiement tp
WHERE tp.type_paie_type = 1
  AND NOT EXISTS (SELECT 1 FROM fandrio_app.passerelles_paiement p WHERE p.type_paie_id = tp.type_paie_id);

-- 2. TRANSACTIONS (paiements client → FANDRIO) -------------------------------------
CREATE TABLE IF NOT EXISTS fandrio_app.transactions_paiement (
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
CREATE INDEX IF NOT EXISTS idx_transactions_res ON fandrio_app.transactions_paiement (res_id);
CREATE INDEX IF NOT EXISTS idx_transactions_comp ON fandrio_app.transactions_paiement (comp_id, created_at);
CREATE INDEX IF NOT EXISTS idx_transactions_attente ON fandrio_app.transactions_paiement (tp_expire_le) WHERE tp_statut = 'en_attente';
CREATE UNIQUE INDEX IF NOT EXISTS idx_transactions_ref_operateur
    ON fandrio_app.transactions_paiement (type_paie_id, tp_reference_operateur) WHERE tp_reference_operateur IS NOT NULL;
COMMENT ON TABLE fandrio_app.transactions_paiement IS 'Paiements des clients encaissés par FANDRIO via l''API d''un opérateur (ou en simulation)';

-- 3. REVERSEMENTS (FANDRIO → compagnie, même opérateur) -----------------------------
CREATE TABLE IF NOT EXISTS fandrio_app.reversements_compagnie (
    rv_id SERIAL PRIMARY KEY,
    tp_id INTEGER NOT NULL UNIQUE REFERENCES fandrio_app.transactions_paiement(tp_id) ON DELETE CASCADE,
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
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_reversements_a_faire ON fandrio_app.reversements_compagnie (rv_prochaine_tentative) WHERE rv_statut IN ('a_envoyer', 'echoue');
CREATE INDEX IF NOT EXISTS idx_reversements_comp ON fandrio_app.reversements_compagnie (comp_id, created_at);
COMMENT ON TABLE fandrio_app.reversements_compagnie IS 'Envois de FANDRIO vers la compagnie : montant payé moins la commission, chez le même opérateur';

-- 4. NUMÉROS DE REVERSEMENT VÉRIFIÉS -------------------------------------------------
ALTER TABLE fandrio_app.compagnie_paiements
    ADD COLUMN IF NOT EXISTS comp_paie_verifie_le TIMESTAMP NULL,
    ADD COLUMN IF NOT EXISTS comp_paie_verifie_par INTEGER NULL REFERENCES fandrio_app.utilisateurs(util_id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS comp_paie_titulaire_operateur VARCHAR(100) NULL;
COMMENT ON COLUMN fandrio_app.compagnie_paiements.comp_paie_verifie_le IS 'Numéro confirmé (titulaire vérifié) : obligatoire pour recevoir des reversements automatiques';

-- 5. COMMISSION PRÉLEVÉE AU PAIEMENT --------------------------------------------------
ALTER TABLE fandrio_app.reservations
    ADD COLUMN IF NOT EXISTS res_commission_prelevee BOOLEAN NOT NULL DEFAULT FALSE;
COMMENT ON COLUMN fandrio_app.reservations.res_commission_prelevee IS 'TRUE : payé par l''API, FANDRIO a déjà gardé sa commission (pas de tranche à verser)';

-- 6. NOTIFICATION 26 : passerelle à traiter par FANDRIO (paiement à rembourser, reversement bloqué)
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
        CHECK (notif_type IN (1, 2, 3, 4, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26));
END $$;

COMMIT;
