<?php
declare(strict_types=1);

namespace App\Domain\Inventory;

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\Cash\CashService;
use App\Domain\Tenancy\Sequence;
use App\Domain\Tenancy\TenantDb;

/**
 * Catálogo de productos, existencias por sucursal y kardex.
 * Toda variación de existencia pasa por move(): bloquea el renglón de existencia, valida la política de stock
 * y deja el movimiento en el kardex con el saldo resultante, dentro de la transacción del llamador.
 */
final class InventoryService
{
    public const TYPES = ['initial' => 'Existencia inicial', 'purchase' => 'Compra', 'sale' => 'Venta', 'return' => 'Devolución de cliente',
        'in' => 'Entrada', 'out' => 'Salida', 'transfer_out' => 'Traspaso enviado', 'transfer_in' => 'Traspaso recibido',
        'adjustment' => 'Ajuste', 'count' => 'Inventario físico'];
    public const PURCHASE_CATEGORY = 'Compra de mercancía';

    public function __construct(private Database $db, private TenantDb $t, private Sequence $seq, private CashService $cash)
    {
    }

    // ---------- Configuración ----------

    public static function allowNegative(?array $org = null): bool
    {
        $s = json_decode((string) (($org ?? tenant()->organization())['settings'] ?? '{}'), true) ?: [];
        return !empty($s['pos']['allow_negative_stock']);
    }

    public function branch(): int
    {
        $b = tenant()->branchId();
        if (!$b) {
            throw new \DomainException('Elige una sucursal en la parte superior para operar el inventario.');
        }
        tenant()->assertBranch($b);
        return $b;
    }

    // ---------- Catálogo ----------

    public function categories(): array
    {
        return $this->t->all('SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.organization_id = c.organization_id AND p.category_id = c.id) AS products
            FROM product_categories c WHERE c.organization_id = :org ORDER BY c.name');
    }

    public function saveCategory(?int $id, string $name): int
    {
        $name = trim($name);
        if ($name === '') {
            throw new \DomainException('Escribe el nombre de la categoría.');
        }
        if ($this->t->value('SELECT id FROM product_categories WHERE organization_id = :org AND name = :n AND id <> :id', ['n' => $name, 'id' => (int) $id])) {
            throw new \DomainException('Ya existe una categoría con ese nombre.');
        }
        if ($id) {
            $this->t->findOrFail('product_categories', $id);
            $this->t->update('product_categories', ['name' => $name], ['id' => $id]);
            return $id;
        }
        return $this->t->insert('product_categories', ['name' => $name]);
    }

    /**
     * Productos con su existencia en la sucursal indicada.
     * @param array{q?:string,category?:int,status?:string,low?:bool} $f
     */
    public function products(int $branchId, array $f = []): array
    {
        $w = ['p.organization_id = :org'];
        $p = ['b' => $branchId];
        if (!empty($f['q'])) {
            $w[] = '(p.name LIKE :q OR p.sku = :exact OR p.barcode = :exact)';
            $p['q'] = '%' . $f['q'] . '%';
            $p['exact'] = $f['q'];
        }
        if (!empty($f['category'])) {
            $w[] = 'p.category_id = :c';
            $p['c'] = (int) $f['category'];
        }
        $w[] = ($f['status'] ?? 'active') === 'inactive' ? "p.status = 'inactive'" : "p.status = 'active'";
        if (!empty($f['low'])) {
            $w[] = 'p.track_stock = 1 AND COALESCE(s.min_stock, p.min_stock) > 0 AND COALESCE(s.quantity, 0) <= COALESCE(s.min_stock, p.min_stock)';
        }
        return $this->t->all('SELECT p.*, c.name AS category, COALESCE(s.quantity, 0) AS stock, COALESCE(s.min_stock, p.min_stock) AS branch_min
            FROM products p LEFT JOIN product_categories c ON c.id = p.category_id
            LEFT JOIN product_stocks s ON s.product_id = p.id AND s.branch_id = :b
            WHERE ' . implode(' AND ', $w) . ' ORDER BY p.name LIMIT 500', $p);
    }

    public function product(int $id): array
    {
        $p = $this->t->one('SELECT p.*, c.name AS category FROM products p LEFT JOIN product_categories c ON c.id = p.category_id
            WHERE p.id = :id AND p.organization_id = :org', ['id' => $id]) ?? throw new HttpException(404);
        $p['stocks'] = $this->t->all('SELECT b.id AS branch_id, b.name AS branch, COALESCE(s.quantity, 0) AS quantity, COALESCE(s.min_stock, :min) AS min_stock
            FROM branches b LEFT JOIN product_stocks s ON s.branch_id = b.id AND s.product_id = :p
            WHERE b.organization_id = :org AND b.deleted_at IS NULL ORDER BY b.name', ['p' => $id, 'min' => (int) $p['min_stock']]);
        return $p;
    }

    /** Busca un producto activo por código de barras o SKU exactos (lector en el punto de venta). */
    public function findByCode(string $code): ?array
    {
        $code = trim($code);
        return $code === '' ? null : $this->t->one("SELECT * FROM products WHERE organization_id = :org AND status = 'active' AND (barcode = :c OR sku = :c2) LIMIT 1",
            ['c' => $code, 'c2' => $code]);
    }

    public function saveProduct(?int $id, array $d): int
    {
        $row = ['sku' => strtoupper(trim((string) $d['sku'])), 'barcode' => trim((string) ($d['barcode'] ?? '')) ?: null, 'name' => trim((string) $d['name']),
            'description' => trim((string) ($d['description'] ?? '')) ?: null, 'category_id' => (int) ($d['category_id'] ?? 0) ?: null,
            'cost' => round((float) ($d['cost'] ?? 0), 2), 'price' => round((float) $d['price'], 2), 'min_stock' => (int) ($d['min_stock'] ?? 0),
            'track_stock' => !empty($d['track_stock']) ? 1 : 0, 'status' => ($d['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active',
            'updated_at' => Database::now()];
        if ($row['category_id']) {
            $this->t->findOrFail('product_categories', $row['category_id']);
        }
        if ($this->t->value('SELECT id FROM products WHERE organization_id = :org AND sku = :s AND id <> :id', ['s' => $row['sku'], 'id' => (int) $id])) {
            throw new \DomainException('Ya hay un producto con el SKU ' . $row['sku'] . '.');
        }
        if ($row['barcode'] && $this->t->value('SELECT id FROM products WHERE organization_id = :org AND barcode = :b AND id <> :id', ['b' => $row['barcode'], 'id' => (int) $id])) {
            throw new \DomainException('Ya hay un producto con ese código de barras.');
        }
        return $this->db->transaction(function () use ($id, $row, $d) {
            if ($id) {
                $old = $this->t->findOrFail('products', $id);
                if ((int) $old['track_stock'] === 1 && !$row['track_stock'] && (int) $this->t->value('SELECT COALESCE(SUM(ABS(quantity)), 0) FROM product_stocks WHERE organization_id = :org AND product_id = :p', ['p' => $id]) > 0) {
                    throw new \DomainException('Este producto tiene existencias: ajústalas a cero antes de dejar de controlar su inventario.');
                }
                $this->t->update('products', $row, ['id' => $id]);
                $changed = array_diff_assoc(array_map('strval', array_intersect_key($row, $old)), array_map('strval', array_intersect_key($old, $row)));
                unset($changed['updated_at']);
                if ($changed) {
                    app()->audit()->log(isset($changed['price']) || isset($changed['cost']) ? 'product.price_changed' : 'product.updated', 'product', $id,
                        array_intersect_key($old, $changed), $changed);
                }
                return $id;
            }
            $id = $this->t->insert('products', $row + ['created_at' => Database::now()]);
            app()->audit()->log('product.created', 'product', $id, null, $row);
            $initial = (int) ($d['initial_stock'] ?? 0);
            if ($initial > 0 && $row['track_stock']) {
                $this->move($id, $this->branch(), $initial, 'initial', ['unit_cost' => $row['cost'], 'reason' => 'Alta del producto']);
            }
            return $id;
        });
    }

    // ---------- Importación desde Excel ----------

    /** Columnas de la plantilla; las mismas que exporta el listado de productos, así un archivo exportado se puede volver a importar. */
    public const IMPORT_COLUMNS = ['SKU', 'Código de barras', 'Producto', 'Categoría', 'Descripción', 'Costo', 'Precio', 'Controlar inventario', 'Existencia', 'Mínimo'];

    private const IMPORT_ALIASES = [
        'sku' => 'sku', 'clave' => 'sku', 'codigo_interno' => 'sku',
        'codigo_de_barras' => 'barcode', 'codigo_barras' => 'barcode', 'barcode' => 'barcode', 'ean' => 'barcode', 'upc' => 'barcode',
        'producto' => 'name', 'nombre' => 'name', 'nombre_del_producto' => 'name', 'articulo' => 'name',
        'categoria' => 'category', 'descripcion' => 'description',
        'costo' => 'cost', 'costo_unitario' => 'cost', 'precio' => 'price', 'precio_de_venta' => 'price', 'precio_venta' => 'price',
        'controlar_inventario' => 'track_stock', 'inventario' => 'track_stock', 'controla_inventario' => 'track_stock',
        'existencia' => 'stock', 'existencia_inicial' => 'stock', 'cantidad' => 'stock', 'stock' => 'stock',
        'minimo' => 'min_stock', 'existencia_minima' => 'min_stock', 'stock_minimo' => 'min_stock',
        'estado' => 'status',
    ];

    private const IMPORT_LABELS = ['sku' => 'SKU', 'barcode' => 'Código de barras', 'name' => 'Producto', 'description' => 'Descripción',
        'cost' => 'Costo', 'price' => 'Precio', 'min_stock' => 'Mínimo', 'initial_stock' => 'Existencia', 'category_id' => 'Categoría', 'status' => 'Estado'];

    /**
     * Da de alta (o actualiza, si se pide) productos a partir de las filas de una hoja. La primera fila son los encabezados.
     * La existencia solo se carga en productos nuevos que controlan inventario, en la sucursal activa.
     * @param list<list<string>> $rows
     * @return array{created:int, updated:int, skipped:array<int,string>, categories:int}
     */
    public function importProducts(array $rows, bool $updateExisting): array
    {
        $map = [];
        foreach (array_shift($rows) ?? [] as $i => $h) {
            $k = $this->normalizeHeader((string) $h);
            if (isset(self::IMPORT_ALIASES[$k]) && !in_array(self::IMPORT_ALIASES[$k], $map, true)) {
                $map[$i] = self::IMPORT_ALIASES[$k];
            }
        }
        if (!in_array('name', $map, true) || !in_array('price', $map, true)) {
            throw new \DomainException('El archivo debe tener al menos las columnas «Producto» y «Precio». Descarga la plantilla.');
        }
        $branch = null;
        $validator = app()->make(\App\Core\Validator::class);
        $cats = [];
        foreach ($this->categories() as $c) {
            $cats[mb_strtolower(trim($c['name']))] = (int) $c['id'];
        }
        $newCats = 0;
        $created = $updated = 0;
        $skipped = [];
        $seen = [];
        foreach ($rows as $n => $row) {
            $line = $n + 2;
            $r = [];
            foreach ($map as $i => $field) {
                $r[$field] = trim((string) ($row[$i] ?? ''));
            }
            if (implode('', $r) === '') {
                continue;
            }
            if ($created + $updated + count($skipped) >= 5000) {
                $skipped[$line] = 'Máximo 5,000 productos por archivo.';
                break;
            }
            try {
                $sku = strtoupper((string) ($r['sku'] ?? ''));
                if ($sku !== '' && isset($seen[$sku])) {
                    throw new \DomainException("El SKU $sku se repite en la fila {$seen[$sku]}.");
                }
                $existing = $sku !== '' ? $this->t->one('SELECT * FROM products WHERE organization_id = :org AND sku = :s', ['s' => $sku]) : null;
                if ($existing && !$updateExisting) {
                    throw new \DomainException("Ya existe el producto con SKU $sku (marca «Actualizar existentes» para cambiarlo).");
                }
                $catId = null;
                if (($r['category'] ?? '') !== '') {
                    $key = mb_strtolower($r['category']);
                    if (!isset($cats[$key])) {
                        $cats[$key] = $this->saveCategory(null, mb_substr($r['category'], 0, 80));
                        $newCats++;
                    }
                    $catId = $cats[$key];
                }
                $input = $existing ? ['sku' => $existing['sku'], 'barcode' => (string) $existing['barcode'], 'name' => $existing['name'],
                    'description' => (string) $existing['description'], 'category_id' => $existing['category_id'], 'cost' => $existing['cost'],
                    'price' => $existing['price'], 'min_stock' => $existing['min_stock'], 'track_stock' => $existing['track_stock'] ? '1' : null,
                    'status' => $existing['status']] : ['sku' => $sku ?: $this->nextSku(), 'track_stock' => '1', 'status' => 'active'];
                foreach (['barcode', 'name', 'description'] as $k) {
                    if (array_key_exists($k, $r) && ($r[$k] !== '' || !$existing)) {
                        $input[$k] = $r[$k];
                    }
                }
                if (array_key_exists('category', $r) && ($catId || !$existing)) {
                    $input['category_id'] = $catId;
                }
                foreach (['cost', 'price'] as $k) {
                    if (($r[$k] ?? '') !== '') {
                        $input[$k] = $this->importNumber($r[$k]);
                    }
                }
                if (($r['min_stock'] ?? '') !== '') {
                    $input['min_stock'] = $this->importNumber($r['min_stock']);
                }
                if (($r['track_stock'] ?? '') !== '') {
                    $input['track_stock'] = $this->importBool($r['track_stock']) ? '1' : null;
                }
                if (($r['status'] ?? '') !== '') {
                    $input['status'] = preg_match('/^(inactiv|baja|no)/i', $r['status']) ? 'inactive' : 'active';
                }
                if (!$existing && ($r['stock'] ?? '') !== '' && $input['track_stock']) {
                    $input['initial_stock'] = $this->importNumber($r['stock']);
                    if ((float) $input['initial_stock'] > 0) {
                        $branch ??= $this->branch();
                    }
                }
                $d = $validator->validate($input, ['sku' => 'required|max:40|regex:/^[A-Za-z0-9._-]+$/', 'barcode' => 'nullable|max:64|regex:/^[A-Za-z0-9._-]+$/',
                    'name' => 'required|max:150', 'description' => 'nullable|max:500', 'category_id' => 'nullable|int', 'cost' => 'nullable|numeric|min:0|max:9999999',
                    'price' => 'required|numeric|min:0|max:9999999', 'min_stock' => 'nullable|int|min:0|max:100000', 'track_stock' => 'nullable|in:1',
                    'status' => 'nullable|in:active,inactive', 'initial_stock' => 'nullable|int|min:0|max:100000']);
                $this->saveProduct($existing ? (int) $existing['id'] : null, $d);
                $existing ? $updated++ : $created++;
                $seen[strtoupper((string) $d['sku'])] = $line;
            } catch (\App\Core\ValidationException $e) {
                $skipped[$line] = implode(' ', array_map(fn ($k, $v) => (self::IMPORT_LABELS[$k] ?? $k) . ': ' . $v, array_keys($e->errors), $e->errors));
            } catch (\DomainException $e) {
                $skipped[$line] = $e->getMessage();
            }
        }
        app()->audit()->log('products.imported', 'product', null, null, ['created' => $created, 'updated' => $updated, 'skipped' => count($skipped)]);
        return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped, 'categories' => $newCats];
    }

    private function normalizeHeader(string $h): string
    {
        $h = mb_strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $h)));
        $h = strtr($h, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        return trim(preg_replace('/[^a-z0-9]+/', '_', $h), '_');
    }

    private function importNumber(string $v): string
    {
        $v = str_replace(['$', ' ', 'MXN', 'mxn'], '', $v);
        if (preg_match('/^\d{1,3}(\.\d{3})+,\d+$/', $v)) {
            $v = str_replace(['.', ','], ['', '.'], $v);
        } else {
            $v = str_replace(',', '', $v);
        }
        return $v;
    }

    private function importBool(string $v): bool
    {
        return !preg_match('/^(no|n|0|false|falso)$/i', trim($v));
    }

    private function nextSku(): string
    {
        $n = (int) $this->t->value("SELECT COUNT(*) FROM products WHERE organization_id = :org") + 1;
        do {
            $sku = sprintf('PRD-%05d', $n++);
        } while ($this->t->value('SELECT id FROM products WHERE organization_id = :org AND sku = :s', ['s' => $sku]));
        return $sku;
    }

    public function setBranchMin(int $productId, int $branchId, ?int $min): void
    {
        $this->t->findOrFail('products', $productId);
        tenant()->assertBranch($branchId);
        $this->t->query('INSERT INTO product_stocks (organization_id, product_id, branch_id, quantity, min_stock, updated_at) VALUES (:org, :p, :b, 0, :m, NOW())
            ON DUPLICATE KEY UPDATE min_stock = VALUES(min_stock)', ['p' => $productId, 'b' => $branchId, 'm' => $min]);
    }

    // ---------- Movimientos ----------

    /**
     * Cambia la existencia de un producto en una sucursal y lo deja en el kardex. Debe llamarse dentro de una transacción.
     * Cuando un documento mueve varios productos, el llamador los recorre ordenados por id para evitar bloqueos cruzados.
     * @param array{unit_cost?:float|null,doc_type?:string,doc_id?:int,folio?:string,reason?:string} $ctx
     * @return int existencia resultante
     */
    public function move(int $productId, int $branchId, int $qty, string $type, array $ctx = []): int
    {
        if ($qty === 0) {
            throw new \LogicException('Movimiento de inventario en cero');
        }
        if (!isset(self::TYPES[$type])) {
            throw new \LogicException("Tipo de movimiento desconocido: $type");
        }
        $product = $this->t->one('SELECT id, name, track_stock FROM products WHERE id = :id AND organization_id = :org', ['id' => $productId]) ?? throw new HttpException(404);
        if (!(int) $product['track_stock']) {
            return 0;
        }
        $this->t->query('INSERT IGNORE INTO product_stocks (organization_id, product_id, branch_id, quantity, updated_at) VALUES (:org, :p, :b, 0, NOW())',
            ['p' => $productId, 'b' => $branchId]);
        $current = (int) $this->t->value('SELECT quantity FROM product_stocks WHERE organization_id = :org AND product_id = :p AND branch_id = :b FOR UPDATE',
            ['p' => $productId, 'b' => $branchId]);
        $balance = $current + $qty;
        if ($qty < 0 && $balance < 0 && ($type === 'adjustment' || $type === 'transfer_out' || ($type !== 'count' && !self::allowNegative()))) {
            throw new \DomainException(sprintf('No hay existencia suficiente de «%s»: hay %d y se necesitan %d.', $product['name'], max(0, $current), -$qty));
        }
        $this->t->update('product_stocks', ['quantity' => $balance, 'updated_at' => Database::now()], ['product_id' => $productId, 'branch_id' => $branchId]);
        $this->t->insert('inventory_movements', ['branch_id' => $branchId, 'product_id' => $productId, 'type' => $type, 'quantity' => $qty,
            'balance_after' => $balance, 'unit_cost' => $ctx['unit_cost'] ?? null, 'doc_type' => $ctx['doc_type'] ?? null, 'doc_id' => $ctx['doc_id'] ?? null,
            'folio' => $ctx['folio'] ?? null, 'reason' => isset($ctx['reason']) ? mb_substr($ctx['reason'], 0, 255) : null,
            'created_by' => auth()->id(), 'created_at' => Database::now()]);
        return $balance;
    }

    /**
     * Entrada, salida o ajuste manual en la sucursal actual.
     * Entradas y salidas: cantidad positiva. Ajuste: cantidad con signo; requiere permiso de autorizar.
     */
    public function manual(int $productId, string $type, int $qty, string $reason): int
    {
        if (!in_array($type, ['in', 'out', 'adjustment'], true)) {
            throw new HttpException(422, 'Tipo de movimiento inválido.');
        }
        if (trim($reason) === '') {
            throw new \DomainException('Escribe el motivo del movimiento.');
        }
        if ($type === 'adjustment' && !can('inventory.authorize')) {
            throw new HttpException(403, 'Los ajustes de inventario requieren permiso de autorizar.');
        }
        if ($qty === 0 || ($type !== 'adjustment' && $qty < 0)) {
            throw new \DomainException('La cantidad debe ser mayor a cero.');
        }
        $p = $this->t->findOrFail('products', $productId);
        if (!(int) $p['track_stock']) {
            throw new \DomainException('Este producto no controla inventario.');
        }
        $branch = $this->branch();
        $signed = $type === 'out' ? -$qty : $qty;
        return $this->db->transaction(function () use ($productId, $branch, $signed, $type, $reason, $p) {
            $folio = $this->seq->folio(tenant()->id(), 'inventory_move', 'MI');
            $bal = $this->move($productId, $branch, $signed, $type, ['reason' => $reason, 'folio' => $folio, 'unit_cost' => (float) $p['cost']]);
            app()->audit()->log($type === 'adjustment' ? 'inventory.adjusted' : 'inventory.' . $type, 'product', $productId, null,
                ['branch' => $branch, 'quantity' => $signed, 'balance' => $bal, 'reason' => $reason, 'folio' => $folio]);
            return $bal;
        });
    }

    /** @param list<array{product_id:int,quantity:int,unit_cost?:float}> $items */
    private function normalizeItems(array $items, bool $withCost = false): array
    {
        $out = [];
        foreach ($items as $it) {
            $pid = (int) ($it['product_id'] ?? 0);
            $qty = (int) ($it['quantity'] ?? 0);
            if (!$pid || $qty === 0) {
                continue;
            }
            if ($qty < 0 || $qty > 100000) {
                throw new \DomainException('Las cantidades deben ser mayores a cero.');
            }
            $cost = $withCost ? round((float) ($it['unit_cost'] ?? 0), 2) : 0.0;
            if ($cost < 0) {
                throw new \DomainException('El costo no puede ser negativo.');
            }
            if (isset($out[$pid])) {
                $out[$pid]['quantity'] += $qty;
                continue;
            }
            $out[$pid] = ['product_id' => $pid, 'quantity' => $qty, 'unit_cost' => $cost];
        }
        if (!$out) {
            throw new \DomainException('Agrega al menos un producto con cantidad.');
        }
        ksort($out);
        return array_values($out);
    }

    /**
     * Compra a proveedor: suma existencia, recalcula el costo promedio y opcionalmente registra el egreso.
     * @param array{items:array,supplier_id?:int,supplier_invoice?:string,notes?:string,expense?:bool,method_kind?:string,from_cash?:bool} $d
     */
    public function purchase(array $d): int
    {
        $items = $this->normalizeItems($d['items'] ?? [], true);
        $branch = $this->branch();
        if (!empty($d['supplier_id'])) {
            $this->t->findOrFail('suppliers', (int) $d['supplier_id']);
        }
        return $this->db->transaction(function () use ($items, $branch, $d) {
            $folio = $this->seq->folio(tenant()->id(), 'purchase', 'C');
            $total = 0.0;
            foreach ($items as $it) {
                $p = $this->t->one('SELECT * FROM products WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $it['product_id']]) ?? throw new HttpException(404);
                if (!(int) $p['track_stock']) {
                    throw new \DomainException("«{$p['name']}» no controla inventario; no se puede comprar como mercancía.");
                }
                $total += $it['quantity'] * $it['unit_cost'];
            }
            $total = round($total, 2);
            $id = $this->t->insert('purchases', ['branch_id' => $branch, 'folio' => $folio, 'supplier_id' => (int) ($d['supplier_id'] ?? 0) ?: null,
                'supplier_invoice' => trim((string) ($d['supplier_invoice'] ?? '')) ?: null, 'total' => $total,
                'notes' => trim((string) ($d['notes'] ?? '')) ?: null, 'created_by' => auth()->id(), 'created_at' => Database::now()]);
            foreach ($items as $it) {
                // Costo promedio ponderado con la existencia de todas las sucursales.
                $p = $this->t->one('SELECT cost FROM products WHERE id = :id AND organization_id = :org', ['id' => $it['product_id']]);
                $onHand = max(0, (int) $this->t->value('SELECT COALESCE(SUM(GREATEST(quantity, 0)), 0) FROM product_stocks WHERE organization_id = :org AND product_id = :p', ['p' => $it['product_id']]));
                $newCost = round((($onHand * (float) $p['cost']) + ($it['quantity'] * $it['unit_cost'])) / ($onHand + $it['quantity']), 2);
                $this->t->update('products', ['cost' => $newCost, 'updated_at' => Database::now()], ['id' => $it['product_id']]);
                $this->t->insert('purchase_items', ['purchase_id' => $id, 'product_id' => $it['product_id'], 'quantity' => $it['quantity'],
                    'unit_cost' => $it['unit_cost'], 'total' => round($it['quantity'] * $it['unit_cost'], 2)]);
                $this->move($it['product_id'], $branch, $it['quantity'], 'purchase', ['unit_cost' => $it['unit_cost'], 'doc_type' => 'purchase', 'doc_id' => $id, 'folio' => $folio]);
            }
            if (!empty($d['expense']) && $total > 0) {
                $this->t->query('INSERT IGNORE INTO expense_categories (organization_id, name) VALUES (:org, :n)', ['n' => self::PURCHASE_CATEGORY]);
                $cat = (int) $this->t->value('SELECT id FROM expense_categories WHERE organization_id = :org AND name = :n', ['n' => self::PURCHASE_CATEGORY]);
                $expense = $this->cash->createExpense(['expense_category_id' => $cat, 'supplier_id' => (int) ($d['supplier_id'] ?? 0) ?: null,
                    'concept' => 'Compra ' . $folio . (!empty($d['supplier_invoice']) ? ' · factura ' . $d['supplier_invoice'] : ''), 'amount' => $total,
                    'expense_date' => today_local(), 'method_kind' => $d['method_kind'] ?? 'cash', 'from_cash' => !empty($d['from_cash'])], null);
                $this->t->update('purchases', ['expense_id' => $expense], ['id' => $id]);
            }
            app()->audit()->log('inventory.purchase', 'purchase', $id, null, ['folio' => $folio, 'total' => $total, 'items' => $items]);
            return $id;
        });
    }

    /** Traspaso inmediato de la sucursal actual a otra. */
    public function transfer(int $toBranch, array $items, ?string $notes): int
    {
        $items = $this->normalizeItems($items);
        $from = $this->branch();
        if ($toBranch === $from) {
            throw new \DomainException('Elige una sucursal destino distinta.');
        }
        $this->t->one('SELECT id FROM branches WHERE id = :id AND organization_id = :org AND deleted_at IS NULL', ['id' => $toBranch]) ?? throw new HttpException(422, 'Sucursal destino inválida.');
        return $this->db->transaction(function () use ($from, $toBranch, $items, $notes) {
            $folio = $this->seq->folio(tenant()->id(), 'transfer', 'T');
            $id = $this->t->insert('stock_transfers', ['folio' => $folio, 'from_branch_id' => $from, 'to_branch_id' => $toBranch,
                'notes' => trim((string) $notes) ?: null, 'created_by' => auth()->id(), 'created_at' => Database::now()]);
            foreach ($items as $it) {
                $p = $this->t->findOrFail('products', $it['product_id']);
                if (!(int) $p['track_stock']) {
                    throw new \DomainException("«{$p['name']}» no controla inventario.");
                }
                $this->t->insert('stock_transfer_items', ['stock_transfer_id' => $id, 'product_id' => $it['product_id'], 'quantity' => $it['quantity']]);
                $ctx = ['doc_type' => 'transfer', 'doc_id' => $id, 'folio' => $folio, 'unit_cost' => (float) $p['cost']];
                $this->move($it['product_id'], $from, -$it['quantity'], 'transfer_out', $ctx);
                $this->move($it['product_id'], $toBranch, $it['quantity'], 'transfer_in', $ctx);
            }
            app()->audit()->log('inventory.transfer', 'stock_transfer', $id, null, ['folio' => $folio, 'from' => $from, 'to' => $toBranch, 'items' => $items]);
            return $id;
        });
    }

    // ---------- Inventario físico ----------

    public function openCount(?int $categoryId, ?string $notes): int
    {
        $branch = $this->branch();
        if ($this->t->value("SELECT id FROM inventory_counts WHERE organization_id = :org AND branch_id = :b AND status = 'open'", ['b' => $branch])) {
            throw new \DomainException('Ya hay un inventario físico abierto en esta sucursal. Aplícalo o cancélalo antes de abrir otro.');
        }
        return $this->db->transaction(function () use ($branch, $categoryId, $notes) {
            $folio = $this->seq->folio(tenant()->id(), 'inventory_count', 'IF');
            $id = $this->t->insert('inventory_counts', ['branch_id' => $branch, 'folio' => $folio, 'status' => 'open', 'notes' => trim((string) $notes) ?: null,
                'created_by' => auth()->id(), 'created_at' => Database::now()]);
            $p = ['b' => $branch, 'c' => $id];
            $cat = '';
            if ($categoryId) {
                $cat = ' AND p.category_id = :cat';
                $p['cat'] = $categoryId;
            }
            $this->t->query("INSERT INTO inventory_count_items (organization_id, inventory_count_id, product_id, expected)
                SELECT p.organization_id, :c, p.id, COALESCE(s.quantity, 0) FROM products p
                LEFT JOIN product_stocks s ON s.product_id = p.id AND s.branch_id = :b
                WHERE p.organization_id = :org AND p.status = 'active' AND p.track_stock = 1$cat", $p);
            app()->audit()->log('inventory.count_opened', 'inventory_count', $id, null, ['folio' => $folio, 'branch' => $branch]);
            return $id;
        });
    }

    public function count(int $id): array
    {
        $c = $this->t->one('SELECT ic.*, b.name AS branch, u.name AS user_name, a.name AS applied_name FROM inventory_counts ic JOIN branches b ON b.id = ic.branch_id
            JOIN users u ON u.id = ic.created_by LEFT JOIN users a ON a.id = ic.applied_by WHERE ic.id = :id AND ic.organization_id = :org', ['id' => $id]) ?? throw new HttpException(404);
        tenant()->assertBranch((int) $c['branch_id']);
        $c['items'] = $this->t->all('SELECT i.*, p.name, p.sku, p.cost FROM inventory_count_items i JOIN products p ON p.id = i.product_id
            WHERE i.organization_id = :org AND i.inventory_count_id = :c ORDER BY p.name', ['c' => $id]);
        return $c;
    }

    /** @param array<int,string|int|null> $counted product_id => contado ('' = sin contar) */
    public function saveCount(int $id, array $counted): void
    {
        $c = $this->count($id);
        if ($c['status'] !== 'open') {
            throw new \DomainException('Este inventario físico ya está cerrado.');
        }
        $this->db->transaction(function () use ($id, $counted) {
            foreach ($counted as $pid => $v) {
                $v = trim((string) $v);
                if ($v !== '' && (!ctype_digit($v) || (int) $v > 1000000)) {
                    throw new \DomainException('Las cantidades contadas deben ser números enteros, cero o mayores.');
                }
                $this->t->query('UPDATE inventory_count_items SET counted = :v WHERE organization_id = :org AND inventory_count_id = :c AND product_id = :p',
                    ['v' => $v === '' ? null : (int) $v, 'c' => $id, 'p' => (int) $pid]);
            }
        });
    }

    /** Ajusta cada producto contado por la diferencia contra la existencia que había al abrir el conteo. */
    public function applyCount(int $id): array
    {
        if (!can('inventory.authorize')) {
            throw new HttpException(403, 'Aplicar un inventario físico requiere permiso de autorizar.');
        }
        return $this->db->transaction(function () use ($id) {
            $c = $this->t->one('SELECT * FROM inventory_counts WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $id]) ?? throw new HttpException(404);
            tenant()->assertBranch((int) $c['branch_id']);
            if ($c['status'] !== 'open') {
                throw new \DomainException('Este inventario físico ya está cerrado.');
            }
            $items = $this->t->all('SELECT i.*, p.cost FROM inventory_count_items i JOIN products p ON p.id = i.product_id
                WHERE i.organization_id = :org AND i.inventory_count_id = :c AND i.counted IS NOT NULL ORDER BY i.product_id', ['c' => $id]);
            if (!$items) {
                throw new \DomainException('Captura al menos una cantidad contada.');
            }
            $adjusted = 0;
            $value = 0.0;
            foreach ($items as $it) {
                $diff = (int) $it['counted'] - (int) $it['expected'];
                if ($diff !== 0) {
                    $this->move((int) $it['product_id'], (int) $c['branch_id'], $diff, 'count',
                        ['doc_type' => 'inventory_count', 'doc_id' => $id, 'folio' => $c['folio'], 'unit_cost' => (float) $it['cost'], 'reason' => 'Diferencia de inventario físico']);
                    $adjusted++;
                    $value += $diff * (float) $it['cost'];
                }
            }
            $this->t->update('inventory_counts', ['status' => 'applied', 'applied_by' => auth()->id(), 'applied_at' => Database::now()], ['id' => $id]);
            $r = ['counted' => count($items), 'adjusted' => $adjusted, 'value' => round($value, 2)];
            app()->audit()->log('inventory.count_applied', 'inventory_count', $id, null, $r + ['folio' => $c['folio']]);
            return $r;
        });
    }

    public function cancelCount(int $id): void
    {
        $c = $this->count($id);
        if ($c['status'] !== 'open') {
            throw new \DomainException('Este inventario físico ya está cerrado.');
        }
        $this->t->update('inventory_counts', ['status' => 'cancelled', 'applied_by' => auth()->id(), 'applied_at' => Database::now()], ['id' => $id]);
        app()->audit()->log('inventory.count_cancelled', 'inventory_count', $id, null, ['folio' => $c['folio']]);
    }

    // ---------- Consultas ----------

    public function kardex(int $productId, int $branchId, int $limit = 300): array
    {
        return $this->t->all('SELECT m.*, u.name AS user_name FROM inventory_movements m JOIN users u ON u.id = m.created_by
            WHERE m.organization_id = :org AND m.product_id = :p AND m.branch_id = :b ORDER BY m.id DESC LIMIT ' . max(1, min(2000, $limit)),
            ['p' => $productId, 'b' => $branchId]);
    }

    /** Documentos recientes (compras, traspasos, inventarios físicos) de la sucursal. */
    public function documents(int $branchId): array
    {
        return [
            'purchases' => $this->t->all('SELECT pu.*, s.name AS supplier, u.name AS user_name FROM purchases pu LEFT JOIN suppliers s ON s.id = pu.supplier_id
                JOIN users u ON u.id = pu.created_by WHERE pu.organization_id = :org AND pu.branch_id = :b ORDER BY pu.id DESC LIMIT 30', ['b' => $branchId]),
            'transfers' => $this->t->all('SELECT t.*, bf.name AS from_name, bt.name AS to_name, u.name AS user_name,
                (SELECT SUM(quantity) FROM stock_transfer_items i WHERE i.organization_id = t.organization_id AND i.stock_transfer_id = t.id) AS units
                FROM stock_transfers t JOIN branches bf ON bf.id = t.from_branch_id JOIN branches bt ON bt.id = t.to_branch_id JOIN users u ON u.id = t.created_by
                WHERE t.organization_id = :org AND (t.from_branch_id = :b OR t.to_branch_id = :b2) ORDER BY t.id DESC LIMIT 30', ['b' => $branchId, 'b2' => $branchId]),
            'counts' => $this->t->all('SELECT ic.*, u.name AS user_name, (SELECT COUNT(*) FROM inventory_count_items i WHERE i.organization_id = ic.organization_id
                AND i.inventory_count_id = ic.id AND i.counted IS NOT NULL) AS counted_items,
                (SELECT COUNT(*) FROM inventory_count_items i WHERE i.organization_id = ic.organization_id AND i.inventory_count_id = ic.id) AS total_items
                FROM inventory_counts ic JOIN users u ON u.id = ic.created_by WHERE ic.organization_id = :org AND ic.branch_id = :b ORDER BY ic.id DESC LIMIT 20', ['b' => $branchId]),
        ];
    }

    public function purchaseDoc(int $id): array
    {
        $p = $this->t->one('SELECT pu.*, s.name AS supplier, u.name AS user_name, b.name AS branch FROM purchases pu LEFT JOIN suppliers s ON s.id = pu.supplier_id
            JOIN users u ON u.id = pu.created_by JOIN branches b ON b.id = pu.branch_id WHERE pu.id = :id AND pu.organization_id = :org', ['id' => $id]) ?? throw new HttpException(404);
        $p['items'] = $this->t->all('SELECT i.*, pr.name, pr.sku FROM purchase_items i JOIN products pr ON pr.id = i.product_id WHERE i.organization_id = :org AND i.purchase_id = :p ORDER BY i.id', ['p' => $id]);
        return $p;
    }

    /** Productos en o por debajo de su mínimo en la sucursal (para el dashboard y avisos). */
    public function lowStockCount(int $branchId): int
    {
        return (int) $this->t->value("SELECT COUNT(*) FROM products p LEFT JOIN product_stocks s ON s.product_id = p.id AND s.branch_id = :b
            WHERE p.organization_id = :org AND p.status = 'active' AND p.track_stock = 1 AND COALESCE(s.min_stock, p.min_stock) > 0
            AND COALESCE(s.quantity, 0) <= COALESCE(s.min_stock, p.min_stock)", ['b' => $branchId]);
    }
}
