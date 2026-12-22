<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Imagen para compartir (Open Graph, 1200×630): fondo azul del sistema, logotipo del gimnasio en una tarjeta blanca
 * y el texto de la invitación. Se genera con GD y se guarda en caché; si el servidor no tiene FreeType,
 * sale solo con el logotipo.
 */
final class OgImage
{
    public const W = 1200;
    public const H = 630;

    /** @param array{title:string, badge:string, lines:list<string>} $text */
    public static function render(?string $logoFile, array $text): string
    {
        $im = imagecreatetruecolor(self::W, self::H);
        imagealphablending($im, true);
        // Degradado diagonal azul marino.
        for ($y = 0; $y < self::H; $y++) {
            $t = $y / self::H;
            $c = imagecolorallocate($im, (int) (15 + 15 * $t), (int) (37 + 21 * $t), (int) (87 + 51 * $t));
            imageline($im, 0, $y, self::W, $y, $c);
        }
        // Círculos decorativos suaves.
        $soft = imagecolorallocatealpha($im, 255, 255, 255, 118);
        imagefilledellipse($im, 1120, 40, 520, 520, $soft);
        imagefilledellipse($im, 1010, 660, 360, 360, $soft);

        // Tarjeta blanca con el logotipo.
        $box = 340;
        [$bx, $by] = [80, (int) ((self::H - $box) / 2)];
        $logo = $logoFile && is_file($logoFile) ? @imagecreatefromstring((string) file_get_contents($logoFile)) : false;
        // Si el logotipo trae fondo propio (JPG), la tarjeta toma ese color para que no se vea un recuadro.
        $card = imagecolorallocate($im, 255, 255, 255);
        if ($logo) {
            $at = imagecolorat($logo, min(1, imagesx($logo) - 1), min(1, imagesy($logo) - 1));
            $px = $at === false ? [] : imagecolorsforindex($logo, $at);
            if ($px && ($px['alpha'] ?? 0) < 20) {
                $card = imagecolorallocate($im, $px['red'], $px['green'], $px['blue']);
            }
        }
        self::roundedRect($im, $bx, $by, $box, $box, 40, $card);
        $font = dirname(__DIR__, 2) . '/resources/fonts/DejaVuSans-Bold.ttf';
        $fontR = dirname(__DIR__, 2) . '/resources/fonts/DejaVuSans.ttf';
        $ttf = function_exists('imagettftext') && is_file($font);
        if ($logo) {
            $pad = 24;
            $max = $box - 2 * $pad;
            $k = min($max / imagesx($logo), $max / imagesy($logo));
            $w = (int) round(imagesx($logo) * $k);
            $h = (int) round(imagesy($logo) * $k);
            imagecopyresampled($im, $logo, $bx + (int) (($box - $w) / 2), $by + (int) (($box - $h) / 2), 0, 0, $w, $h, imagesx($logo), imagesy($logo));
        } elseif ($ttf) {
            $ini = mb_strtoupper(mb_substr($text['title'], 0, 1));
            self::center($im, $font, 150, imagecolorallocate($im, 15, 37, 87), $ini, $bx, $by, $box, $box);
        }

        if ($ttf) {
            $white = imagecolorallocate($im, 255, 255, 255);
            $soft2 = imagecolorallocate($im, 191, 219, 254);
            $x = 480;
            $y = 175;
            // Etiqueta
            $bb = imagettfbbox(22, 0, $font, $text['badge']);
            $bw = $bb[2] - $bb[0] + 44;
            self::roundedRect($im, $x, $y - 4, $bw, 52, 26, imagecolorallocate($im, 16, 185, 129));
            imagettftext($im, 22, 0, $x + 22, $y + 33, $white, $font, $text['badge']);
            $y += 135;
            // Nombre del gimnasio (hasta 2 renglones; se achica si no cabe).
            $size = 56;
            do {
                $lines = self::wrap($text['title'], $font, $size, self::W - $x - 60);
                $size -= 4;
            } while (count($lines) > 2 && $size > 30);
            foreach (array_slice($lines, 0, 2) as $l) {
                imagettftext($im, $size + 4, 0, $x, $y, $white, $font, $l);
                $y += (int) (($size + 4) * 1.3);
            }
            $y += 18;
            foreach ($text['lines'] as $l) {
                foreach (self::wrap($l, $fontR, 25, self::W - $x - 60) as $w) {
                    imagettftext($im, 25, 0, $x, $y, $soft2, $fontR, $w);
                    $y += 38;
                }
            }
        }
        ob_start();
        imagepng($im, null, 7);
        $png = (string) ob_get_clean();
        imagedestroy($im);
        return $png;
    }

    /** @return list<string> */
    private static function wrap(string $s, string $font, int $size, int $max): array
    {
        $out = [];
        $cur = '';
        foreach (preg_split('/\s+/u', trim($s)) as $w) {
            $try = $cur === '' ? $w : "$cur $w";
            $bb = imagettfbbox($size, 0, $font, $try);
            if ($bb[2] - $bb[0] > $max && $cur !== '') {
                $out[] = $cur;
                $cur = $w;
            } else {
                $cur = $try;
            }
        }
        if ($cur !== '') {
            $out[] = $cur;
        }
        return $out;
    }

    private static function center(\GdImage $im, string $font, int $size, int $color, string $t, int $x, int $y, int $w, int $h): void
    {
        $bb = imagettfbbox($size, 0, $font, $t);
        imagettftext($im, $size, 0, $x + (int) (($w - ($bb[2] - $bb[0])) / 2) - $bb[0], $y + (int) (($h - ($bb[1] - $bb[7])) / 2) - $bb[7], $color, $font, $t);
    }

    private static function roundedRect(\GdImage $im, int $x, int $y, int $w, int $h, int $r, int $c): void
    {
        imagefilledrectangle($im, $x + $r, $y, $x + $w - $r, $y + $h, $c);
        imagefilledrectangle($im, $x, $y + $r, $x + $w, $y + $h - $r, $c);
        foreach ([[$x + $r, $y + $r], [$x + $w - $r, $y + $r], [$x + $r, $y + $h - $r], [$x + $w - $r, $y + $h - $r]] as [$cx, $cy]) {
            imagefilledellipse($im, $cx, $cy, 2 * $r, 2 * $r, $c);
        }
    }
}
