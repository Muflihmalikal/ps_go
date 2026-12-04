/**
 * assets/js/form_sewa.js
 * Tampilan form sewa: hitung estimasi (server tetap yang menentukan harga final)
 * dan pilihan Ambil di Toko / Antar ke Rumah.
 * Aturan harga dan durasi HARUS sama dengan modules/sewa/proses_sewa.php.
 */
(function () {
    'use strict';

    var form = document.getElementById('formSewa');
    if (!form) return;

    var $ = function (id) { return document.getElementById(id); };
    var d = form.dataset;

    var TARIF = {
        weekday: { h12: Number(d.wk12), h24: Number(d.wk24) },
        weekend: { h12: Number(d.wn12), h24: Number(d.wn24) }
    };
    var MAKS_JAM = Number(d.maksJam) || 168;
    var ONGKIR = Number(d.ongkir) || 0;
    var TARIF_AWAL = d.tarifAwal === 'weekend' ? 'weekend' : 'weekday';
    var BULAN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    var el = {
        mulai: $('mulai'),
        durasi: $('durasi'),
        satuan: $('satuanDurasi'),
        info: $('infoDurasi'),
        kurang: $('btnKurang'),
        tambah: $('btnTambah'),
        metode: $('metodeTerima'),
        boxAmbil: $('boxAmbil'),
        boxAntar: $('boxAntar'),
        unitHarga: $('unitHarga'),
        sumHarga: $('sumHarga'),
        sumTarif: $('sumTarif'),
        sumDurasi: $('sumDurasi'),
        sumMulai: $('sumMulai'),
        sumKembali: $('sumKembali'),
        sumTerima: $('sumTerima'),
        rowOngkir: $('rowOngkir'),
        sumOngkir: $('sumOngkir'),
        sumJaminan: $('sumJaminan'),
        sumTotal: $('sumTotal'),
        submit: $('btnSubmit')
    };

    function rp(n) { return 'Rp ' + Math.round(n).toLocaleString('id-ID'); }
    function pad(n) { return String(n).padStart(2, '0'); }

    function tipe() {
        var r = form.querySelector('input[name="tipe_sewa"]:checked');
        return r && r.value === 'jam' ? 'jam' : 'harian';
    }
    function jaminanTerpilih() {
        var r = form.querySelector('input[name="jenis_jaminan"]:checked');
        return r ? r.value : '';
    }
    function langkah() { return tipe() === 'jam' ? 12 : 1; }
    function maksDurasi() { return tipe() === 'jam' ? MAKS_JAM : Math.floor(MAKS_JAM / 24); }

    // Sama dengan sewa_hitung_biaya() di server.
    function hitungBiaya(jenis, durasi, h12, h24) {
        if (jenis === 'harian') return h24 * durasi;
        var blok = Math.floor(durasi / 12);
        return Math.floor(blok / 2) * h24 + (blok % 2) * h12;
    }

    // Durasi yang sah dari isi kolom (belum menulis balik ke kolom).
    function durasiSah() {
        var n = parseInt(el.durasi.value.replace(/\D/g, ''), 10);
        if (!isFinite(n) || n < 1) n = langkah();
        if (tipe() === 'jam') n = Math.ceil(n / 12) * 12;
        return Math.min(n, maksDurasi());
    }

    // Waktu "dinding" dari datetime-local sebagai ms UTC, supaya tidak terpengaruh zona browser.
    function parseMulai() {
        var m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/.exec(el.mulai.value);
        if (!m) return null;
        return Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]);
    }
    function fmtWaktu(ms) {
        var t = new Date(ms);
        return pad(t.getUTCDate()) + ' ' + BULAN[t.getUTCMonth()] + ' ' + t.getUTCFullYear() +
            ' ' + pad(t.getUTCHours()) + ':' + pad(t.getUTCMinutes()) + ' WIB';
    }

    function render(tulis) {
        var n = durasiSah();
        if (tulis) el.durasi.value = String(n);

        var jenis = tipe();
        var jamTotal = jenis === 'jam' ? n : n * 24;
        var ms = parseMulai();

        // Jumat-Minggu = weekend (sama dengan server: format 'N' >= 5).
        var kodeTarif = TARIF_AWAL;
        if (ms !== null) {
            var hari = new Date(ms).getUTCDay();
            kodeTarif = (hari === 0 || hari >= 5) ? 'weekend' : 'weekday';
        }
        var t = TARIF[kodeTarif];
        var biaya = hitungBiaya(jenis, n, t.h12, t.h24);

        var antar = el.metode.value === 'antar';
        var ongkir = antar ? ONGKIR : 0;

        el.satuan.textContent = jenis === 'jam' ? 'Jam' : 'Hari';
        el.info.textContent = jenis === 'jam'
            ? 'Kelipatan 12 jam, maksimal ' + MAKS_JAM + ' jam.'
            : n + ' hari = ' + (n * 24) + ' jam';

        var teksHarga = rp(t.h12) + ' / 12 jam \u2022 ' + rp(t.h24) + ' / 24 jam';
        if (el.unitHarga) el.unitHarga.textContent = teksHarga;
        el.sumHarga.textContent = teksHarga;
        el.sumTarif.textContent = kodeTarif === 'weekend' ? 'Weekend (Jum-Min)' : 'Weekday (Sen-Kam)';
        el.sumDurasi.textContent = n + (jenis === 'jam' ? ' Jam' : ' Hari');
        el.sumMulai.textContent = ms !== null ? fmtWaktu(ms) : '-';
        el.sumKembali.textContent = ms !== null ? fmtWaktu(ms + jamTotal * 3600000) : '-';

        el.sumTerima.textContent = antar ? 'Antar ke Rumah' : 'Ambil di Toko';
        el.rowOngkir.classList.toggle('d-none', !antar);
        el.sumOngkir.textContent = rp(ongkir);
        el.sumJaminan.textContent = antar ? (jaminanTerpilih() || '-') : 'Diserahkan di toko';
        el.sumTotal.textContent = rp(biaya + ongkir);
    }

    /* ---------------- Durasi & tipe sewa ---------------- */
    el.durasi.addEventListener('input', function () {
        el.durasi.value = el.durasi.value.replace(/\D/g, '');
        render(false);
    });
    el.durasi.addEventListener('change', function () { render(true); });
    el.durasi.addEventListener('blur', function () { render(true); });

    el.kurang.addEventListener('click', function () {
        el.durasi.value = String(durasiSah() - langkah());
        render(true);
    });
    el.tambah.addEventListener('click', function () {
        el.durasi.value = String(durasiSah() + langkah());
        render(true);
    });

    var tipeSebelum = tipe();
    form.querySelectorAll('input[name="tipe_sewa"]').forEach(function (r) {
        r.addEventListener('change', function () {
            var baru = tipe();
            if (baru !== tipeSebelum) {
                var n = parseInt(el.durasi.value, 10) || 1;
                el.durasi.value = String(baru === 'jam'
                    ? Math.min(n * 24, MAKS_JAM)
                    : Math.max(1, Math.round(n / 24)));
                tipeSebelum = baru;
            }
            render(true);
        });
    });

    el.mulai.addEventListener('input', function () { render(true); });
    el.mulai.addEventListener('change', function () { render(true); });

    /* ---------------- Metode penerimaan ---------------- */
    function aturMetode() {
        var antar = el.metode.value === 'antar';
        el.boxAmbil.classList.toggle('d-none', antar);
        el.boxAntar.classList.toggle('d-none', !antar);
        // Kontrol yang dinonaktifkan tidak ikut terkirim dan tidak ikut divalidasi browser.
        el.boxAntar.querySelectorAll('input, textarea').forEach(function (i) { i.disabled = !antar; });
        render(false);
    }
    el.metode.addEventListener('change', aturMetode);
    form.querySelectorAll('input[name="jenis_jaminan"]').forEach(function (r) {
        r.addEventListener('change', function () { render(false); });
    });

    /* ---------------- Kirim form ---------------- */
    var disabledAwal = el.submit.disabled;   // tombol mati sejak awal bila paket belum siap dipesan
    var teksTombol = el.submit.innerHTML;
    var terkirim = false;

    form.addEventListener('submit', function (ev) {
        if (terkirim) { ev.preventDefault(); return; }
        render(true);

        terkirim = true;
        el.submit.disabled = true;
        el.submit.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Memproses...';
    });

    // Tombol Kembali di browser memuat halaman dari cache: pulihkan tombol.
    window.addEventListener('pageshow', function (ev) {
        if (!ev.persisted) return;
        terkirim = false;
        el.submit.disabled = disabledAwal;
        el.submit.innerHTML = teksTombol;
    });

    aturMetode();
    render(true);
})();