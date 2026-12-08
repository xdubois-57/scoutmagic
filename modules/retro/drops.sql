-- Explicit, reviewed drops for the retro module.
--
-- SchemaComparator never auto-drops anything it finds in the database but
-- no longer declared (a data-loss safety net). This file is the narrow,
-- reviewed exception: MigrationRunner::applyExplicitDrops() executes each
-- statement only while its target still exists, so every line here is
-- idempotent and a no-op on a fresh install.

-- The three settings that looked like access control and were not, replaced
-- by retro_boards.access_mode (issue #833). `listed` was read nowhere but a
-- badge, `link_visibility` only decided who saw the link in the calendar,
-- and `anti_duplicate_mode` now follows from the access mode. Their values
-- are NOT migrated: the site was still in test when the change was made,
-- the maintainer said so on the issue, and every existing board takes the
-- column's default, « animators » — the most closed of the three.
ALTER TABLE retro_boards DROP COLUMN listed;
ALTER TABLE retro_boards DROP COLUMN anti_duplicate_mode;
ALTER TABLE retro_boards DROP COLUMN link_visibility;

-- NOT here, deliberately: `retro_boards.close_notify_email`. The closing
-- address is now `close_notify_email_encrypted` (plus its blind index),
-- and the old plaintext column no longer appears in schema.sql — so
-- MigrationRunner leaves it alone, which is its data-loss safety net doing
-- its job. Repository\NotifyAddressCarryOver carries each value over the
-- first time a board is read or written, and empties it as it goes.
-- Dropping the column in the same release would race that carry-over and
-- lose every address a unit had set; once every installation has carried
-- its values over, the drop can come here.

-- NOT here either, for the same reason: `retro_boards.ai_summary` and
-- `retro_comments.body`, the AI summary and a comment's text in clear.
-- They are now `ai_summary_encrypted` and `body_encrypted`, and
-- Repository\FreeTextCarryOver carries each value over on the first read
-- and empties it. `body` is even still declared, nullable, in schema.sql:
-- it was NOT NULL, and an undeclared NOT NULL column would refuse every new
-- comment. Its drop and the removal of its declaration go together, in a
-- later release.
