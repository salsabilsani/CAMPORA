<?php
declare(strict_types=1);

require_once __DIR__ . '/_fungsi.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php', true, 303);
    exit;
}

$token = $_POST['csrf_token'] ?? null;
$tokenSesi = $_SESSION['csrf_artikel'] ?? null;

if (
    !is_string($token)
    || !is_string($tokenSesi)
    || $tokenSesi === ''
    || !hash_equals($tokenSesi, $token)
) {
    arAlihkan(
        'index.php',
        'error',
        'Sesi formulir tidak valid. Muat ulang halaman lalu coba kembali.'
    );
}

$aksi = $_POST['aksi'] ?? null;

if (
    !is_string($aksi)
    || !in_array($aksi, ['simpan', 'status', 'hapus'], true)
) {
    arAlihkan('index.php', 'error', 'Aksi artikel tidak dikenali.');
}

$idInput = $_POST['id'] ?? null;

$id = filter_var(
    $idInput,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 0]]
);

if ($id === false || $id === null || ($aksi !== 'simpan' && $id < 1)) {
    arAlihkan('index.php', 'error', 'Identitas artikel tidak valid.');
}

$id = (int) $id;
$idAdmin = (int) ($adminArtikel['id_pengguna'] ?? 0);

if ($idAdmin < 1) {
    arAlihkan('index.php', 'error', 'Identitas admin tidak ditemukan.');
}

$tujuanGagal = 'index.php';

if ($aksi === 'simpan') {
    $tujuanGagal = $id > 0
        ? 'index.php?halaman=edit&id=' . $id
        : 'index.php?halaman=tambah';
}

$judul = '';
$isi = '';
$status = 'draf';
$gambarBaru = null;
$gambarDihapus = null;
$transaksiAktif = false;
$berhasilCommit = false;

try {
    if ($aksi === 'simpan') {
        $judulInput = $_POST['judul'] ?? null;
        $isiInput = $_POST['isi'] ?? null;
        $statusInput = $_POST['status_publikasi'] ?? null;

        if (
            !is_string($judulInput)
            || !is_string($isiInput)
            || !is_string($statusInput)
        ) {
            throw new DomainException('Isian artikel tidak valid.');
        }

        $judul = trim($judulInput);
        $isi = trim($isiInput);
        $status = $statusInput;

        $_SESSION['input_artikel'] = [
            'id' => $id,
            'judul' => $judul,
            'isi' => $isi,
            'status_publikasi' => in_array($status, ['draf', 'terbit'], true)
                ? $status
                : 'draf',
        ];

        if (!preg_match('//u', $judul) || !preg_match('//u', $isi)) {
            throw new DomainException('Teks artikel memuat karakter yang tidak valid.');
        }

        $panjangJudul = preg_match_all('/./us', $judul);

        if (
            $judul === ''
            || $panjangJudul === false
            || $panjangJudul > 180
        ) {
            throw new DomainException(
                'Judul wajib diisi dan maksimal 180 karakter.'
            );
        }

        if ($isi === '') {
            throw new DomainException('Isi artikel wajib diisi.');
        }

        // Kolom isi menggunakan TEXT, batasnya dihitung dalam byte.
        if (strlen($isi) > 65535) {
            throw new DomainException(
                'Isi artikel terlalu panjang. Ringkas menjadi kurang dari 64 KB teks.'
            );
        }

        if (!in_array($status, ['draf', 'terbit'], true)) {
            throw new DomainException('Status publikasi tidak valid.');
        }

        $hapusSampul = ($_POST['hapus_sampul'] ?? '') === '1';

        $gambarBaru = arUnggahGambar($root);

        if ($hapusSampul && $gambarBaru !== null) {
            throw new DomainException(
                'Pilih salah satu: hapus sampul atau unggah sampul pengganti.'
            );
        }
    } elseif ($aksi === 'status') {
        $statusInput = $_POST['status_publikasi'] ?? null;

        if (
            !is_string($statusInput)
            || !in_array($statusInput, ['draf', 'terbit'], true)
        ) {
            throw new DomainException('Status publikasi tidak valid.');
        }

        $status = $statusInput;
    }

    $koneksi->begin_transaction();
    $transaksiAktif = true;

    $artikelLama = null;

    if ($id > 0) {
        $stmt = arQuery(
            $koneksi,
            "
                SELECT *
                FROM artikel
                WHERE id_artikel = ?
                FOR UPDATE
            ",
            'i',
            [$id]
        );

        $artikelLama = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$artikelLama) {
            throw new DomainException(
                'Artikel tidak ditemukan atau sudah dihapus.'
            );
        }

        $versi = $_POST['versi'] ?? null;

        if (
            !is_string($versi)
            || !hash_equals(arVersi($artikelLama), $versi)
        ) {
            // Jangan menampilkan kembali isian lama di atas versi yang baru.
            unset($_SESSION['input_artikel']);
            $tujuanGagal = 'index.php';

            throw new DomainException(
                'Artikel berubah sejak halaman dibuka. '
                . 'Buka kembali artikel dan periksa perubahan terbaru.'
            );
        }
    }

    $waktu = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
    $aksiLog = '';
    $ringkasan = '';
    $pesanSukses = '';

    if ($aksi === 'simpan' && $id === 0) {
        $slug = arSlug($judul);
        $tanggalTerbit = $status === 'terbit' ? $waktu : null;

        $stmt = arQuery(
            $koneksi,
            "
                INSERT INTO artikel (
                    id_penulis,
                    judul,
                    slug,
                    isi,
                    gambar_sampul,
                    status_publikasi,
                    diterbitkan_pada
                )
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ",
            'issssss',
            [
                $idAdmin,
                $judul,
                $slug,
                $isi,
                $gambarBaru,
                $status,
                $tanggalTerbit,
            ]
        );

        $id = (int) $koneksi->insert_id;
        $stmt->close();

        $aksiLog = 'tambah_artikel';
        $ringkasan = 'Artikel #' . $id . ' ditambahkan dengan status ' . $status . '.';
        $pesanSukses = 'Artikel berhasil ditambahkan sebagai ' . $status . '.';
    } elseif ($aksi === 'simpan') {
        $gambar = $artikelLama['gambar_sampul'];

        if ($gambarBaru !== null) {
            $gambarDihapus = $gambar;
            $gambar = $gambarBaru;
        } elseif ($hapusSampul) {
            $gambarDihapus = $gambar;
            $gambar = null;
        }

        // Waktu terbit pertama dipertahankan ketika diedit atau dijadikan draf.
        $tanggalTerbit = $artikelLama['diterbitkan_pada'];

        if ($status === 'terbit' && $tanggalTerbit === null) {
            $tanggalTerbit = $waktu;
        }

        $stmt = arQuery(
            $koneksi,
            "
                UPDATE artikel
                SET
                    judul = ?,
                    isi = ?,
                    gambar_sampul = ?,
                    status_publikasi = ?,
                    diterbitkan_pada = ?
                WHERE id_artikel = ?
            ",
            'sssssi',
            [
                $judul,
                $isi,
                $gambar,
                $status,
                $tanggalTerbit,
                $id,
            ]
        );
        $stmt->close();

        $aksiLog = 'edit_artikel';
        $ringkasan = 'Artikel #' . $id . ' diperbarui dengan status ' . $status . '.';
        $pesanSukses = 'Perubahan artikel berhasil disimpan.';
    } elseif ($aksi === 'status') {
        if ($artikelLama['status_publikasi'] === $status) {
            throw new DomainException(
                'Artikel sudah berstatus ' . $status . '. Muat ulang daftar artikel.'
            );
        }

        if (
            $status === 'terbit'
            && (
                trim($artikelLama['judul']) === ''
                || trim($artikelLama['isi']) === ''
            )
        ) {
            throw new DomainException(
                'Lengkapi judul dan isi artikel sebelum menerbitkan.'
            );
        }

        $tanggalTerbit = $artikelLama['diterbitkan_pada'];

        if ($status === 'terbit' && $tanggalTerbit === null) {
            $tanggalTerbit = $waktu;
        }

        $stmt = arQuery(
            $koneksi,
            "
                UPDATE artikel
                SET status_publikasi = ?, diterbitkan_pada = ?
                WHERE id_artikel = ?
            ",
            'ssi',
            [$status, $tanggalTerbit, $id]
        );
        $stmt->close();

        $aksiLog = $status === 'terbit'
            ? 'terbitkan_artikel'
            : 'drafkan_artikel';

        $ringkasan = 'Status artikel #' . $id . ' diubah menjadi ' . $status . '.';

        $pesanSukses = $status === 'terbit'
            ? 'Artikel berhasil diterbitkan.'
            : 'Artikel berhasil dijadikan draf.';
    } else {
        $gambarDihapus = $artikelLama['gambar_sampul'];

        $stmt = arQuery(
            $koneksi,
            'DELETE FROM artikel WHERE id_artikel = ?',
            'i',
            [$id]
        );

        if ($stmt->affected_rows !== 1) {
            $stmt->close();
            throw new DomainException('Artikel belum dapat dihapus.');
        }

        $stmt->close();

        $aksiLog = 'hapus_artikel';
        $ringkasan = 'Artikel #' . $id . ' dihapus.';
        $pesanSukses = 'Artikel berhasil dihapus.';
    }

    $stmt = arQuery(
        $koneksi,
        "
            INSERT INTO log_aktivitas (
                id_pelaku,
                aksi,
                jenis_objek,
                id_objek,
                ringkasan,
                dibuat_pada
            )
            VALUES (?, ?, 'artikel', ?, ?, ?)
        ",
        'isiss',
        [$idAdmin, $aksiLog, $id, $ringkasan, $waktu]
    );
    $stmt->close();

    $koneksi->commit();
    $transaksiAktif = false;
    $berhasilCommit = true;
} catch (Throwable $e) {
    if ($transaksiAktif) {
        try {
            $koneksi->rollback();
        } catch (Throwable $rollbackError) {
            error_log(
                'CAMPORA rollback artikel: ' . $rollbackError->getMessage()
            );
        }
    }

    if (!$berhasilCommit && $gambarBaru !== null) {
        arHapusGambar($root, $gambarBaru);
    }

    if ($e instanceof DomainException) {
        arAlihkan($tujuanGagal, 'error', $e->getMessage());
    }

    error_log('CAMPORA proses artikel: ' . $e->getMessage());

    arAlihkan(
        $tujuanGagal,
        'error',
        'Artikel belum dapat disimpan. Coba kembali. '
        . 'Jika mengunggah gambar, pilih ulang berkasnya.'
    );
}

// Bersihkan gambar lama setelah perubahan database berhasil.
if ($gambarDihapus !== null) {
    try {
        $stmt = arQuery(
            $koneksi,
            'SELECT id_artikel FROM artikel WHERE gambar_sampul = ? LIMIT 1',
            's',
            [$gambarDihapus]
        );

        $masihDipakai = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$masihDipakai) {
            arHapusGambar($root, $gambarDihapus);
        }
    } catch (Throwable $e) {
        // Artikel tetap berhasil disimpan meskipun pembersihan berkas gagal.
        error_log('CAMPORA pembersihan sampul: ' . $e->getMessage());
    }
}

unset($_SESSION['input_artikel']);

arAlihkan('index.php', 'sukses', $pesanSukses);