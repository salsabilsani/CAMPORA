<?php
declare(strict_types=1);

require_once __DIR__ . '/_fungsi.php';

kmWajibPost();

kmJalankan($koneksi, function () use ($koneksi, $admin): string {
    $idPenggantian = kmPostId('id_penggantian');
    $aksi = kmPostTeks('aksi', 20);
    $bentuk = kmPostTeks('bentuk_penggantian', 20);
    $catatan = kmPostTeks('catatan');
    $nominalInput = kmPostTeks('nominal', 30);
    $verifikasi = kmPostTeks('verifikasi', 10);

    if (!in_array($aksi, ['simpan', 'selesai'], true)) {
        throw new DomainException('Tindakan tidak dikenali.');
    }

    if (!in_array($bentuk, ['perbaikan', 'uang', 'barang'], true)) {
        throw new DomainException('Pilih bentuk penyelesaian.');
    }

    if ($catatan === '') {
        throw new DomainException('Catatan penanganan wajib diisi.');
    }

    $tandaiSelesai = $aksi === 'selesai';

    if ($tandaiSelesai && $verifikasi !== '1') {
        throw new DomainException(
            'Centang verifikasi setelah penyelesaian benar-benar dipenuhi.'
        );
    }

    /*
     * Nominal disimpan sebagai string angka agar sesuai DECIMAL database.
     */
    $nominal = null;

    if ($bentuk !== 'barang') {
        if ($nominalInput === '') {
            if ($bentuk === 'uang') {
                throw new DomainException(
                    'Nominal penggantian uang wajib diisi.'
                );
            }

            $nominalInput = '0';
        }

        if (!ctype_digit($nominalInput)) {
            throw new DomainException(
                'Nominal harus berupa rupiah bulat tanpa titik atau koma.'
            );
        }

        $nominal = ltrim($nominalInput, '0');

        if ($nominal === '') {
            $nominal = '0';
        }

        if (strlen($nominal) > 14) {
            throw new DomainException('Nominal melebihi batas penyimpanan.');
        }

        if ($bentuk === 'uang' && $nominal === '0') {
            throw new DomainException(
                'Nominal penggantian uang harus lebih dari nol.'
            );
        }
    }

    $stmt = $koneksi->prepare("
        SELECT d.id_reservasi
        FROM penggantian AS g
        INNER JOIN detail_pengembalian AS d
            ON d.id_detail_kembali = g.id_detail_kembali
        WHERE g.id_penggantian = ?
    ");
    $stmt->bind_param('i', $idPenggantian);
    $stmt->execute();
    $asal = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$asal) {
        throw new DomainException('Kasus penggantian tidak ditemukan.');
    }

    $idReservasi = (int) $asal['id_reservasi'];
    $data = kmKunciPesanan($koneksi, $idReservasi);

    $kasus = $data['kasus'][$idPenggantian] ?? null;

    if (!$kasus || $kasus['status_penggantian'] !== 'belum_selesai') {
        throw new DomainException(
            'Kasus sudah selesai atau tidak tersedia. Muat ulang halaman.'
        );
    }

    $idDetail = (int) $kasus['id_detail_kembali'];
    $detail = $data['detail'][$idDetail] ?? null;

    if (!$detail) {
        throw new DomainException('Detail unit kasus tidak ditemukan.');
    }

    $idAlokasi = (int) $detail['id_alokasi'];
    $alokasi = $data['alokasi'][$idAlokasi];
    $jenis = $kasus['jenis_masalah'];

    if ($jenis === 'rusak') {
        if (
            $detail['status_penerimaan'] !== 'diterima'
            || $detail['hasil_pemeriksaan'] !== 'rusak'
        ) {
            throw new DomainException(
                'Kasus kerusakan tidak sesuai dengan hasil pemeriksaan.'
            );
        }
    } elseif ($jenis === 'hilang') {
        if (
            $detail['status_penerimaan'] !== 'hilang'
            || $detail['hilang_dikonfirmasi_pada'] === null
        ) {
            throw new DomainException(
                'Kehilangan unit belum dikonfirmasi.'
            );
        }

        if ($bentuk === 'perbaikan') {
            throw new DomainException(
                'Unit hilang diselesaikan melalui penggantian uang atau barang.'
            );
        }
    } else {
        throw new DomainException('Jenis masalah tidak dikenali.');
    }

    $idAdmin = (int) $admin['id_pengguna'];
    $idUnit = (int) $alokasi['id_unit'];
    $idPengembalian = (int) $data['pengembalian']['id_pengembalian'];

    $sekarang = new DateTimeImmutable();
    $waktu = $sekarang->format('Y-m-d H:i:s');

    if ($tandaiSelesai) {
        /*
         * Jangan mengubah unit yang kondisinya sudah bergeser
         * ke proses lain.
         */
        if (
            $alokasi['status_fisik'] !== $jenis
            || $alokasi['dilepas_pada'] === null
        ) {
            throw new DomainException(
                'Kondisi atau alokasi unit sudah berubah. Periksa inventaris sebelum menutup kasus.'
            );
        }

        if ($bentuk === 'perbaikan') {
            $catatanKondisi =
                '[Perbaikan diverifikasi ' .
                $sekarang->format('d/m/Y H:i') .
                ' WIB] Layak digunakan. ' . $catatan;

            $stmt = $koneksi->prepare("
                UPDATE unit_alat
                SET
                    status_fisik = 'layak',
                    dinonaktifkan_pada = NULL,
                    catatan_kondisi = ?
                WHERE id_unit = ? AND status_fisik = 'rusak'
            ");
            $stmt->bind_param('si', $catatanKondisi, $idUnit);
            $stmt->execute();

            if ($stmt->affected_rows !== 1) {
                throw new DomainException(
                    'Unit tidak dapat diaktifkan kembali karena kondisinya berubah.'
                );
            }
            $stmt->close();
        } else {
            /*
             * Pembayaran atau penggantian barang menyelesaikan kasus.
             * Unit lama tetap rusak/hilang dan nonaktif.
             */
            $stmt = $koneksi->prepare("
                UPDATE unit_alat
                SET dinonaktifkan_pada = COALESCE(dinonaktifkan_pada, ?)
                WHERE id_unit = ? AND status_fisik = ?
            ");
            $stmt->bind_param('sis', $waktu, $idUnit, $jenis);
            $stmt->execute();
            $stmt->close();
        }

        $stmt = $koneksi->prepare("
            UPDATE penggantian
            SET
                bentuk_penggantian = ?,
                nominal = ?,
                catatan_admin = ?,
                status_penggantian = 'selesai',
                diselesaikan_pada = ?,
                diverifikasi_oleh = ?
            WHERE id_penggantian = ?
              AND status_penggantian = 'belum_selesai'
        ");
        $stmt->bind_param(
            'ssssii',
            $bentuk,
            $nominal,
            $catatan,
            $waktu,
            $idAdmin,
            $idPenggantian
        );
        $stmt->execute();

        if ($stmt->affected_rows !== 1) {
            throw new DomainException(
                'Kasus sudah diproses oleh permintaan lain.'
            );
        }
        $stmt->close();

        $pesananSelesai = kmSinkronkan(
            $koneksi,
            $idReservasi,
            $idPengembalian,
            $data['reservasi']['batas_kembali']
        );

        kmLog(
            $koneksi,
            $idAdmin,
            'selesai_penggantian',
            $idReservasi,
            'Menyelesaikan kasus unit ' . $alokasi['kode_unit'] .
            ' melalui ' . $bentuk .
            '. ID kasus: ' . $idPenggantian . '.'
        );

        $pesan = 'Kasus unit ' . $alokasi['kode_unit'] .
            ' berhasil ditandai selesai.';

        if ($bentuk === 'perbaikan') {
            $pesan .= ' Unit dinyatakan layak dan diaktifkan kembali.';
        } else {
            $pesan .= ' Unit lama tetap nonaktif.';
        }

        if ($pesananSelesai) {
            $pesan .= ' Seluruh proses pesanan juga sudah selesai.';
        } else {
            $pesan .= ' Pesanan masih memiliki proses lain yang belum selesai.';
        }

        return $pesan;
    }

    /*
     * Simpan kesepakatan tanpa mengubah status unit atau menutup kasus.
     */
    $stmt = $koneksi->prepare("
        UPDATE penggantian
        SET
            bentuk_penggantian = ?,
            nominal = ?,
            catatan_admin = ?
        WHERE id_penggantian = ?
          AND status_penggantian = 'belum_selesai'
    ");
    $stmt->bind_param(
        'sssi',
        $bentuk,
        $nominal,
        $catatan,
        $idPenggantian
    );
    $stmt->execute();
    $stmt->close();

    kmLog(
        $koneksi,
        $idAdmin,
        'simpan_penanganan',
        $idReservasi,
        'Menyimpan penanganan unit ' . $alokasi['kode_unit'] .
        ' melalui ' . $bentuk .
        '. ID kasus: ' . $idPenggantian . '.'
    );

    return 'Penanganan unit ' . $alokasi['kode_unit'] .
        ' berhasil disimpan. Kasus tetap berstatus Belum selesai.';
});