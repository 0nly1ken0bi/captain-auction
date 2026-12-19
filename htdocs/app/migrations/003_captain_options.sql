-- Per-captain options set by the organiser, the ready-up signal, overdraft tracking and the sub pool.
-- bonus_tokens: extra starting tokens on top of the shared amount.
-- overdraft_budget: tokens this captain may go over the max-bid cap in total (overdraft_left counts it down).
-- ready_at: when the captain pressed Ready before the start (NULL = not ready).

ALTER TABLE ca_captains
  ADD COLUMN bonus_tokens     INT    NOT NULL DEFAULT 0,
  ADD COLUMN overdraft_budget INT    NOT NULL DEFAULT 0,
  ADD COLUMN overdraft_left   INT    NOT NULL DEFAULT 0,
  ADD COLUMN overdrafts_used  INT    NOT NULL DEFAULT 0,
  ADD COLUMN ready_at         BIGINT NULL;

-- overdraft: tokens of the price that went over the cap. sub_ok: the player said yes to being a substitute.
ALTER TABLE ca_players
  ADD COLUMN overdraft INT     NOT NULL DEFAULT 0,
  ADD COLUMN sub_ok    TINYINT NOT NULL DEFAULT 0;
