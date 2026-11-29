-- =============================================================================
-- DEMANDES « DEVENIR PARTENAIRE » ENVOYÉES DEPUIS LE SITE PUBLIC
-- Suivies par l'admin système dans le back-office. Notification 19 : nouvelle demande.
-- Idempotent : peut être rejoué sans risque.
-- =============================================================================

CREATE TABLE IF NOT EXISTS fandrio_app.demandes_partenaires (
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
CREATE INDEX IF NOT EXISTS idx_demandes_partenaires_statut ON fandrio_app.demandes_partenaires(dp_statut, created_at DESC);
COMMENT ON TABLE fandrio_app.demandes_partenaires IS 'Demandes de partenariat envoyées par les compagnies depuis le site public';

-- Notification 19 : nouvelle demande de partenariat (admin système)
DO $$
DECLARE
    v_constraint_name TEXT;
BEGIN
    SELECT conname INTO v_constraint_name
    FROM pg_constraint
    WHERE conrelid = 'fandrio_app.notifications'::regclass
      AND contype = 'c'
      AND pg_get_constraintdef(oid) ILIKE '%notif_type%';
    IF v_constraint_name IS NOT NULL THEN
        EXECUTE format('ALTER TABLE fandrio_app.notifications DROP CONSTRAINT %I', v_constraint_name);
    END IF;

    ALTER TABLE fandrio_app.notifications
        ADD CONSTRAINT notifications_notif_type_check
        CHECK (notif_type IN (1, 2, 3, 4, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19));
END $$;
