<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

function kembaliKeDaftar(string $pesan): void
{
    $_SESSION['pesan_alat'] = $pesan;
    header('Location: index.php', true, 303);
    exit;
}

function inputEdit(string $nama): string
{
    $nilai = $_POST[$nama] ?? '';
    return is_string($nilai) ? trim($nilai) : '';
}

function simpanFotoEdit(array $file, string $folder): ?string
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

    $namaFoto = bin2hex(random_bytes(16)) . '.' . $format[$mime];

    if (!move_uploaded_file($sementara, $folder . '/' . $namaFoto)) {
        throw new RuntimeException('Foto baru gagal disimpan.');
    }

    return $namaFoto;
}

function tambahUnitFisik(mysqli $koneksi, int $idAlat, int $jumlah): void
{
    if ($jumlah === 0) {
        return;
    }

    // Baris induk alat sudah dikunci oleh transaksi pemanggil.
    $cek = $koneksi->prepare("
        SELECT kode_unit
        FROM unit_alat
        WHERE id_alat = ?
        FOR UPDATE
    ");
    $cek->bind_param('i', $idAlat);
    $cek->execute();
    $hasil = $cek->get_result();

    $nomorTerakhir = 0;
    $pola = '/^ALT-' . $idAlat . '-([0-9]+)$/iD';

    while ($unit = $hasil->fetch_assoc()) {
        if (preg_match($pola, $unit['kode_unit'], $cocok)) {
            $nomorTerakhir = max($nomorTerakhir, (int) $cocok[1]);
        }
    }
    $cek->close();

    $stmt = $koneksi->prepare("
        INSERT INTO unit_alat (id_alat, kode_unit, status_fisik)
        VALUES (?, ?, 'layak')
    ");
    $kodeUnit = '';
    $stmt->bind_param('is', $idAlat, $kodeUnit);

    for ($urutan = 1; $urutan <= $jumlah; $urutan++) {
        $kodeUnit = sprintf('ALT-%d-%03d', $idAlat, $nomorTerakhir + $urutan);
        $stmt->execute();
    }

    $stmt->close();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php', true, 303);
    exit;
}

$idAlat = filter_var(inputEdit('id'), FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

if ($idAlat === false) {
    kembaliKeDaftar('Pilih alat yang ingin diedit.');
}

$alamatEdit = 'edit.php?id=' . $idAlat;
$tokenSesi = $_SESSION['token_edit_alat'][$idAlat] ?? null;

if (!is_string($tokenSesi) || !hash_equals($tokenSesi, inputEdit('token'))) {
    $_SESSION['koreksi_edit_alat'][$idAlat] = [
        'pesan' => 'Form sudah kedaluwarsa atau sudah dikirim. Periksa jumlah unit sebelum menyimpan lagi.',
    ];
    header('Location: ' . $alamatEdit, true, 303);
    exit;
}

$form = [
    'nama'      => inputEdit('nama'),
    'kategori'  => inputEdit('kategori'),
    'deskripsi' => inputEdit('deskripsi'),
    'tarif'     => inputEdit('tarif'),
    'aktif'     => inputEdit('aktif') === '1' ? '1' : '0',
    'tambahan'  => isset($_POST['tambahan']) ? inputEdit('tambahan') : '0',
];

$folderFoto = $root . '/assets/imag/alat';
$fotoBaru = null;
$fotoLama = null;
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

    $tambahan = filter_var($form['tambahan'], FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0, 'max_range' => 500],
    ]);

    if ($tambahan === false) {
        throw new InvalidArgumentException('Jumlah unit tambahan harus berupa bilangan bulat antara 0 dan 500.');
    }

    $idKategori = filter_var($form['kategori'], FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);

    if ($idKategori === false) {
        throw new InvalidArgumentException('Pilih kategori yang tersedia.');
    }

    $cek = $koneksi->prepare('SELECT id_kategori FROM kategori WHERE id_kategori = ?');
    $cek->bind_param('i', $idKategori);
    $cek->execute();
    $kategoriAda = $cek->get_result()->fetch_assoc();
    $cek->close();

    if (!$kategoriAda) {
        throw new InvalidArgumentException('Kategori sudah tidak tersedia. Pilih kategori lain.');
    }

    $fotoBaru = simpanFotoEdit($_FILES['foto'] ?? [], $folderFoto);

    $koneksi->begin_transaction();
    $dalamTransaksi = true;

    $cek = $koneksi->prepare('SELECT foto FROM alat WHERE id_alat = ? FOR UPDATE');
    $cek->bind_param('i', $idAlat);
    $cek->execute();
    $alat = $cek->get_result()->fetch_assoc();
    $cek->close();

    if (!$alat) {
        throw new InvalidArgumentException('Alat sudah tidak tersedia dalam inventaris.');
    }

    $fotoLama = $alat['foto'];
    $fotoSimpan = $fotoBaru ?? $fotoLama;
    $aktif = (int) $form['aktif'];
    $labelStatus = $aktif === 1 ? 'Aktif' : 'Nonaktif';

    $stmt = $koneksi->prepare("
        UPDATE alat
        SET id_kategori = ?, nama_alat = ?, deskripsi = ?,
            tarif_harian = ?, foto = ?, aktif = ?
        WHERE id_alat = ?
    ");
    $stmt->bind_param(
        'issssii',
        $idKategori,
        $form['nama'],
        $form['deskripsi'],
        $form['tarif'],
        $fotoSimpan,
        $aktif,
        $idAlat
    );
    $stmt->execute();
    $stmt->close();

    tambahUnitFisik($koneksi, $idAlat, $tambahan);

    $ringkasan = sprintf('Memperbarui %s. Status katalog: %s.', $form['nama'], $labelStatus);
    if ($tambahan > 0) {
        $ringkasan .= sprintf(' Menambahkan %d unit fisik dengan kondisi layak.', $tambahan);
    }

    $idPelaku = (int) $admin['id_pengguna'];
    $log = $koneksi->prepare("
        INSERT INTO log_aktivitas (id_pelaku, aksi, jenis_objek, id_objek, ringkasan)
        VALUES (?, 'edit_alat', 'alat', ?, ?)
    ");
    $log->bind_param('iis', $idPelaku, $idAlat, $ringkasan);
    $log->execute();
    $log->close();

    $koneksi->commit();
    $dalamTransaksi = false;
} catch (Throwable $exception) {
    if ($dalamTransaksi) {
        $koneksi->rollback();
    }

    if ($fotoBaru !== null && is_file($folderFoto . '/' . $fotoBaru)) {
        unlink($folderFoto . '/' . $fotoBaru);
    }

    if ($exception instanceof InvalidArgumentException) {
        $pesan = $exception->getMessage();
    } else {
        error_log('CAMPORA edit alat: ' . $exception->getMessage());
        $pesan = 'Perubahan gagal disimpan. Periksa daftar alat sebelum mencoba lagi.';
    }

    if (isset($_FILES['foto']['error']) && $_FILES['foto']['error'] !== UPLOAD_ERR_NO_FILE) {
        $pesan .= ' Pilih ulang foto jika ingin menggantinya.';
    }

    $_SESSION['koreksi_edit_alat'][$idAlat] = [
        'form'  => $form,
        'pesan' => $pesan,
    ];

    header('Location: ' . $alamatEdit, true, 303);
    exit;
}

unset($_SESSION['token_edit_alat'][$idAlat], $_SESSION['koreksi_edit_alat'][$idAlat]);

// Hapus foto unggahan lama hanya setelah perubahan berhasil disimpan.
if ($fotoBaru !== null && is_string($fotoLama)
    && preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/D', $fotoLama)) {
    try {
        $cek = $koneksi->prepare('SELECT id_alat FROM alat WHERE foto = ? LIMIT 1');
        $cek->bind_param('s', $fotoLama);
        $cek->execute();
        $masihDipakai = $cek->get_result()->fetch_assoc();
        $cek->close();

        $lokasiLama = $folderFoto . '/' . $fotoLama;
        if (!$masihDipakai && is_file($lokasiLama)) {
            unlink($lokasiLama);
        }
    } catch (mysqli_sql_exception $exception) {
        error_log('CAMPORA pembersihan foto lama: ' . $exception->getMessage());
    }
}

$pesan = sprintf('%s berhasil diperbarui. Status: %s.', $form['nama'], $labelStatus);
if ($tambahan > 0) {
    $pesan .= sprintf(' %d unit baru berhasil ditambahkan.', $tambahan);
}

kembaliKeDaftar($pesan);