-- Captain Auction schema. Every table is prefixed ca_ so it can share a database with other apps.
-- Times are Unix milliseconds (BIGINT) taken from the server clock.

CREATE TABLE IF NOT EXISTS ca_auctions (
  id                  CHAR(10)     NOT NULL PRIMARY KEY,
  title               VARCHAR(120) NOT NULL,
  org_key_hash        CHAR(64)     NOT NULL,
  status              VARCHAR(12)  NOT NULL DEFAULT 'setup',
  mode                VARCHAR(8)   NOT NULL DEFAULT 'live',
  settings            TEXT         NOT NULL,
  columns_json        TEXT         NOT NULL,
  round_no            INT          NOT NULL DEFAULT 1,
  round_sales         INT          NOT NULL DEFAULT 0,
  lot_count           INT          NOT NULL DEFAULT 0,
  current_lot_id      INT          NULL,
  next_lot_at         BIGINT       NULL,
  paused_remaining_ms INT          NULL,
  version             INT          NOT NULL DEFAULT 1,
  created_at          BIGINT       NOT NULL,
  started_at          BIGINT       NULL,
  finished_at         BIGINT       NULL,
  updated_at          BIGINT       NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ca_captains (
  id          INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
  auction_id  CHAR(10)     NOT NULL,
  name        VARCHAR(60)  NOT NULL,
  team_name   VARCHAR(60)  NOT NULL,
  access_key  CHAR(32)     NOT NULL,
  color       VARCHAR(16)  NOT NULL,
  tokens      INT          NOT NULL DEFAULT 0,
  sort_order  INT          NOT NULL DEFAULT 0,
  UNIQUE KEY uq_ca_captains_key (access_key),
  KEY ix_ca_captains_auction (auction_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ca_players (
  id          INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
  auction_id  CHAR(10)     NOT NULL,
  name        VARCHAR(120) NOT NULL,
  data_json   TEXT         NOT NULL,
  status      VARCHAR(10)  NOT NULL DEFAULT 'queued',
  queue_pos   INT          NULL,
  captain_id  INT          NULL,
  price       INT          NULL,
  won_round   INT          NULL,
  acquired_at BIGINT       NULL,
  sort_order  INT          NOT NULL DEFAULT 0,
  KEY ix_ca_players_auction (auction_id, status, queue_pos)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ca_lots (
  id              INT         NOT NULL AUTO_INCREMENT PRIMARY KEY,
  auction_id      CHAR(10)    NOT NULL,
  player_id       INT         NOT NULL,
  lot_no          INT         NOT NULL,
  round_no        INT         NOT NULL,
  mode            VARCHAR(8)  NOT NULL,
  status          VARCHAR(10) NOT NULL DEFAULT 'open',
  opened_at       BIGINT      NOT NULL,
  ends_at         BIGINT      NOT NULL,
  closed_at       BIGINT      NULL,
  top_bid         INT         NULL,
  top_captain_id  INT         NULL,
  KEY ix_ca_lots_auction (auction_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ca_bids (
  id          INT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
  auction_id  CHAR(10)  NOT NULL,
  lot_id      INT       NOT NULL,
  captain_id  INT       NOT NULL,
  amount      INT       NULL,
  created_at  BIGINT    NOT NULL,
  KEY ix_ca_bids_lot (lot_id, captain_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ca_events (
  id          INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
  auction_id  CHAR(10)     NOT NULL,
  at_ms       BIGINT       NOT NULL,
  type        VARCHAR(16)  NOT NULL,
  round_no    INT          NOT NULL DEFAULT 1,
  lot_id      INT          NULL,
  player_id   INT          NULL,
  captain_id  INT          NULL,
  amount      INT          NULL,
  note        TEXT         NULL,
  KEY ix_ca_events_auction (auction_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ca_schema (
  version     INT     NOT NULL PRIMARY KEY,
  applied_at  BIGINT  NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
