<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

function kembaliKeAlat(): void
{
    header('Location: index.php', true, 303);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    kembaliKeAlat();
}

$token = $_POST['token'] ?? null;
$tokenSesi = $_SESSION['token_aksi_alat'] ?? null;

if (!is_string($token) || !is_string($tokenSesi) || !hash_equals($tokenSesi, $token)) {
    $_SESSION['error_aksi_alat'] = 'Sesi formulir kedaluwarsa. Silakan coba lagi.';
    kembaliKeAlat();
}

$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
$aksi = $_POST['aksi'] ?? '';

if (!$id || !in_array($aksi, ['aktifkan', 'nonaktifkan', 'hapus'], true)) {
    $_SESSION['error_aksi_alat'] = 'Pilihan alat atau aksi tidak valid.';
    kembaliKeAlat();
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$dalamTransaksi = false;
$fotoTerhapus = null;

try {
    $koneksi->begin_transaction();
    $dalamTransaksi = true;

    $stmt = $koneksi->prepare("
        SELECT nama_alat, aktif, foto
        FROM alat
        WHERE id_alat = ?
        FOR UPDATE
    ");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $alat = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$alat) {
        $koneksi->rollback();
        $_SESSION['error_aksi_alat'] = 'Alat ini sudah tidak tersedia.';
        kembaliKeAlat();
    }

    $nama = $alat['nama_alat'];
    $aktif = (int) $alat['aktif'];

    if ($aksi === 'hapus') {
        // Kunci unit sebelum memeriksa riwayat dan menghapusnya.
        $stmt = $koneksi->prepare("
            SELECT id_unit FROM unit_alat WHERE id_alat = ? FOR UPDATE
        ");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->store_result();
        $stmt->close();

        $stmt = $koneksi->prepare("
            SELECT
                EXISTS(
                    SELECT 1 FROM detail_reservasi WHERE id_alat = ?
                ) AS pernah_dipesan,
                EXISTS(
                    SELECT 1
                    FROM alokasi_unit AS alokasi
                    JOIN unit_alat AS unit ON unit.id_unit = alokasi.id_unit
                    WHERE unit.id_alat = ?
                ) AS pernah_dialokasikan,
                EXISTS(
                    SELECT 1 FROM detail_paket WHERE id_alat = ?
                ) AS ada_di_paket
        ");
        $stmt->bind_param('iii', $id, $id, $id);
        $stmt->execute();
        $relasi = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $alasan = '';

        if ($relasi['pernah_dipesan'] || $relasi['pernah_dialokasikan']) {
            $alasan = "$nama memiliki riwayat transaksi penyewaan.";
        } elseif ($relasi['ada_di_paket']) {
            $alasan = "$nama masih menjadi bagian dari paket sewa.";
        }

        if ($alasan !== '') {
            $koneksi->rollback();
            $_SESSION['hapus_alat_terhalang'] = [
                'id'    => $id,
                'aktif' => $aktif,
                'pesan' => $alasan . ($aktif
                    ? ' Kamu bisa menonaktifkannya dari katalog.'
                    : ' Status alat saat ini Nonaktif.'),
            ];
            kembaliKeAlat();
        }

        $stmt = $koneksi->prepare('DELETE FROM unit_alat WHERE id_alat = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();

        $stmt = $koneksi->prepare('DELETE FROM alat WHERE id_alat = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();

        $aksiLog = 'hapus_alat';
        $ringkasan = "$nama berhasil dihapus.";
        $fotoTerhapus = $alat['foto'];
    } else {
        $statusTujuan = $aksi === 'aktifkan' ? 1 : 0;
        $label = $statusTujuan ? 'Aktif' : 'Nonaktif';

        // Pengiriman ulang memakai status tujuan yang sama.
        if ($aktif === $statusTujuan) {
            $koneksi->commit();
            $_SESSION['pesan_alat'] = "$nama sudah berstatus $label.";
            kembaliKeAlat();
        }

        $stmt = $koneksi->prepare('UPDATE alat SET aktif = ? WHERE id_alat = ?');
        $stmt->bind_param('ii', $statusTujuan, $id);
        $stmt->execute();
        $stmt->close();

        $aksiLog = $statusTujuan ? 'aktifkan_alat' : 'nonaktifkan_alat';
        $ringkasan = "Status katalog $nama berhasil diubah menjadi $label.";
    }

    $idAdmin = (int) $admin['id_pengguna'];
    $stmt = $koneksi->prepare("
        INSERT INTO log_aktivitas (id_pelaku, aksi, jenis_objek, id_objek, ringkasan)
        VALUES (?, ?, 'alat', ?, ?)
    ");
    $stmt->bind_param('isis', $idAdmin, $aksiLog, $id, $ringkasan);
    $stmt->execute();
    $stmt->close();

    $koneksi->commit();
    $dalamTransaksi = false;
    $_SESSION['pesan_alat'] = $ringkasan;
} catch (mysqli_sql_exception $exception) {
    if ($dalamTransaksi) {
        $koneksi->rollback();
    }

    error_log('CAMPORA aksi alat: ' . $exception->getMessage());

    if ($aksi === 'hapus' && $exception->getCode() === 1451 && isset($alat['nama_alat'])) {
        $_SESSION['hapus_alat_terhalang'] = [
            'id'    => $id,
            'aktif' => (int) $alat['aktif'],
            'pesan' => 'Alat masih digunakan oleh data terkait sehingga penghapusan dibatalkan.',
        ];
    } else {
        $_SESSION['error_aksi_alat'] = 'Perubahan gagal disimpan. Silakan coba lagi.';
    }

    kembaliKeAlat();
}

// Bersihkan foto unggahan setelah penghapusan database berhasil.
if (is_string($fotoTerhapus) && preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/D', $fotoTerhapus)) {
    try {
        $stmt = $koneksi->prepare('SELECT id_alat FROM alat WHERE foto = ? LIMIT 1');
        $stmt->bind_param('s', $fotoTerhapus);
        $stmt->execute();
        $masihDipakai = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $lokasi = $root . '/assets/imag/alat/' . $fotoTerhapus;
        if (!$masihDipakai && is_file($lokasi)) {
            unlink($lokasi);
        }
    } catch (mysqli_sql_exception $exception) {
        error_log('CAMPORA pembersihan foto: ' . $exception->getMessage());
    }
}

kembaliKeAlat();