<?php
/**
 * Presenter PDF/HTML untuk file export laporan.
 * Dipanggil SETELAH $table (array baris) & $base dibangun oleh tiap *_export.php,
 * sehingga CSV/XLSX/PDF memakai data yang sama persis (tidak ada query ulang).
 *
 * Baris pemisah bagian: ['', 'Judul Bagian'] (kolom ke-2 berisi judul, kolom lain kosong).
 * Baris total: baris yang kolom keduanya 'TOTAL'. Sisanya = baris data.
 *
 * $table  : array of array (baris siap-tulis)
 * $title  : judul dokumen (mis. 'Laporan Booking')
 * $base   : nama berkas tanpa ekstensi
 * $sub    : subjudul (mis. 'Periode 01/10/2026 s/d 31/10/2026')
 */
require_once __DIR__ . '/../../includes/pdf.php';

/** Apakah baris ini pemisah bagian? ['' , 'Judul'] → true. */
function rpt_is_section(array $row): bool
{
    $n = count($row);
    return $n >= 2 && trim((string) $row[0]) === '' && trim((string) $row[1]) !== ''
        && trim((string) $row[1]) !== 'TOTAL';
}

/** Apakah baris ini baris total? */
function rpt_is_total(array $row): bool
{
    foreach ($row as $c) {
        if (is_string($c) && trim($c) === 'TOTAL') {
            return true;
        }
    }
    return false;
}

/** Buat HTML laporan generik dari $table (tiap bagian berdiri dengan jumlah kolom aslinya). */
function rpt_table_html(array $table, string $title, string $sub, ?array $company = null): string
{
    $css = pdf_base_css();

    $sections = [];
    $cur = ['title' => null, 'rows' => []];
    foreach ($table as $row) {
        if (!$row || (count($row) === 1 && trim((string) $row[0]) === '')) {
            if ($cur['rows'] || $cur['title'] !== null) {
                $sections[] = $cur;
                $cur = ['title' => null, 'rows' => []];
            }
            continue;
        }
        if (rpt_is_section($row)) {
            if ($cur['rows'] || $cur['title'] !== null) {
                $sections[] = $cur;
            }
            $cur = ['title' => (string) $row[1], 'rows' => []];
            continue;
        }
        $cur['rows'][] = $row;
    }
    if ($cur['rows'] || $cur['title'] !== null) {
        $sections[] = $cur;
    }

    $renderCell = static function ($v): array {
        if (is_bool($v)) {
            $v = $v ? 'Ya' : 'Tidak';
        }
        $is_num = is_int($v) || is_float($v);
        $txt = $is_num
            ? (is_float($v) && abs($v - round($v)) > 0.0001 ? number_format((float) $v, 2, ',', '.') : number_format((float) $v, 0, ',', '.'))
            : (string) $v;
        return [$is_num, htmlspecialchars($txt, ENT_QUOTES, 'UTF-8')];
    };

    $body = '';
    foreach ($sections as $sec) {
        $rows = $sec['rows'];
        if (!$rows && $sec['title'] === null) {
            continue;
        }
        $secTitle = $sec['title'];
        $secRows  = $rows;
        // Dukung pola ['Judul Bagian', ''] di baris awal bagian (tanpa leading empty cell)
        if ($secTitle === null && count($secRows) >= 2 && count($secRows[0]) === 2 && trim((string) $secRows[0][0]) !== '' && trim((string) $secRows[0][1]) === '') {
            $secTitle = (string) $secRows[0][0];
            array_shift($secRows);
        }
        if ($secTitle !== null) {
            $body .= '<h3>' . htmlspecialchars($secTitle, ENT_QUOTES, 'UTF-8') . '</h3>';
        }
        if (!$secRows) {
            continue;
        }

        $secCols = 0;
        foreach ($secRows as $sr) {
            $secCols = max($secCols, count($sr));
        }

        $hasHeaderRow = false;
        $isKvSummary  = $secTitle !== null && stripos($secTitle, 'Ringkasan') !== false && $secCols === 2;
        if (!$isKvSummary && count($secRows) >= 2) {
            $firstRow = $secRows[0];
            $strCells = 0;
            foreach ($firstRow as $fc) {
                if (is_string($fc) && trim($fc) !== '' && !is_numeric(trim($fc))) {
                    $strCells++;
                }
            }
            $hasHeaderRow = $strCells >= 2 && !rpt_is_total($firstRow);
        }

        $body .= '<table>';
        if ($hasHeaderRow) {
            $hdr = array_shift($secRows);
            $body .= '<thead><tr class="hdr">';
            for ($i = 0; $i < $secCols; $i++) {
                $body .= '<th>' . htmlspecialchars((string) ($hdr[$i] ?? ''), ENT_QUOTES, 'UTF-8') . '</th>';
            }
            $body .= '</tr></thead>';
        }
        $body .= '<tbody>';
        foreach ($secRows as $row) {
            $is_total = rpt_is_total($row);
            $body .= '<tr' . ($is_total ? ' class="tot"' : '') . '>';
            for ($i = 0; $i < $secCols; $i++) {
                [$is_num, $txt] = $renderCell($row[$i] ?? '');
                $body .= '<td' . ($is_num ? ' class="right"' : '') . '>' . $txt . '</td>';
            }
            $body .= '</tr>';
        }
        $body .= '</tbody></table>';
    }

    return '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8">'
        . '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title><style>' . $css . '
           body { padding: 12px; }
           tr.hdr th { font-weight: bold; background: #eef3f8; color: #0d3b66; text-align: left; }
           tr.tot td { font-weight: bold; background: #f1f3f5; }
           .toolbar { margin-bottom: 12px; }
           .btn { font-family: "DejaVu Sans", sans-serif; font-size: 12px; padding: 7px 12px;
                  border: 1px solid #0d3b66; background: #0d3b66; color: #fff;
                  border-radius: 4px; cursor: pointer; text-decoration: none; display: inline-block; }
           @media print { .toolbar { display: none; } body { padding: 0; } }
           </style></head><body>'
        . (isset($_GET['print']) ? '<div class="toolbar"><button class="btn" onclick="window.print()">Cetak / Simpan PDF</button></div>' : '')
        . pdf_doc_head($title, $company, $sub)
        . $body
        . pdf_footer($company)
        . '</body></html>';
}

/**
 * Titik masuk: ?format=pdf (default) → unduh PDF; ?format=html[&print] → HTML siap cetak.
 * $company = baris companies (opsional; default konstanta).
 */
function rpt_send(array $table, string $title, string $base, string $sub = '', ?array $company = null, string $orient = 'portrait', ?string $audit_action = null): void
{
    $fmt = (string) ($_GET['format'] ?? 'pdf');
    $html = rpt_table_html($table, $title, $sub, $company);

    if ($fmt === 'html') {
        header('Content-Type: text/html; charset=UTF-8');
        echo $html;
        exit;
    }

    if ($audit_action) {
        audit($audit_action, $base . ' (PDF)');
    }
    pdf_send_or_html($html, $base, 'A4', $orient);
}
