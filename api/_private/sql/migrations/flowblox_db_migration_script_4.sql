-- Rename complete task flows without changing reusable functions or project references.
UPDATE FbProject SET Classification = 'Solution' WHERE Classification = 'Standard';
ALTER TABLE FbProject ALTER COLUMN Classification SET DEFAULT 'Solution';
