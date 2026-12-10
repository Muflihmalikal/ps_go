BEGIN;

ALTER TABLE percobaan_akses
    DROP CONSTRAINT IF EXISTS ck_percobaan_jenis,
    ADD CONSTRAINT ck_percobaan_jenis
    CHECK (jenis IN ('login', 'register', 'upload', 'google_oauth', 'password_reset'));

INSERT INTO schema_migrations (versi, keterangan)
VALUES ('007_perbaikan_constraint_percobaan', 'Tambahkan jenis google_oauth dan password_reset pada percobaan_akses')
ON CONFLICT (versi) DO NOTHING;

COMMIT;