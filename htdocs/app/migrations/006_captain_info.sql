-- One detail about each captain, usually their rank, shown next to their name when the organiser turns that on.

ALTER TABLE ca_captains
  ADD COLUMN info VARCHAR(80) NOT NULL DEFAULT '';
