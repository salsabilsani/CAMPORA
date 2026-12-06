<?php
declare(strict_types=1);

// Batas pembayaran dalam menit.
const CAMPORA_BATAS_BAYAR = 15;

// ==================================================
// KUNCI RESERVASI DAN PEMBAYARAN
// ==================================================

function camporaKunciPembayaran(
    mysqli $koneksi,
    int $idReservasi,
    ?int $idPengguna = null
): bool {

    $sql = "
        SELECT id_reservasi
        FROM reservasi
        WHERE id_reservasi = ?
    ";

    if ($idPengguna !== null) {
        $sql .= " AND id_pengguna = ?";
    }

    $sql .= " FOR UPDATE";

    $stmt = $koneksi->prepare($sql);

    if ($idPengguna !== null) {

        $stmt->bind_param(
            'ii',
            $idReservasi,
            $idPengguna
        );

    } else {

        $stmt->bind_param(
            'i',
            $idReservasi
        );
    }

    $stmt->execute();

    $reservasi = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    if (!$reservasi) {
        return false;
    }

    $stmt = $koneksi->prepare("
        SELECT id_pembayaran
        FROM pembayaran
        WHERE id_reservasi = ?
        FOR UPDATE
    ");

    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();

    $pembayaran = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    return $pembayaran !== null;
}

// ==================================================
// PROSES PEMBAYARAN KEDALUWARSA
// Dipanggil dalam transaksi setelah penguncian data.
// ==================================================

function camporaKedaluwarsaTerkunci(
    mysqli $koneksi,
    int $idReservasi
): bool {

    $menit = CAMPORA_BATAS_BAYAR;

    // Ubah pembayaran hanya jika belum dibayar
    // dan batas waktu telah habis.

    $stmt = $koneksi->prepare("
        UPDATE pembayaran p

        INNER JOIN reservasi r
            ON r.id_reservasi = p.id_reservasi

        SET p.status_pembayaran = 'kedaluwarsa'

        WHERE r.id_reservasi = ?

        AND p.status_pembayaran = 'menunggu'

        AND r.status_reservasi = 'menunggu_persetujuan'

        AND r.diambil_pada IS NULL

        AND DATE_ADD(
            r.dibuat_pada,
            INTERVAL $menit MINUTE
        ) <= NOW()
    ");

    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();

    $berubah = $stmt->affected_rows === 1;

    $stmt->close();

    if (!$berubah) {
        return false;
    }

    // Batalkan reservasi.

    $stmt = $koneksi->prepare("
        UPDATE reservasi

        SET status_reservasi = 'cancelled'

        WHERE id_reservasi = ?
    ");

    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();
    $stmt->close();

    // Lepaskan seluruh alokasi unit.

    $stmt = $koneksi->prepare("
        UPDATE alokasi_unit

        SET dilepas_pada = NOW()

        WHERE id_reservasi = ?

        AND dilepas_pada IS NULL
    ");

    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();
    $stmt->close();

    // Tutup pengajuan pembatalan yang masih pending,
    // karena reservasi sudah batal otomatis.

    $stmt = $koneksi->prepare("
        UPDATE pengajuan_pembatalan

        SET
            status_pengajuan = 'rejected',

            diproses_pada = NOW(),

            catatan_staff =
                'Pengajuan ditutup otomatis karena pembayaran kedaluwarsa.'

        WHERE id_reservasi = ?

        AND status_pengajuan = 'pending'
    ");

    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();
    $stmt->close();

    // Tidak membuat refund karena pembayaran
    // belum pernah berhasil.

    return true;
}

// ==================================================
// BERSIHKAN SELURUH PEMBAYARAN KEDALUWARSA
// ==================================================

function camporaBersihkanPembayaran(
    mysqli $koneksi
): int {

    $menit = CAMPORA_BATAS_BAYAR;

    $hasil = $koneksi->query("
        SELECT r.id_reservasi

        FROM reservasi r

        INNER JOIN pembayaran p
            ON p.id_reservasi = r.id_reservasi

        WHERE r.status_reservasi = 'menunggu_persetujuan'

        AND p.status_pembayaran = 'menunggu'

        AND r.diambil_pada IS NULL

        AND DATE_ADD(
            r.dibuat_pada,
            INTERVAL $menit MINUTE
        ) <= NOW()

        ORDER BY r.id_reservasi
    ");

    $daftar = $hasil->fetch_all(MYSQLI_ASSOC);

    $hasil->free();

    $jumlah = 0;

    foreach ($daftar as $item) {

        $idReservasi = (int) $item['id_reservasi'];

        $koneksi->begin_transaction();

        try {

            if (
                camporaKunciPembayaran(
                    $koneksi,
                    $idReservasi
                )
            ) {

                $berubah = camporaKedaluwarsaTerkunci(
                    $koneksi,
                    $idReservasi
                );

            } else {

                $berubah = false;
            }

            $koneksi->commit();

            if ($berubah) {
                $jumlah++;
            }

        } catch (Throwable $e) {

            $koneksi->rollback();

            throw $e;
        }
    }

    return $jumlah;
}

// ==================================================
// KONFIRMASI PEMBAYARAN QRIS SIMULASI
// ==================================================

function camporaKonfirmasiQris(
    mysqli $koneksi,
    int $idReservasi,
    int $idPengguna
): bool {

    $menit = CAMPORA_BATAS_BAYAR;

    $koneksi->begin_transaction();

    try {

        if (
            !camporaKunciPembayaran(
                $koneksi,
                $idReservasi,
                $idPengguna
            )
        ) {

            $koneksi->rollback();

            return false;
        }

        // Server tetap memeriksa batas waktu,
        // meskipun tombol pembayaran masih terlihat.

        $stmt = $koneksi->prepare("
            UPDATE pembayaran p

            INNER JOIN reservasi r
                ON r.id_reservasi = p.id_reservasi

            SET
                p.status_pembayaran = 'berhasil',
                p.dibayar_pada = NOW()

            WHERE r.id_reservasi = ?

            AND r.id_pengguna = ?

            AND r.status_reservasi = 'menunggu_persetujuan'

            AND p.status_pembayaran = 'menunggu'

            AND DATE_ADD(
                r.dibuat_pada,
                INTERVAL $menit MINUTE
            ) > NOW()
        ");

        $stmt->bind_param(
            'ii',
            $idReservasi,
            $idPengguna
        );

        $stmt->execute();

        $berhasil = $stmt->affected_rows === 1;

        $stmt->close();

        if (!$berhasil) {

            camporaKedaluwarsaTerkunci(
                $koneksi,
                $idReservasi
            );
        }

        $koneksi->commit();

        return $berhasil;

    } catch (Throwable $e) {

        $koneksi->rollback();

        throw $e;
    }
}