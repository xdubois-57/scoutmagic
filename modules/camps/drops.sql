-- Explicit, reviewed drops for the camps module.
--
-- SchemaComparator never auto-drops anything it finds in the database but
-- no longer declared (a data-loss safety net). This file is the narrow,
-- reviewed exception: MigrationRunner::applyExplicitDrops() executes each
-- statement only while its target still exists, so every line here is
-- idempotent and a no-op on a fresh install.

-- The clear street address of a place, replaced by `address_encrypted`
-- (issue #1736, after #1722). Repository\PlaceRepository encrypts and
-- empties it on the first read of `camp_places`. `DROP EMPTY`: the column
-- goes only once no row holds an address in it any more — on an
-- installation nobody has opened since its update, the drop waits for the
-- next migration rather than lose the addresses not yet carried over.
ALTER TABLE camp_places DROP EMPTY COLUMN address;

-- Not in this file: the clear place name. It used to be mandatory, so
-- schema.sql still declares it, now optional, and an index still names it.
-- It leaves together with that declaration and that index.
