<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Lector de hojas de cálculo sin dependencias: .xlsx (primera hoja) y .csv.
 * No requiere la extensión zip: lee el directorio central del archivo y descomprime con gzinflate.
 * Devuelve filas como listas de cadenas (los números en su forma más corta: 150, 19.5).
 */
final class SheetReader
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** @return list<list<string>> */
    public static function read(string $path, string $originalName): array
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $head = (string) file_get_contents($path, false, null, 0, 4);
        if ($ext === 'xlsx' || str_starts_with($head, "PK\x03\x04")) {
            if (!str_starts_with($head, "PK\x03\x04")) {
                throw new \DomainException('El archivo no es un Excel válido (.xlsx).');
            }
            return self::xlsx((string) file_get_contents($path));
        }
        if ($ext === 'xls') {
            throw new \DomainException('Ese es el formato antiguo de Excel (.xls). En Excel usa Archivo → Guardar como → Libro de Excel (.xlsx).');
        }
        return self::csv($path);
    }

    /** @return list<list<string>> */
    public static function csv(string $path): array
    {
        $fh = fopen($path, 'r');
        $first = preg_replace('/^\xEF\xBB\xBF/', '', (string) fgets($fh));
        $delim = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        $rows = [str_getcsv(rtrim($first, "\r\n"), $delim)];
        while (($r = fgetcsv($fh, 0, $delim)) !== false) {
            $rows[] = array_map(fn ($v) => (string) $v, $r);
        }
        fclose($fh);
        if (!mb_check_encoding(implode('', array_merge(...$rows)), 'UTF-8')) {
            $rows = array_map(fn ($r) => array_map(fn ($v) => mb_convert_encoding($v, 'UTF-8', 'Windows-1252'), $r), $rows);
        }
        return $rows;
    }

    /** @return list<list<string>> */
    public static function xlsx(string $bin): array
    {
        $files = self::unzip($bin, ['xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/sharedStrings.xml']);
        // Primera hoja del libro según sus relaciones.
        $target = 'xl/worksheets/sheet1.xml';
        $wb = self::xml($files['xl/workbook.xml'] ?? null);
        $rels = self::xml($files['xl/_rels/workbook.xml.rels'] ?? null);
        if ($wb && $rels) {
            $sheet = $wb->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->sheets->sheet[0] ?? null;
            $rid = $sheet ? (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] : '';
            foreach ($rels->children('http://schemas.openxmlformats.org/package/2006/relationships')->Relationship as $rel) {
                // Atributos sin prefijo: se leen con attributes() sin espacio de nombres.
                $a = $rel->attributes();
                if ($rid !== '' && (string) $a['Id'] === $rid && (string) $a['Target'] !== '') {
                    $t = ltrim((string) $a['Target'], '/');
                    $target = str_starts_with($t, 'xl/') ? $t : 'xl/' . $t;
                }
            }
        }
        $shared = [];
        if ($ss = self::xml($files['xl/sharedStrings.xml'] ?? null)) {
            foreach ($ss->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->si as $si) {
                $shared[] = self::text($si);
            }
        }
        $sheetXml = self::unzip($bin, [$target])[$target] ?? null;
        $doc = self::xml($sheetXml) ?? throw new \DomainException('No encontramos la primera hoja del archivo.');
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rows = [];
        foreach ($doc->children($ns)->sheetData->row as $row) {
            $r = [];
            foreach ($row->children($ns)->c as $c) {
                $ca = $c->attributes();
                $ref = (string) $ca['r'];
                $col = $ref !== '' ? self::colIndex($ref) : count($r);
                $type = (string) $ca['t'];
                $cc = $c->children($ns);
                $v = match ($type) {
                    's' => $shared[(int) $cc->v] ?? '',
                    'inlineStr' => self::text($cc->is),
                    'b' => ((string) $cc->v) === '1' ? 'SÍ' : 'NO',
                    'str', 'e' => (string) $cc->v,
                    default => self::number((string) $cc->v),
                };
                while (count($r) < $col) {
                    $r[] = '';
                }
                $r[$col] = $v;
            }
            $idx = (int) $row->attributes()['r'] ?: count($rows) + 1;
            while (count($rows) < $idx - 1) {
                $rows[] = [];
            }
            $rows[$idx - 1] = $r;
            if (count($rows) > 20000) {
                break;
            }
        }
        return array_values($rows);
    }

    private static function number(string $v): string
    {
        if ($v === '' || !is_numeric($v)) {
            return $v;
        }
        $f = (float) $v;
        return $f == floor($f) && abs($f) < 1e15 ? (string) (int) $f : rtrim(rtrim(number_format($f, 6, '.', ''), '0'), '.');
    }

    private static function text(?\SimpleXMLElement $node): string
    {
        if (!$node) {
            return '';
        }
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $out = (string) $node->children($ns)->t;
        foreach ($node->children($ns)->r as $run) {
            $out .= (string) $run->children($ns)->t;
        }
        return $out;
    }

    private static function colIndex(string $ref): int
    {
        preg_match('/^[A-Z]+/', strtoupper($ref), $m);
        $n = 0;
        foreach (str_split($m[0] ?? 'A') as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }
        return $n - 1;
    }

    private static function xml(?string $s): ?\SimpleXMLElement
    {
        if ($s === null || $s === '') {
            return null;
        }
        if (stripos($s, '<!DOCTYPE') !== false) {
            throw new \DomainException('El archivo de Excel no es válido.');
        }
        $x = @simplexml_load_string($s, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        return $x === false ? null : $x;
    }

    /**
     * Extrae del zip solo los archivos pedidos.
     * @param list<string> $want
     * @return array<string,string>
     */
    private static function unzip(string $bin, array $want): array
    {
        $eocd = strrpos(substr($bin, -65557), "PK\x05\x06");
        if ($eocd === false) {
            throw new \DomainException('El archivo de Excel está dañado.');
        }
        $eocd += max(0, strlen($bin) - 65557);
        $e = unpack('vdisk/vcdisk/ventries/vtotal/Vsize/Voffset', substr($bin, $eocd + 4, 16));
        $pos = $e['offset'];
        $out = [];
        for ($i = 0; $i < $e['total'] && $pos + 46 <= strlen($bin); $i++) {
            if (substr($bin, $pos, 4) !== "PK\x01\x02") {
                break;
            }
            $h = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/velen/vclen/vdisk/vint/Vext/Vlocal', substr($bin, $pos + 4, 42));
            $name = substr($bin, $pos + 46, $h['nlen']);
            $pos += 46 + $h['nlen'] + $h['elen'] + $h['clen'];
            if (!in_array($name, $want, true)) {
                continue;
            }
            if ($h['usize'] > 50 * 1024 * 1024) {
                throw new \DomainException('El archivo de Excel es demasiado grande.');
            }
            $l = unpack('vnlen/velen', substr($bin, $h['local'] + 26, 4));
            $data = substr($bin, $h['local'] + 30 + $l['nlen'] + $l['elen'], $h['csize']);
            $out[$name] = match ($h['method']) {
                0 => $data,
                8 => @gzinflate($data, max(1, $h['usize'])) ?: throw new \DomainException('No pudimos leer el archivo de Excel.'),
                default => throw new \DomainException('Compresión de Excel no soportada.'),
            };
        }
        return $out;
    }
}
