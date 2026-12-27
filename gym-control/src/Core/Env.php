<?php
declare(strict_types=1);

namespace App\Core;

/** Lector mínimo de archivos .env (KEY=valor, comentarios con #). */
final class Env
{
    private static array $values = [];

    public static function load(string $file): void
    {
        if (!is_file($file)) {
            return;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = array_map('trim', explode('=', $line, 2));
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) {
                $v = substr($v, 1, -1);
            }
            self::$values[$k] = $v;
        }
    }

    public static function set(string $key, ?string $value): void
    {
        self::$values[$key] = $value;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $v = self::$values[$key] ?? getenv($key);
        if ($v === false || $v === null) {
            return $default;
        }
        return match (strtolower((string) $v)) {
            'true' => true,
            'false' => false,
            'null', '' => $default,
            default => $v,
        };
    }
}
