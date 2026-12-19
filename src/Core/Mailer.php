<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Envío de correo sin dependencias.
 * Drivers: log (storage/logs/mail.log, para desarrollo), mail (función mail() del hosting), smtp (SSL/TLS).
 */
final class Mailer
{
    public array $sent = []; // usado por las pruebas

    public function __construct(private array $cfg)
    {
    }

    public function send(string $to, string $subject, string $body): void
    {
        $this->sent[] = compact('to', 'subject', 'body');
        match ($this->cfg['driver']) {
            'mail' => $this->viaMail($to, $subject, $body),
            'smtp' => $this->viaSmtp($to, $subject, $body),
            default => $this->viaLog($to, $subject, $body),
        };
    }

    private function headers(): string
    {
        $from = $this->cfg['from'];
        $name = mb_encode_mimeheader($this->cfg['from_name'], 'UTF-8');
        return "From: $name <$from>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
    }

    private function viaLog(string $to, string $subject, string $body): void
    {
        if (app()->config('testing')) {
            return;
        }
        $dir = app()->basePath . '/storage/logs';
        @mkdir($dir, 0750, true);
        file_put_contents($dir . '/mail.log', sprintf("[%s] Para: %s\nAsunto: %s\n%s\n\n", gmdate('c'), $to, $subject, $body), FILE_APPEND);
    }

    private function viaMail(string $to, string $subject, string $body): void
    {
        if (!mail($to, mb_encode_mimeheader($subject, 'UTF-8'), $body, $this->headers())) {
            throw new \RuntimeException('No se pudo enviar el correo');
        }
    }

    private function viaSmtp(string $to, string $subject, string $body): void
    {
        $c = $this->cfg;
        $host = ($c['encryption'] === 'ssl' ? 'ssl://' : 'tcp://') . $c['host'] . ':' . $c['port'];
        $fp = stream_socket_client($host, $errno, $errstr, 15);
        if (!$fp) {
            throw new \RuntimeException("SMTP: $errstr");
        }
        $read = function () use ($fp): string {
            $data = '';
            while (($line = fgets($fp, 515)) !== false) {
                $data .= $line;
                if (isset($line[3]) && $line[3] === ' ') {
                    break;
                }
            }
            return $data;
        };
        $cmd = function (string $command, array $expect) use ($fp, $read): string {
            fwrite($fp, $command . "\r\n");
            $r = $read();
            if (!in_array((int) substr($r, 0, 3), $expect, true)) {
                throw new \RuntimeException('SMTP respondió: ' . trim($r));
            }
            return $r;
        };
        $read();
        $ehlo = 'EHLO ' . (gethostname() ?: 'localhost');
        $cmd($ehlo, [250]);
        if ($c['encryption'] === 'tls') {
            $cmd('STARTTLS', [220]);
            stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            $cmd($ehlo, [250]);
        }
        $cmd('AUTH LOGIN', [334]);
        $cmd(base64_encode((string) $c['username']), [334]);
        $cmd(base64_encode((string) $c['password']), [235]);
        $cmd('MAIL FROM:<' . $c['from'] . '>', [250]);
        $cmd('RCPT TO:<' . $to . '>', [250, 251]);
        $cmd('DATA', [354]);
        $msg = $this->headers() . "\r\nTo: <$to>\r\nSubject: " . mb_encode_mimeheader($subject, 'UTF-8')
            . "\r\nDate: " . date('r') . "\r\n\r\n" . preg_replace('/^\./m', '..', str_replace("\n", "\r\n", $body));
        $cmd($msg . "\r\n.", [250]);
        $cmd('QUIT', [221]);
        fclose($fp);
    }
}
