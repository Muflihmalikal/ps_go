
(function () {
    'use strict';

    const $ = (id) => document.getElementById(id);
    const rupiah = (n) => 'Rp ' + Number(n).toLocaleString('id-ID');

    /* ---------- 1. Sidebar responsif ----------
       Off-canvas di layar < 992px. Mendukung beberapa tombol #menuBtn (topbar dan mobile-bar). */
    function initSidebar() {
        const sidebar = $('sidebar');
        if (!sidebar) return;
        const backdrop = $('backdrop');

        function buka(terbuka) {
            sidebar.classList.toggle('show', terbuka);
            if (backdrop) backdrop.classList.toggle('show', terbuka);
            document.body.classList.toggle('sidebar-open', terbuka);
        }

        document.querySelectorAll('#menuBtn').forEach((btn) => btn.addEventListener('click', () => buka(true)));
        if (backdrop) backdrop.addEventListener('click', () => buka(false));
        sidebar.querySelectorAll('a').forEach((a) => a.addEventListener('click', () => buka(false)));
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') buka(false);
        });

        // Layar melebar ke desktop: tutup panel agar tidak tertinggal terbuka.
        const lebar = window.matchMedia('(min-width: 992px)');
        const tutupSaatLebar = (e) => {
            if (e.matches) buka(false);
        };
        if (lebar.addEventListener) lebar.addEventListener('change', tutupSaatLebar);
        else if (lebar.addListener) lebar.addListener(tutupSaatLebar);
    }

    /* ---------- 2. Katalog beranda ---------- */
    const KELAS_TOMBOL_AKTIF = ['btn-primary', 'fw-semibold'];
    const KELAS_TOMBOL_BIASA = ['bg-light', 'border', 'text-secondary'];
    let kategoriAktif = 'semua';

    // Sama dengan server (proses_sewa.php): Jumat, Sabtu, Minggu = weekend.
    function jenisTarifUntuk(tanggal) {
        const hari = tanggal.getDay();
        return hari === 0 || hari >= 5 ? 'weekend' : 'weekday';
    }

    function filterKatalog() {
        const hanyaTersedia = $('cekSedia') ? $('cekSedia').checked : false;
        document.querySelectorAll('.item-produk').forEach((kartu) => {
            const cocokKategori = kategoriAktif === 'semua' || kartu.classList.contains(kategoriAktif);
            const cocokStok = !hanyaTersedia || parseInt(kartu.dataset.stok || '0', 10) > 0;
            kartu.classList.toggle('d-none', !(cocokKategori && cocokStok));
        });
    }

    // Dipanggil dari onclick di index.php.
    function ubahKategori(tombolAktif, kategori) {
        kategoriAktif = kategori;
        document.querySelectorAll('.tombol-kategori').forEach((btn) => {
            const aktif = btn === tombolAktif;
            btn.classList.remove(...(aktif ? KELAS_TOMBOL_BIASA : KELAS_TOMBOL_AKTIF));
            btn.classList.add(...(aktif ? KELAS_TOMBOL_AKTIF : KELAS_TOMBOL_BIASA));
        });
        filterKatalog();
    }

    // Harga di kartu mengikuti tarif terpilih, dan tautan "Sewa" membawa pilihan itu (?tarif=...).
    function perbaruiHarga(jenis) {
        const weekend = jenis === 'weekend';
        document.querySelectorAll('.item-produk').forEach((kartu) => {
            const d = kartu.dataset;
            if (d.wk12 !== undefined && d.wn12 !== undefined) {
                const el12 = kartu.querySelector('[data-harga="j12"]');
                const el24 = kartu.querySelector('[data-harga="j24"]');
                if (el12) el12.textContent = rupiah(weekend ? d.wn12 : d.wk12);
                if (el24) el24.textContent = rupiah(weekend ? d.wn24 : d.wk24);
            }
            const tautan = kartu.querySelector('a[href*="form_sewa"]');
            if (tautan) {
                const param = new URLSearchParams(tautan.search);
                param.set('tarif', jenis);
                tautan.search = param.toString();
            }
        });
    }

    // Dipanggil dari onclick di index.php.
    function geserTarif(keWeekend) {
        perbaruiHarga(keWeekend ? 'weekend' : 'weekday');
        const slider = $('sliderTarif');
        const teksWeekday = $('teksWeekday');
        const teksWeekend = $('teksWeekend');
        if (!slider || !teksWeekday || !teksWeekend) return;

        slider.style.transform = keWeekend ? 'translateX(100%)' : 'translateX(0)';
        const tandai = (el, aktif) => {
            el.classList.toggle('text-white', aktif);
            el.classList.toggle('fw-bold', aktif);
            el.classList.toggle('text-muted', !aktif);
            el.classList.toggle('fw-semibold', !aktif);
        };
        tandai(teksWeekend, keWeekend);
        tandai(teksWeekday, !keWeekend);
    }

    function initBeranda() {
        if ($('sliderTarif')) geserTarif(jenisTarifUntuk(new Date()) === 'weekend');
        if ($('cekSedia')) $('cekSedia').addEventListener('change', filterKatalog);
    }

    /* ---------- 3. Notifikasi pelanggan (lonceng di topbar) ----------
       Data dari pelanggan/notifikasi.php. Semua teks dari server dipasang lewat textContent (bukan innerHTML).
       Penanda "sudah dibaca" disimpan server (tabel notifikasi_dibaca); bila tabel itu belum ada, server menjawab
       penyimpanan = "lokal" dan penanda disimpan di browser dengan awalan "ps_notif_" (bukan "psr_", yang dibersihkan di bawah). */
    function initNotifikasi() {
        const wrap = $('notifWrap');
        if (!wrap) return;
        const tombol = $('notifBtn');
        const panel = $('notifPanel');
        const lencana = $('notifBadge');
        const daftar = $('notifList');
        const tombolSemua = $('notifSemua');
        const live = $('notifLive');
        if (!tombol || !panel || !lencana || !daftar || !tombolSemua) return;

        const endpoint = new URL(wrap.dataset.url, location.href);
        const csrf = wrap.dataset.csrf || '';
        const kunciLokal = 'ps_notif_dibaca_' + (wrap.dataset.user || '0');
        const INTERVAL_MS = 30000;
        const MAKS_GAGAL = 5;
        const POLA_IKON = /^bi-[a-z0-9-]+$/;
        const JENIS_VALID = ['sukses', 'info', 'peringatan', 'bahaya'];

        let data = null;
        let selisihWaktu = 0;          // jam server dikurangi jam perangkat (ms), agar "5 menit lalu" tetap akurat
        let gagalBeruntun = 0;
        let timer = null;
        let terbuka = false;
        let toastAktif = null;
        let sudahCoba = false;         // true setelah pemuatan pertama selesai (berhasil atau gagal)

        /* --- penanda dibaca di browser (cadangan) --- */
        function bacaLokal() {
            try {
                const isi = JSON.parse(window.localStorage.getItem(kunciLokal) || '[]');
                return new Set(Array.isArray(isi) ? isi : []);
            } catch (err) {
                return new Set();
            }
        }
        function simpanLokal(set) {
            try {
                window.localStorage.setItem(kunciLokal, JSON.stringify(Array.from(set).slice(-200)));
            } catch (err) {
                /* penyimpanan diblokir: penanda hanya berlaku selama halaman terbuka */
            }
        }

        const modeLokal = () => !!data && data.penyimpanan === 'lokal';
        function sudahDibaca(item, lokal) {
            return lokal ? lokal.has(item.kunci) : item.dibaca === true;
        }
        function hitungBelum() {
            if (!data) return 0;
            const lokal = modeLokal() ? bacaLokal() : null;
            return data.item.filter((it) => !sudahDibaca(it, lokal)).length;
        }

        function waktuRelatif(iso) {
            const detik = Math.round((Date.now() + selisihWaktu - Date.parse(iso)) / 1000);
            if (!isFinite(detik)) return '';
            if (detik < 45) return 'baru saja';
            const menit = Math.round(detik / 60);
            if (menit < 60) return menit + ' menit lalu';
            const jam = Math.round(menit / 60);
            if (jam < 24) return jam + ' jam lalu';
            const hari = Math.round(jam / 24);
            if (hari === 1) return 'kemarin';
            if (hari < 7) return hari + ' hari lalu';
            return new Date(iso).toLocaleDateString('id-ID', { day: 'numeric', month: 'short' });
        }

        // Hanya tautan satu asal (origin) yang diikuti.
        function tautanAman(url) {
            try {
                const u = new URL(url, endpoint);
                return u.origin === location.origin ? u.href : null;
            } catch (err) {
                return null;
            }
        }

        function buatIkon(item) {
            const bungkus = document.createElement('span');
            bungkus.className = 'notif-ikon ' + (JENIS_VALID.includes(item.jenis) ? item.jenis : 'info');
            const ikon = document.createElement('i');
            ikon.className = 'bi ' + (POLA_IKON.test(item.ikon) ? item.ikon : 'bi-bell-fill');
            ikon.setAttribute('aria-hidden', 'true');
            bungkus.appendChild(ikon);
            return bungkus;
        }

        function buatIsi(item) {
            const isi = document.createElement('span');
            isi.className = 'notif-isi';
            [['notif-judul', item.judul], ['notif-pesan', item.pesan], ['notif-waktu', waktuRelatif(item.waktu)]].forEach(([kelas, teks]) => {
                const el = document.createElement('span');
                el.className = kelas;
                el.textContent = teks || '';
                isi.appendChild(el);
            });
            return isi;
        }

        function pesanKosong(teks, ikon, tombolUlang) {
            const el = document.createElement('div');
            el.className = 'notif-kosong';
            const i = document.createElement('i');
            i.className = 'bi ' + ikon;
            i.setAttribute('aria-hidden', 'true');
            el.appendChild(i);
            el.appendChild(document.createTextNode(teks));
            if (tombolUlang) {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = 'btn btn-sm btn-outline-primary rounded-pill mt-2 d-block mx-auto';
                b.textContent = 'Coba lagi';
                b.addEventListener('click', muat);
                el.appendChild(b);
            }
            return el;
        }

        function render() {
            const belum = hitungBelum();
            lencana.textContent = belum > 99 ? '99+' : String(belum);
            lencana.classList.toggle('d-none', belum === 0);
            tombol.setAttribute('aria-label', belum ? 'Notifikasi, ' + belum + ' belum dibaca' : 'Notifikasi');
            tombolSemua.disabled = belum === 0;

            if (!data) {
                daftar.replaceChildren(sudahCoba
                    ? pesanKosong('Notifikasi belum bisa dimuat.', 'bi-wifi-off', true)
                    : pesanKosong('Memuat...', 'bi-hourglass-split'));
                return;
            }
            if (!data.item.length) {
                daftar.replaceChildren(pesanKosong('Belum ada notifikasi. Kabar pesanan Anda akan muncul di sini.', 'bi-bell-slash'));
                return;
            }

            const lokal = modeLokal() ? bacaLokal() : null;
            const anak = data.item.map((item) => {
                const href = tautanAman(item.url);
                const el = document.createElement(href ? 'a' : 'div');
                el.className = 'notif-item' + (sudahDibaca(item, lokal) ? '' : ' baru');
                el.dataset.kunci = item.kunci;
                if (href) el.href = href;
                el.appendChild(buatIkon(item));
                el.appendChild(buatIsi(item));
                el.addEventListener('click', () => {
                    if (!sudahDibaca(item, modeLokal() ? bacaLokal() : null)) tandai('baca', [item.kunci]);
                    buka(false);
                });
                return el;
            });
            daftar.replaceChildren(...anak);
        }

        /* --- posisi & buka/tutup panel --- */
        function posisi() {
            if (!terbuka) return;
            const r = tombol.getBoundingClientRect();
            panel.style.top = Math.round(r.bottom + 8) + 'px';
            const layarKecil = window.matchMedia('(max-width: 575.98px)').matches;
            panel.style.right = layarKecil ? '' : Math.max(12, Math.round(window.innerWidth - r.right)) + 'px';
        }
        function buka(ya) {
            if (terbuka === ya) return;
            terbuka = ya;
            panel.classList.toggle('d-none', !ya);
            tombol.setAttribute('aria-expanded', String(ya));
            if (ya) {
                tutupToast();
                posisi();
                render();          // segarkan teks waktu relatif
                muat();
            }
        }
        tombol.addEventListener('click', () => buka(!terbuka));
        document.addEventListener('click', (e) => {
            if (terbuka && !wrap.contains(e.target)) buka(false);
        });
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && terbuka) {
                buka(false);
                tombol.focus();
            }
        });
        window.addEventListener('resize', posisi);
        window.addEventListener('scroll', posisi, { passive: true });
        tombolSemua.addEventListener('click', () => tandai('semua', []));

        /* --- toast saat ada notifikasi baru --- */
        function tutupToast() {
            if (toastAktif) {
                toastAktif.remove();
                toastAktif = null;
            }
        }
        function tampilToast(itemBaru, jumlah) {
            tutupToast();
            const el = document.createElement('a');
            el.className = 'notif-toast';
            el.setAttribute('role', 'status');
            el.href = tautanAman(itemBaru.url) || '#';
            el.appendChild(buatIkon(itemBaru));
            const isi = buatIsi(itemBaru);
            if (jumlah > 1) isi.querySelector('.notif-pesan').textContent = '+' + (jumlah - 1) + ' notifikasi baru lainnya. ' + itemBaru.pesan;
            el.appendChild(isi);
            el.addEventListener('click', (e) => {
                if (el.getAttribute('href') === '#') e.preventDefault();
                tandai('baca', [itemBaru.kunci]);
                tutupToast();
            });
            document.body.appendChild(el);
            toastAktif = el;
            setTimeout(() => { if (toastAktif === el) tutupToast(); }, 7000);
        }

        /* --- komunikasi dengan server --- */
        function terapkan(json) {
            if (!json || json.ok !== true || !Array.isArray(json.item)) throw new Error('format jawaban tidak dikenal');
            const selisih = Date.parse(json.sekarang) - Date.now();
            if (isFinite(selisih)) selisihWaktu = selisih;

            const pertama = data === null;
            const kunciLama = new Set(pertama ? [] : data.item.map((it) => it.kunci));
            const dataLama = data;
            data = json;

            if (!pertama && dataLama) {
                const lokal = modeLokal() ? bacaLokal() : null;
                const baru = json.item.filter((it) => !kunciLama.has(it.kunci) && !sudahDibaca(it, lokal));
                if (baru.length) {
                    lencana.classList.remove('pulse');
                    tombol.classList.remove('bergetar');
                    void lencana.offsetWidth;                       // mulai ulang animasi
                    lencana.classList.add('pulse');
                    tombol.classList.add('bergetar');
                    if (live) live.textContent = 'Notifikasi baru: ' + baru[0].judul;
                    if (!terbuka) tampilToast(baru[0], baru.length);
                }
            }
            render();
        }

        async function muat() {
            try {
                const res = await fetch(endpoint, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
                if (res.status === 401) { berhenti(); return; }          // sesi habis: jangan terus menembak server
                if (!res.ok) throw new Error('HTTP ' + res.status);
                terapkan(await res.json());
                gagalBeruntun = 0;
            } catch (err) {
                gagalBeruntun += 1;
                if (gagalBeruntun >= MAKS_GAGAL) berhenti();
            } finally {
                sudahCoba = true;
                if (!data) render();
            }
        }

        async function tandai(aksi, daftarKunci) {
            if (data) {
                // Perbarui tampilan dulu; server menjadi sumber kebenaran pada jawaban berikutnya.
                const sasaran = aksi === 'semua' ? data.item.map((it) => it.kunci) : daftarKunci;
                if (modeLokal()) {
                    const set = bacaLokal();
                    sasaran.forEach((k) => set.add(k));
                    simpanLokal(set);
                } else {
                    data.item.forEach((it) => { if (sasaran.includes(it.kunci)) it.dibaca = true; });
                }
                render();
                if (modeLokal()) return;
            }
            try {
                const badan = new URLSearchParams();
                badan.set('aksi', aksi);
                daftarKunci.forEach((k) => badan.append('kunci[]', k));
                const res = await fetch(endpoint, {
                    method: 'POST', credentials: 'same-origin', keepalive: true,           // keepalive: tetap terkirim walau halaman berpindah
                    headers: { 'X-CSRF-Token': csrf, Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: badan,
                });
                if (res.ok) terapkan(await res.json());
            } catch (err) {
                /* tampilan sudah diperbarui; polling berikutnya menyelaraskan lagi */
            }
        }

        function berhenti() {
            if (timer) clearInterval(timer);
            timer = null;
        }
        timer = setInterval(() => { if (!document.hidden) muat(); }, INTERVAL_MS);
        document.addEventListener('visibilitychange', () => { if (!document.hidden && timer) muat(); });

        muat();
    }

    /* ---------- 4. Pilih cabang ----------
       Modal #modalCabang (includes/header.php) terbuka otomatis di beranda selama pelanggan belum memilih cabang
       (data-wajib="1"; tidak bisa ditutup). Tombol cabang di topbar membukanya lewat atribut data-bs-toggle. */
    function initPilihCabang() {
        const modal = $('modalCabang');
        if (!modal || modal.dataset.wajib !== '1') return;
        const tampilkan = () => {
            if (window.bootstrap) window.bootstrap.Modal.getOrCreateInstance(modal).show();
        };
        if (window.bootstrap) tampilkan();
        else window.addEventListener('load', tampilkan);          // bundel Bootstrap dimuat setelah skrip ini
    }

    /* ---------- 5. Pembersihan sekali jalan ----------
       Versi lama menyimpan data simulasi (katalog, draf pesanan) di penyimpanan browser dengan awalan "psr_".
       Datanya tidak dipakai lagi; hapus agar tidak tertinggal di perangkat pengguna. */
    function bersihkanSisaSimulasi() {
        [window.localStorage, window.sessionStorage].forEach((penyimpanan) => {
            try {
                Object.keys(penyimpanan)
                    .filter((kunci) => kunci.startsWith('psr_'))
                    .forEach((kunci) => penyimpanan.removeItem(kunci));
            } catch (err) {
                /* penyimpanan diblokir browser: abaikan */
            }
        });
    }

    /* ---------- Penjalan ---------- */
    function jalankan() {
        // Tiap modul punya guard sendiri (hanya jalan bila elemen halamannya ada),
        // dan error di satu modul tidak menghentikan modul lain.
        [initSidebar, initBeranda, initNotifikasi, initPilihCabang, bersihkanSisaSimulasi].forEach((fn) => {
            try {
                fn();
            } catch (err) {
                console.error(`[PS Rental] ${fn.name} gagal dijalankan:`, err);
            }
        });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', jalankan);
    else jalankan();

    // Fungsi yang dipanggil lewat atribut onclick di index.php harus ada di scope global.
    Object.assign(window, { ubahKategori, geserTarif });
})();