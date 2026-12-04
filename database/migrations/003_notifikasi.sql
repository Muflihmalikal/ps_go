CREATE TABLE IF NOT EXISTS notifikasi_dibaca (
    id_user   int         NOT NULL REFERENCES users (id_user) ON DELETE CASCADE,
    kunci     varchar(60) NOT NULL,
    dibaca_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (id_user, kunci)
);