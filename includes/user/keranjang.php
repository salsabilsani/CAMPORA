<?php
declare(strict_types=1);

// ==================================================
// KEAMANAN CSRF
// ==================================================

function keranjangToken(): string
{
    if (empty($_SESSION['csrf_keranjang'])) {
        $_SESSION['csrf_keranjang'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_keranjang'];
}

function keranjangTokenValid($token): bool
{
    return is_string($token)
        && isset($_SESSION['csrf_keranjang'])
        && hash_equals($_SESSION['csrf_keranjang'], $token);
}

// ==================================================
// VALIDASI JUMLAH BARANG
// ==================================================

function keranjangValidasiJumlah(int $jumlah): void
{
    if ($jumlah < 1 || $jumlah > 999) {
        throw new InvalidArgumentException(
            'Jumlah harus antara 1 dan 999.'
        );
    }
}

// ==================================================
// TAMBAH BARANG KE KERANJANG
// ==================================================

// ID pengguna wajib berasal dari wajibRole(), bukan dari form.

function keranjangTambah(
    mysqli $db,
    int $idPengguna,
    string $jenis,
    int $idItem,
    int $jumlah = 1
): void {
    keranjangValidasiJumlah($jumlah);

    if (
        !in_array($jenis, ['alat', 'paket'], true)
        || $idItem < 1
    ) {
        throw new InvalidArgumentException('Item tidak valid.');
    }

    $kolom = $jenis === 'alat'
        ? 'id_alat'
        : 'id_paket';

    $db->begin_transaction();

    try {

        // Membuat keranjang jika belum tersedia.
        $stmt = $db->prepare(
            'INSERT INTO keranjang (id_pengguna)
             VALUES (?)
             ON DUPLICATE KEY UPDATE
             id_keranjang = LAST_INSERT_ID(id_keranjang)'
        );

        $stmt->bind_param('i', $idPengguna);
        $stmt->execute();

        $idKeranjang = (int) $db->insert_id;

        $stmt->close();

        // Memastikan item masih aktif di katalog.
        $stmt = $db->prepare(
            "SELECT $kolom
             FROM $jenis
             WHERE $kolom = ?
             AND aktif = 1
             FOR UPDATE"
        );

        $stmt->bind_param('i', $idItem);
        $stmt->execute();

        $item = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        if (!$item) {
            throw new DomainException(
                'Perlengkapan tidak tersedia di katalog.'
            );
        }

        // Memeriksa jumlah item sebelumnya.
        $stmt = $db->prepare(
            "SELECT jumlah
             FROM detail_keranjang
             WHERE id_keranjang = ?
             AND $kolom = ?
             FOR UPDATE"
        );

        $stmt->bind_param(
            'ii',
            $idKeranjang,
            $idItem
        );

        $stmt->execute();

        $lama = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        keranjangValidasiJumlah(
            (int) ($lama['jumlah'] ?? 0) + $jumlah
        );

        // Jika item sudah ada, jumlahnya ditambahkan.
        $stmt = $db->prepare(
            "INSERT INTO detail_keranjang
                (id_keranjang, $kolom, jumlah)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE
                jumlah = jumlah + VALUES(jumlah)"
        );

        $stmt->bind_param(
            'iii',
            $idKeranjang,
            $idItem,
            $jumlah
        );

        $stmt->execute();
        $stmt->close();

        $db->commit();

    } catch (Throwable $e) {

        $db->rollback();

        throw $e;
    }
}

// ==================================================
// MENGAMBIL DAFTAR ISI KERANJANG
// ==================================================

function keranjangDaftar(
    mysqli $db,
    int $idPengguna
): array {
    $stmt = $db->prepare(
        "SELECT
            d.id_detail_keranjang,
            d.id_alat,
            d.id_paket,
            d.jumlah,

            CASE
                WHEN d.id_alat IS NOT NULL
                THEN 'alat'
                ELSE 'paket'
            END AS jenis,

            COALESCE(
                a.nama_alat,
                p.nama_paket
            ) AS nama,

            COALESCE(
                a.tarif_harian,
                p.tarif_harian
            ) AS tarif_harian,

            CASE
                WHEN d.id_alat IS NOT NULL
                THEN a.foto
                ELSE p.foto
            END AS foto,

            COALESCE(
                a.aktif,
                p.aktif,
                0
            ) AS aktif,

            d.jumlah * COALESCE(
                a.tarif_harian,
                p.tarif_harian
            ) AS subtotal_harian

         FROM detail_keranjang d

         JOIN keranjang k
            ON k.id_keranjang = d.id_keranjang

         LEFT JOIN alat a
            ON a.id_alat = d.id_alat

         LEFT JOIN paket p
            ON p.id_paket = d.id_paket

         WHERE k.id_pengguna = ?

         ORDER BY
            d.ditambahkan_pada DESC,
            d.id_detail_keranjang DESC"
    );

    $stmt->bind_param('i', $idPengguna);
    $stmt->execute();

    $data = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $stmt->close();

    return $data;
}

// ==================================================
// MENGHITUNG TOTAL JUMLAH BARANG
// ==================================================

function keranjangJumlah(
    mysqli $db,
    int $idPengguna
): int {
    $stmt = $db->prepare(
        'SELECT
            COALESCE(SUM(d.jumlah), 0) AS total

         FROM keranjang k

         JOIN detail_keranjang d
            ON d.id_keranjang = k.id_keranjang

         WHERE k.id_pengguna = ?'
    );

    $stmt->bind_param('i', $idPengguna);
    $stmt->execute();

    $data = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    return (int) $data['total'];
}

// ==================================================
// MENGUBAH JUMLAH BARANG
// ==================================================

function keranjangUbahJumlah(
    mysqli $db,
    int $idPengguna,
    int $idDetail,
    int $jumlah
): void {
    keranjangValidasiJumlah($jumlah);

    $stmt = $db->prepare(
        'UPDATE detail_keranjang d

         JOIN keranjang k
            ON k.id_keranjang = d.id_keranjang

         SET d.jumlah = ?

         WHERE d.id_detail_keranjang = ?
         AND k.id_pengguna = ?'
    );

    $stmt->bind_param(
        'iii',
        $jumlah,
        $idDetail,
        $idPengguna
    );

    $stmt->execute();
    $stmt->close();
}

// ==================================================
// MENGHAPUS BARANG DARI KERANJANG
// ==================================================

function keranjangHapus(
    mysqli $db,
    int $idPengguna,
    int $idDetail
): void {
    $stmt = $db->prepare(
        'DELETE d

         FROM detail_keranjang d

         JOIN keranjang k
            ON k.id_keranjang = d.id_keranjang

         WHERE d.id_detail_keranjang = ?
         AND k.id_pengguna = ?'
    );

    $stmt->bind_param(
        'ii',
        $idDetail,
        $idPengguna
    );

    $stmt->execute();
    $stmt->close();
}