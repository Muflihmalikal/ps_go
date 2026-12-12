BEGIN;

ALTER TABLE log_serah_terima
    ALTER COLUMN foto_bukti DROP NOT NULL;

INSERT INTO schema_migrations (versi, keterangan)
VALUES ('008_log_serah_terima_nullable', 'Izinkan log serah terima tanpa foto ketika bukti fisik tidak diunggah')
ON CONFLICT (versi) DO NOTHING;

COMMIT;
