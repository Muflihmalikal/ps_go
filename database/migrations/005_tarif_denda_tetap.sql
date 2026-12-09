BEGIN;

UPDATE paket_sewa
   SET denda_per_jam = 10000
 WHERE denda_per_jam IS DISTINCT FROM 10000;

ALTER TABLE paket_sewa
    ALTER COLUMN denda_per_jam SET DEFAULT 10000;

INSERT INTO schema_migrations (versi, keterangan)
VALUES ('005_tarif_denda_tetap', 'Samakan tarif denda semua paket menjadi Rp10.000 per jam')
ON CONFLICT (versi) DO NOTHING;

COMMIT;
