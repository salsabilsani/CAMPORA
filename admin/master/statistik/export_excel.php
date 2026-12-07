<?php
declare(strict_types=1);
require __DIR__ . '/_export.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

if (!class_exists(Spreadsheet::class)) {
    exFail('PhpSpreadsheet belum terpasang. Jalankan composer require phpoffice/phpspreadsheet.');
}
$tmpFile = null;
try {
    $workbook = new Spreadsheet();
    $workbook->getProperties()->setCreator('CAMPORA')->setTitle('Laporan keuangan dan penyewaan')->setDescription('Periode ' . $periodeTeks);
    $workbook->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
    foreach ($exSections as $i => $section) {
        $sheet = $i === 0 ? $workbook->getActiveSheet() : $workbook->createSheet();
        $sheet->setTitle($section['name']);
        $lastCol = Coordinate::stringFromColumnIndex(count($section['headers']));
        $writeText = static function (string $cell, string $text) use ($sheet): void {
            // Explicit string: nama dan kode dari database tidak dieksekusi sebagai formula Excel.
            $sheet->setCellValueExplicit($cell, $text, DataType::TYPE_STRING);
        };
        foreach ([1,2,3,4] as $rowNo) $sheet->mergeCells('A' . $rowNo . ':' . $lastCol . $rowNo);
        $writeText('A1', 'CAMPORA | ' . $section['title']);
        $writeText('A2', 'Periode: ' . $periodeTeks . ' (WIB)');
        $writeText('A3', 'Dicetak: ' . $exPrinted . ' | Admin: ' . $exAdmin);
        $writeText('A4', $section['note']);
        $sheet->getStyle('A1:' . $lastCol . '1')->applyFromArray([
            'font'=>['bold'=>true,'size'=>16,'color'=>['rgb'=>'FFFFFF']],
            'fill'=>['fillType'=>Fill::FILL_SOLID,'startColor'=>['rgb'=>'732553']],
            'alignment'=>['vertical'=>Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(30);
        $sheet->getStyle('A2:' . $lastCol . '4')->getFont()->getColor()->setRGB('655B60');
        $sheet->getStyle('A4')->getAlignment()->setWrapText(true);
        $sheet->getRowDimension(4)->setRowHeight(55);
        $headerRow = 6;
        foreach ($section['headers'] as $j => $header) {
            $writeText(Coordinate::stringFromColumnIndex($j + 1) . $headerRow, $header);
        }
        $sheet->getStyle('A6:' . $lastCol . '6')->applyFromArray([
            'font'=>['bold'=>true,'color'=>['rgb'=>'FFFFFF']],
            'fill'=>['fillType'=>Fill::FILL_SOLID,'startColor'=>['rgb'=>'243746']],
            'alignment'=>['wrapText'=>true,'vertical'=>Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(6)->setRowHeight(30);
        $rowNo = 7;
        $widths = array_map(static fn($header) => max(14, min(48, strlen($header) + 4)), $section['headers']);
        foreach ($section['rows'] as $n => $row) {
            foreach ($row as $j => $value) {
                $col = Coordinate::stringFromColumnIndex($j + 1);
                $cell = $col . $rowNo;
                if (is_int($value)) {
                    $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_NUMERIC);
                    $sheet->getStyle($cell)->getNumberFormat()->setFormatCode(in_array($j, $section['money'], true) ? '"Rp" #,##0;[Red]-"Rp" #,##0;"Rp" 0' : '#,##0');
                    $widths[$j] = max($widths[$j], 19);
                } else {
                    $writeText($cell, (string)$value);
                    $widths[$j] = max($widths[$j], min(65, strlen((string)$value) + 3));
                }
            }
            $range = 'A' . $rowNo . ':' . $lastCol . $rowNo;
            $sheet->getStyle($range)->getAlignment()->setVertical(Alignment::VERTICAL_TOP)->setWrapText(true);
            if ($n % 2 === 1) $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F8F0E9');
            if ($row[0] === 'TOTAL PERIODE' || $row[0] === 'Penerimaan kas bersih') {
                $sheet->getStyle($range)->getFont()->setBold(true);
                $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EEDBE5');
            }
            $rowNo++;
        }
        if (!$section['rows']) {
            $sheet->mergeCells('A7:' . $lastCol . '7');
            $writeText('A7', 'Tidak ada data.');
        } elseif ($i >= 3) {
            $sheet->setAutoFilter('A6:' . $lastCol . ($rowNo - 1));
        }
        foreach ($widths as $j => $width) {
            // Beri ruang pada dua sheet ringkasan supaya keterangan panjang terbaca.
            if ($j === 0 && $i <= 1) $width = max($width, 66);
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($j + 1))->setWidth($width);
        }
        $sheet->freezePane('A7');
        $sheet->setShowGridlines(false);
    }
    $workbook->setActiveSheetIndex(0);
    // Buat berkas sementara sebelum mengirim header agar kegagalan writer tidak merusak unduhan.
    $tmpFile = tempnam(sys_get_temp_dir(), 'campora_xlsx_');
    if ($tmpFile === false) throw new RuntimeException('Tidak bisa membuat file sementara.');
    (new Xlsx($workbook))->save($tmpFile);
    $workbook->disconnectWorksheets();
    if (headers_sent()) throw new RuntimeException('Header sudah dikirim.');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $exBaseName . '.xlsx"');
    header('Content-Length: ' . filesize($tmpFile));
    readfile($tmpFile);
    unlink($tmpFile);
    exit;
} catch (Throwable $e) {
    if (is_string($tmpFile) && is_file($tmpFile)) unlink($tmpFile);
    error_log('CAMPORA export Excel: ' . $e->getMessage());
    exFail('Excel gagal dibuat. Periksa pemasangan library dan log PHP.');
}
