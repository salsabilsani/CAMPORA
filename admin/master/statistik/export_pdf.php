<?php
declare(strict_types=1);
require __DIR__ . '/_export.php';

if (!class_exists(\Dompdf\Dompdf::class)) {
    exFail('Dompdf belum terpasang. Jalankan composer require dompdf/dompdf.');
}
try {
    $html = '<!doctype html><html lang="id"><head><meta charset="UTF-8"><style>
        @page { margin: 32px 36px 38px; }
        body { font-family: DejaVu Sans, sans-serif; color:#172636; font-size:9px; }
        h1 { font-size:24px; margin:0; color:#732553; letter-spacing:1px; }
        .subtitle { font-size:15px; font-weight:bold; margin:5px 0; }
        .meta { color:#655b60; margin:4px 0; }
        .rule { border-top:2px solid #732553; margin:15px 0; }
        h2 { font-size:13px; margin:15px 0 6px; color:#732553; }
        .note { font-size:8px; line-height:1.4; color:#655b60; margin:0 0 8px; }
        table { width:100%; border-collapse:collapse; table-layout:fixed; margin-bottom:14px; }
        th,td { border:1px solid #ddcfc5; padding:6px; vertical-align:top; word-wrap:break-word; }
        th { background:#732553; color:white; text-align:left; font-weight:bold; }
        thead { display:table-header-group; } tr { page-break-inside:avoid; }
        .alt { background:#f8f0e9; } .num { text-align:right; }
        .total { background:#eedbe5; font-weight:bold; }
        </style></head><body>';
    $html .= '<h1>CAMPORA</h1><div class="subtitle">LAPORAN KEUANGAN DAN PENYEWAAN</div>'
        . '<p class="meta">Periode: ' . stEscape($periodeTeks) . ' | WIB</p>'
        . '<p class="meta">Dicetak: ' . stEscape($exPrinted) . ' | Admin: ' . stEscape($exAdmin) . '</p>'
        . '<div class="rule"></div>';
    foreach ($exSections as $i => $section) {
        // Mulai rincian transaksi pada halaman baru, agar ringkasan tetap jelas.
        if ($i === 3) $html .= '<div style="page-break-before:always"></div>';
        $html .= '<h2>' . ($i + 1) . '. ' . stEscape($section['title']) . '</h2>'
            . '<p class="note">' . stEscape($section['note']) . '</p><table><thead><tr>';
        foreach ($section['headers'] as $header) {
            $html .= '<th>' . stEscape($header) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        if (!$section['rows']) {
            $html .= '<tr><td colspan="' . count($section['headers']) . '">Tidak ada data.</td></tr>';
        }
        foreach ($section['rows'] as $n => $row) {
            $isTotal = $row[0] === 'TOTAL PERIODE' || $row[0] === 'Penerimaan kas bersih';
            $html .= '<tr class="' . ($isTotal ? 'total' : ($n % 2 ? 'alt' : '')) . '">';
            foreach ($row as $j => $value) {
                $money = in_array($j, $section['money'], true);
                $display = $money ? stRupiah((int)$value) : (is_int($value) ? stAngka($value) : (string)$value);
                $html .= '<td' . (is_int($value) ? ' class="num"' : '') . '>' . stEscape($display) . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';
    }
    $html .= '<p class="note">Laporan dihasilkan oleh sistem CAMPORA. Pembayaran dan penggantian uang merupakan pencatatan simulasi.</p></body></html>';

    $options = new \Dompdf\Options();
    $options->set('isRemoteEnabled', false);
    $options->set('isPhpEnabled', false);
    $options->set('defaultFont', 'DejaVu Sans');
    $pdf = new \Dompdf\Dompdf($options);
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('A4', 'landscape');
    $pdf->render();
    $canvas = $pdf->getCanvas();
    $font = $pdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
    $canvas->page_text(36, $canvas->get_height() - 25, 'CAMPORA | ' . $awalForm . ' - ' . $akhirForm, $font, 8, [0.3,0.3,0.3]);
    $canvas->page_text($canvas->get_width() - 120, $canvas->get_height() - 25, 'Hal. {PAGE_NUM}/{PAGE_COUNT}', $font, 8, [0.3,0.3,0.3]);
    $bytes = $pdf->output();
    if (headers_sent()) throw new RuntimeException('Header sudah dikirim.');
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $exBaseName . '.pdf"');
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
    exit;
} catch (Throwable $e) {
    error_log('CAMPORA export PDF: ' . $e->getMessage());
    exFail('PDF gagal dibuat. Periksa pemasangan library dan log PHP.');
}
