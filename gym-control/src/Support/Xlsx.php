<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Escritor .xlsx mínimo sin dependencias (no requiere la extensión zip de PHP).
 * Una hoja, encabezado en negritas, columnas con ancho automático aproximado.
 * Los textos se guardan como cadenas en línea: Excel no los interpreta como fórmulas.
 */
final class Xlsx
{
    public static function build(array $header, array $rows, string $sheetName = 'Datos'): string
    {
        $sheetName = mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/u', '', $sheetName) ?: 'Datos', 0, 31);
        $all = array_merge([$header], $rows);
        $widths = [];
        foreach ($all as $r) {
            foreach (array_values($r) as $i => $v) {
                $widths[$i] = min(60, max($widths[$i] ?? 8, mb_strlen((string) $v) + 2));
            }
        }
        $cols = '';
        foreach ($widths as $i => $w) {
            $cols .= sprintf('<col min="%d" max="%d" width="%d" customWidth="1"/>', $i + 1, $i + 1, $w);
        }
        $data = '';
        foreach ($all as $ri => $r) {
            $data .= '<row r="' . ($ri + 1) . '">';
            foreach (array_values($r) as $ci => $v) {
                $ref = self::col($ci) . ($ri + 1);
                $style = $ri === 0 ? ' s="1"' : '';
                if ((is_int($v) || is_float($v)) && $ri > 0) {
                    $data .= "<c r=\"$ref\"$style><v>$v</v></c>";
                } else {
                    $text = htmlspecialchars(self::clean((string) $v), ENT_XML1 | ENT_QUOTES, 'UTF-8');
                    $data .= "<c r=\"$ref\" t=\"inlineStr\"$style><is><t xml:space=\"preserve\">$text</t></is></c>";
                }
            }
            $data .= '</row>';
        }
        $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . "<cols>$cols</cols><sheetData>$data</sheetData></worksheet>";
        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
                . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . htmlspecialchars($sheetName, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
                . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
                . '<fill><patternFill patternType="solid"><fgColor rgb="FF163A85"/><bgColor indexed="64"/></patternFill></fill></fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs>'
                . '</styleSheet>',
            'xl/worksheets/sheet1.xml' => $sheet,
        ];
        return self::zip($files);
    }

    private static function clean(string $v): string
    {
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v);
    }

    private static function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }
        return $s;
    }

    /** ZIP con compresión deflate (o sin compresión si zlib no está disponible). */
    private static function zip(array $files): string
    {
        $out = '';
        $central = '';
        $deflate = function_exists('gzdeflate');
        foreach ($files as $name => $content) {
            $crc = crc32($content);
            $data = $deflate ? gzdeflate($content, 6) : $content;
            $method = $deflate ? 8 : 0;
            $header = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, $method, 0, 0x21, $crc, strlen($data), strlen($content), strlen($name), 0);
            $offset = strlen($out);
            $out .= $header . $name . $data;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, $method, 0, 0x21, $crc, strlen($data), strlen($content), strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        }
        $end = pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), strlen($out), 0);
        return $out . $central . $end;
    }
}
