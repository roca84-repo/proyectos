<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Generador PDF mínimo (sin dependencias): texto con Helvetica, líneas y rectángulos.
 * Suficiente para recibos y cortes. Acentos vía WinAnsiEncoding (Windows-1252).
 */
final class Pdf
{
    private array $pages = [];
    private string $current = '';
    private float $w;
    private float $h;

    public function __construct(float $widthMm = 80, float $heightMm = 200)
    {
        $this->w = $widthMm * 72 / 25.4;
        $this->h = $heightMm * 72 / 25.4;
    }

    public function addPage(): void
    {
        if ($this->current !== '') {
            $this->pages[] = $this->current;
        }
        $this->current = '';
    }

    private static function mm(float $v): float
    {
        return $v * 72 / 25.4;
    }

    private static function enc(string $s): string
    {
        $s = mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        return strtr($s, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);
    }

    /** Ancho aproximado de Helvetica (promedio) para alinear a la derecha y centrar. */
    public static function textWidth(string $s, float $size): float
    {
        $len = mb_strlen($s);
        $narrow = preg_match_all('/[ilI.,:;|!\'1t]/u', $s);
        $wide = preg_match_all('/[MWmw@]/u', $s);
        return (($len - $narrow - $wide) * 0.53 + $narrow * 0.28 + $wide * 0.83) * $size;
    }

    /** @param string $align L|R|C ; x,y en mm desde la esquina superior izquierda */
    public function text(float $x, float $y, string $s, float $size = 8, bool $bold = false, string $align = 'L'): void
    {
        $px = self::mm($x);
        $tw = self::textWidth($s, $size);
        if ($align === 'R') {
            $px -= $tw;
        } elseif ($align === 'C') {
            $px -= $tw / 2;
        }
        $py = $this->h - self::mm($y);
        $this->current .= sprintf("BT /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $px, $py, self::enc($s));
    }

    public function line(float $x1, float $y1, float $x2, float $y2, float $width = 0.3): void
    {
        $this->current .= sprintf("%.2F w %.2F %.2F m %.2F %.2F l S\n", $width, self::mm($x1), $this->h - self::mm($y1), self::mm($x2), $this->h - self::mm($y2));
    }

    /** Parte un texto en líneas que caben en $widthMm. */
    public static function wrap(string $s, float $widthMm, float $size): array
    {
        $max = self::mm($widthMm);
        $lines = [];
        $cur = '';
        foreach (preg_split('/\s+/u', trim($s)) as $word) {
            $try = $cur === '' ? $word : "$cur $word";
            if (self::textWidth($try, $size) > $max && $cur !== '') {
                $lines[] = $cur;
                $cur = $word;
            } else {
                $cur = $try;
            }
        }
        if ($cur !== '') {
            $lines[] = $cur;
        }
        return $lines;
    }

    public function output(): string
    {
        $pages = $this->pages;
        $pages[] = $this->current;
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $n = 5;
        $pageObjs = [];
        foreach ($pages as $content) {
            $kids[] = "$n 0 R";
            $pageObjs[$n] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', $this->w, $this->h, $n + 1);
            $pageObjs[$n + 1] = "<< /Length " . strlen($content) . " >>\nstream\n" . $content . "endstream";
            $n += 2;
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objs += $pageObjs;
        ksort($objs);
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objs as $i => $o) {
            $offsets[$i] = strlen($out);
            $out .= "$i 0 obj\n$o\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $out .= sprintf("%010d 00000 n \n", $off);
        }
        return $out . "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
    }
}
