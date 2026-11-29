<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$adminArtikel = wajibRole($koneksi, ['admin']);

date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (
    !isset($_SESSION['csrf_artikel'])
    || !is_string($_SESSION['csrf_artikel'])
    || $_SESSION['csrf_artikel'] === ''
) {
    $_SESSION['csrf_artikel'] = bin2hex(random_bytes(32));
}

function arEscape($nilai): string
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function arQuery(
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

function arTanggal(?string $nilai): string
{
    if (!$nilai) {
        return 'Belum pernah diterbitkan';
    }

    return (new DateTimeImmutable($nilai))->format('d/m/Y H:i') . ' WIB';
}

function arVersi(array $artikel): string
{
    // Mendeteksi perubahan oleh admin lain sejak halaman dibuka.
    $data = [
        (string) $artikel['id_artikel'],
        (string) $artikel['id_penulis'],
        (string) $artikel['judul'],
        (string) $artikel['slug'],
        (string) $artikel['isi'],
        (string) ($artikel['gambar_sampul'] ?? ''),
        (string) $artikel['status_publikasi'],
        (string) ($artikel['diterbitkan_pada'] ?? ''),
    ];

    return hash(
        'sha256',
        json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
    );
}

function arGambarUrl(?string $path): ?string
{
    if (!$path) {
        return null;
    }

    // Hanya izinkan gambar dari folder artikel.
    if (
        !preg_match(
            '~\Aassets/imag/artikel/[a-zA-Z0-9_-]+\.(jpg|jpeg|png|webp)\z~',
            $path
        )
    ) {
        return null;
    }

    return '/campora/' . $path;
}

function arSlug(string $judul): string
{
    $dasar = strtolower($judul);
    $dasar = preg_replace('/[^a-z0-9]+/', '-', $dasar);
    $dasar = trim((string) $dasar, '-');
    $dasar = rtrim(substr($dasar, 0, 140), '-');

    if ($dasar === '') {
        $dasar = 'artikel';
    }

    // Akhiran acak menjaga keunikan tanpa bergantung pada judul.
    return $dasar . '-' . bin2hex(random_bytes(6));
}

function arUnggahGambar(string $root): ?string
{
    if (!isset($_FILES['gambar_sampul'])) {
        return null;
    }

    $file = $_FILES['gambar_sampul'];

    if (
        !is_array($file)
        || !isset($file['error'])
        || !is_int($file['error'])
    ) {
        throw new DomainException('Data unggahan gambar tidak valid.');
    }

    if ($file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if (
        $file['error'] === UPLOAD_ERR_INI_SIZE
        || $file['error'] === UPLOAD_ERR_FORM_SIZE
    ) {
        throw new DomainException('Ukuran gambar maksimal 2 MB.');
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new DomainException(
            'Unggahan gambar belum berhasil. Pilih gambar lalu coba kembali.'
        );
    }

    $sementara = $file['tmp_name'] ?? null;

    if (
        !is_string($sementara)
        || !is_uploaded_file($sementara)
    ) {
        throw new DomainException('Berkas unggahan tidak valid.');
    }

    $ukuran = filesize($sementara);

    if ($ukuran === false || $ukuran < 1 || $ukuran > 2 * 1024 * 1024) {
        throw new DomainException('Ukuran gambar harus antara 1 byte dan 2 MB.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($sementara);

    $format = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    if (!isset($format[$mime])) {
        throw new DomainException('Gunakan gambar JPG, PNG, atau WebP.');
    }

    $dimensi = @getimagesize($sementara);

    if (
        $dimensi === false
        || ($dimensi['mime'] ?? '') !== $mime
        || $dimensi[0] < 1
        || $dimensi[1] < 1
    ) {
        throw new DomainException('Isi berkas tidak dikenali sebagai gambar.');
    }

    if ($dimensi[0] > 8000 || $dimensi[1] > 8000) {
        throw new DomainException(
            'Dimensi gambar terlalu besar. Maksimal 8000 × 8000 piksel.'
        );
    }

    $folder = $root . '/assets/imag/artikel';

    if (!is_dir($folder)) {
        if (!@mkdir($folder, 0755, true) && !is_dir($folder)) {
            throw new RuntimeException('Folder gambar artikel tidak dapat dibuat.');
        }
    }

    $nama = 'artikel_' . bin2hex(random_bytes(16)) . '.' . $format[$mime];
    $path = 'assets/imag/artikel/' . $nama;

    if (!move_uploaded_file($sementara, $root . '/' . $path)) {
        throw new RuntimeException('Gambar artikel tidak dapat disimpan.');
    }

    return $path;
}

function arHapusGambar(string $root, ?string $path): void
{
    if (!$path) {
        return;
    }

    // Hanya hapus berkas yang dibuat oleh pengunggah modul ini.
    if (
        !preg_match(
            '~\Aassets/imag/artikel/artikel_[a-f0-9]{32}\.(jpg|png|webp)\z~',
            $path
        )
    ) {
        return;
    }

    $file = $root . '/' . $path;

    if (is_file($file) && !@unlink($file)) {
        error_log('CAMPORA: gambar artikel tidak dapat dihapus: ' . $path);
    }
}

function arAlihkan(
    string $tujuan,
    string $jenis,
    string $pesan
): void {
    $_SESSION['flash_artikel'] = [
        'jenis' => $jenis,
        'pesan' => $pesan,
    ];

    header('Location: ' . $tujuan, true, 303);
    exit;
}