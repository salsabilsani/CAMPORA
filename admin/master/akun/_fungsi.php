<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$adminAkun = wajibRole($koneksi, ['admin']);

date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (
    !isset($_SESSION['csrf_akun'])
    || !is_string($_SESSION['csrf_akun'])
    || $_SESSION['csrf_akun'] === ''
) {
    $_SESSION['csrf_akun'] = bin2hex(random_bytes(32));
}

function akEscape($nilai): string
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function akQuery(
    mysqli $db,
    string $sql,
    string $tipe = '',
    array $parameter = []
): mysqli_stmt {
    $stmt = $db->prepare($sql);

    if ($tipe !== '') {
        $stmt->bind_param($tipe, ...$parameter);
    }

    $stmt->execute();

    return $stmt;
}

function akPeran(string $role): string
{
    return [
        'admin' => 'Admin',
        'staff' => 'Staf',
        'user' => 'Penyewa',
    ][$role] ?? $role;
}

function akVersi(array $akun): string
{
    return hash('sha256', json_encode([
        (int) $akun['id_pengguna'],
        $akun['nama'],
        $akun['email'],
        $akun['no_telepon'] ?? '',
        $akun['role'],
        (int) $akun['aktif'],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

function akPanjang(string $teks): int
{
    if (!preg_match('//u', $teks)) {
        throw new DomainException('Teks mengandung karakter yang tidak valid.');
    }

    return (int) preg_match_all('/./us', $teks);
}

function akPassword($password, $konfirmasi): string
{
    if (!is_string($password) || !is_string($konfirmasi)) {
        throw new DomainException('Password dan konfirmasinya wajib diisi.');
    }

    if (
        akPanjang($password) < 8
        || strlen($password) > 72
        || str_contains($password, "\0")
    ) {
        throw new DomainException(
            'Password minimal 8 karakter dan maksimal 72 byte. '
            . 'Untuk huruf atau angka biasa, batasnya 72 karakter.'
        );
    }

    if ($password !== $konfirmasi) {
        throw new DomainException('Konfirmasi password tidak sama.');
    }

    return password_hash($password, PASSWORD_BCRYPT);
}

function akAlihkan(
    string $tujuan,
    string $jenis,
    string $pesan
): void {
    $_SESSION['flash_akun'] = [
        'jenis' => $jenis,
        'pesan' => $pesan,
    ];

    header('Location: ' . $tujuan, true, 303);
    exit;
}