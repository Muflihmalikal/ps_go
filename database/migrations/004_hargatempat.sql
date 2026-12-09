BEGIN;

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS google_id VARCHAR(255),
    ADD COLUMN IF NOT EXISTS email_verified_at TIMESTAMPTZ NULL,
    ALTER COLUMN password DROP NOT NULL,
    ALTER COLUMN no_wa DROP NOT NULL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_users_google_id
    ON users (google_id)
    WHERE google_id IS NOT NULL;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
          FROM pg_constraint
         WHERE conname = 'chk_users_auth_method'
           AND conrelid = 'users'::regclass
    ) THEN
        ALTER TABLE users
            ADD CONSTRAINT chk_users_auth_method
            CHECK (password IS NOT NULL OR google_id IS NOT NULL);
    END IF;
END $$;

CREATE TABLE IF NOT EXISTS tarif_ditempat (
    id_tarif   serial        PRIMARY KEY,
    id_paket   int           NOT NULL REFERENCES paket_sewa (id_paket) ON DELETE CASCADE,
    durasi_jam smallint      NOT NULL CHECK (durasi_jam BETWEEN 1 AND 24),
    harga      numeric(12,2) NOT NULL CHECK (harga > 0),
    updated_at timestamptz   NOT NULL DEFAULT now(),
    UNIQUE (id_paket, durasi_jam)
);

ALTER TABLE paket_sewa
    DROP CONSTRAINT IF EXISTS ck_paket_kategori,
    ADD CONSTRAINT ck_paket_kategori
    CHECK (kategori IN ('ps3', 'ps4', 'ps5', 'playbox', 'combo', 'tv'));

COMMIT;