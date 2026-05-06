-- Migration 001: Scheduled publishing

-- Adding scheduled publishing: nullable publish_at means "publish immediately"
ALTER TABLE documents ADD COLUMN publish_at TEXT DEFAULT NULL;