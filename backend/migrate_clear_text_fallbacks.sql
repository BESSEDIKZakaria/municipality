-- Optional one-time cleanup after switching to relational-only writes.
USE municipal_assets;

UPDATE properties SET designation_text = NULL WHERE designation_id IS NOT NULL;
UPDATE productive_properties SET usage_text = NULL WHERE usage_id IS NOT NULL;
