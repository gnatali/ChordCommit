-- Migration 015 : « Rester connecté », délai de grâce à la rotation.
-- L'empreinte du validateur précédent reste acceptée quelques secondes :
-- réponse perdue ou deux onglets rouverts ensemble ne sont pas un vol.
ALTER TABLE partitions_remember_tokens
  ADD COLUMN previous_validator_hash VARCHAR(64) NULL,
  ADD COLUMN rotated_at DATETIME NULL;
