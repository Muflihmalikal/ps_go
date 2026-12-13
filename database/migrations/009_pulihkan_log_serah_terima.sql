BEGIN;

INSERT INTO log_serah_terima (
    id_sewa, id_operator, jenis_log, foto_bukti, kondisi_unit, catatan, waktu_log
)
SELECT a.id_target,
       a.id_user,
       CASE a.aksi
           WHEN 'serah_terima' THEN 'penyerahan'
           ELSE 'pengembalian'
       END,
       NULL,
       CASE
           WHEN a.aksi = 'serah_terima' THEN 'baik'
           WHEN a.detail->>'kondisi' = 'maintenance' THEN 'maint'
           ELSE COALESCE(a.detail->>'kondisi', 'baik')
       END,
       CASE a.aksi
           WHEN 'serah_terima' THEN 'Serah terima unit (' || COALESCE(a.detail->>'via', 'manual') || ')'
           ELSE 'Pengembalian unit (' || COALESCE(a.detail->>'via', 'manual') || ')'
       END,
       a.created_at
  FROM audit_log a
  JOIN penyewaan s ON s.id_sewa = a.id_target
  JOIN users op ON op.id_user = a.id_user
 WHERE a.tabel = 'penyewaan'
   AND a.aksi IN ('serah_terima', 'terima_unit')
   AND NOT EXISTS (
       SELECT 1
         FROM log_serah_terima l
        WHERE l.id_sewa = a.id_target
          AND l.id_operator = a.id_user
          AND l.jenis_log = CASE a.aksi
              WHEN 'serah_terima' THEN 'penyerahan'
              ELSE 'pengembalian'
          END
          AND l.waktu_log = a.created_at
   );

INSERT INTO schema_migrations (versi, keterangan)
VALUES ('009_pulihkan_log_serah_terima', 'Pulihkan log serah terima yang terekam di audit log')
ON CONFLICT (versi) DO NOTHING;

COMMIT;
