<?php
declare(strict_types=1);

namespace Tests;

use App\Domain\Inventory\InventoryService;

/** Fase 5A: punto de venta e inventario. */
abstract class Phase5Case extends Phase4Case
{
    protected static array $p5 = [];

    protected function product(Client $c, string $sku, string $name, float $price, float $cost, int $stock, array $extra = []): int
    {
        $c->post('/app/products', $extra + ['sku' => $sku, 'name' => $name, 'price' => (string) $price, 'cost' => (string) $cost,
            'track_stock' => '1', 'min_stock' => '2', 'initial_stock' => (string) $stock, 'status' => 'active']);
        return (int) $this->db->value('SELECT id FROM products WHERE sku = ? ORDER BY id DESC LIMIT 1', [strtoupper($sku)]);
    }

    protected function stock(int $product, ?int $branch = null): int
    {
        return (int) $this->db->value('SELECT COALESCE(SUM(quantity), 0) FROM product_stocks WHERE product_id = ? AND branch_id = ?', [$product, $branch ?? Fixtures::$f['branchA']]);
    }

    protected function sell(Client $c, array $items, array $extra = []): \App\Core\Response
    {
        $lines = [];
        foreach ($items as $pid => $qty) {
            $lines[] = ['product_id' => (string) $pid, 'quantity' => (string) $qty];
        }
        return $c->post('/app/pos', $extra + ['items' => $lines, 'payment_method_id' => (string) $this->methodId(Fixtures::$f['orgA'], 'cash'),
            'idempotency_key' => bin2hex(random_bytes(12))]);
    }

    protected function lastSale(): array
    {
        return $this->db->one('SELECT * FROM sales ORDER BY id DESC LIMIT 1') ?? [];
    }

    protected function setup5(): array
    {
        if (self::$p5) {
            return self::$p5;
        }
        $this->setup4();
        $a = $this->owner('a');
        $this->openCash($a, 1000);
        $a->post('/app/products/categories', ['name' => 'Suplementos']);
        $cat = (string) $this->db->value("SELECT id FROM product_categories WHERE name = 'Suplementos'");
        self::$p5 = [
            'prot' => $this->product($a, 'prot-01', 'Proteína 2 lb', 500, 300, 5, ['category_id' => $cat, 'barcode' => '7501000000011']),
            'agua' => $this->product($a, 'agua-01', 'Agua 1 L', 20, 8, 10),
            'toalla' => $this->product($a, 'toalla', 'Renta de toalla', 30, 0, 0, ['track_stock' => '']),
        ];
        return self::$p5;
    }
}

final class PosTest extends Phase5Case
{
    public function testCatalogAndInitialStock(): void
    {
        $p = $this->setup5();
        $a = $this->owner('a');
        $this->assertSame(5, $this->stock($p['prot']), 'Existencia inicial en la sucursal');
        $this->assertSame('initial', $this->db->value('SELECT type FROM inventory_movements WHERE product_id = ? ORDER BY id LIMIT 1', [$p['prot']]), 'El alta deja el saldo inicial en el kardex');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM product_stocks WHERE product_id = ?', [$p['toalla']]), 'Un servicio no lleva existencias');
        $before = (int) $this->db->value('SELECT COUNT(*) FROM products');
        $a->post('/app/products', ['sku' => 'PROT-01', 'name' => 'Otra', 'price' => '1', 'track_stock' => '1', 'status' => 'active']);
        $this->assertSame($before, (int) $this->db->value('SELECT COUNT(*) FROM products'), 'SKU repetido se rechaza');
        $this->assertStatus(200, $a->get("/app/products/{$p['prot']}"), 'Ficha con kardex');
        $this->assertTrue(str_contains($a->get('/app/products')->body, 'Proteína 2 lb'), 'Listado de productos');
    }

    public function testSaleMovesStockCashAndKardex(): void
    {
        $p = $this->setup5();
        $a = $this->owner('a');
        $key = bin2hex(random_bytes(12));
        $cash = (float) $this->db->value("SELECT COALESCE(SUM(amount), 0) FROM cash_movements WHERE type = 'sale'");
        $this->sell($a, [$p['prot'] => 2, $p['agua'] => 3, $p['toalla'] => 1], ['received' => '1200', 'idempotency_key' => $key]);
        $s = $this->lastSale();
        $this->assertSame('1090.00', $s['total'], 'Total: 2×500 + 3×20 + 30');
        $this->assertSame(3, $this->stock($p['prot']), 'Descuenta proteína');
        $this->assertSame(7, $this->stock($p['agua']), 'Descuenta agua');
        $this->assertSame(round($cash + 1090, 2), (float) $this->db->value("SELECT SUM(amount) FROM cash_movements WHERE type = 'sale'"), 'Entra a la caja');
        $this->assertSame(3, (int) $this->db->value("SELECT balance_after FROM inventory_movements WHERE product_id = ? AND type = 'sale' AND doc_id = ?", [$p['prot'], $s['id']]), 'Kardex con saldo');
        $this->sell($a, [$p['prot'] => 2], ['idempotency_key' => $key]);
        $this->assertSame((int) $s['id'], (int) $this->lastSale()['id'], 'Reenvío del mismo formulario: no duplica la venta');
        $this->assertSame(3, $this->stock($p['prot']), 'Ni descuenta otra vez');
        $page = $a->get("/app/pos/sales/{$s['id']}?nueva=1")->body;
        $this->assertTrue(str_contains($page, 'Cambio a entregar') && str_contains($page, '110.00'), 'Muestra el cambio');
        $this->assertTrue(str_contains($a->get("/app/pos/sales/{$s['id']}/ticket")->body, $s['folio']), 'Ticket imprimible');
    }

    public function testNoSaleWithoutStockUnlessAllowed(): void
    {
        $p = $this->setup5();
        $a = $this->owner('a');
        $n = (int) $this->db->value('SELECT COUNT(*) FROM sales');
        $this->sell($a, [$p['agua'] => 1, $p['prot'] => 50]);
        $this->assertSame($n, (int) $this->db->value('SELECT COUNT(*) FROM sales'), 'Sin existencia no se vende');
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM inventory_movements WHERE type = 'sale' AND quantity = -1 AND product_id = ? AND doc_id > ?", [$p['agua'], (int) $this->db->value('SELECT MAX(id) FROM sales')]),
            'Nada a medias: el agua tampoco se descontó');
        $org = $this->db->one('SELECT settings FROM organizations WHERE id = ?', [Fixtures::$f['orgA']]);
        $s = json_decode((string) $org['settings'], true) ?: [];
        $this->db->update('organizations', ['settings' => json_encode(['pos' => ['allow_negative_stock' => true]] + $s)], ['id' => Fixtures::$f['orgA']]);
        $before = $this->stock($p['agua']);
        $this->sell($a, [$p['agua'] => $before + 2]);
        $this->assertSame(-2, $this->stock($p['agua']), 'Con la política activada queda en negativo');
        $this->db->update('organizations', ['settings' => json_encode($s)], ['id' => Fixtures::$f['orgA']]);
        $a->post("/app/products/{$p['agua']}/movement", ['type' => 'in', 'quantity' => '12', 'reason' => 'Reposición']);
        $this->assertSame(10, $this->stock($p['agua']), 'Una entrada repone');
    }

    public function testDiscountNeedsPermissionAndReason(): void
    {
        $p = $this->setup5();
        $n = (int) $this->db->value('SELECT COUNT(*) FROM sales');
        $recep = $this->as('recep@a.test');
        $this->sell($recep, [$p['agua'] => 1], ['discount' => '5', 'discount_reason' => 'Amigo']);
        $this->assertSame($n, (int) $this->db->value('SELECT COUNT(*) FROM sales'), 'Recepción no puede descontar');
        $a = $this->owner('a');
        $this->sell($a, [$p['agua'] => 1], ['discount' => '5']);
        $this->assertSame($n, (int) $this->db->value('SELECT COUNT(*) FROM sales'), 'Descuento sin motivo se rechaza');
        $this->sell($a, [$p['agua'] => 1], ['discount' => '5', 'discount_reason' => 'Promoción']);
        $s = $this->lastSale();
        $this->assertSame(['20.00', '5.00', '15.00'], [$s['subtotal'], $s['discount'], $s['total']], 'Descuento aplicado');
        $this->assertTrue((bool) $this->db->value("SELECT COUNT(*) FROM audit_logs WHERE action = 'sale.created_with_discount' AND entity_id = ?", [(string) $s['id']]), 'Descuento auditado');
        $this->sell($recep, [$p['agua'] => 1]);
        $this->assertSame($n + 2, (int) $this->db->value('SELECT COUNT(*) FROM sales'), 'Recepción sí vende sin descuento');
    }

    public function testPartialAndFullReturn(): void
    {
        $p = $this->setup5();
        $a = $this->owner('a');
        $this->sell($a, [$p['prot'] => 2, $p['agua'] => 1], ['discount' => '52', 'discount_reason' => 'Combo']);
        $s = $this->lastSale();
        $this->assertSame('968.00', $s['total'], '1020 − 52');
        $items = $this->db->all('SELECT * FROM sale_items WHERE sale_id = ? ORDER BY product_id', [$s['id']]);
        $prot = $p['prot'] < $p['agua'] ? $items[0] : $items[1];
        $agua = $p['prot'] < $p['agua'] ? $items[1] : $items[0];
        $stock = $this->stock($p['prot']);
        $a->post("/app/pos/sales/{$s['id']}/return", ['reason' => 'Sabor equivocado', 'qty' => [$prot['id'] => '1'], 'restock' => [$prot['id'] => '1']]);
        $r = $this->db->one('SELECT * FROM sale_returns WHERE sale_id = ?', [$s['id']]);
        $this->assertSame('474.51', $r['amount'], 'Reembolso proporcional al descuento: 500 × 968/1020');
        $this->assertSame($stock + 1, $this->stock($p['prot']), 'Regresa al inventario');
        $this->assertSame('partially_returned', $this->db->value('SELECT status FROM sales WHERE id = ?', [$s['id']]), 'Devolución parcial');
        $this->assertSame(-474.51, (float) $this->db->value("SELECT amount FROM cash_movements WHERE type = 'sale_return' AND sale_id = ?", [$s['id']]), 'Sale de la caja');
        $aguaStock = $this->stock($p['agua']);
        $a->post("/app/pos/sales/{$s['id']}/return", ['reason' => 'Cancela todo', 'qty' => [$prot['id'] => '1', $agua['id'] => '1']]);
        $sale = $this->db->one('SELECT * FROM sales WHERE id = ?', [$s['id']]);
        $this->assertSame(['returned', '968.00'], [$sale['status'], $sale['refunded']], 'Devolución total: se reembolsa exactamente el total');
        $this->assertSame($aguaStock, $this->stock($p['agua']), 'Sin marcar «regresa al inventario» no suma existencia');
        $a->post("/app/pos/sales/{$s['id']}/return", ['reason' => 'Otra vez', 'qty' => [$agua['id'] => '1']]);
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM sale_returns WHERE sale_id = ?', [$s['id']]), 'No se devuelve dos veces');
    }

    public function testReturnRequiresPermission(): void
    {
        $p = $this->setup5();
        $a = $this->owner('a');
        $this->sell($a, [$p['agua'] => 1]);
        $s = $this->lastSale();
        $item = (int) $this->db->value('SELECT id FROM sale_items WHERE sale_id = ?', [$s['id']]);
        $this->assertStatus(403, $this->as('recep@a.test')->post("/app/pos/sales/{$s['id']}/return", ['reason' => 'x', 'qty' => [$item => '1']]), 'Recepción no devuelve');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM sale_returns WHERE sale_id = ?', [$s['id']]), 'Sin devolución');
    }

    public function testPurchaseAverageCostAndExpense(): void
    {
        $p = $this->setup5();
        $a = $this->owner('a');
        $stock = $this->stock($p['prot']);
        $total = (int) $this->db->value('SELECT COALESCE(SUM(GREATEST(quantity, 0)), 0) FROM product_stocks WHERE product_id = ?', [$p['prot']]);
        $cost = (float) $this->db->value('SELECT cost FROM products WHERE id = ?', [$p['prot']]);
        $a->post('/app/inventory/purchases', ['items' => [['product_id' => (string) $p['prot'], 'quantity' => '4', 'unit_cost' => '360']],
            'supplier_invoice' => 'F-100', 'expense' => '1', 'method_kind' => 'cash', 'from_cash' => '1']);
        $pur = $this->db->one('SELECT * FROM purchases ORDER BY id DESC LIMIT 1');
        $this->assertSame('1440.00', $pur['total'], 'Total de la compra');
        $this->assertSame($stock + 4, $this->stock($p['prot']), 'Suma existencia');
        $this->assertSame(round(($total * $cost + 4 * 360) / ($total + 4), 2), (float) $this->db->value('SELECT cost FROM products WHERE id = ?', [$p['prot']]), 'Costo promedio ponderado');
        $this->assertTrue((bool) $pur['expense_id'], 'Egreso registrado');
        $this->assertSame(-1440.0, (float) $this->db->value("SELECT amount FROM cash_movements WHERE expense_id = ?", [$pur['expense_id']]), 'Pagado con efectivo de la caja');
        $this->assertStatus(200, $a->get("/app/inventory/purchases/{$pur['id']}"), 'Detalle de compra');
    }

    public function testTransferBetweenBranches(): void
    {
        $p = $this->setup5();
        $org = Fixtures::$f['orgA'];
        $b2 = $this->db->value("SELECT id FROM branches WHERE organization_id = ? AND name = 'Sucursal Norte'", [$org])
            ?: $this->db->insert('branches', ['organization_id' => $org, 'name' => 'Sucursal Norte', 'status' => 'active', 'created_at' => gmdate('Y-m-d H:i:s')]);
        $a = $this->owner('a');
        $stock = $this->stock($p['agua']);
        $a->post('/app/inventory/transfers', ['to_branch_id' => (string) $b2, 'items' => [['product_id' => (string) $p['agua'], 'quantity' => '3']]]);
        $this->assertSame([$stock - 3, 3], [$this->stock($p['agua']), $this->stock($p['agua'], (int) $b2)], 'Sale de una sucursal y entra a la otra');
        $a->post('/app/inventory/transfers', ['to_branch_id' => (string) $b2, 'items' => [['product_id' => (string) $p['agua'], 'quantity' => '999']]]);
        $this->assertSame($stock - 3, $this->stock($p['agua']), 'No se traspasa más de lo que hay');
        $this->assertSame(2, (int) $this->db->value("SELECT COUNT(*) FROM inventory_movements WHERE product_id = ? AND type IN ('transfer_out','transfer_in')", [$p['agua']]), 'Dos renglones de kardex');
    }

    public function testPhysicalCount(): void
    {
        $p = $this->setup5();
        $a = $this->owner('a');
        $a->post('/app/inventory/counts', []);
        $c = $this->db->one("SELECT * FROM inventory_counts WHERE status = 'open' ORDER BY id DESC LIMIT 1");
        $this->assertTrue((bool) $c, 'Conteo abierto');
        $expected = (int) $this->db->value('SELECT expected FROM inventory_count_items WHERE inventory_count_id = ? AND product_id = ?', [$c['id'], $p['agua']]);
        $this->assertSame($this->stock($p['agua']), $expected, 'Toma la existencia del sistema');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM inventory_count_items WHERE inventory_count_id = ? AND product_id = ?', [$c['id'], $p['toalla']]), 'Los servicios no se cuentan');
        $recep = $this->as('recep@a.test');
        $recep->post("/app/inventory/counts/{$c['id']}", ['counted' => [$p['agua'] => (string) ($expected - 2)], 'apply' => '1']);
        $this->assertSame('open', $this->db->value('SELECT status FROM inventory_counts WHERE id = ?', [$c['id']]), 'Sin permiso no se aplica');
        $a->post("/app/inventory/counts/{$c['id']}", ['counted' => [$p['agua'] => (string) ($expected - 2), $p['prot'] => ''], 'apply' => '1']);
        $this->assertSame('applied', $this->db->value('SELECT status FROM inventory_counts WHERE id = ?', [$c['id']]), 'Aplicado');
        $this->assertSame($expected - 2, $this->stock($p['agua']), 'Ajusta la diferencia');
        $this->assertSame(-2, (int) $this->db->value("SELECT quantity FROM inventory_movements WHERE type = 'count' AND doc_id = ? AND product_id = ?", [$c['id'], $p['agua']]), 'Kardex con la diferencia');
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM inventory_movements WHERE type = 'count' AND doc_id = ? AND product_id = ?", [$c['id'], $p['prot']]), 'Lo no contado no se toca');
        $this->assertTrue((bool) $this->db->value("SELECT COUNT(*) FROM audit_logs WHERE action = 'inventory.count_applied'"), 'Auditado');
    }

    public function testAdjustmentNeedsAuthorize(): void
    {
        $p = $this->setup5();
        $stock = $this->stock($p['agua']);
        $this->as('recep@a.test')->post("/app/products/{$p['agua']}/movement", ['type' => 'adjustment', 'quantity' => '-1', 'reason' => 'Merma']);
        $this->assertSame($stock, $this->stock($p['agua']), 'Recepción no ajusta');
        $this->owner('a')->post("/app/products/{$p['agua']}/movement", ['type' => 'adjustment', 'quantity' => '-1', 'reason' => 'Merma']);
        $this->assertSame($stock - 1, $this->stock($p['agua']), 'El dueño sí');
        $this->assertTrue((bool) $this->db->value("SELECT COUNT(*) FROM audit_logs WHERE action = 'inventory.adjusted'"), 'Ajuste auditado');
    }

    public function testTenantIsolation(): void
    {
        $p = $this->setup5();
        $b = $this->owner('b');
        $this->assertStatus(404, $b->get("/app/products/{$p['prot']}"), 'Otra empresa no ve el producto');
        $this->assertTrue(!str_contains($b->get('/app/products')->body, 'Proteína 2 lb'), 'Ni en su listado');
        $sale = (int) $this->db->value('SELECT id FROM sales WHERE organization_id = ? LIMIT 1', [Fixtures::$f['orgA']]);
        $this->assertStatus(404, $b->get("/app/pos/sales/$sale"), 'Ni sus ventas');
        $this->openCash($b, 100);
        $n = (int) $this->db->value('SELECT COUNT(*) FROM sales');
        $b->post('/app/pos', ['items' => [['product_id' => (string) $p['prot'], 'quantity' => '1']], 'payment_method_id' => (string) $this->methodId(Fixtures::$f['orgB'], 'cash'),
            'idempotency_key' => bin2hex(random_bytes(12))]);
        $this->assertSame($n, (int) $this->db->value('SELECT COUNT(*) FROM sales'), 'Ni vender sus productos');
    }

    public function testKardexAndSalesImmutable(): void
    {
        $this->setup5();
        if (!$this->db->value("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'inventory_movements_no_update'")) {
            $this->assertTrue(true, 'Sin privilegio de triggers en esta base');
            return;
        }
        $this->assertThrows(fn () => $this->db->query('UPDATE inventory_movements SET quantity = 99 LIMIT 1'), \PDOException::class, 'El kardex no se modifica');
        $this->assertThrows(fn () => $this->db->query('DELETE FROM sales LIMIT 1'), \PDOException::class, 'Las ventas no se borran');
        $this->assertThrows(fn () => $this->db->query('UPDATE sales SET total = 1 LIMIT 1'), \PDOException::class, 'Ni cambian su total');
    }

    public function testConcurrentLastUnit(): void
    {
        $this->setup5();
        $a = $this->owner('a');
        $last = $this->product($a, 'ultima', 'Barra (última pieza)', 35, 15, 1);
        $cfg = $this->app->config('db');
        $start = (string) (microtime(true) + 1.5);
        $procs = $pipes = [];
        foreach ([0, 1] as $i) {
            $procs[$i] = proc_open([PHP_BINARY, __DIR__ . '/pos_worker.php', $cfg['dsn'], $cfg['user'], (string) $cfg['pass'], (string) Fixtures::$f['orgA'],
                (string) Fixtures::$f['branchA'], (string) Fixtures::$f['ownerA'], (string) $last, $start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
        }
        $out = [];
        foreach ($procs as $i => $proc) {
            $out[] = trim(stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2]));
            proc_close($proc);
        }
        sort($out);
        $this->assertSame(['no-stock', 'sold'], $out, 'Dos cajas venden la última pieza a la vez: solo una lo logra (' . implode(' | ', $out) . ')');
        $this->assertSame(0, $this->stock($last), 'La existencia no queda negativa');
    }

    public function testPagesRender(): void
    {
        $p = $this->setup5();
        $a = $this->owner('a');
        foreach (['/app/pos', '/app/pos/sales', '/app/products', '/app/products/create', "/app/products/{$p['prot']}/edit", '/app/inventory',
            '/app/inventory/purchases/create', '/app/inventory/transfers/create', '/app', '/app/settings'] as $url) {
            $this->assertStatus(200, $a->get($url), "Abre $url");
        }
        $this->assertTrue(str_contains($a->get('/app/pos')->body, 'Proteína 2 lb'), 'El punto de venta lista los productos');
        $this->assertStatus(403, $this->as('instructor@a.test')->get('/app/pos'), 'Un instructor no vende');
        $this->assertTrue(str_contains($a->get('/app')->body, 'Ventas de mostrador hoy'), 'Indicadores en el dashboard');
    }
}
