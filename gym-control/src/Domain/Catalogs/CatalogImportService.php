<?php
declare(strict_types=1);

namespace App\Domain\Catalogs;

use App\Domain\Tenancy\TenantDb;

/**
 * Importa catálogos sencillos desde una hoja de cálculo: categorías de productos, categorías de gastos y proveedores.
 * La primera fila son los encabezados; se aceptan varios nombres por columna (ver ALIASES).
 * Un nombre que ya existe no se duplica: se cuenta como «ya existía» o, en proveedores, se actualiza si se pide.
 */
final class CatalogImportService
{
    public const MAX_ROWS = 2000;

    /** kind => [título, tabla, permiso, columnas de la plantilla, largo máximo del nombre, ejemplos] */
    public const KINDS = [
        'product_categories' => ['title' => 'Categorías de productos', 'table' => 'product_categories', 'perm' => 'inventory.update',
            'columns' => ['Categoría'], 'max' => 80, 'examples' => [['Suplementos'], ['Bebidas'], ['Accesorios'], ['Ropa deportiva']]],
        'expense_categories' => ['title' => 'Categorías de gastos', 'table' => 'expense_categories', 'perm' => 'expenses.create',
            'columns' => ['Categoría'], 'max' => 80, 'examples' => [['Renta'], ['Luz'], ['Agua'], ['Sueldos'], ['Mantenimiento de equipo'], ['Publicidad']]],
        'suppliers' => ['title' => 'Proveedores', 'table' => 'suppliers', 'perm' => 'expenses.create',
            'columns' => ['Proveedor', 'RFC', 'Teléfono'], 'max' => 150,
            'examples' => [['Distribuidora de Suplementos del Sureste', 'DSS150312AB1', '9931234567'], ['Agua Purificada La Fuente', '', '9937654321'], ['CFE', 'CSS160330CP7', '']]],
    ];

    private const ALIASES = [
        'categoria' => 'name', 'nombre' => 'name', 'nombre_de_la_categoria' => 'name', 'proveedor' => 'name', 'nombre_del_proveedor' => 'name',
        'razon_social' => 'name', 'empresa' => 'name', 'name' => 'name',
        'rfc' => 'rfc',
        'telefono' => 'phone', 'tel' => 'phone', 'celular' => 'phone', 'whatsapp' => 'phone', 'phone' => 'phone',
    ];

    public function __construct(private TenantDb $t)
    {
    }

    /**
     * @param list<list<string>> $rows
     * @return array{kind:string, created:int, updated:int, existing:int, skipped:array<int,string>}
     */
    public function import(string $kind, array $rows, bool $updateExisting): array
    {
        $cfg = self::KINDS[$kind] ?? throw new \DomainException('Tipo de catálogo desconocido.');
        $map = [];
        foreach (array_shift($rows) ?? [] as $i => $h) {
            $k = self::ALIASES[self::normalizeHeader((string) $h)] ?? null;
            if ($k && !in_array($k, $map, true) && ($k === 'name' || $kind === 'suppliers')) {
                $map[$i] = $k;
            }
        }
        if (!in_array('name', $map, true)) {
            throw new \DomainException('El archivo debe tener la columna «' . $cfg['columns'][0] . '». Descarga la plantilla.');
        }
        $known = [];
        foreach ($this->t->all("SELECT id, name FROM {$cfg['table']} WHERE organization_id = :org") as $r) {
            $known[self::key($r['name'])] = (int) $r['id'];
        }
        $out = ['kind' => $kind, 'created' => 0, 'updated' => 0, 'existing' => 0, 'skipped' => []];
        $seen = [];
        $count = 0;
        foreach ($rows as $n => $row) {
            $line = $n + 2;
            $r = [];
            foreach ($map as $i => $field) {
                $r[$field] = trim(preg_replace('/\s+/u', ' ', (string) ($row[$i] ?? '')));
            }
            if (implode('', $r) === '') {
                continue;
            }
            if (++$count > self::MAX_ROWS) {
                $out['skipped'][$line] = 'Máximo ' . number_format(self::MAX_ROWS) . ' filas por archivo.';
                break;
            }
            try {
                $name = $r['name'] ?? '';
                if ($name === '') {
                    throw new \DomainException('Falta el nombre.');
                }
                if (mb_strlen($name) > $cfg['max']) {
                    throw new \DomainException("El nombre pasa de {$cfg['max']} caracteres.");
                }
                $key = self::key($name);
                if (isset($seen[$key])) {
                    throw new \DomainException("«{$name}» se repite en la fila {$seen[$key]}.");
                }
                $seen[$key] = $line;
                $data = ['name' => $name];
                if ($kind === 'suppliers') {
                    $data += $this->supplierFields($r);
                }
                if (isset($known[$key])) {
                    if ($kind === 'suppliers' && $updateExisting) {
                        $changes = array_filter(['rfc' => $data['rfc'], 'phone' => $data['phone']], fn ($v) => $v !== null);
                        if ($changes) {
                            $this->t->update('suppliers', $changes, ['id' => $known[$key]]);
                            $out['updated']++;
                            continue;
                        }
                    }
                    $out['existing']++;
                    continue;
                }
                $known[$key] = $this->t->insert($cfg['table'], $data);
                $out['created']++;
            } catch (\DomainException $e) {
                $out['skipped'][$line] = $e->getMessage();
            }
        }
        if ($out['created'] || $out['updated']) {
            app()->audit()->log('catalog.imported', 'organization', tenant()->id(), null, ['kind' => $kind, 'created' => $out['created'], 'updated' => $out['updated']]);
        }
        return $out;
    }

    /** @return array{rfc:?string, phone:?string} */
    private function supplierFields(array $r): array
    {
        $rfc = mb_strtoupper(str_replace([' ', '-'], '', (string) ($r['rfc'] ?? '')));
        if ($rfc !== '' && !preg_match('/^[A-ZÑ&]{3,4}\d{6}[A-Z0-9]{3}$/u', $rfc)) {
            throw new \DomainException("El RFC «{$rfc}» no tiene un formato válido.");
        }
        $phone = preg_replace('/\D/', '', (string) ($r['phone'] ?? ''));
        if (strlen($phone) === 12 && str_starts_with($phone, '52')) {
            $phone = substr($phone, 2);
        }
        if ($phone !== '' && strlen($phone) !== 10) {
            throw new \DomainException('El teléfono debe tener 10 dígitos.');
        }
        return ['rfc' => $rfc ?: null, 'phone' => $phone ?: null];
    }

    private static function key(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }

    private static function normalizeHeader(string $h): string
    {
        $h = mb_strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $h)));
        $h = strtr($h, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        return trim(preg_replace('/[^a-z0-9]+/', '_', $h), '_');
    }
}
