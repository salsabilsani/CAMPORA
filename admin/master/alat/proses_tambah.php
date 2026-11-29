<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: tambah.php', true, 303);
    exit;
}

function inputTambah(string $key): string
{
    $nilai = $_POST[$key] ?? '';
    return is_string($nilai) ? trim($nilai) : '';
}

function kembaliKeForm(string $pesan, array $form): void
{
    $_SESSION['error_tambah_alat'] = $pesan;
    $_SESSION['form_tambah_alat'] = $form;

    header('Location: tambah.php', true, 303);
    exit;
}

function simpanFotoTambah(array $file, string $folder): ?string
{
    $status = $file['error'] ?? UPLOAD_ERR_NO_FILE;

    if ($status === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if ($status === UPLOAD_ERR_INI_SIZE || $status === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException('Ukuran foto maksimal 2 MB.');
    }

    $sementara = $file['tmp_name'] ?? null;

    if ($status !== UPLOAD_ERR_OK || !is_string($sementara) || !is_uploaded_file($sementara)) {
        throw new InvalidArgumentException('Foto gagal diterima. Silakan pilih ulang fotonya.');
    }

    $ukuran = filesize($sementara);

    if ($ukuran === false || $ukuran < 1 || $ukuran > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('Ukuran foto harus antara 1 byte dan 2 MB.');
    }

    $format = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($sementara);
    $info = @getimagesize($sementara);

    if (!isset($format[$mime]) || !$info || ($info['mime'] ?? '') !== $mime) {
        throw new InvalidArgumentException('Pilih gambar JPG, PNG, atau WebP yang valid.');
    }

    if (!is_dir($folder) && !@mkdir($folder, 0755, true) && !is_dir($folder)) {
        throw new RuntimeException('Folder foto alat gagal dibuat.');
    }

    $namaFile = bin2hex(random_bytes(16)) . '.' . $format[$mime];

    if (!move_uploaded_file($sementara, $folder . '/' . $namaFile)) {
        throw new RuntimeException('Foto alat gagal disimpan.');
    }

    return $namaFile;
}

// Browser mengirim nilai "1" hanya ketika kotak dicentang.
$form = [
    'nama'      => inputTambah('nama'),
    'kategori'  => inputTambah('kategori'),
    'deskripsi' => inputTambah('deskripsi'),
    'tarif'     => inputTambah('tarif'),
    'jumlah'    => inputTambah('jumlah'),
    'aktif'     => inputTambah('aktif') === '1' ? '1' : '0',
];

$tokenSesi = $_SESSION['token_tambah_alat'] ?? null;

if (!is_string($tokenSesi) || !hash_equals($tokenSesi, inputTambah('token'))) {
    kembaliKeForm(
        'Form sudah kedaluwarsa atau sudah dikirim. Periksa daftar alat sebelum mencoba lagi.',
        $form
    );
}

$folderFoto = $root . '/assets/imag/alat';
$namaFoto = null;
$dalamTransaksi = false;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    if (!preg_match('/^.{1,150}$/uD', $form['nama'])) {
        throw new InvalidArgumentException('Nama alat wajib diisi, maksimal 150 karakter.');
    }

    if ($form['deskripsi'] === '' || strlen($form['deskripsi']) > 65535) {
        throw new InvalidArgumentException('Isi deskripsi alat dan pastikan teks tidak terlalu panjang.');
    }

    if (!preg_match('/^[0-9]{1,12}$/D', $form['tarif'])) {
        throw new InvalidArgumentException('Tarif harus berupa angka rupiah, maksimal 12 digit.');
    }

    $jumlahUnit = filter_var($form['jumlah'], FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0, 'max_range' => 500],
    ]);

    if ($jumlahUnit === false) {
        throw new InvalidArgumentException('Jumlah unit awal harus antara 0 dan 500.');
    }

    $idKategori = filter_var($form['kategori'], FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);

    if ($idKategori === false) {
        throw new InvalidArgumentException('Pilih kategori alat yang tersedia.');
    }

    $cek = $koneksi->prepare('SELECT id_kategori FROM kategori WHERE id_kategori = ?');
    $cek->bind_param('i', $idKategori);
    $cek->execute();
    $kategoriAda = $cek->get_result()->fetch_assoc();
    $cek->close();

    if (!$kategoriAda) {
        throw new InvalidArgumentException('Kategori tidak ditemukan. Silakan pilih kategori lain.');
    }

    $namaFoto = simpanFotoTambah($_FILES['foto'] ?? [], $folderFoto);
    $aktif = (int) $form['aktif'];
    $labelStatus = $aktif === 1 ? 'Aktif' : 'Nonaktif';

    $koneksi->begin_transaction();
    $dalamTransaksi = true;

    $stmt = $koneksi->prepare("
        INSERT INTO alat (id_kategori, nama_alat, deskripsi, tarif_harian, foto, aktif)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $stmt->bind_param(
        'issssi',
        $idKategori,
        $form['nama'],
        $form['deskripsi'],
        $form['tarif'],
        $namaFoto,
        $aktif
    );
    $stmt->execute();
    $idAlat = (int) $koneksi->insert_id;
    $stmt->close();

    if ($jumlahUnit > 0) {
        $stmtUnit = $koneksi->prepare("
            INSERT INTO unit_alat (id_alat, kode_unit, status_fisik)
            VALUES (?, ?, 'layak')
        ");

        $kodeUnit = '';
        $stmtUnit->bind_param('is', $idAlat, $kodeUnit);

        for ($nomor = 1; $nomor <= $jumlahUnit; $nomor++) {
            $kodeUnit = sprintf('ALT-%d-%03d', $idAlat, $nomor);
            $stmtUnit->execute();
        }

        $stmtUnit->close();
    }

    $idPelaku = (int) $admin['id_pengguna'];
    $ringkasan = sprintf(
        'Menambahkan %s dengan %d unit awal. Status: %s.',
        $form['nama'],
        $jumlahUnit,
        $labelStatus
    );

    $stmtLog = $koneksi->prepare("
        INSERT INTO log_aktivitas (id_pelaku, aksi, jenis_objek, id_objek, ringkasan)
        VALUES (?, 'tambah_alat', 'alat', ?, ?)
    ");
    $stmtLog->bind_param('iis', $idPelaku, $idAlat, $ringkasan);
    $stmtLog->execute();
    $stmtLog->close();

    $koneksi->commit();
    $dalamTransaksi = false;

    unset($_SESSION['token_tambah_alat']);
    $_SESSION['pesan_alat'] = sprintf(
        '%s berhasil ditambahkan dengan %d unit awal. Status: %s.',
        $form['nama'],
        $jumlahUnit,
        $labelStatus
    );

    header('Location: index.php', true, 303);
    exit;
} catch (Throwable $exception) {
    if ($dalamTransaksi) {
        $koneksi->rollback();
    }

    if ($namaFoto !== null && is_file($folderFoto . '/' . $namaFoto)) {
        unlink($folderFoto . '/' . $namaFoto);
    }

    if ($exception instanceof InvalidArgumentException) {
        $pesan = $exception->getMessage();
    } else {
        error_log('CAMPORA tambah alat: ' . $exception->getMessage());
        $pesan = 'Alat gagal disimpan. Silakan periksa koneksi database dan folder foto.';
    }

    if (isset($_FILES['foto']['error']) && $_FILES['foto']['error'] !== UPLOAD_ERR_NO_FILE) {
        $pesan .= ' Pilih ulang foto sebelum menyimpan.';
    }

    kembaliKeForm($pesan, $form);
}