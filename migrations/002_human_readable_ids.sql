-- Migration 002: Human Readable IDS

-- Adding human-readable slug: unique, URL-safe, e.g. "welcome-packet-7qx4"
-- Nullable initially to allow backfilling existing rows before enforcing NOT NULL
ALTER TABLE documents ADD COLUMN readable_id TEXT DEFAULT NULL;

-- Unique index on readable_id (sparse: only enforced when non-null)
CREATE UNIQUE INDEX idx_documents_readable_id ON documents (readable_id)
    WHERE readable_id IS NOT NULL;