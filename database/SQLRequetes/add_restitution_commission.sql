-- =============================================================================
-- RESTITUTION DE LA COMMISSION (voyage annulé par la compagnie, paiement direct)
--
-- Décision du 24/12/2026 : quand la compagnie annule un voyage payé par le
-- paiement direct, elle rembourse tout le client, puis FANDRIO lui rend sa
-- commission (déjà gardée au paiement) sur son numéro du même opérateur,
-- dès que le remboursement est déclaré. Pas de voyage, pas de commission.
--
-- reversements_compagnie distingue maintenant :
--   part       : la part de la compagnie sur le billet (envoyée au paiement)
--   commission : la commission rendue par FANDRIO après une annulation
-- Idempotent.
-- =============================================================================

BEGIN;

ALTER TABLE fandrio_app.reversements_compagnie
    ADD COLUMN IF NOT EXISTS rv_type VARCHAR(12) NOT NULL DEFAULT 'part';

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'reversements_compagnie_rv_type_check') THEN
        ALTER TABLE fandrio_app.reversements_compagnie
            ADD CONSTRAINT reversements_compagnie_rv_type_check CHECK (rv_type IN ('part', 'commission'));
    END IF;
    -- Un reversement de chaque type au plus par paiement
    IF EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'reversements_compagnie_tp_id_key') THEN
        ALTER TABLE fandrio_app.reversements_compagnie DROP CONSTRAINT reversements_compagnie_tp_id_key;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'reversements_compagnie_tp_type_key') THEN
        ALTER TABLE fandrio_app.reversements_compagnie
            ADD CONSTRAINT reversements_compagnie_tp_type_key UNIQUE (tp_id, rv_type);
    END IF;
END $$;

COMMENT ON COLUMN fandrio_app.reversements_compagnie.rv_type IS 'part : part de la compagnie sur le billet ; commission : commission rendue par FANDRIO (voyage annulé par la compagnie)';

COMMIT;
