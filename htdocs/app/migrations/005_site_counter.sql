-- All-time count of auctions that were started, shown on the home page. Auctions delete themselves
-- after 30/90 days, so counting rows would make the total shrink. This single row only ever goes up.
-- It starts from the auctions already started when this migration runs.

CREATE TABLE IF NOT EXISTS ca_counter (
  id            TINYINT NOT NULL PRIMARY KEY,
  auctions_run  BIGINT  NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO ca_counter (id, auctions_run)
  SELECT 1, COUNT(*) FROM ca_auctions WHERE status <> 'setup';
