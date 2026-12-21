<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOStatement;
use Throwable;

/** Envoltura de PDO: consultas siempre parametrizadas y transacciones anidables. */
final class Database
{
    private PDO $pdo;
    private int $depth = 0;

    public function __construct(string $dsn, string $user, string $pass)
    {
        $this->pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $this->pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+00:00', sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO'");
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $name = is_int($k) ? $k + 1 : (str_starts_with($k, ':') ? $k : ':' . $k);
            $type = match (true) {
                is_int($v) => PDO::PARAM_INT,
                is_bool($v) => PDO::PARAM_INT,
                $v === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($name, is_bool($v) ? (int) $v : $v, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    public function all(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll();
    }

    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public function value(string $sql, array $params = []): mixed
    {
        $v = $this->query($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            self::ident($table),
            implode(', ', array_map([self::class, 'ident'], $cols)),
            implode(', ', array_map(fn ($c) => ':' . $c, $cols))
        );
        $this->query($sql, $data);
        return (int) $this->pdo->lastInsertId();
    }

    /** UPDATE con WHERE obligatorio expresado como arreglo de igualdades. */
    public function update(string $table, array $data, array $where): int
    {
        if ($where === []) {
            throw new \LogicException('UPDATE sin WHERE no permitido');
        }
        $set = [];
        $params = [];
        foreach ($data as $c => $v) {
            $set[] = self::ident($c) . ' = :s_' . $c;
            $params['s_' . $c] = $v;
        }
        $cond = [];
        foreach ($where as $c => $v) {
            $cond[] = self::ident($c) . ' = :w_' . $c;
            $params['w_' . $c] = $v;
        }
        $sql = sprintf('UPDATE %s SET %s WHERE %s', self::ident($table), implode(', ', $set), implode(' AND ', $cond));
        return $this->query($sql, $params)->rowCount();
    }

    public function transaction(callable $fn): mixed
    {
        if ($this->depth === 0) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT sp' . $this->depth);
        }
        $this->depth++;
        try {
            $result = $fn($this);
            $this->depth--;
            if ($this->depth === 0) {
                $this->pdo->commit();
            } else {
                $this->pdo->exec('RELEASE SAVEPOINT sp' . $this->depth);
            }
            return $result;
        } catch (Throwable $e) {
            $this->depth--;
            if ($this->depth === 0) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            } else {
                // Si el motor ya deshizo toda la transacción (bloqueo mutuo, espera agotada), el punto de guardado ya no existe:
                // se conserva el error original, que es el útil.
                try {
                    $this->pdo->exec('ROLLBACK TO SAVEPOINT sp' . $this->depth);
                } catch (\PDOException) {
                }
            }
            throw $e;
        }
    }

    public static function ident(string $name): string
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException("Identificador inválido: $name");
        }
        return '`' . $name . '`';
    }

    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
