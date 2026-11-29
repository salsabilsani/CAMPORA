<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

function kembaliKeDaftarUnit(string $jenis, string $pesan): void
{
    $_SESSION[$jenis] = $pesan;
    header('Location: index.php', true, 303);
    exit;
}

function teksUnit($nilai): string
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

$idUnit = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

if (!$idUnit) {
    kembaliKeDaftarUnit('error_unit', 'Pilih unit yang ingin diedit.');
}

$labelKondisi = [
    'layak'                => 'Layak',
    'rusak'                => 'Rusak',
    'hilang'               => 'Hilang',
    'disewa'               => 'Disewa',
    'menunggu_pemeriksaan' => 'Menunggu pemeriksaan',
];

$kondisiManual = ['layak', 'rusak', 'hilang'];
$kondisiNonaktif = ['rusak', 'hilang'];

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $stmt = $koneksi->prepare("
        SELECT
            u.kode_unit,
            u.status_fisik,
            u.catatan_kondisi,
            u.dinonaktifkan_pada,
            a.nama_alat
        FROM unit_alat AS u
        JOIN alat AS a ON a.id_alat = u.id_alat
        WHERE u.id_unit = ?
    ");

    $stmt->bind_param('i', $idUnit);
    $stmt->execute();
    $unit = $stmt->get_result()->fetch_assoc();
    $stmt->close();
} catch (mysqli_sql_exception $exception) {
    error_log('CAMPORA baca unit: ' . $exception->getMessage());

    kembaliKeDaftarUnit(
        'error_unit',
        'Data unit gagal dimuat. Silakan coba lagi.'
    );
}

if (!$unit) {
    kembaliKeDaftarUnit('error_unit', 'Unit yang dipilih sudah tidak tersedia.');
}

$_SESSION['token_edit_unit'] ??= bin2hex(random_bytes(32));
$token = $_SESSION['token_edit_unit'];

$kodeUnit = $unit['kode_unit'];
$kondisiAwal = $unit['status_fisik'];
$catatanAwal = $unit['catatan_kondisi'];
$waktuNonaktifAwal = $unit['dinonaktifkan_pada'];
$aktifSaatIni = $waktuNonaktifAwal === null;

$bolehUbahKondisi = in_array($kondisiAwal, $kondisiManual, true);
$kondisiForm = $kondisiAwal;
$catatanForm = (string) $catatanAwal;
$error = '';

// Periksa juga status inventaris jika unit dibuka dari dua tab.
$versi = hash('sha256', serialize([
    $idUnit,
    $kondisiAwal,
    $catatanAwal,
    $waktuNonaktifAwal,
]));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tokenKirim = $_POST['token'] ?? null;
    $versiKirim = $_POST['versi'] ?? null;
    $kondisiKirim = $_POST['kondisi'] ?? null;
    $catatanKirim = $_POST['catatan'] ?? null;

    $pilihanSah = $bolehUbahKondisi ? $kondisiManual : [$kondisiAwal];

    if (!is_string($tokenKirim) || !hash_equals($token, $tokenKirim)) {
        $error = 'Sesi form sudah berubah. Periksa data lalu simpan kembali.';
    } elseif (!is_string($versiKirim) || !hash_equals($versi, $versiKirim)) {
        $error = 'Data unit telah berubah. Periksa data terbaru di bawah sebelum menyimpan.';
    } elseif (!in_array($kondisiKirim, $pilihanSah, true)) {
        $error = 'Pilih kondisi yang tersedia untuk unit ini.';
    } elseif (!is_string($catatanKirim)) {
        $error = 'Catatan kondisi gagal dibaca. Silakan isi kembali.';
    } else {
        $kondisiForm = $kondisiKirim;
        $catatanForm = trim($catatanKirim);

        if (strlen($catatanForm) > 65535) {
            $error = 'Catatan terlalu panjang. Persingkat catatan lalu simpan kembali.';
        }
    }

    if ($error === '') {
        $wajibNonaktif = in_array($kondisiForm, $kondisiNonaktif, true);
        $perluDinonaktifkan = $aktifSaatIni && $wajibNonaktif;

        // Unit lama yang sudah Rusak atau Hilang tetapi masih Aktif
        // tetap harus diperbarui meskipun isi form sama.
        if (
            $kondisiForm === $kondisiAwal
            && $catatanForm === (string) $catatanAwal
            && !$perluDinonaktifkan
        ) {
            kembaliKeDaftarUnit('pesan_unit', "Data unit {$kodeUnit} sudah sesuai.");
        }

        $dalamTransaksi = false;

        try {
            $koneksi->begin_transaction();
            $dalamTransaksi = true;

            $nonaktifkan = (int) $wajibNonaktif;
            $catatanUntukDatabase = $catatanForm === '' ? null : $catatanForm;

            // Pertahankan tanggal nonaktif lama jika ada.
            // Mengubah kondisi menjadi Layak tetap memerlukan aktivasi manual.
            $stmt = $koneksi->prepare("
                UPDATE unit_alat
                SET
                    status_fisik = ?,
                    catatan_kondisi = ?,
                    dinonaktifkan_pada = CASE
                        WHEN ? = 1
                            THEN COALESCE(dinonaktifkan_pada, CURRENT_TIMESTAMP)
                        ELSE dinonaktifkan_pada
                    END
                WHERE id_unit = ?
                  AND status_fisik = ?
                  AND (BINARY catatan_kondisi <=> BINARY ?)
                  AND (dinonaktifkan_pada <=> ?)
            ");

            $stmt->bind_param(
                'ssiisss',
                $kondisiForm,
                $catatanUntukDatabase,
                $nonaktifkan,
                $idUnit,
                $kondisiAwal,
                $catatanAwal,
                $waktuNonaktifAwal
            );

            $stmt->execute();
            $jumlahDiubah = $stmt->affected_rows;
            $stmt->close();

            if ($jumlahDiubah !== 1) {
                $koneksi->rollback();

                kembaliKeDaftarUnit(
                    'error_unit',
                    "Data {$kodeUnit} telah berubah. Buka kembali Edit kondisi."
                );
            }

            $statusAkhir = $aktifSaatIni && !$wajibNonaktif ? 'Aktif' : 'Nonaktif';
            $namaKondisi = $labelKondisi[$kondisiForm];
            $idAdmin = (int) $admin['id_pengguna'];

            $ringkasan = sprintf(
                'Memperbarui unit %s. Kondisi: %s. Status inventaris: %s.',
                $kodeUnit,
                $namaKondisi,
                $statusAkhir
            );

            $log = $koneksi->prepare("
                INSERT INTO log_aktivitas
                    (id_pelaku, aksi, jenis_objek, id_objek, ringkasan)
                VALUES (?, 'edit_kondisi_unit', 'unit_alat', ?, ?)
            ");

            $log->bind_param('iis', $idAdmin, $idUnit, $ringkasan);
            $log->execute();
            $log->close();

            $koneksi->commit();
            $dalamTransaksi = false;

            $pesan = $perluDinonaktifkan
                ? "Unit {$kodeUnit} otomatis dinonaktifkan karena kondisinya {$namaKondisi}."
                : "Unit {$kodeUnit} berhasil diperbarui. Kondisi {$namaKondisi} · {$statusAkhir}.";

            kembaliKeDaftarUnit('pesan_unit', $pesan);
        } catch (mysqli_sql_exception $exception) {
            if ($dalamTransaksi) {
                $koneksi->rollback();
            }

            error_log('CAMPORA edit unit: ' . $exception->getMessage());
            $error = 'Perubahan gagal disimpan. Silakan coba lagi.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edit Kondisi Unit | CAMPORA</title>

    <style>
        body.campora-admin-layout {
            background: #f6efe8;
            color: #152232;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .edit-unit,
        .edit-unit * {
            box-sizing: border-box;
        }

        .edit-unit {
            width: 100%;
            min-width: 0;
            padding: clamp(22px, 4vw, 64px);
            padding-bottom: calc(90px + env(safe-area-inset-bottom));
        }

        .edit-unit-inner {
            max-width: 840px;
            margin: 0 auto;
        }

        .edit-unit h1 {
            margin: 0 0 8px;
            font-size: clamp(32px, 4vw, 48px);
            line-height: 1.15;
            letter-spacing: -.04em;
        }

        .edit-unit-identitas {
            margin: 0 0 22px;
            color: #655852;
        }

        .edit-unit-form {
            display: grid;
            gap: 20px;
            padding: clamp(20px, 4vw, 36px);
            border: 1px solid #e1cdbf;
            border-radius: 20px;
            background: #fffaf5;
        }

        .edit-unit-field {
            display: grid;
            gap: 7px;
        }

        .edit-unit-field label {
            font-weight: 700;
        }

        .edit-unit-field select,
        .edit-unit-field textarea {
            width: 100%;
            padding: 12px 14px;
            border: 1px solid #cbb5a6;
            border-radius: 12px;
            background: #fffdf9;
            color: inherit;
            font: inherit;
        }

        .edit-unit-field textarea {
            min-height: 105px;
            resize: vertical;
        }

        .edit-unit-field small {
            color: #655852;
            line-height: 1.45;
        }

        .edit-unit-aksi {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 18px;
        }

        .edit-unit-aksi button {
            padding: 12px 20px;
            border: 0;
            border-radius: 999px;
            background: #ff84ac;
            color: #152232;
            font: inherit;
            font-weight: 700;
            cursor: pointer;
        }

        .edit-unit-aksi a {
            color: #812c54;
            font-weight: 700;
        }

        .edit-unit-error {
            padding: 14px 16px;
            border-radius: 12px;
            background: #ffe6e8;
            color: #812b40;
        }

        @media (max-width: 760px) {
            .edit-unit {
                padding: 22px 16px calc(80px + env(safe-area-inset-bottom));
            }
        }
    </style>
</head>

<body class="campora-admin-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <main class="edit-unit">
        <div class="edit-unit-inner">
            <h1>Edit kondisi unit</h1>

            <p class="edit-unit-identitas">
                <?= teksUnit($kodeUnit) ?> ·
                <?= teksUnit($unit['nama_alat']) ?> ·
                Status saat ini: <?= $aktifSaatIni ? 'Aktif' : 'Nonaktif' ?>
            </p>

            <?php if ($error !== ''): ?>
                <p class="edit-unit-error" role="alert">
                    <?= teksUnit($error) ?>
                </p>
            <?php endif; ?>

            <form class="edit-unit-form" method="post" action="edit.php?id=<?= $idUnit ?>">
                <input type="hidden" name="token" value="<?= teksUnit($token) ?>">
                <input type="hidden" name="versi" value="<?= teksUnit($versi) ?>">

                <div class="edit-unit-field">
                    <label for="kondisi">Kondisi unit</label>

                    <?php if ($bolehUbahKondisi): ?>
                        <select id="kondisi" name="kondisi" required
                                aria-describedby="info-kondisi">
                            <?php foreach ($kondisiManual as $nilai): ?>
                                <option value="<?= teksUnit($nilai) ?>"
                                    <?= $nilai === $kondisiForm ? 'selected' : '' ?>>
                                    <?= teksUnit($labelKondisi[$nilai]) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <small id="info-kondisi">
                            Unit rusak atau hilang otomatis dinonaktifkan saat disimpan.
                            <?php if (!$aktifSaatIni): ?>
                                Setelah unit layak, gunakan tombol Aktifkan kembali
                                pada daftar unit.
                            <?php endif; ?>
                        </small>
                    <?php else: ?>
                        <select id="kondisi" disabled aria-describedby="info-kondisi">
                            <option>
                                <?= teksUnit($labelKondisi[$kondisiAwal] ?? $kondisiAwal) ?>
                            </option>
                        </select>

                        <input type="hidden" name="kondisi"
                               value="<?= teksUnit($kondisiAwal) ?>">

                        <small id="info-kondisi">
                            Kondisi ini mengikuti proses penyewaan dan pemeriksaan unit.
                            Kamu tetap bisa memperbarui catatannya.
                        </small>
                    <?php endif; ?>
                </div>

                <div class="edit-unit-field">
                    <label for="catatan">Catatan kondisi (opsional)</label>
                    <textarea id="catatan" name="catatan" rows="4"
                              placeholder="Contoh: Baterai mengalami korosi."><?= teksUnit($catatanForm) ?></textarea>
                </div>

                <div class="edit-unit-aksi">
                    <button type="submit">Simpan perubahan</button>
                    <a href="index.php">Batal</a>
                </div>
            </form>
        </div>

        <?php require $root . '/includes/admin/footer.php'; ?>
    </main>
</body>
</html>