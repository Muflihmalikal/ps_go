BEGIN;

UPDATE log_serah_terima
   SET foto_bukti = '-'
 WHERE foto_bukti IS NULL OR btrim(foto_bukti) = '';

ALTER TABLE log_serah_terima
    ALTER COLUMN foto_bukti SET NOT NULL,
    DROP CONSTRAINT IF EXISTS ck_log_foto_bukti_wajib,
    ADD CONSTRAINT ck_log_foto_bukti_wajib CHECK (btrim(foto_bukti) <> '');

INSERT INTO schema_migrations (versi, keterangan)
VALUES ('010_log_serah_terima_foto_wajib', 'Wajibkan foto_bukti operator pada setiap log serah terima')
ON CONFLICT (versi) DO NOTHING;

COMMIT;