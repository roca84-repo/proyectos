<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Cola en base de datos (sustituye a Redis/BullMQ en hosting compartido).
 * Un trabajo es una clase con método handle(array $payload): void.
 * El cron de cPanel ejecuta el worker cada minuto con tiempo máximo.
 */
final class Queue
{
    public function __construct(private Database $db)
    {
    }

    public function push(string $handler, array $payload, int $delaySeconds = 0, int $maxAttempts = 3, string $queue = 'default'): int
    {
        return $this->db->insert('jobs', [
            'queue' => $queue, 'handler' => $handler, 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'available_at' => time() + $delaySeconds, 'max_attempts' => $maxAttempts, 'created_at' => Database::now(),
        ]);
    }

    /** Procesa trabajos hasta vaciar la cola o agotar el tiempo. @return int procesados */
    public function work(int $maxSeconds = 50, string $queue = 'default'): int
    {
        $start = time();
        $done = 0;
        while (time() - $start < $maxSeconds) {
            $job = $this->reserve($queue);
            if (!$job) {
                break;
            }
            try {
                $handler = $job['handler'];
                (new $handler())->handle(json_decode($job['payload'], true));
                $this->db->query('DELETE FROM jobs WHERE id = ?', [$job['id']]);
            } catch (\Throwable $e) {
                $attempts = (int) $job['attempts'];
                $failed = $attempts >= (int) $job['max_attempts'];
                $this->db->update('jobs', [
                    'reserved_at' => null,
                    'available_at' => time() + min(3600, 60 * 2 ** $attempts), // reintento exponencial
                    'last_error' => mb_substr($e->getMessage(), 0, 2000),
                    'failed_at' => $failed ? Database::now() : null,
                ], ['id' => $job['id']]);
                app()->log($e);
            }
            $done++;
        }
        return $done;
    }

    private function reserve(string $queue): ?array
    {
        return $this->db->transaction(function () use ($queue) {
            $now = time();
            // Libera trabajos que se quedaron reservados por un worker interrumpido.
            $job = $this->db->one(
                'SELECT * FROM jobs WHERE queue = ? AND failed_at IS NULL AND available_at <= ?
                 AND (reserved_at IS NULL OR reserved_at < ?) ORDER BY id LIMIT 1 FOR UPDATE',
                [$queue, $now, $now - 300]
            );
            if ($job) {
                $this->db->query('UPDATE jobs SET reserved_at = ?, attempts = attempts + 1 WHERE id = ?', [$now, $job['id']]);
                $job['attempts']++;
            }
            return $job;
        });
    }
}
