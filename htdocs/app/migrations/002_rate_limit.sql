-- Rate limiting for actions anyone can call without a key (creating an auction).
-- Visitors are stored only as a keyed hash, and rows are deleted once they leave the time window.

CREATE TABLE IF NOT EXISTS ca_rate (
  id          INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
  bucket      VARCHAR(16)  NOT NULL,
  visitor     CHAR(64)     NOT NULL,
  created_at  BIGINT       NOT NULL,
  KEY ix_ca_rate (bucket, visitor, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Finds auctions that were set up but never started, for the 30-day cleanup.
ALTER TABLE ca_auctions ADD KEY ix_ca_auctions_stale (status, created_at);
