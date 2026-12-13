-- =============================================================================
-- Voyageurs : la CIN n'est plus unique.
--
-- Une ligne « voyageur » est créée à chaque réservation (photo des informations
-- saisies) : une même personne qui voyage plusieurs fois a donc plusieurs lignes
-- avec la même CIN. L'unicité bloquait toute 2e réservation avec la même CIN
-- (erreur 23505 voyageurs_voya_cin_key). Un index simple garde les recherches rapides.
-- Idempotent.
-- =============================================================================

ALTER TABLE fandrio_app.voyageurs DROP CONSTRAINT IF EXISTS voyageurs_voya_cin_key;
CREATE INDEX IF NOT EXISTS idx_voyageurs_cin ON fandrio_app.voyageurs (voya_cin) WHERE voya_cin IS NOT NULL;
