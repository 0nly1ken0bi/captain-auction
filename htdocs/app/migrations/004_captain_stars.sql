-- The players a captain starred on their player list before the start (JSON array of player names).
-- Only that captain ever gets it back; the live drawer lists just these players.

ALTER TABLE ca_captains
  ADD COLUMN stars_json TEXT NULL;
