<?php

const PROFIL_MIN_PASS = 8;
const PROFIL_MAKS_PASS_BYTE = 72;
const PROFIL_PASS_UMUM = [
    '12345678', '123456789', '1234567890', '87654321', '11111111', '00000000',
    'password', 'password1', 'password123', 'qwertyui', 'qwerty123', 'abcd1234',
    'admin123', 'iloveyou', 'kucing123', 'rahasia123',
];

function validasi_password_baru(string $baru, string $konf, string $email): void
{
    if (strlen($baru) < PROFIL_MIN_PASS) {
        throw new InvalidArgumentException('Password baru minimal ' . PROFIL_MIN_PASS . ' karakter.');
    }
    if (strlen($baru) > PROFIL_MAKS_PASS_BYTE) {
        throw new InvalidArgumentException('Password baru terlalu panjang (maksimal ' . PROFIL_MAKS_PASS_BYTE . ' karakter).');
    }
    if ($baru !== $konf) {
        throw new InvalidArgumentException('Konfirmasi password baru tidak sama.');
    }
    $emailLower = strtolower($email);
    $emailPrefix = (string) strstr($emailLower, '@', true);
    if (
        in_array(strtolower($baru), PROFIL_PASS_UMUM, true)
        || count(array_unique(str_split($baru))) === 1
        || strtolower($baru) === $emailLower
        || (strlen($emailPrefix) >= 5 && stripos($baru, $emailPrefix) !== false)
    ) {
        throw new InvalidArgumentException('Password terlalu mudah ditebak. Gunakan password yang lebih unik dan tidak memuat nama email Anda.');
    }
}
