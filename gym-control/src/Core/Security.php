<?php
declare(strict_types=1);

namespace App\Core;

/** Cifrado simétrico autenticado (AES-256-GCM) con la llave APP_KEY. */
final class Crypto
{
    public function __construct(private string $key)
    {
        if (strlen($this->key) < 32) {
            throw new \RuntimeException('APP_KEY debe tener al menos 32 bytes. Ejecute: php bin/console key:generate');
        }
        $this->key = hash('sha256', $this->key, true);
    }

    public function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        return base64_encode($iv . $tag . $cipher);
    }

    public function decrypt(string $payload): string
    {
        $raw = base64_decode($payload, true);
        if ($raw === false || strlen($raw) < 28) {
            throw new \RuntimeException('Dato cifrado inválido');
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($plain === false) {
            throw new \RuntimeException('No se pudo descifrar');
        }
        return $plain;
    }
}

/** TOTP RFC 6238 (SHA-1, 6 dígitos, 30 s), compatible con Google Authenticator. */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function generateSecret(int $bytes = 20): string
    {
        return self::base32Encode(random_bytes($bytes));
    }

    public static function code(string $secret, int $step): string
    {
        $key = self::base32Decode($secret);
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[19]) & 0x0f;
        $bin = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
        return str_pad((string) ($bin % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /** Devuelve el paso de tiempo aceptado o null. Tolera ±1 paso de desfase de reloj. */
    public static function verify(string $secret, string $code, ?int $now = null, ?int $lastStep = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code);
        if (!preg_match('/^\d{6}$/', $code)) {
            return null;
        }
        $step = intdiv($now ?? time(), 30);
        foreach ([0, -1, 1] as $d) {
            $s = $step + $d;
            if ($lastStep !== null && $s <= $lastStep) {
                continue; // un código ya usado no se acepta otra vez
            }
            if (hash_equals(self::code($secret, $s), $code)) {
                return $s;
            }
        }
        return null;
    }

    public static function uri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account)
            . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
    }

    public static function base32Encode(string $data): string
    {
        $bits = '';
        foreach (str_split($data) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    public static function base32Decode(string $b32): string
    {
        $b32 = strtoupper(rtrim($b32, '='));
        $bits = '';
        foreach (str_split($b32) as $c) {
            $i = strpos(self::ALPHABET, $c);
            if ($i === false) {
                throw new \InvalidArgumentException('Base32 inválido');
            }
            $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }
}

/** Limitador de intentos en base de datos (funciona sin Redis). */
final class RateLimiter
{
    public function __construct(private Database $db)
    {
    }

    public function tooManyAttempts(string $key, int $max): bool
    {
        $row = $this->db->one('SELECT hits, reset_at FROM rate_limits WHERE `key` = ?', [$key]);
        return $row && $row['reset_at'] > time() && $row['hits'] >= $max;
    }

    public function hit(string $key, int $decaySeconds): int
    {
        $now = time();
        $this->db->query(
            'INSERT INTO rate_limits (`key`, hits, reset_at) VALUES (:k, 1, :r)
             ON DUPLICATE KEY UPDATE hits = IF(reset_at <= :now, 1, hits + 1), reset_at = IF(reset_at <= :now2, VALUES(reset_at), reset_at)',
            ['k' => $key, 'r' => $now + $decaySeconds, 'now' => $now, 'now2' => $now]
        );
        return (int) $this->db->value('SELECT hits FROM rate_limits WHERE `key` = ?', [$key]);
    }

    public function availableIn(string $key): int
    {
        return max(0, (int) $this->db->value('SELECT reset_at FROM rate_limits WHERE `key` = ?', [$key]) - time());
    }

    public function clear(string $key): void
    {
        $this->db->query('DELETE FROM rate_limits WHERE `key` = ?', [$key]);
    }
}
