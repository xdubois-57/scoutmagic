-- Explicit, reviewed drops for the presences module.
--
-- SchemaComparator never auto-drops anything it finds in the database but
-- no longer declared (a data-loss safety net). This file is the narrow,
-- reviewed exception: MigrationRunner::applyExplicitDrops() executes each
-- statement only while its target still exists, so every line here is
-- idempotent and a no-op on a fresh install.

-- One short code per event, replaced by one per (event, kind) —
-- `idx_presences_link_event_kind` (issue #1713, D13): an evening now has a
-- code for the staff's sheet and another for the families' page. Left in
-- place, this index would refuse the second. Dropping it loses no data,
-- and runs after the new index exists.
ALTER TABLE presences_event_links DROP INDEX idx_presences_link_event;
