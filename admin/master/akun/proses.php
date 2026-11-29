<?php
declare(strict_types=1);

require_once __DIR__ . '/_fungsi.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php', true, 303);
    exit;
}

$token = $_POST['csrf_token'] ?? null;
$tokenSesi = $_SESSION['csrf_akun'] ?? null;

if (
    !is_string($token)
    || !is_string($tokenSesi)
    || $tokenSesi === ''
    || !hash_equals($tokenSesi, $token)
) {
    akAlihkan(
        'index.php',
        'error',
        'Sesi formulir tidak valid. Muat ulang halaman lalu coba kembali.'
    );
}

$aksi = $_POST['aksi'] ?? null;

if (
    !is_string($aksi)
    || !in_array($aksi, ['simpan', 'status', 'password'], true)
) {
    akAlihkan('index.php', 'error', 'Aksi akun tidak dikenali.');
}

$id = filter_var(
    $_POST['id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 0]]
);

if ($id === false || $id === null || ($aksi !== 'simpan' && $id < 1)) {
    akAlihkan('index.php', 'error', 'Identitas akun tidak valid.');
}

$id = (int) $id;
$idAdmin = (int) $adminAkun['id_pengguna'];

$tujuanGagal = 'index.php';

if ($aksi === 'simpan') {
    $tujuanGagal = $id > 0
        ? 'index.php?halaman=edit&id=' . $id
        : 'index.php?halaman=tambah';
} elseif ($aksi === 'password') {
    $tujuanGagal = 'index.php?halaman=password&id=' . $id;
}

$nama = '';
$email = '';
$telepon = '';
$role = '';
$passwordAdmin = null;
$hashPassword = null;
$aktifBaru = null;
$transaksiAktif = false;
$profilSendiri = null;

try {
    if ($aksi === 'simpan') {
        foreach (['nama', 'email', 'no_telepon', 'role'] as $kolom) {
            if (!isset($_POST[$kolom]) || !is_string($_POST[$kolom])) {
                throw new DomainException('Isian akun tidak valid.');
            }
        }

        $nama = trim($_POST['nama']);
        $email = strtolower(trim($_POST['email']));
        $telepon = trim($_POST['no_telepon']);
        $role = $_POST['role'];

        // Tidak menyimpan password dalam sesi.
        $_SESSION['input_akun'] = [
            'id' => $id,
            'nama' => $nama,
            'email' => $email,
            'no_telepon' => $telepon,
            'role' => in_array($role, ['admin', 'staff', 'user'], true)
                ? $role
                : 'staff',
        ];

        if ($nama === '' || akPanjang($nama) > 100) {
            throw new DomainException(
                'Nama wajib diisi dan maksimal 100 karakter.'
            );
        }

        if (
            strlen($email) > 190
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            throw new DomainException(
                'Email tidak valid atau melebihi 190 karakter.'
            );
        }

        if (
            akPanjang($telepon) > 24
            || (
                $telepon !== ''
                && !preg_match('/\A\+?[0-9][0-9 ()-]*\z/', $telepon)
            )
        ) {
            throw new DomainException(
                'Nomor telepon maksimal 24 karakter. '
                . 'Gunakan angka, tanda + di awal, spasi, tanda kurung, '
                . 'atau tanda hubung.'
            );
        }

        if (!in_array($role, ['admin', 'staff', 'user'], true)) {
            throw new DomainException('Peran akun tidak valid.');
        }

        if ($id === 0) {
            $hashPassword = akPassword(
                $_POST['password'] ?? null,
                $_POST['konfirmasi_password'] ?? null
            );
        }
    } elseif ($aksi === 'password') {
        $passwordAdmin = $_POST['password_admin'] ?? null;

        if (
            !is_string($passwordAdmin)
            || $passwordAdmin === ''
            || strlen($passwordAdmin) > 4096
        ) {
            throw new DomainException(
                'Masukkan password akun admin yang sedang login.'
            );
        }

        // Validasi password baru dan konfirmasinya.
        $hashPassword = akPassword(
            $_POST['password'] ?? null,
            $_POST['konfirmasi_password'] ?? null
        );
    } else {
        $nilaiAktif = $_POST['aktif'] ?? null;

        if (
            !is_string($nilaiAktif)
            || !in_array($nilaiAktif, ['0', '1'], true)
        ) {
            throw new DomainException('Status akun tidak valid.');
        }

        $aktifBaru = (int) $nilaiAktif;
    }

    $koneksi->begin_transaction();
    $transaksiAktif = true;

    /*
     * Urutan penguncian dipertahankan agar perubahan akun oleh
     * beberapa admin tidak berjalan saling bertabrakan.
     */
    $hasilKunci = $koneksi->query("
        SELECT id_pengguna, role, aktif
        FROM pengguna
        ORDER BY id_pengguna
        FOR UPDATE
    ");

    $akunTerkunci = $hasilKunci->fetch_all(MYSQLI_ASSOC);
    $hasilKunci->free();

    $pelakuMasihAdmin = false;
    $jumlahAdminAktif = 0;

    foreach ($akunTerkunci as $baris) {
        if ($baris['role'] === 'admin' && (int) $baris['aktif'] === 1) {
            $jumlahAdminAktif++;

            if ((int) $baris['id_pengguna'] === $idAdmin) {
                $pelakuMasihAdmin = true;
            }
        }
    }

    if (!$pelakuMasihAdmin) {
        unset($_SESSION['input_akun']);
        $tujuanGagal = 'index.php';

        throw new DomainException(
            'Akses admin berubah. Permintaan tidak dapat diproses.'
        );
    }

    /*
     * Khusus perubahan password:
     * verifikasi password ADMIN PELAKU dari database.
     * ID pelaku berasal dari sesi yang sudah diperiksa wajibRole().
     */
    if ($aksi === 'password') {
        $stmt = akQuery(
            $koneksi,
            "
                SELECT password_hash
                FROM pengguna
                WHERE id_pengguna = ?
                  AND role = 'admin'
                  AND aktif = 1
                FOR UPDATE
            ",
            'i',
            [$idAdmin]
        );

        $kredensialAdmin = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (
            !$kredensialAdmin
            || !password_verify(
                $passwordAdmin,
                $kredensialAdmin['password_hash']
            )
        ) {
            throw new DomainException(
                $id === $idAdmin
                    ? 'Password saat ini tidak sesuai. Perubahan belum disimpan.'
                    : 'Password admin yang sedang login tidak sesuai. '
                        . 'Reset password belum diproses.'
            );
        }

        unset($kredensialAdmin, $passwordAdmin);
    }

    $akunLama = null;

    if ($id > 0) {
        $stmt = akQuery(
            $koneksi,
            "
                SELECT
                    id_pengguna, nama, email, no_telepon,
                    role, aktif, dibuat_pada
                FROM pengguna
                WHERE id_pengguna = ?
                FOR UPDATE
            ",
            'i',
            [$id]
        );

        $akunLama = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$akunLama) {
            throw new DomainException('Akun tidak ditemukan.');
        }

        $versi = $_POST['versi'] ?? null;

        if (
            !is_string($versi)
            || !hash_equals(akVersi($akunLama), $versi)
        ) {
            unset($_SESSION['input_akun']);
            $tujuanGagal = 'index.php';

            throw new DomainException(
                'Data akun berubah sejak halaman dibuka. '
                . 'Buka kembali akun sebelum melanjutkan.'
            );
        }
    }

    if ($aksi === 'simpan') {
        if ($id === $idAdmin && $role !== 'admin') {
            throw new DomainException(
                'Kamu tidak dapat menurunkan peran akun sendiri.'
            );
        }

        if (
            $akunLama
            && $akunLama['role'] === 'admin'
            && (int) $akunLama['aktif'] === 1
            && $role !== 'admin'
            && $jumlahAdminAktif <= 1
        ) {
            throw new DomainException(
                'Peran admin aktif terakhir tidak dapat diubah.'
            );
        }

        $stmt = akQuery(
            $koneksi,
            "
                SELECT id_pengguna
                FROM pengguna
                WHERE email = ?
                  AND id_pengguna <> ?
                LIMIT 1
            ",
            'si',
            [$email, $id]
        );

        $emailTerpakai = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($emailTerpakai) {
            throw new DomainException(
                'Email sudah digunakan oleh akun lain.'
            );
        }
    }

    $waktu = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
    $aksiLog = '';
    $ringkasan = '';
    $pesanSukses = '';

    if ($aksi === 'simpan' && $id === 0) {
        $nomorTelepon = $telepon !== '' ? $telepon : null;

        $stmt = akQuery(
            $koneksi,
            "
                INSERT INTO pengguna (
                    nama,
                    email,
                    no_telepon,
                    password_hash,
                    role,
                    aktif,
                    dibuat_pada
                )
                VALUES (?, ?, ?, ?, ?, 1, ?)
            ",
            'ssssss',
            [
                $nama,
                $email,
                $nomorTelepon,
                $hashPassword,
                $role,
                $waktu,
            ]
        );

        $id = (int) $koneksi->insert_id;
        $stmt->close();

        $aksiLog = 'tambah_akun';
        $ringkasan = 'Akun #' . $id
            . ' ditambahkan sebagai ' . akPeran($role) . '.';

        $pesanSukses = 'Akun berhasil ditambahkan dan langsung aktif.';
    } elseif ($aksi === 'simpan') {
        $nomorTelepon = $telepon !== '' ? $telepon : null;

        $stmt = akQuery(
            $koneksi,
            "
                UPDATE pengguna
                SET
                    nama = ?,
                    email = ?,
                    no_telepon = ?,
                    role = ?
                WHERE id_pengguna = ?
            ",
            'ssssi',
            [$nama, $email, $nomorTelepon, $role, $id]
        );
        $stmt->close();

        $aksiLog = 'edit_akun';

        $ringkasan = 'Profil akun #' . $id . ' diperbarui. Peran: '
            . akPeran($akunLama['role'])
            . ' → '
            . akPeran($role)
            . '.';

        $pesanSukses = 'Perubahan akun berhasil disimpan.';

        if ($id === $idAdmin) {
            $profilSendiri = [
                'id_pengguna' => $id,
                'nama' => $nama,
                'email' => $email,
                'role' => $role,
            ];
        }
    } elseif ($aksi === 'status') {
        if ($id === $idAdmin) {
            throw new DomainException(
                'Status aktif akun sendiri tidak dapat diubah melalui menu ini.'
            );
        }

        if ((int) $akunLama['aktif'] === $aktifBaru) {
            throw new DomainException(
                'Akun sudah memiliki status tersebut. Muat ulang daftar akun.'
            );
        }

        if (
            $aktifBaru === 0
            && $akunLama['role'] === 'admin'
            && (int) $akunLama['aktif'] === 1
            && $jumlahAdminAktif <= 1
        ) {
            throw new DomainException(
                'Admin aktif terakhir tidak dapat dinonaktifkan.'
            );
        }

        $stmt = akQuery(
            $koneksi,
            'UPDATE pengguna SET aktif = ? WHERE id_pengguna = ?',
            'ii',
            [$aktifBaru, $id]
        );
        $stmt->close();

        $aksiLog = $aktifBaru === 1
            ? 'aktifkan_akun'
            : 'nonaktifkan_akun';

        $ringkasan = 'Akun #' . $id
            . ($aktifBaru === 1 ? ' diaktifkan.' : ' dinonaktifkan.');

        $pesanSukses = $aktifBaru === 1
            ? 'Akun berhasil diaktifkan.'
            : 'Akun berhasil dinonaktifkan. Riwayatnya tetap tersimpan.';
    } else {
        $stmt = akQuery(
            $koneksi,
            'UPDATE pengguna SET password_hash = ? WHERE id_pengguna = ?',
            'si',
            [$hashPassword, $id]
        );
        $stmt->close();

        if ($id === $idAdmin) {
            $aksiLog = 'ubah_password';
            $ringkasan = 'Admin mengubah password akunnya sendiri.';
            $pesanSukses = 'Password akunmu berhasil diubah.';
        } else {
            $aksiLog = 'reset_password';
            $ringkasan = 'Password akun #' . $id . ' direset oleh admin.';
            $pesanSukses = 'Password akun yang dipilih berhasil direset.';
        }
    }

    // Log hanya menyimpan tindakan, tidak pernah isi password.
    $stmt = akQuery(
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
            VALUES (?, ?, 'pengguna', ?, ?, ?)
        ",
        'isiss',
        [$idAdmin, $aksiLog, $id, $ringkasan, $waktu]
    );
    $stmt->close();

    $koneksi->commit();
    $transaksiAktif = false;
} catch (Throwable $e) {
    if ($transaksiAktif) {
        try {
            $koneksi->rollback();
        } catch (Throwable $rollbackError) {
            error_log(
                'CAMPORA rollback akun gagal; kode='
                . $rollbackError->getCode()
            );
        }
    }

    if ($e instanceof DomainException) {
        akAlihkan($tujuanGagal, 'error', $e->getMessage());
    }

    if (
        $e instanceof mysqli_sql_exception
        && (int) $e->getCode() === 1062
    ) {
        akAlihkan(
            $tujuanGagal,
            'error',
            'Email sudah digunakan oleh akun lain.'
        );
    }

    // Tidak mencatat POST, hash, atau password dalam log kesalahan.
    error_log(
        'CAMPORA proses akun gagal; jenis=' . get_class($e)
        . '; kode=' . $e->getCode()
    );

    akAlihkan(
        $tujuanGagal,
        'error',
        'Perubahan belum dapat disimpan. Coba kembali. '
        . 'Jika mengisi password, masukkan ulang seluruh kolom password.'
    );
}

if ($profilSendiri !== null) {
    $_SESSION['pengguna'] = array_merge(
        $_SESSION['pengguna'] ?? [],
        $profilSendiri
    );
}

unset($_SESSION['input_akun']);

akAlihkan('index.php', 'sukses', $pesanSukses);