<?php
if (!class_exists('SewaGagal', false)) {
    final class SewaGagal extends RuntimeException {}
}

const SEWA_TZ                = 'Asia/Jakarta';
const SEWA_MAKS_JAM          = 168;   
const SEWA_MAKS_HARI_DEPAN   = 30;    
const SEWA_TOLERANSI_MENIT   = 15;    
const SEWA_BATAS_BAYAR_MENIT = 60;    
const SEWA_MAKS_BELUM_BAYAR  = 2;    

const DENDA_TOLERANSI_PENGEMBALIAN_MENIT = 60;
const DENDA_TARIF_PER_JAM = 10000;

const SEWA_TOLERANSI_COD_MENIT = 60;

const SEWA_MAKS_BUKTI_BYTE  = 5 * 1024 * 1024; 
const SEWA_MIN_SISI_PIKSEL  = 200;             
const SEWA_MAKS_PIKSEL      = 12000000;        
const SEWA_SISI_MAKS_SIMPAN = 1600;            

const SEWA_LAYANAN_AMBIL = 'pickup';
const SEWA_LAYANAN_ANTAR = 'delivery';   
const SEWA_ONGKIR_ANTAR  = 10000;        

const SEWA_JENIS_JAMINAN = ['KTP', 'SIM'];