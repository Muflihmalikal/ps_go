BEGIN;

ALTER TABLE denda
    ADD COLUMN IF NOT EXISTS id_operator_bayar INT
        REFERENCES users (id_user) ON UPDATE CASCADE ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS waktu_bayar TIMESTAMPTZ;

UPDATE denda
   SET waktu_bayar = created_at
 WHERE status_denda = 'lunas'
   AND waktu_bayar IS NULL;

INSERT INTO schema_migrations (versi, keterangan)
VALUES ('004_pembayaran_denda', 'Catat waktu dan petugas pembayaran denda')
ON CONFLICT (versi) DO NOTHING;

COMMIT;
