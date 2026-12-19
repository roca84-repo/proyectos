<?php
declare(strict_types=1);

namespace App\Core;

/** Ejecuta database/migrations/*.sql en orden y registra las aplicadas. */
final class Migrator
{
    public function __construct(private Database $db, private string $dir)
    {
    }

    /** @return string[] mensajes */
    public function migrate(): array
    {
        $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(190) PRIMARY KEY, applied_at TIMESTAMP NOT NULL) ENGINE=InnoDB');
        $done = array_column($this->db->all('SELECT name FROM migrations'), 'name');
        $out = [];
        $files = glob($this->dir . '/*.sql');
        sort($files);
        foreach ($files as $file) {
            $name = basename($file);
            if (in_array($name, $done, true)) {
                continue;
            }
            $sql = file_get_contents($file);
            $optional = str_contains($sql, '@optional');
            if (str_contains($sql, '-- @statement')) {
                // Archivos con triggers/bloques BEGIN…END: las sentencias se separan con el marcador.
                $statements = array_filter(array_map(
                    fn ($s) => rtrim(trim(preg_replace('/^\s*--.*$/m', '', $s)), ';'),
                    explode('-- @statement', $sql)
                ));
            } else {
                $statements = array_filter(array_map('trim', preg_split('/;\s*(?:\r?\n|$)/', preg_replace('/^\s*--.*$/m', '', $sql))));
            }
            try {
                foreach ($statements as $stmt) {
                    $this->db->pdo()->exec($stmt); // DDL de MySQL hace commit implícito
                }
                $out[] = "✔ $name";
            } catch (\PDOException $e) {
                if (!$optional) {
                    throw new \RuntimeException("Error en $name: " . $e->getMessage(), 0, $e);
                }
                $out[] = "⚠ $name omitida (opcional): " . $e->getMessage();
            }
            $this->db->insert('migrations', ['name' => $name, 'applied_at' => Database::now()]);
        }
        return $out ?: ['Nada que migrar.'];
    }

    /** Solo desarrollo/pruebas: borra todas las tablas. */
    public function fresh(): array
    {
        $this->db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->db->all('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"') as $row) {
            $this->db->pdo()->exec('DROP TABLE IF EXISTS ' . Database::ident((string) array_values($row)[0]));
        }
        $this->db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
        return $this->migrate();
    }
}
