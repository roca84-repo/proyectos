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
        $tk = $a->get("/app/pos/sales/{$s['id']}/ticket")->body;
        $this->assertTrue(str_contains($tk, $s['folio']) && str_contains($tk, 'data-back'), 'Ticket imprimible con botón para regresar');
    }

    public function testSalesReports(): void
    {
        $p = $this->setup5();
        $a = $this->owner('a');
        $this->sell($a, [$p['prot'] => 1, $p['agua'] => 2], ['received' => '600']);
        $s = $this->lastSale();
        $idx = $a->get('/app/reports')->body;
        $this->assertTrue(str_contains($idx, 'r=sales') && str_contains($idx, 'r=sales_products') && !str_contains($idx, 'fases 3 a 5'), 'Ventas aparece en Reportes');
        $rep = $a->get('/app/reports/view?r=sales')->body;
        $this->assertTrue(str_contains($rep, $s['folio']) && str_contains($rep, 'Ticket promedio') && str_contains($rep, '‹ Reportes'), 'Reporte de ventas con regreso al menú');
        $prod = $a->get('/app/reports/view?r=sales_products')->body;
        $this->assertTrue(str_contains($prod, 'Utilidad bruta') && str_contains($prod, 'Productos distintos'), 'Reporte de productos vendidos');
        $x = $a->get('/app/reports/export?r=sales');
        $this->assertTrue($x->status === 200 && str_contains($x->headers['Content-Type'] ?? '', 'spreadsheet'), 'Se exporta a Excel');
        $this->assertSame(200, $a->get('/app/reports/view?r=income')->status, 'Los demás reportes siguen igual');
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

/** Fase 5B: WhatsApp Business y cobro en línea con Mercado Pago (con un doble de HTTP: sin internet). */
final class OnlineTest extends Phase5Case
{
    protected static array $on = [];

    private function http(): FakeHttp
    {
        return FakeHttp::get();
    }

    private function setupOnline(): array
    {
        if (self::$on) {
            return self::$on;
        }
        $this->setup5();
        $a = $this->owner('a');
        $h = $this->http();
        $h->on('GET', '#api\.mercadopago\.com/users/me#', [200, ['nickname' => 'GIMNASIO A', 'email' => 'pagos@a.test']]);
        $h->on('GET', '#graph\.facebook\.com/v[\d.]+/\d+\?fields#', [200, ['display_phone_number' => '+52 993 000 0000', 'verified_name' => 'Gimnasio A']]);
        $a->post('/app/settings/integrations/mercadopago', ['enabled' => '1', 'access_token' => 'APP_USR-1234567890abcdef', 'webhook_secret' => 'secretoMP123']);
        $a->post('/app/settings/integrations/whatsapp', ['enabled' => '1', 'phone_number_id' => '1234567890', 'waba_id' => '555', 'access_token' => 'EAAGtoken123', 'app_secret' => 'appsecret123']);
        $t = [];
        foreach (['expiry_reminder' => 'recordatorio_vencimiento', 'membership_expired' => 'membresia_vencida', 'payment_confirmation' => 'confirmacion_pago',
            'booking_confirmation' => 'confirmacion_reserva', 'welcome' => 'bienvenida'] as $k => $n) {
            $t[$k] = ['meta_name' => $n, 'language' => 'es_MX', 'enabled' => '1'];
        }
        $a->post('/app/settings/integrations/templates', ['t' => $t, 'rules' => ['expiry_days' => '3, 0', 'expired_days' => '1', 'class_hours' => '0',
            'window_from' => '0', 'window_to' => '24', 'birthday' => '', 'pay_link' => '1']]);
        $monthly = $this->plan($a, 'Mensual en línea', 600, ['online_sale' => '1']);
        $quarter = $this->plan($a, 'Trimestral en línea', 1500, ['online_sale' => '1']);
        $this->plan($a, 'Plan solo en recepción', 400);
        $m = $this->member($a, 'Laura', 'Pagos', ['whatsapp' => '9931234567', 'whatsapp_opt_in' => '1']);
        $a->post("/app/members/$m/memberships", ['membership_plan_id' => (string) $monthly, 'starts_on' => today_local('America/Mexico_City')]);
        $this->pay($a, $m, 600, 'cash', [(int) $this->rec($m)['id']]);
        $ends = (new \DateTimeImmutable(today_local('America/Mexico_City')))->modify('+3 days')->format('Y-m-d');
        $this->db->query('UPDATE member_memberships SET ends_on = ? WHERE member_id = ?', [$ends, $m]);
        return self::$on = ['monthly' => $monthly, 'quarter' => $quarter, 'm' => $m, 'ends' => $ends];
    }

    private function hook(string $path, array $query, array $body, array $headers): \App\Core\Response
    {
        $this->app->resetRequestState();
        $server = ['REMOTE_ADDR' => '10.60.0.1', 'HTTP_USER_AGENT' => 'webhook', 'HTTP_HOST' => 'localhost', 'GC_RAW_BODY' => json_encode($body)];
        foreach ($headers as $k => $v) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        }
        return $this->app->handle(new \App\Core\Request('POST', $path, $query, $body, $server));
    }

    private function mpSignature(string $dataId, string $requestId = 'req-1', string $secret = 'secretoMP123'): string
    {
        $ts = (string) time();
        return "ts=$ts,v1=" . hash_hmac('sha256', "id:$dataId;request-id:$requestId;ts:$ts;", $secret);
    }

    public function testCredentialsAreEncryptedAndVerified(): void
    {
        $this->setupOnline();
        $org = Fixtures::$f['orgA'];
        $row = $this->db->one("SELECT * FROM organization_integrations WHERE organization_id = ? AND provider = 'mercadopago'", [$org]);
        $this->assertTrue($row && !str_contains((string) $row['secrets'], 'APP_USR') && !str_contains((string) $row['settings'], 'APP_USR'), 'El token se guarda cifrado');
        $this->assertTrue((bool) $row['verified_at'], 'Conexión verificada con Mercado Pago');
        $this->assertTrue((bool) $this->db->value("SELECT verified_at FROM organization_integrations WHERE organization_id = ? AND provider = 'whatsapp'", [$org]), 'Y con Meta');
        $page = $this->owner('a')->get('/app/settings/integrations')->body;
        $this->assertTrue(!str_contains($page, 'APP_USR-1234567890abcdef') && str_contains($page, 'cdef'), 'La pantalla solo muestra los últimos caracteres');
        $this->assertTrue(!str_contains((string) $this->db->value("SELECT new_values FROM audit_logs WHERE action = 'integration.updated' ORDER BY id DESC LIMIT 1"), 'EAAGtoken'), 'La bitácora no guarda secretos');
        $this->assertStatus(403, $this->as('recep@a.test')->get('/app/settings/integrations'), 'Recepción no ve credenciales');
    }

    public function testReminderWithPayLinkCancelledWhenPaid(): void
    {
        $s = $this->setupOnline();
        $org = Fixtures::$f['orgA'];
        $msg = $this->app->make(\App\Domain\Messaging\MessageService::class);
        $pay = $this->app->make(\App\Domain\Payments\OnlinePaymentService::class);
        $n = $msg->plan($org, fn ($o, $m) => $pay->linkFor($o, $m, 'recordatorio'));
        $this->assertTrue($n >= 1, 'Agenda el recordatorio de vencimiento');
        $row = $this->db->one("SELECT * FROM messages WHERE member_id = ? AND template_key = 'expiry_reminder'", [$s['m']]);
        $params = json_decode((string) $row['params'], true);
        $this->assertSame('529931234567', $row['to_phone'], 'Número en formato internacional');
        $this->assertTrue(str_contains((string) $row['preview'], local_date($s['ends'])), 'El texto lleva la fecha de vencimiento');
        $this->assertTrue((bool) $this->db->value("SELECT id FROM payment_links WHERE token = ? AND member_id = ? AND status = 'active'", [$params['button'], $s['m']]), 'El botón lleva la liga de pago del socio');
        $this->assertSame(0, $msg->plan($org, fn ($o, $m) => $pay->linkFor($o, $m, 'recordatorio')), 'Correr de nuevo no duplica');
        // Paga en recepción antes de que salga el aviso: se cancela y se confirma el pago.
        $a = $this->owner('a');
        $mm = (int) $this->db->value('SELECT id FROM member_memberships WHERE member_id = ? ORDER BY id DESC LIMIT 1', [$s['m']]);
        $a->post("/app/memberships/$mm/renew", []);
        $this->pay($a, $s['m'], 600, 'cash', [(int) $this->rec($s['m'])['id']]);
        $this->assertSame('cancelled', $this->db->value('SELECT status FROM messages WHERE id = ?', [$row['id']]), 'El recordatorio se cancela al pagar');
        $this->assertSame('El socio pagó', $this->db->value('SELECT cancel_reason FROM messages WHERE id = ?', [$row['id']]), 'Con su motivo');
        $this->assertTrue((bool) $this->db->value("SELECT id FROM messages WHERE member_id = ? AND template_key = 'payment_confirmation' AND status = 'queued'", [$s['m']]), 'Se encola la confirmación de pago');
        $this->db->query("UPDATE messages SET status = 'cancelled' WHERE member_id = ? AND status = 'queued'", [$s['m']]);
    }

    public function testDispatchRetriesAndDeliveryStatuses(): void
    {
        $s = $this->setupOnline();
        $org = Fixtures::$f['orgA'];
        $msg = $this->app->make(\App\Domain\Messaging\MessageService::class);
        $id = $msg->enqueue($org, $s['m'], 'welcome', ['vars' => ['Laura', 'Gimnasio A'], 'dedupe' => 'test-welcome-' . uniqid()]);
        $this->assertTrue($id > 0, 'Encolado');
        $h = $this->http();
        $h->on('POST', '#/1234567890/messages$#', [503, ['error' => ['message' => 'Servicio no disponible']]]);
        $msg->dispatch();
        $row = $this->db->one('SELECT * FROM messages WHERE id = ?', [$id]);
        $this->assertSame(['queued', 1], [$row['status'], (int) $row['attempts']], 'Error temporal: se reintentará');
        $this->assertTrue($row['next_attempt_at'] !== null && strtotime($row['next_attempt_at'] . ' UTC') > time(), 'Con espera antes del reintento');
        $this->db->query('UPDATE messages SET next_attempt_at = NULL WHERE id = ?', [$id]);
        $h->on('POST', '#/1234567890/messages$#', function ($json) {
            return [200, ['messages' => [['id' => 'wamid.TEST' . $json['to']]]]];
        });
        $msg->dispatch();
        $row = $this->db->one('SELECT * FROM messages WHERE id = ?', [$id]);
        $this->assertSame(['sent', 'wamid.TEST529931234567'], [$row['status'], $row['provider_message_id']], 'Enviado con el id de Meta');
        $sent = $h->last('#/1234567890/messages$#')['json'];
        $this->assertSame(['bienvenida', 'es_MX'], [$sent['template']['name'], $sent['template']['language']['code']], 'Usa la plantilla aprobada');
        $body = ['entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.TEST529931234567', 'status' => 'delivered']]]]]]]];
        $bad = $this->hook('/webhooks/whatsapp/' . $this->db->value("SELECT webhook_key FROM organization_integrations WHERE organization_id = ? AND provider = 'whatsapp'", [$org]),
            [], $body, ['X-Hub-Signature-256' => 'sha256=' . str_repeat('0', 64)]);
        $this->assertStatus(401, $bad, 'Firma de Meta inválida: se rechaza');
        $key = $this->db->value("SELECT webhook_key FROM organization_integrations WHERE organization_id = ? AND provider = 'whatsapp'", [$org]);
        $ok = $this->hook("/webhooks/whatsapp/$key", [], $body, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($body), 'appsecret123')]);
        $this->assertStatus(200, $ok, 'Aviso de Meta aceptado');
        $this->assertSame('delivered', $this->db->value('SELECT status FROM messages WHERE id = ?', [$id]), 'Estado: entregado');
        // Error de datos (plantilla no aprobada): no se reintenta.
        $id2 = $msg->enqueue($org, $s['m'], 'welcome', ['vars' => ['Laura', 'Gimnasio A'], 'dedupe' => 'test-welcome-' . uniqid()]);
        $h->on('POST', '#/1234567890/messages$#', [400, ['error' => ['code' => 132001, 'message' => 'Template does not exist']]]);
        $msg->dispatch();
        $row = $this->db->one('SELECT * FROM messages WHERE id = ?', [$id2]);
        $this->assertTrue($row['status'] === 'failed' && str_contains((string) $row['error'], 'plantilla'), 'Plantilla inválida: falla sin reintentos y explica por qué');
    }

    public function testSendWhatsAppTestMessage(): void
    {
        $this->setupOnline();
        $a = $this->owner('a');
        $h = $this->http();
        $this->assertTrue(str_contains($a->get('/app/settings/integrations')->body, 'Enviar mensaje de prueba'), 'Aparece la prueba de envío');
        $h->on('POST', '#/1234567890/messages$#', [200, ['messages' => [['id' => 'wamid.PRUEBA']]]]);
        $a->post('/app/settings/integrations/whatsapp/send-test', ['test_phone' => '9931112233', 'test_template' => 'hello_world']);
        $sent = $h->last('#/1234567890/messages$#')['json'];
        $this->assertSame(['529931112233', 'hello_world', 'en_US'], [$sent['to'], $sent['template']['name'], $sent['template']['language']['code']], 'Envía hello_world al celular');
        $this->assertTrue(str_contains((string) json_encode($a->flash(), JSON_UNESCAPED_UNICODE), 'Mensaje de prueba enviado'), 'Confirma el envío');
        $a->post('/app/settings/integrations/whatsapp/send-test', ['test_phone' => '9931112233', 'test_template' => 'expiry_reminder']);
        $sent = $h->last('#/1234567890/messages$#')['json'];
        $this->assertSame(['recordatorio_vencimiento', 'Prueba', 'prueba'], [$sent['template']['name'], $sent['template']['components'][0]['parameters'][0]['text'],
            $sent['template']['components'][1]['parameters'][0]['text']], 'Plantilla propia con datos de ejemplo y botón');
        $h->on('POST', '#/1234567890/messages$#', [400, ['error' => ['code' => 131042, 'message' => 'Business eligibility payment issue']]]);
        $a->post('/app/settings/integrations/whatsapp/send-test', ['test_phone' => '9931112233', 'test_template' => 'hello_world']);
        $this->assertTrue(str_contains((string) json_encode($a->flash(), JSON_UNESCAPED_UNICODE), 'Meta no envió'), 'Muestra el error de Meta');
        // Meta avisa por webhook que la primera prueba no se entregó: se guarda el motivo y se ve en pantalla.
        $org = Fixtures::$f['orgA'];
        $msg = $this->app->make(\App\Domain\Messaging\MessageService::class);
        $n = $msg->applyStatuses($org, ['entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.PRUEBA', 'status' => 'failed',
            'errors' => [['code' => 131049, 'title' => 'Meta chose not to deliver', 'error_data' => ['details' => 'healthy ecosystem']]]]]]]]]]]);
        $this->assertTrue($n >= 1, 'Aplica el estado a la prueba');
        $page = $a->get('/app/settings/integrations')->body;
        $this->assertTrue(str_contains($page, 'Últimas pruebas') && str_contains($page, '131049') && str_contains($page, 'No entregado'), 'Muestra por qué no llegó');
        // Sin liga de pago: el aviso pide pasar a Administración y no manda botón.
        $a->post('/app/settings/integrations/templates', ['t' => ['expiry_reminder' => ['meta_name' => 'recordatorio_vencimiento', 'language' => 'es_MX']],
            'rules' => ['expiry_days' => '3, 0', 'expired_days' => 1, 'class_hours' => 0, 'window_from' => 9, 'window_to' => 20]]);
        $this->assertTrue(str_contains($a->get('/app/settings/integrations')->body, 'pasa a Administración'), 'Sugiere el texto sin liga');
        $h->on('POST', '#/1234567890/messages$#', [200, ['messages' => [['id' => 'wamid.SINLIGA']]]]);
        $a->post('/app/settings/integrations/whatsapp/send-test', ['test_phone' => '9931112233', 'test_template' => 'expiry_reminder']);
        $sent = $h->last('#/1234567890/messages$#')['json'];
        $this->assertSame(['body'], array_column($sent['template']['components'], 'type'), 'Sin botón de pago');
        $t = [];
        foreach (['expiry_reminder' => 'recordatorio_vencimiento', 'membership_expired' => 'membresia_vencida', 'payment_confirmation' => 'confirmacion_pago',
            'booking_confirmation' => 'confirmacion_reserva', 'welcome' => 'bienvenida'] as $k => $n) {
            $t[$k] = ['meta_name' => $n, 'language' => 'es_MX', 'enabled' => '1'];
        }
        $a->post('/app/settings/integrations/templates', ['t' => $t, 'rules' => ['expiry_days' => '3, 0', 'expired_days' => '1', 'class_hours' => '0',
            'window_from' => '0', 'window_to' => '24', 'birthday' => '', 'pay_link' => '1']]); // como las esperan las demás pruebas
        $other = $msg->applyStatuses(Fixtures::$f['orgB'], ['entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.PRUEBA', 'status' => 'read']]]]]]]]);
        $this->assertSame(0, $other, 'Otra empresa no puede cambiar las pruebas ajenas');
    }

    public function testConsentRequired(): void
    {
        $s = $this->setupOnline();
        $org = Fixtures::$f['orgA'];
        $msg = $this->app->make(\App\Domain\Messaging\MessageService::class);
        $a = $this->owner('a');
        $other = $this->member($a, 'Sin', 'Consentimiento', ['whatsapp' => '9930000000']);
        $this->assertSame(null, $msg->enqueue($org, $other, 'welcome', ['vars' => ['Sin', 'A']]), 'Sin consentimiento no se manda nada');
        $id = $msg->enqueue($org, $s['m'], 'welcome', ['vars' => ['Laura', 'A'], 'dedupe' => 'c-' . uniqid()]);
        $a->post("/app/members/{$s['m']}/consent", []);
        $this->assertSame('cancelled', $this->db->value('SELECT status FROM messages WHERE id = ?', [$id]), 'Al retirar el consentimiento se cancela lo pendiente');
        $this->assertSame(null, $msg->enqueue($org, $s['m'], 'welcome', ['vars' => ['Laura', 'A']]), 'Y ya no se encola');
        $a->post("/app/members/{$s['m']}/consent", ['opt_in' => '1', 'prefs' => ['billing' => '1', 'classes' => '1', 'general' => '1']]);
        $this->assertSame(null, $msg->enqueue($org, $s['m'], 'birthday', ['vars' => ['Laura', 'A']]), 'Respeta la preferencia (sin promociones)');
        $this->assertTrue((bool) $this->db->value("SELECT COUNT(*) FROM audit_logs WHERE action = 'member.whatsapp_opt_out' AND entity_id = ?", [(string) $s['m']]), 'El consentimiento queda auditado');
    }

    public function testPayLinkCheckoutAndWebhook(): void
    {
        $s = $this->setupOnline();
        $org = Fixtures::$f['orgA'];
        $a = $this->owner('a');
        $a->post("/app/members/{$s['m']}/pay-link", []);
        $token = (string) $this->db->value("SELECT token FROM payment_links WHERE member_id = ? AND status = 'active' ORDER BY id DESC LIMIT 1", [$s['m']]);
        $this->assertTrue(str_contains($a->get("/app/members/{$s['m']}?tab=cuentas")->body, '/pagar/' . $token), 'El expediente muestra la liga para copiar o enviar');
        $page = $this->client('10.61.0.1')->get('/pagar/' . $token)->body;
        $this->assertTrue(str_contains($page, 'Mensual en línea') && str_contains($page, 'Trimestral en línea') && !str_contains($page, 'Plan solo en recepción'), 'La liga muestra solo los planes en línea');
        $this->assertStatus(404, $this->client('10.61.0.2')->get('/pagar/' . str_repeat('a', 40)), 'Una liga inventada no existe');
        $h = $this->http();
        $h->on('POST', '#/checkout/preferences$#', fn ($json) => [201, ['id' => 'pref-' . $json['external_reference'], 'init_point' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?pref_id=x']]);
        $res = $this->client('10.61.0.3')->post('/pagar/' . $token, ['plan_id' => (string) $s['quarter'], 'k' => \App\Http\Controllers\Api\PayController::sig($token)]);
        $this->assertTrue($res->status === 302 && str_contains((string) ($res->headers['Location'] ?? ''), 'mercadopago.com.mx'), 'Lleva al socio a Mercado Pago');
        $c = $this->db->one('SELECT * FROM online_checkouts WHERE member_id = ? ORDER BY id DESC LIMIT 1', [$s['m']]);
        $this->assertSame('1500.00', $c['amount'], 'Con el precio del plan elegido');
        $sentPref = $h->last('#/checkout/preferences$#');
        $this->assertTrue(str_contains($sentPref['json']['notification_url'], '/webhooks/mercadopago/') && $sentPref['json']['items'][0]['unit_price'] === 1500.0, 'Preferencia con importe y webhook');
        $this->client('10.61.0.4')->post('/pagar/' . $token, ['plan_id' => (string) $s['quarter'], 'k' => 'falsa']);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM online_checkouts WHERE member_id = ?', [$s['m']]), 'Sin la firma del formulario no se crea el cobro');

        $key = $this->db->value("SELECT webhook_key FROM organization_integrations WHERE organization_id = ? AND provider = 'mercadopago'", [$org]);
        $approved = fn ($amount) => fn () => [200, ['id' => 777001, 'status' => 'approved', 'status_detail' => 'accredited', 'transaction_amount' => $amount,
            'currency_id' => 'MXN', 'external_reference' => $c['external_reference']]];
        $h->on('GET', '#/v1/payments/777001$#', $approved(1500));
        $bad = $this->hook("/webhooks/mercadopago/$key", ['type' => 'payment', 'data.id' => '777001'], ['type' => 'payment', 'data' => ['id' => '777001']],
            ['X-Signature' => $this->mpSignature('777001', 'req-1', 'otra-clave'), 'X-Request-Id' => 'req-1']);
        $this->assertStatus(401, $bad, 'Firma de Mercado Pago inválida: se rechaza');
        $this->assertSame('pending', $this->db->value('SELECT status FROM online_checkouts WHERE id = ?', [$c['id']]), 'Y no aplica nada');
        $cash = (float) $this->db->value('SELECT COALESCE(SUM(amount), 0) FROM cash_movements');
        $before = $this->db->value("SELECT MAX(ends_on) FROM member_memberships WHERE member_id = ? AND status = 'active'", [$s['m']]);
        foreach ([1, 2] as $i) {  // Mercado Pago reenvía el mismo aviso
            $r = $this->hook("/webhooks/mercadopago/$key", ['type' => 'payment', 'data.id' => '777001'], ['type' => 'payment', 'data' => ['id' => '777001']],
                ['X-Signature' => $this->mpSignature('777001'), 'X-Request-Id' => 'req-1']);
            $this->assertStatus(200, $r, "Aviso $i aceptado");
        }
        $c = $this->db->one('SELECT * FROM online_checkouts WHERE id = ?', [$c['id']]);
        $this->assertSame('approved', $c['status'], 'Cobro aprobado');
        $p = $this->db->one('SELECT * FROM payments WHERE id = ?', [$c['payment_id']]);
        $this->assertSame(['online', null, '1500.00', 'confirmed'], [$p['channel'], $p['cash_session_id'], $p['amount'], $p['status']], 'Pago en línea, fuera de la caja');
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM payments WHERE idempotency_key = 'mp-777001'"), 'Un solo pago aunque llegaron dos avisos');
        $this->assertSame($cash, (float) $this->db->value('SELECT COALESCE(SUM(amount), 0) FROM cash_movements'), 'La caja física no cambia');
        $this->assertSame('1500.00', $p['applied_amount'], 'Aplicado completo al cargo de la membresía');
        $this->assertTrue((bool) $this->db->value("SELECT mm.id FROM member_memberships mm JOIN membership_plans p ON p.id = mm.membership_plan_id WHERE mm.member_id = ? AND p.name = 'Trimestral en línea' AND mm.starts_on > ?",
            [$s['m'], $before]), 'Plan nuevo que inicia al terminar el actual (no pierde días)');
        $this->assertSame('paid', $this->db->value('SELECT status FROM payment_links WHERE token = ?', [$token]), 'La liga queda usada');
        $this->assertStatus(200, $this->client('10.61.0.5')->get('/pagar/' . $token . '/resultado?ref=' . $c['external_reference']), 'Página de resultado');
        $this->assertTrue(str_contains($this->client('10.61.0.6')->get('/pagar/' . $token . '/resultado?ref=' . $c['external_reference'])->body, 'Pago recibido'), 'Confirma al socio');
        $this->assertTrue(str_contains($a->get("/app/payments/{$p['id']}")->body, 'Pago en línea'), 'El detalle del pago lo identifica');
    }

    public function testAmountMismatchGoesToReview(): void
    {
        $s = $this->setupOnline();
        $org = Fixtures::$f['orgA'];
        $svc = $this->app->make(\App\Domain\Payments\OnlinePaymentService::class);
        $token = $svc->linkFor($org, $s['m'], 'staff');
        $this->db->query("UPDATE payment_links SET status = 'active' WHERE token = ?", [$token]);
        $this->http()->on('POST', '#/checkout/preferences$#', [201, ['id' => 'p2', 'init_point' => 'https://www.mercadopago.com.mx/x']]);
        $svc->checkout($token, $s['monthly']);
        $c = $this->db->one('SELECT * FROM online_checkouts ORDER BY id DESC LIMIT 1');
        $n = (int) $this->db->value('SELECT COUNT(*) FROM payments');
        $note = $svc->apply($org, ['id' => 888001, 'status' => 'approved', 'transaction_amount' => 1.00, 'currency_id' => 'MXN', 'external_reference' => $c['external_reference']]);
        $this->assertTrue(str_contains($note, 'revisión'), 'Importe distinto: a revisión');
        $this->assertSame([$n, 'review'], [(int) $this->db->value('SELECT COUNT(*) FROM payments'), $this->db->value('SELECT status FROM online_checkouts WHERE id = ?', [$c['id']])], 'Sin registrar el cobro');
        $this->assertSame('Referencia ajena', $svc->apply((int) Fixtures::$f['orgB'], ['id' => 888002, 'status' => 'approved', 'transaction_amount' => 600, 'external_reference' => $c['external_reference']]),
            'Otra empresa no puede aplicar un cobro ajeno');
    }

    public function testPagesRender(): void
    {
        $s = $this->setupOnline();
        $a = $this->owner('a');
        foreach (['/app/settings/integrations', '/app/messages', "/app/messages?member={$s['m']}", "/app/members/{$s['m']}", "/app/membership-plans/{$s['monthly']}/edit", '/app/settings/payment-methods'] as $u) {
            $this->assertStatus(200, $a->get($u), "Abre $u");
        }
        $this->assertStatus(403, $this->as('recep@a.test')->get('/app/settings/integrations'), 'Recepción no configura integraciones');
    }

    public function testWhatsAppInbox(): void
    {
        $s = $this->setupOnline();
        $org = Fixtures::$f['orgA'];
        $key = $this->db->value("SELECT webhook_key FROM organization_integrations WHERE organization_id = ? AND provider = 'whatsapp'", [$org]);
        $send = fn (array $body) => $this->hook("/webhooks/whatsapp/$key", [], $body, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($body), 'appsecret123')]);
        $msg = fn (string $from, string $id, array $content, string $name = '') => ['entry' => [['changes' => [['field' => 'messages', 'value' => [
            'contacts' => $name ? [['wa_id' => $from, 'profile' => ['name' => $name]]] : [], 'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string) time()] + $content]]]]]]];
        $r = $send($msg('5219931234567', 'wamid.IN1', ['type' => 'text', 'text' => ['body' => '¿A qué hora abren mañana?']], 'Lau'));
        $this->assertStatus(200, $r, 'Meta entrega el mensaje entrante');
        $chat = $this->db->one('SELECT * FROM whatsapp_chats WHERE organization_id = ? AND wa_id = ?', [$org, '5219931234567']);
        $this->assertTrue($chat && (int) $chat['member_id'] === $s['m'] && (int) $chat['unread'] === 1, 'Se crea la conversación ligada a la socia por su número');
        $send($msg('5219931234567', 'wamid.IN1', ['type' => 'text', 'text' => ['body' => '¿A qué hora abren mañana?']], 'Lau'));
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM whatsapp_chat_messages WHERE chat_id = ?', [$chat['id']]), 'Un aviso repetido de Meta no duplica');
        $send($msg('5219990001111', 'wamid.IN2', ['type' => 'image', 'image' => ['caption' => 'mi comprobante']]));
        $this->assertSame('[Imagen] mi comprobante', $this->db->value("SELECT body FROM whatsapp_chat_messages WHERE provider_message_id = 'wamid.IN2'"), 'Las fotos se anotan con su texto');
        $a = $this->owner('a');
        $list = $a->get('/app/inbox')->body;
        $this->assertTrue(str_contains($list, 'Bandeja WhatsApp') && str_contains($list, 'Pagos') && str_contains($list, '+5219990001111'), 'La bandeja lista ambas conversaciones');
        $page = $a->get('/app/inbox?chat=' . $chat['id'])->body;
        $this->assertTrue(str_contains($page, '¿A qué hora abren mañana?') && str_contains($page, 'Enviar'), 'Se lee el mensaje y se puede responder');
        $this->assertSame(0, (int) $this->db->value('SELECT unread FROM whatsapp_chats WHERE id = ?', [$chat['id']]), 'Al abrirla queda leída');
        $h = $this->http();
        $h->on('POST', '#/1234567890/messages$#', [200, ['messages' => [['id' => 'wamid.OUT1']]]]);
        $a->post('/app/inbox/' . $chat['id'] . '/reply', ['body' => 'Abrimos a las 6:00. ¡Te esperamos!']);
        $sent = $h->last('#/1234567890/messages$#')['json'];
        $this->assertSame(['5219931234567', 'text', 'Abrimos a las 6:00. ¡Te esperamos!'], [$sent['to'], $sent['type'], $sent['text']['body']], 'Responde con texto libre al número de WhatsApp');
        $this->assertSame('sent', $this->db->value("SELECT status FROM whatsapp_chat_messages WHERE provider_message_id = 'wamid.OUT1'"), 'Guarda la respuesta');
        $send(['entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.OUT1', 'status' => 'read']]]]]]]]);
        $this->assertSame('read', $this->db->value("SELECT status FROM whatsapp_chat_messages WHERE provider_message_id = 'wamid.OUT1'"), 'Meta avisa que la leyó');
        $stamp = json_decode($a->get('/app/inbox/stamp')->body, true);
        $this->assertTrue(isset($stamp['stamp'], $stamp['unread']) && (int) $stamp['unread'] === 1, 'La pantalla puede saber si llegó algo nuevo');
        // Fuera de la ventana de 24 horas no se puede responder con texto libre.
        $this->db->query('UPDATE whatsapp_chats SET last_inbound_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 25 HOUR) WHERE id = ?', [$chat['id']]);
        $before = count($h->calls ?? []);
        $a->post('/app/inbox/' . $chat['id'] . '/reply', ['body' => 'Hola de nuevo']);
        $this->assertTrue(str_contains((string) json_encode($a->flash(), JSON_UNESCAPED_UNICODE), '24 horas'), 'Explica la regla de 24 horas');
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM whatsapp_chat_messages WHERE body = 'Hola de nuevo'"), 'Y no envía nada');
        $this->assertTrue(str_contains($a->get('/app/inbox?chat=' . $chat['id'])->body, 'Pasaron más de 24 horas'), 'La pantalla lo indica');
        // Aislamiento y permisos.
        $this->assertStatus(404, $this->owner('b')->get('/app/inbox?chat=' . $chat['id']), 'Otra empresa no ve la conversación');
        $this->assertStatus(403, $this->as('recep@a.test')->get('/app/inbox'), 'Recepción sin permiso de comunicaciones no la ve');
        $this->assertSame(0, $this->app->make(\App\Domain\Messaging\InboxService::class)->applyStatuses(Fixtures::$f['orgB'],
            ['entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.OUT1', 'status' => 'failed']]]]]]]]), 'Otra empresa no altera respuestas ajenas');
    }

    public function testBrowserPushDigest(): void
    {
        $s = $this->setupOnline();
        $org = Fixtures::$f['orgA'];
        $tz = 'America/Mexico_City';
        $today = today_local($tz);
        $this->db->query('UPDATE member_memberships SET ends_on = ? WHERE member_id = ?', [(new \DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d'), $s['m']]);
        $this->db->query('UPDATE members SET birth_date = ? WHERE id = ?', ['1990-' . substr($today, 5), $s['m']]);
        $a = $this->owner('a');
        $page = $a->get('/app/push');
        $this->assertTrue(str_contains($page->body, 'Activar avisos en este equipo') && str_contains($page->body, 'Avisos en Windows'), 'La página de avisos se muestra');
        $ep = 'https://fcm.googleapis.com/fcm/send/prueba-' . bin2hex(random_bytes(8));
        $a->post('/app/push/subscribe', ['endpoint' => $ep]);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM push_subscriptions WHERE organization_id = ? AND endpoint_hash = ?', [$org, hash('sha256', $ep)]), 'Se guarda el equipo');
        $a->post('/app/push/subscribe', ['endpoint' => 'http://malo.test/x']);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM push_subscriptions WHERE organization_id = ?', [$org]), 'Rechaza suscripciones inválidas');
        $h = $this->http();
        $h->on('POST', '#^https://fcm\.googleapis\.com/#', [201, []]);
        $push = $this->app->make(\App\Domain\Notifications\PushService::class);
        $push->saveSettings($org, ['enabled' => '1', 'hour' => '8', 'days' => '3', 'expiring' => '1', 'birthdays' => '1']);
        $before = new \DateTimeImmutable($today . ' 07:30', new \DateTimeZone($tz));
        $this->assertSame(0, $push->runDaily($org, $tz, $before), 'Antes de la hora elegida no envía');
        $at = new \DateTimeImmutable($today . ' 08:10', new \DateTimeZone($tz));
        $this->assertSame(1, $push->runDaily($org, $tz, $at), 'A la hora elegida despierta al navegador');
        $this->assertSame(0, $push->runDaily($org, $tz, $at->modify('+2 hours')), 'Solo una vez al día');
        // El aviso lleva una firma VAPID válida (ES256) sobre el servidor de avisos.
        $req = $h->last('#fcm\.googleapis\.com#');
        $this->assertTrue((bool) preg_match('/^vapid t=([^,]+), k=(\S+)$/', $req['headers']['Authorization'], $mt), 'Encabezado VAPID');
        [$hd, $cl, $sig] = explode('.', $mt[1]);
        $dec = fn (string $x) => base64_decode(strtr($x, '-_', '+/') . str_repeat('=', (4 - strlen($x) % 4) % 4));
        $claims = json_decode($dec($cl), true);
        $this->assertSame('https://fcm.googleapis.com', $claims['aud'], 'Audiencia = servidor de avisos');
        $raw = $dec($sig);
        $int = fn (string $b) => (ord($b[0]) & 0x80 ? "\0" . $b : (ltrim($b, "\0") === '' ? "\0" : (ord(ltrim($b, "\0")[0]) & 0x80 ? "\0" . ltrim($b, "\0") : ltrim($b, "\0"))));
        $r = $int(substr($raw, 0, 32));
        $sv = $int(substr($raw, 32));
        $der = "\x30" . chr(4 + strlen($r) + strlen($sv)) . "\x02" . chr(strlen($r)) . $r . "\x02" . chr(strlen($sv)) . $sv;
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $dec($mt[2])), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $this->assertSame(1, openssl_verify("$hd.$cl", $der, $pem, OPENSSL_ALGO_SHA256), 'La firma VAPID es válida');
        // El navegador pide el contenido: quiénes vencen y quién cumple años.
        $items = json_decode($this->hook('/push/pending', [], ['endpoint' => $ep], [])->body, true)['items'];
        $exp = array_values(array_filter($items, fn ($i) => $i['tag'] === 'vencimientos'))[0] ?? null;
        $this->assertTrue($exp && str_contains($exp['title'], 'por vencer') && (bool) preg_match('/Mañana: [^\n]*Laura P\./u', $exp['body'])
            && substr_count($exp['body'], 'Laura P.') === 1, 'Avisa quién vence y cuándo, una vez por socio');
        $this->assertTrue((bool) array_filter($items, fn ($i) => $i['tag'] === 'cumpleanos' && str_contains($i['body'], 'Laura P.')), 'Avisa los cumpleaños');
        $this->assertSame([], json_decode($this->hook('/push/pending', [], ['endpoint' => $ep], [])->body, true)['items'], 'Cada aviso se entrega una sola vez');
        $this->assertSame([], json_decode($this->hook('/push/pending', [], ['endpoint' => 'https://fcm.googleapis.com/fcm/send/otro'], [])->body, true)['items'], 'Un equipo desconocido no recibe nada');
        // Prueba manual desde la página y equipo dado de baja por el navegador (410).
        $this->assertStatus(200, $a->post('/app/push/test'), 'El aviso de prueba sale');
        $h->on('POST', '#^https://fcm\.googleapis\.com/#', [410, []]);
        $a->post('/app/push/test');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM push_subscriptions WHERE organization_id = ?', [$org]), 'Si el navegador ya no existe, se borra el equipo');
        $this->assertStatus(403, $this->as('recep@a.test')->post('/app/push/settings', ['hour' => '9']), 'Recepción no cambia los ajustes del gimnasio');
    }

    public function testManualWhatsAppNoticeFromMemberPage(): void
    {
        $s = $this->setupOnline();
        $org = Fixtures::$f['orgA'];
        $ends = (new \DateTimeImmutable(today_local('America/Mexico_City')))->modify('+2 days')->format('Y-m-d');
        $this->db->query('UPDATE member_memberships SET ends_on = ? WHERE member_id = ?', [$ends, $s['m']]);
        $this->db->query('UPDATE message_templates SET enabled = 0 WHERE organization_id = ?', [$org]); // ninguno automático activo
        $a = $this->owner('a');
        $page = $a->get('/app/members/' . $s['m'])->body;
        $this->assertTrue(str_contains($page, 'Enviar aviso por WhatsApp') && str_contains($page, 'Laura, tu membresía'), 'La ficha ofrece el aviso con su texto');
        $h = $this->http();
        $h->on('POST', '#/1234567890/messages$#', [200, ['messages' => [['id' => 'wamid.MANUAL1']]]]);
        $before = (int) $this->db->value('SELECT COUNT(*) FROM messages WHERE organization_id = ?', [$org]);
        $a->post('/app/members/' . $s['m'] . '/whatsapp-notice', ['key' => 'expiry_reminder']);
        $msg = $this->db->one('SELECT * FROM messages WHERE organization_id = ? ORDER BY id DESC LIMIT 1', [$org]);
        $this->assertSame([$before + 1, 'expiry_reminder', 'sent', 'wamid.MANUAL1'], [(int) $this->db->value('SELECT COUNT(*) FROM messages WHERE organization_id = ?', [$org]),
            $msg['template_key'], $msg['status'], $msg['provider_message_id']], 'Se envía al momento y queda en Mensajes');
        $sent = $h->last('#/1234567890/messages$#')['json'];
        $this->assertSame('recordatorio_vencimiento', $sent['template']['name'], 'Usa la plantilla aprobada de Meta');
        $this->assertTrue(str_contains((string) json_encode($a->flash(), JSON_UNESCAPED_UNICODE), 'enviado por WhatsApp'), 'Confirma el envío');
        $this->assertTrue(str_contains($a->get('/app/messages')->body, 'Laura'), 'Aparece en Mensajes');
        // Meta avisa la entrega como con cualquier otro mensaje.
        $key = $this->db->value("SELECT webhook_key FROM organization_integrations WHERE organization_id = ? AND provider = 'whatsapp'", [$org]);
        $body = ['entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.MANUAL1', 'status' => 'delivered']]]]]]]];
        $this->hook("/webhooks/whatsapp/$key", [], $body, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($body), 'appsecret123')]);
        $this->assertSame('delivered', $this->db->value('SELECT status FROM messages WHERE id = ?', [$msg['id']]), 'Se sigue su entrega');
        // Validaciones: aviso que no corresponde, socio sin permiso de WhatsApp, usuario sin permiso.
        $a->post('/app/members/' . $s['m'] . '/whatsapp-notice', ['key' => 'membership_expired']);
        $this->assertTrue(str_contains((string) json_encode($a->flash(), JSON_UNESCAPED_UNICODE), 'sigue vigente'), 'No manda «vencida» a quien sigue vigente');
        $other = $this->member($a, 'Sin', 'Permiso', ['whatsapp' => '9930000001']);
        $a->post("/app/members/$other/whatsapp-notice", ['key' => 'welcome']);
        $this->assertTrue(str_contains((string) json_encode($a->flash(), JSON_UNESCAPED_UNICODE), 'no ha aceptado'), 'Respeta el consentimiento');
        $this->assertStatus(403, $this->as('recep@a.test')->post('/app/members/' . $s['m'] . '/whatsapp-notice', ['key' => 'welcome']), 'Requiere permiso de comunicaciones');
        $this->db->query('UPDATE message_templates SET enabled = 1 WHERE organization_id = ?', [$org]);
    }

    public function testMembersLiveSearchContainer(): void
    {
        $a = $this->owner('a');
        $body = $a->get('/app/members?q=Laura')->body;
        $this->assertTrue(str_contains($body, 'liveFilter(') && str_contains($body, 'id="members-results"') && !str_contains($body, '>Filtrar</button>'),
            'La búsqueda de socios se aplica mientras escribes y devuelve el bloque de resultados');
    }

    public function testWhatsAppInboxMedia(): void
    {
        $this->setupOnline();
        $org = Fixtures::$f['orgA'];
        $key = $this->db->value("SELECT webhook_key FROM organization_integrations WHERE organization_id = ? AND provider = 'whatsapp'", [$org]);
        $send = fn (array $body) => $this->hook("/webhooks/whatsapp/$key", [], $body, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($body), 'appsecret123')]);
        $wrap = fn (array $msgs) => ['entry' => [['changes' => [['field' => 'messages', 'value' => ['contacts' => [['wa_id' => '5219935550000', 'profile' => ['name' => 'Foto']]], 'messages' => $msgs]]]]]];
        $send($wrap([
            ['from' => '5219935550000', 'id' => 'wamid.IMG1', 'timestamp' => (string) time(), 'type' => 'image', 'image' => ['id' => 'MEDIA-IMG', 'mime_type' => 'image/png', 'caption' => 'mi comprobante']],
            ['from' => '5219935550000', 'id' => 'wamid.DOC1', 'timestamp' => (string) time(), 'type' => 'document', 'document' => ['id' => 'MEDIA-DOC', 'mime_type' => 'application/pdf', 'filename' => '../../recibo enero.pdf']],
            ['from' => '5219935550000', 'id' => 'wamid.HTM1', 'timestamp' => (string) time(), 'type' => 'document', 'document' => ['id' => 'MEDIA-HTM', 'mime_type' => 'text/html', 'filename' => 'x.html']],
        ]));
        $img = $this->db->one("SELECT * FROM whatsapp_chat_messages WHERE provider_message_id = 'wamid.IMG1'");
        $doc = $this->db->one("SELECT * FROM whatsapp_chat_messages WHERE provider_message_id = 'wamid.DOC1'");
        $htm = $this->db->one("SELECT * FROM whatsapp_chat_messages WHERE provider_message_id = 'wamid.HTM1'");
        $this->assertSame(['MEDIA-IMG', 'recibo enero.pdf'], [$img['media_id'], $doc['media_name']], 'Guarda el archivo recibido y su nombre (sin rutas)');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $h = $this->http();
        $h->on('GET', '#graph\.facebook\.com/v\d+\.\d+/MEDIA-IMG$#', [200, ['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=IMG', 'mime_type' => 'image/png', 'file_size' => strlen($png)]]);
        $h->on('GET', '#lookaside\.fbsbx\.com/.*mid=IMG#', [200, $png]);
        $h->on('GET', '#graph\.facebook\.com/v\d+\.\d+/MEDIA-DOC$#', [404, ['error' => ['message' => 'not found']]]);
        $h->on('GET', '#graph\.facebook\.com/v\d+\.\d+/MEDIA-HTM$#', [200, ['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=HTM', 'mime_type' => 'text/html', 'file_size' => 40]]);
        $h->on('GET', '#lookaside\.fbsbx\.com/.*mid=HTM#', [200, '<html><script>alert(1)</script></html>']);
        $a = $this->owner('a');
        $chat = (int) $img['chat_id'];
        $page = $a->get('/app/inbox?chat=' . $chat)->body;
        $this->assertTrue(str_contains($page, '/app/inbox/media/' . $img['id']) && str_contains($page, 'mi comprobante') && str_contains($page, 'recibo enero.pdf'), 'El chat muestra la foto y el documento');
        $r = $a->get('/app/inbox/media/' . $img['id']);
        $this->assertSame([200, 'image/png', $png], [$r->status, $r->headers['Content-Type'] ?? null, $r->body], 'Descarga la foto de Meta y la muestra');
        $this->assertTrue(str_contains((string) $this->db->value('SELECT media_path FROM whatsapp_chat_messages WHERE id = ?', [$img['id']]), 'whatsapp/' . $org . '/'), 'La guarda en el servidor');
        $calls = count($h->log);
        $a->get('/app/inbox/media/' . $img['id']);
        $this->assertSame($calls, count($h->log), 'La segunda vez no la vuelve a bajar');
        $r = $a->get('/app/inbox/media/' . $doc['id']);
        $this->assertTrue($r->status === 404 && str_contains($r->body, '30 días'), 'Explica si Meta ya no tiene el archivo');
        $r = $a->get('/app/inbox/media/' . $htm['id']);
        $this->assertTrue(($r->headers['Content-Type'] ?? '') === 'application/octet-stream' && str_starts_with($r->headers['Content-Disposition'] ?? '', 'attachment'), 'Archivos no seguros solo se descargan');
        $this->assertStatus(404, $this->owner('b')->get('/app/inbox/media/' . $img['id']), 'Otra empresa no ve los archivos');
        // Eliminar la conversación: se van los mensajes y los archivos guardados.
        $file = $this->app->basePath . '/storage/app/private/' . $this->db->value('SELECT media_path FROM whatsapp_chat_messages WHERE id = ?', [$img['id']]);
        $this->assertTrue(is_file($file), 'El archivo existe antes de borrar');
        $this->owner('b')->post('/app/inbox/' . $chat . '/delete');
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM whatsapp_chats WHERE id = ?', [$chat]), 'Otra empresa no puede borrarla');
        $this->assertTrue(str_contains($page, '/app/inbox/' . $chat . '/delete'), 'El chat ofrece eliminar la conversación');
        $a->post('/app/inbox/' . $chat . '/delete');
        $this->assertSame([0, 0], [(int) $this->db->value('SELECT COUNT(*) FROM whatsapp_chats WHERE id = ?', [$chat]),
            (int) $this->db->value('SELECT COUNT(*) FROM whatsapp_chat_messages WHERE chat_id = ?', [$chat])], 'Se borran la conversación y sus mensajes');
        $this->assertTrue(!is_file($file), 'Y los archivos guardados');
    }

    public function testInboxPushNotification(): void
    {
        $this->setupOnline();
        $org = Fixtures::$f['orgA'];
        $push = $this->app->make(\App\Domain\Notifications\PushService::class);
        $push->saveSettings($org, ['enabled' => '1', 'hour' => '8', 'days' => '3', 'expiring' => '1', 'birthdays' => '1', 'inbox' => '1']);
        $epOwner = 'https://fcm.googleapis.com/fcm/send/owner-' . bin2hex(random_bytes(6));
        $epRecep = 'https://fcm.googleapis.com/fcm/send/recep-' . bin2hex(random_bytes(6));
        $this->owner('a')->post('/app/push/subscribe', ['endpoint' => $epOwner]);
        $this->as('recep@a.test')->post('/app/push/subscribe', ['endpoint' => $epRecep]);
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM push_subscriptions WHERE organization_id = ? AND endpoint_hash IN (?, ?)',
            [$org, hash('sha256', $epOwner), hash('sha256', $epRecep)]), 'Ambos equipos con avisos');
        $h = $this->http();
        $h->on('POST', '#^https://fcm\.googleapis\.com/#', [201, []]);
        $key = $this->db->value("SELECT webhook_key FROM organization_integrations WHERE organization_id = ? AND provider = 'whatsapp'", [$org]);
        $body = ['entry' => [['changes' => [['field' => 'messages', 'value' => ['contacts' => [['wa_id' => '5219931234567', 'profile' => ['name' => 'Lau']]],
            'messages' => [['from' => '5219931234567', 'id' => 'wamid.PUSH1', 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => '¿Tienen clase de box hoy?']]]]]]]]];
        $this->hook("/webhooks/whatsapp/$key", [], $body, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($body), 'appsecret123')]);
        $this->assertTrue((bool) $h->last('#fcm\.googleapis\.com/fcm/send/owner-#'), 'Despierta el equipo del dueño al llegar un mensaje');
        $this->assertSame(null, $h->last('#fcm\.googleapis\.com/fcm/send/recep-#'), 'Recepción sin permiso de comunicaciones no recibe el aviso');
        $items = json_decode($this->hook('/push/pending', [], ['endpoint' => $epOwner], [])->body, true)['items'];
        $wa = array_values(array_filter($items, fn ($i) => str_starts_with($i['tag'], 'wa-')))[0] ?? null;
        $this->assertTrue($wa && str_contains($wa['title'], 'WhatsApp · Laura') && str_contains($wa['body'], '¿Tienen clase de box hoy?')
            && str_contains($wa['url'], '/app/inbox?chat='), 'El aviso dice quién escribió, el texto y abre la conversación');
        $push->saveSettings($org, ['enabled' => '1', 'hour' => '8', 'days' => '3', 'expiring' => '1', 'birthdays' => '1']);
        $calls = count($h->log);
        $body['entry'][0]['changes'][0]['value']['messages'][0]['id'] = 'wamid.PUSH2';
        $this->hook("/webhooks/whatsapp/$key", [], $body, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($body), 'appsecret123')]);
        $this->assertSame($calls, count($h->log), 'Si se desactiva, ya no avisa');
        $this->db->query('DELETE FROM push_subscriptions WHERE organization_id = ?', [$org]);
    }
}

/** Fase 5C y 5D: fidelización y recuperación de socios. */
final class GrowthTest extends Phase5Case
{
    protected static array $g = [];

    private function setupGrowth(): array
    {
        if (self::$g) {
            return self::$g;
        }
        $this->setup5();
        $a = $this->owner('a');
        $a->post('/app/loyalty/rules', ['enabled' => '1', 'points_per_100' => '5', 'visit_points' => '1', 'renewal_bonus' => '20', 'referral_points' => '100',
            'birthday_points' => '50', 'seniority' => '6:100', 'expiry_months' => '12']);
        $plan = $this->plan($a, 'Mensual fidelidad', 1000);
        $m = $this->member($a, 'Pedro', 'Puntos', ['phone' => '9930001111']);
        $a->post("/app/members/$m/memberships", ['membership_plan_id' => (string) $plan, 'starts_on' => today_local('America/Mexico_City')]);
        return self::$g = ['plan' => $plan, 'm' => $m];
    }

    private function points(int $m): int
    {
        return (int) $this->db->value('SELECT COALESCE(SUM(points), 0) FROM loyalty_ledger WHERE member_id = ?', [$m]);
    }

    public function testPointsAreAwardedOnceAndReversed(): void
    {
        $g = $this->setupGrowth();
        $a = $this->owner('a');
        $key = bin2hex(random_bytes(12));
        $this->pay($a, $g['m'], 1000, 'cash', [(int) $this->rec($g['m'])['id']], $key);
        $this->assertSame(50, $this->points($g['m']), '5 puntos por cada $100');
        $this->pay($a, $g['m'], 1000, 'cash', [], $key);
        $this->assertSame(50, $this->points($g['m']), 'Un pago reenviado no da puntos dos veces');
        $org = Fixtures::$f['orgA'];
        $loy = $this->app->make(\App\Domain\Loyalty\LoyaltyService::class);
        $loy->onVisit($org, $g['m'], '2026-12-21');
        $loy->onVisit($org, $g['m'], '2026-12-21');
        $this->assertSame(51, $this->points($g['m']), 'Una visita por día');
        $extra = $this->db->value('SELECT id FROM payments WHERE member_id = ? ORDER BY id DESC LIMIT 1', [$g['m']]);
        $this->pay($a, $g['m'], 200, 'cash');
        $pid = (int) $this->db->value('SELECT id FROM payments WHERE member_id = ? ORDER BY id DESC LIMIT 1', [$g['m']]);
        $this->assertTrue($pid !== (int) $extra && $this->points($g['m']) === 61, 'Un anticipo de $200 da 10 puntos');
        $a->post("/app/payments/$pid/reverse", ['reason' => 'Error de captura']);
        $this->assertSame(51, $this->points($g['m']), 'Al reversar el pago se retiran sus puntos');
        if ($this->db->value("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'loyalty_ledger_no_update'")) {
            $this->assertThrows(fn () => $this->db->query('UPDATE loyalty_ledger SET points = 999 LIMIT 1'), \PDOException::class, 'El libro de puntos no se modifica');
        }
    }

    public function testRedeemRewards(): void
    {
        $g = $this->setupGrowth();
        $a = $this->owner('a');
        $a->post('/app/loyalty/rewards', ['name' => 'Shaker de regalo', 'points_cost' => '30', 'once_per_member' => '1', 'redeem_days' => '15']);
        $a->post('/app/loyalty/rewards', ['name' => 'Mes gratis', 'points_cost' => '5000']);
        $shaker = (int) $this->db->value("SELECT id FROM rewards WHERE name = 'Shaker de regalo'");
        $big = (int) $this->db->value("SELECT id FROM rewards WHERE name = 'Mes gratis'");
        $before = $this->points($g['m']);
        $this->assertTrue($before >= 30, 'Tiene puntos suficientes');
        $a->post("/app/members/{$g['m']}/redeem", ['reward_id' => (string) $shaker]);
        $x = $this->db->one('SELECT * FROM reward_redemptions WHERE member_id = ? AND reward_id = ?', [$g['m'], $shaker]);
        $this->assertTrue($x && strlen($x['code']) === 8 && $x['status'] === 'issued', 'Canje con código de entrega');
        $this->assertSame($before - 30, $this->points($g['m']), 'Descuenta los puntos');
        $a->post("/app/members/{$g['m']}/redeem", ['reward_id' => (string) $shaker]);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM reward_redemptions WHERE member_id = ? AND reward_id = ?', [$g['m'], $shaker]), 'Recompensa de una vez: no se duplica');
        $a->post("/app/members/{$g['m']}/redeem", ['reward_id' => (string) $big]);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM reward_redemptions WHERE reward_id = ?', [$big]), 'Sin puntos suficientes no se canjea');
        $this->assertStatus(403, $this->as('recep@a.test')->post("/app/members/{$g['m']}/redeem", ['reward_id' => (string) $shaker]), 'Recepción sin permiso de fidelización');
        $a->post("/app/loyalty/redemptions/{$x['id']}", ['action' => 'cancel']);
        $this->assertSame($before, $this->points($g['m']), 'Cancelar el canje devuelve los puntos');
        $a->post("/app/loyalty/redemptions/{$x['id']}", ['action' => 'cancel']);
        $this->assertSame($before, $this->points($g['m']), 'Y solo una vez');
        $a->post("/app/members/{$g['m']}/redeem", ['reward_id' => (string) $shaker]);
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM reward_redemptions WHERE member_id = ? AND reward_id = ?', [$g['m'], $shaker]), 'Tras cancelar puede volver a canjearla');
        $this->assertTrue(str_contains($a->get("/app/members/{$g['m']}?tab=puntos")->body, 'Shaker de regalo'), 'Se ve en la pestaña Puntos');
    }

    public function testCouponInPointOfSale(): void
    {
        $p = $this->setup5();
        $this->setupGrowth();
        $a = $this->owner('a');
        $a->post('/app/loyalty/coupons', ['code' => 'bienvenida10', 'discount_type' => 'percent', 'value' => '10', 'max_uses' => '1']);
        $p['agua'] = $this->product($a, 'cupon-agua', 'Agua para cupón', 20, 8, 50);
        $recep = $this->as('recep@a.test');
        $this->sell($recep, [$p['agua'] => 5], ['coupon' => 'BIENVENIDA10']);
        $s = $this->lastSale();
        $this->assertSame(['100.00', '10.00', '90.00'], [$s['subtotal'], $s['discount'], $s['total']], 'El cupón aplica 10% (recepción puede usarlo sin permiso de descuento)');
        $this->assertTrue((bool) $s['coupon_id'] && (bool) $this->db->value('SELECT id FROM coupon_uses WHERE sale_id = ?', [$s['id']]), 'Uso registrado');
        $n = (int) $this->db->value('SELECT COUNT(*) FROM sales');
        $this->sell($recep, [$p['agua'] => 1], ['coupon' => 'BIENVENIDA10']);
        $this->assertSame($n, (int) $this->db->value('SELECT COUNT(*) FROM sales'), 'Agotado: no se vuelve a usar');
        $this->sell($a, [$p['agua'] => 1], ['coupon' => 'NOEXISTE']);
        $this->assertSame($n, (int) $this->db->value('SELECT COUNT(*) FROM sales'), 'Cupón inexistente: no vende');
    }

    public function testReferralBirthdayAndSeniority(): void
    {
        $g = $this->setupGrowth();
        $a = $this->owner('a');
        $org = Fixtures::$f['orgA'];
        $num = (int) $this->db->value('SELECT member_number FROM members WHERE id = ?', [$g['m']]);
        $new = $this->member($a, 'Nueva', 'Referida', ['birth_date' => '1995-' . substr(today_local('America/Mexico_City'), 5)]);
        $a->post("/app/members/$new/referral", ['referrer_number' => (string) $num]);
        $this->assertSame($g['m'], (int) $this->db->value('SELECT referred_by_member_id FROM members WHERE id = ?', [$new]), 'Referido registrado');
        $before = $this->points($g['m']);
        $this->pay($a, $new, 100, 'cash');
        $this->pay($a, $new, 100, 'cash');
        $this->assertSame($before + 100, $this->points($g['m']), 'Quien recomendó recibe 100 puntos, una sola vez');
        $this->db->query("UPDATE members SET status = 'active', registered_on = '2025-01-01' WHERE id = ?", [$new]);
        $loy = $this->app->make(\App\Domain\Loyalty\LoyaltyService::class);
        $loy->daily($org);
        $loy->daily($org);
        $types = array_column($this->db->all('SELECT type FROM loyalty_ledger WHERE member_id = ?', [$new]), 'type');
        $this->assertSame(1, count(array_keys($types, 'birthday')), 'Regalo de cumpleaños una vez al año');
        $this->assertSame(1, count(array_keys($types, 'seniority')), 'Reconocimiento por 6 meses de antigüedad una sola vez');
    }

    public function testRecoveryWorkflow(): void
    {
        $g = $this->setupGrowth();
        $a = $this->owner('a');
        $m = $this->member($a, 'Lucas', 'Ausente', ['phone' => '9937778888']);
        $a->post("/app/members/$m/memberships", ['membership_plan_id' => (string) $g['plan'], 'starts_on' => today_local('America/Mexico_City')]);
        $this->pay($a, $m, 1000, 'cash', [(int) $this->rec($m)['id']]);
        $ended = (new \DateTimeImmutable(today_local('America/Mexico_City')))->modify('-10 days')->format('Y-m-d');
        $this->db->query("UPDATE member_memberships SET ends_on = ?, status = 'expired' WHERE member_id = ?", [$ended, $m]);
        $this->db->query("UPDATE members SET status = 'expired' WHERE id = ?", [$m]);
        $page = $a->get('/app/recovery')->body;
        $this->assertTrue(str_contains($page, 'Lucas Ausente') && str_contains($page, 'Membresía vencida'), 'Aparece por contactar con su motivo');
        $c = array_values(array_filter($this->inOrg(Fixtures::$f['orgA'], fn () => $this->app->make(\App\Domain\Recovery\RecoveryService::class)->candidates()), fn ($x) => (int) $x['id'] === $m))[0] ?? null;
        $this->assertSame(['high', 'expired'], [$c['risk'] ?? null, $c['reason'] ?? null], 'Riesgo alto por membresía vencida');
        $a->post('/app/recovery/tasks', ['member_ids' => [(string) $m], 'assigned_to' => (string) Fixtures::$f['recepA'], 'due_days' => '1']);
        $a->post('/app/recovery/tasks', ['member_ids' => [(string) $m]]);
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM recovery_tasks WHERE member_id = ? AND status = 'open'", [$m]), 'Una sola tarea abierta por socio');
        $t = (int) $this->db->value('SELECT id FROM recovery_tasks WHERE member_id = ?', [$m]);
        $a->post("/app/recovery/tasks/$t/contact", ['channel' => 'llamada', 'result' => 'renovara', 'next_action' => 'Llamar el viernes', 'next_action_on' => today_local('America/Mexico_City')]);
        $ct = $this->db->one('SELECT * FROM recovery_contacts WHERE task_id = ?', [$t]);
        $this->assertSame(['llamada', 'renovara', 'Llamar el viernes'], [$ct['channel'], $ct['result'], $ct['next_action']], 'Contacto con medio, resultado y próxima acción');
        $this->assertTrue((int) $ct['user_id'] === Fixtures::$f['ownerA'], 'Con su responsable');
        $this->pay($a, $m, 500, 'cash');
        $this->app->make(\App\Domain\Recovery\RecoveryService::class)->autoClose(Fixtures::$f['orgA']);
        $this->assertSame(['done', 'renovo'], array_values($this->db->one('SELECT status, outcome FROM recovery_tasks WHERE id = ?', [$t])), 'Al pagar, la tarea se cierra como recuperada');
        $this->assertTrue(str_contains($a->get('/app/recovery?v=report')->body, 'Recuperados'), 'Reporte de efectividad');
        $rep = $this->inOrg(Fixtures::$f['orgA'], function () {
            $ctx = $this->app->make(\App\Domain\Tenancy\TenantContext::class);
            $ctx->set($this->db->one('SELECT * FROM organizations WHERE id = ?', [Fixtures::$f['orgA']]), [Fixtures::$f['branchA']], true, Fixtures::$f['branchA']);
            return $this->app->make(\App\Domain\Recovery\RecoveryService::class)->effectiveness(today_local('America/Mexico_City'), today_local('America/Mexico_City'));
        });
        $this->assertTrue($rep['recovered'] >= 1 && $rep['amount'] >= 500 && $rep['contacted'] >= 1, 'Cuenta contactados, recuperados e ingreso recuperado');
        $this->assertStatus(403, $this->as('instructor@a.test')->get('/app/recovery'), 'Un instructor no ve la recuperación');
    }

    public function testPagesRender(): void
    {
        $g = $this->setupGrowth();
        $a = $this->owner('a');
        foreach (['/app/loyalty', '/app/recovery', '/app/recovery?v=tasks', '/app/recovery?v=report', "/app/members/{$g['m']}?tab=puntos", '/app/pos', '/app'] as $u) {
            $this->assertStatus(200, $a->get($u), "Abre $u");
        }
        $this->assertStatus(403, $this->as('recep@a.test')->get('/app/loyalty'), 'Recepción no administra fidelización');
    }
}

final class CatalogImportTest extends Phase5Case
{
    private ?\Tests\Client $c = null;

    private function upload(string $kind, string $csv, array $extra = []): \App\Core\Response
    {
        $a = $this->c ??= $this->owner('a');
        $f = tempnam(sys_get_temp_dir(), 'cat');
        file_put_contents($f, "\xEF\xBB\xBF" . $csv);
        return $a->post('/app/catalogs/import?kind=' . $kind, $extra, ['file' => ['name' => 'c.csv', 'type' => 'text/csv', 'tmp_name' => $f, 'error' => 0, 'size' => filesize($f)]]);
    }

    public function testImportsCategoriesWithoutDuplicates(): void
    {
        $this->setup5();
        $org = Fixtures::$f['orgA'];
        $this->upload('product_categories', "Categoría\nSuplementos Import\n  suplementos   import \nBebidas Import\n\nBebidas import\n");
        $this->assertSame(2, (int) $this->db->value("SELECT COUNT(*) FROM product_categories WHERE organization_id = ? AND name LIKE '%Import'", [$org]), 'Sin duplicados por mayúsculas o espacios');
        $page = $this->c->get('/app/catalogs/import?kind=product_categories')->body;
        $this->assertTrue(str_contains($page, '2 nuevos') && str_contains($page, '2 omitidos'), 'Resumen con filas repetidas omitidas: ' . substr(strip_tags($page), (int) strpos(strip_tags($page), 'Resultado'), 300));
        $this->upload('product_categories', "Nombre\nSuplementos Import\nAccesorios Import\n");
        $page = $this->c->get('/app/catalogs/import?kind=product_categories')->body;
        $this->assertTrue(str_contains($page, '1 nuevos') && str_contains($page, '1 ya existían'), 'Las existentes no se duplican');
        $this->upload('expense_categories', "categoria\nRenta Import\nLuz Import\n");
        $this->assertSame(2, (int) $this->db->value("SELECT COUNT(*) FROM expense_categories WHERE organization_id = ? AND name LIKE '%Import'", [$org]), 'Categorías de gastos');
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM expense_categories WHERE organization_id <> ? AND name LIKE '%Import'", [$org]), 'Solo en la empresa activa');
    }

    public function testImportsSuppliersAndUpdates(): void
    {
        $this->setup5();
        $org = Fixtures::$f['orgA'];
        $this->upload('suppliers', "Proveedor,RFC,Teléfono\nProv Uno SA,PUN150312AB1,+52 993 123 4567\nProv Dos,XX,\nProv Tres,,123\nProv Cuatro,,\n");
        $one = $this->db->one("SELECT * FROM suppliers WHERE organization_id = ? AND name = 'Prov Uno SA'", [$org]);
        $this->assertSame(['PUN150312AB1', '9931234567'], [$one['rfc'], $one['phone']], 'RFC y teléfono normalizados');
        $this->assertSame(null, $this->db->value("SELECT id FROM suppliers WHERE name IN ('Prov Dos','Prov Tres')"), 'RFC o teléfono inválidos se omiten');
        $this->upload('suppliers', "proveedor,telefono\nProv Cuatro,9930000000\n");
        $this->assertSame(null, $this->db->value("SELECT phone FROM suppliers WHERE name = 'Prov Cuatro'"), 'Sin marcar «actualizar» no cambia');
        $this->upload('suppliers', "proveedor,telefono\nProv Cuatro,9930000000\nProv Uno SA,\n", ['update' => '1']);
        $this->assertSame('9930000000', $this->db->value("SELECT phone FROM suppliers WHERE name = 'Prov Cuatro'"), 'Actualiza el teléfono');
        $this->assertSame('PUN150312AB1', $this->db->value("SELECT rfc FROM suppliers WHERE name = 'Prov Uno SA'"), 'Las celdas vacías no borran');
        $tpl = $this->c->get('/app/catalogs/import/template?kind=suppliers');
        $this->assertSame(200, $tpl->status, 'Plantilla de proveedores');
        $x = tempnam(sys_get_temp_dir(), 'tpl');
        file_put_contents($x, $tpl->body);
        $this->c->post('/app/catalogs/import?kind=suppliers', [], ['file' => ['name' => 'p.xlsx', 'type' => 'application/octet-stream', 'tmp_name' => $x, 'error' => 0, 'size' => filesize($x)]]);
        $this->assertSame('DSS150312AB1', $this->db->value("SELECT rfc FROM suppliers WHERE organization_id = ? AND name = 'Distribuidora de Suplementos del Sureste'", [$org]), 'La plantilla en Excel se importa tal cual');
        $this->assertSame(404, $this->c->get('/app/catalogs/import?kind=otra')->status, 'Tipo desconocido');
    }

    public function testImportsProductsFromTheExcelTemplate(): void
    {
        $this->setup5();
        $this->c ??= $this->owner('a');
        $tpl = $this->c->get('/app/products/import/template');
        $this->assertSame(200, $tpl->status, 'Plantilla de productos');
        $x = tempnam(sys_get_temp_dir(), 'tpl');
        file_put_contents($x, $tpl->body);
        $this->c->post('/app/products/import', [], ['file' => ['name' => 'p.xlsx', 'type' => 'application/octet-stream', 'tmp_name' => $x, 'error' => 0, 'size' => filesize($x)]]);
        $org = Fixtures::$f['orgA'];
        $p = $this->db->one("SELECT p.*, c.name AS cat FROM products p LEFT JOIN product_categories c ON c.id = p.category_id WHERE p.organization_id = ? AND p.sku = 'PROT-001'", [$org]);
        $this->assertSame(['Proteína whey 2 lb', '690.00', '450.00', 'Suplementos'], [$p['name'] ?? null, $p['price'] ?? null, $p['cost'] ?? null, $p['cat'] ?? null], 'Producto creado desde la plantilla con su categoría');
        $page = $this->c->get('/app/products/import')->body;
        $this->assertTrue(str_contains($page, 'Resultado') && (bool) preg_match('/[23] nuevos/', $page), 'Resumen de la importación de productos: ' . preg_replace('/\s+/', ' ', substr(strip_tags($page), (int) strpos(strip_tags($page), 'Resultado'), 400)));
    }
}

final class OrgPurgeTest extends Phase5Case
{
    public function testPurgesOneOrganizationKeepingMembersUsersAndConfig(): void
    {
        $this->setup5();
        $a = Fixtures::$f['orgA'];
        $b = Fixtures::$f['orgB'];
        $count = fn (string $t, int $org) => (int) $this->db->value("SELECT COUNT(*) FROM `$t` WHERE organization_id = ?", [$org]);
        $this->assertTrue($count('payments', $a) > 0 && $count('member_memberships', $a) > 0, 'Hay datos que borrar');
        $keep = ['members', 'users', 'branches', 'membership_plans', 'payment_methods', 'roles'];
        $before = array_map(fn ($t) => $count($t, $a), array_combine($keep, $keep));
        $bBefore = $count('payments', $b) + $count('member_memberships', $b);
        $names = fn () => $this->db->all("SELECT trigger_name AS n, action_statement AS s FROM information_schema.triggers WHERE trigger_schema = DATABASE() ORDER BY trigger_name");
        $trigBefore = $names();
        $log = [];
        $purge = new \App\Console\OrgPurge($this->db, function (string $m) use (&$log) { $log[] = $m; });
        $purge->run($a);
        foreach (\App\Console\OrgPurge::TABLES as $t) {
            $this->assertSame(0, $count($t, $a), "Sin renglones en $t");
        }
        foreach ($keep as $t) {
            $this->assertSame($before[$t], $count($t, $a), "Se conserva $t");
        }
        $this->assertSame($bBefore, $count('payments', $b) + $count('member_memberships', $b), 'La otra empresa no se toca');
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM members WHERE organization_id = ? AND status = 'active'", [$a]), 'Ningún socio queda vigente');
        $this->assertSame($trigBefore, $names(), 'Protecciones restauradas tal cual: ' . implode(' | ', $log));
    }
}

final class SocikoMembershipsTest extends Phase5Case
{
    public function testImportsPlansAndMembershipsRespectingDates(): void
    {
        $this->setup5();
        $a = $this->owner('a');
        $org = Fixtures::$f['orgA'];
        $abel = $this->member($a, 'Abel', 'Lazo Sk');
        $emili = $this->member($a, 'Emili', 'Ramirez Sk');
        $data = [
            ['name' => 'Abel  lazo sk', 'memberships' => [['plan' => 'Semanal', 'starts_on' => '2026-12-15', 'ends_on' => '2099-12-21', 'source' => 'venta', 'sociko' => 'Semanal 15 dic — 21 dic $150']]],
            ['name' => 'Emili Ramírez Sk', 'memberships' => [
                ['plan' => 'Mensual', 'starts_on' => '2026-10-11', 'ends_on' => '2026-11-10', 'source' => 'migrado', 'sociko' => 'x'],
                ['plan' => 'Estudiante', 'starts_on' => '2026-11-11', 'ends_on' => '2099-01-10', 'source' => 'venta', 'sociko' => 'y']]],
            ['name' => 'Nadie Aqui', 'memberships' => [['plan' => 'Mensual', 'starts_on' => '2026-01-01', 'ends_on' => '2026-01-31', 'source' => 'venta', 'sociko' => 'z']]],
        ];
        $svc = new \App\Console\SocikoMemberships($this->db, fn () => null);
        $preview = $svc->run($org, $data, false);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM member_memberships WHERE member_id IN (?, ?)', [$abel, $emili]), 'La vista previa no guarda');
        $this->assertSame(3, $preview['created'], 'Vista previa cuenta 3');
        $r = $svc->run($org, $data, true);
        $this->assertSame(['Nadie Aqui'], $r['missing'], 'Reporta el socio que no existe');
        $mm = $this->db->one('SELECT * FROM member_memberships WHERE member_id = ?', [$abel]);
        $this->assertSame(['2026-12-15', '2099-12-21', 'active'], [$mm['starts_on'], $mm['ends_on'], $mm['status']], 'Respeta inicio y vigencia');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM receivables WHERE member_id IN (?, ?)', [$abel, $emili]), 'Sin cargos');
        $this->assertSame('expired', $this->db->value("SELECT status FROM member_memberships WHERE member_id = ? AND starts_on = '2026-10-11'", [$emili]), 'Historial vencido');
        $this->assertSame('active', $this->db->value('SELECT status FROM members WHERE id = ?', [$emili]), 'Socio vigente');
        $again = $svc->run($org, $data, true);
        $this->assertSame([0, 3], [$again['created'], $again['existing']], 'Idempotente');
        $this->assertSame('weekly', $this->db->value("SELECT duration_type FROM membership_plans WHERE organization_id = ? AND name = 'Semanal'", [$org]), 'Plan Semanal creado');
        $vig = $a->get('/app/members?vig=vigentes&q=Sk');
        $this->assertTrue($vig->status === 200 && str_contains($vig->body, 'Abel Lazo Sk') && str_contains($vig->body, 'Vigentes'), 'Filtro rápido Vigentes');
        $this->assertTrue(!str_contains($a->get('/app/members?vig=vencidos&q=Sk')->body, 'Abel Lazo Sk'), 'Filtro rápido Vencidos excluye vigentes');
        $this->assertSame(200, $a->get('/app/members?sort=cumple')->status, 'Orden por cumpleaños');
        $this->assertSame(200, $a->get('/app/members?sort=vence&vig=por_vencer')->status, 'Orden por vencimiento');
    }
}

final class SignupTest extends Phase5Case
{
    public function testPublicSignupReviewAndApproval(): void
    {
        $this->setup5();
        $a = $this->owner('a');
        $org = Fixtures::$f['orgA'];
        $a->post('/app/signups/settings', ['enabled' => '1']);
        $key = (string) $this->db->value('SELECT signup_key FROM organizations WHERE id = ?', [$org]);
        $this->assertSame(32, strlen($key), 'Liga generada');
        $pub = $this->client('10.30.0.9');
        $page = $pub->get("/alta/$key");
        $this->assertTrue($page->status === 200 && str_contains($page->body, 'Aviso de privacidad'), 'Formulario público');
        $ts = time() - 30;
        $sig = \App\Http\Controllers\Api\SignupController::sig($key, $ts);
        $form = ['ts' => (string) $ts, 'k' => $sig, 'first_name' => 'lucía', 'last_name' => 'MENDOZA RUIZ', 'phone' => '9931230000', 'email' => 'Lucia@Ejemplo.test',
            'health_notes' => 'Lesión de rodilla', 'how_found' => 'redes', 'whatsapp_opt_in' => '1', 'privacy' => '1', 'has_injury' => '0'];
        $this->assertSame(302, $pub->post("/alta/$key", $form)->status, 'Registro enviado');
        $s = $this->db->one("SELECT * FROM member_signups WHERE organization_id = ? AND phone = '9931230000'", [$org]);
        $this->assertSame(['Lucía', 'Mendoza Ruiz', 'lucia@ejemplo.test', 'pending'], [$s['first_name'], $s['last_name'], $s['email'], $s['status']], 'Datos normalizados');
        $pub->post("/alta/$key", $form);
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM member_signups WHERE phone = '9931230000'"), 'Reenviar no duplica');
        $pub->post("/alta/$key", ['website' => 'spam'] + $form + ['phone' => '9931239999']);
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM member_signups WHERE phone = '9931239999'"), 'Campo trampa descarta bots');
        $this->assertSame(419, $pub->post("/alta/$key", ['k' => 'mala'] + $form)->status, 'Firma inválida');
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM member_signups WHERE organization_id <> ?", [$org]), 'Solo en su empresa');
        $this->assertTrue(str_contains($a->get('/app/signups')->body, 'Mendoza Ruiz'), 'Bandeja de pre-registros');
        $branch = (int) $s['branch_id'];
        $r = $a->post('/app/signups/' . $s['id'] . '/approve', ['first_name' => 'Lucía', 'last_name' => 'Mendoza Ruiz', 'phone' => '9931230000',
            'email' => 'lucia@ejemplo.test', 'branch_id' => (string) $branch]);
        $m = $this->db->one("SELECT * FROM members WHERE organization_id = ? AND phone = '9931230000'", [$org]);
        $this->assertTrue($m && str_contains((string) $m['notes'], 'Lesión de rodilla') && str_contains((string) $m['notes'], 'Redes sociales'), 'Socio creado con notas del pre-registro');
        $this->assertSame(1, (int) $m['whatsapp_opt_in'], 'Consentimiento de WhatsApp');
        $this->assertSame('approved', $this->db->value('SELECT status FROM member_signups WHERE id = ?', [$s['id']]), 'Solicitud aprobada');
        // Duplicado: mismo teléfono
        $pub->post("/alta/$key", ['ts' => (string) $ts, 'k' => $sig] + $form + ['first_name' => 'Otra']);
        $s2 = (int) $this->db->value("SELECT id FROM member_signups WHERE status = 'pending' AND phone = '9931230000'");
        $this->assertTrue(str_contains($a->get("/app/signups/$s2")->body, 'Puede que esta persona ya sea socia'), 'Aviso de duplicado');
        $a->post("/app/signups/$s2/approve", ['first_name' => 'Otra', 'last_name' => 'Persona', 'phone' => '9931230000', 'branch_id' => (string) $branch]);
        $this->assertSame('pending', $this->db->value('SELECT status FROM member_signups WHERE id = ?', [$s2]), 'No aprueba duplicado sin confirmar');
        $a->post("/app/signups/$s2/reject", ['reason' => 'Ya es socia']);
        $this->assertSame('rejected', $this->db->value('SELECT status FROM member_signups WHERE id = ?', [$s2]), 'Rechazada');
        $a->post('/app/signups/settings', []);
        $this->assertSame(404, $pub->get("/alta/$key")->status, 'Liga desactivada');
        $this->assertSame(404, $this->owner('b')->get('/app/signups/' . $s['id'])->status, 'Otra empresa no ve la solicitud');
    }

    public function testQuestionsAndIdScanSwitch(): void
    {
        $this->setup5();
        $a = $this->owner('a');
        $org = Fixtures::$f['orgA'];
        $a->post('/app/signups/settings', ['enabled' => '1']);
        $key = (string) $this->db->value('SELECT signup_key FROM organizations WHERE id = ?', [$org]);
        $pub = $this->client('10.30.0.31');
        $page = $pub->get("/alta/$key")->body;
        $this->assertTrue(!str_contains($page, 'Tu identificación') && !str_contains($page, '¿Qué plan te interesa?'), 'Sin foto de identificación ni plan de interés');
        $this->assertTrue(str_contains($page, 'secuela que afecte tu movilidad') && str_contains($page, 'Ganar masa muscular'), 'Preguntas nuevas');
        $ts = time() - 30;
        $base = ['ts' => (string) $ts, 'k' => \App\Http\Controllers\Api\SignupController::sig($key, $ts), 'first_name' => 'Rosa', 'last_name' => 'Ruiz Q',
            'phone' => '9931240001', 'privacy' => '1'];
        $pub->post("/alta/$key", $base);
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM member_signups WHERE phone = '9931240001'"), 'La pregunta de lesión es obligatoria');
        $pub->post("/alta/$key", $base + ['has_injury' => '1']);
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM member_signups WHERE phone = '9931240001'"), 'Con Sí pide el detalle');
        $pub->post("/alta/$key", $base + ['has_injury' => '1', 'injury_notes' => 'Esguince de rodilla', 'join_reasons' => ['bajar_peso', 'invitacion', 'xx']]);
        $s = $this->db->one("SELECT * FROM member_signups WHERE phone = '9931240001'");
        $this->assertSame(['1', 'Esguince de rodilla', 'bajar_peso,invitacion'], [(string) $s['has_injury'], $s['injury_notes'], $s['join_reasons']], 'Lesión y razones guardadas');
        $this->assertTrue(str_contains($a->get('/app/signups/' . $s['id'])->body, 'Invitación de un amigo o familiar'), 'Se ven en la revisión');
        $a->post('/app/signups/' . $s['id'] . '/approve', ['first_name' => 'Rosa', 'last_name' => 'Ruiz Q', 'phone' => '9931240001', 'branch_id' => (string) $s['branch_id']]);
        $notes = (string) $this->db->value("SELECT notes FROM members WHERE phone = '9931240001'");
        $this->assertTrue(str_contains($notes, 'Razón por la que entró: Bajar de peso, Invitación de un amigo o familiar') && str_contains($notes, 'Sí — Esguince de rodilla'), 'Pasan a observaciones');
    }

    public function testDeleteSignupAndBackLink(): void
    {
        $this->setup5();
        $a = $this->owner('a');
        $org = Fixtures::$f['orgA'];
        $a->post('/app/signups/settings', ['enabled' => '1']);
        $key = (string) $this->db->value('SELECT signup_key FROM organizations WHERE id = ?', [$org]);
        $pub = $this->client('10.30.0.41');
        $ts = time() - 30;
        $pub->post("/alta/$key", ['ts' => (string) $ts, 'k' => \App\Http\Controllers\Api\SignupController::sig($key, $ts), 'first_name' => 'Borrar', 'last_name' => 'Prueba',
            'phone' => '9931250001', 'privacy' => '1', 'has_injury' => '0']);
        $id = (int) $this->db->value("SELECT id FROM member_signups WHERE phone = '9931250001'");
        $page = $a->get("/app/signups/$id")->body;
        $this->assertTrue(str_contains($page, 'Regresar a pre-registros') && str_contains($page, "/app/signups/$id/delete"), 'Regresar y eliminar en la revisión');
        Fixtures::staff($this->app, $org, Fixtures::$f['branchA'], 'recep-del@a.test', 'receptionist');
        $rec = $this->client('10.30.0.42');
        Fixtures::login($rec, $this->app, 'recep-del@a.test');
        $rec->post("/app/signups/$id/delete");
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM member_signups WHERE id = ?', [$id]), 'Sin permiso no se elimina');
        $res = $a->post("/app/signups/$id/delete");
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM member_signups WHERE id = ?', [$id]), 'Pre-registro eliminado');
        $this->assertSame('/app/signups', parse_url($res->headers['Location'], PHP_URL_PATH), 'Regresa a la lista');
        $this->assertTrue((bool) $this->db->value("SELECT 1 FROM audit_logs WHERE action = 'member_signup.deleted' AND entity_id = ?", [$id]), 'Queda en bitácora');
    }

    private function jpg(): array
    {
        $im = imagecreatetruecolor(40, 30);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 50, 50));
        $f = tempnam(sys_get_temp_dir(), 'img');
        imagejpeg($im, $f);
        return ['name' => 'foto.jpg', 'type' => 'image/jpeg', 'tmp_name' => $f, 'error' => 0, 'size' => filesize($f)];
    }

    public function testSignupWithPhotoAndIdIsReviewedAndMoved(): void
    {
        $this->setup5();
        $a = $this->owner('a');
        $org = Fixtures::$f['orgA'];
        $a->post('/app/signups/settings', ['enabled' => '1', 'id_scan' => '1']);
        $key = (string) $this->db->value('SELECT signup_key FROM organizations WHERE id = ?', [$org]);
        $pub = $this->client('10.30.0.21');
        $ts = time() - 30;
        $form = ['ts' => (string) $ts, 'k' => \App\Http\Controllers\Api\SignupController::sig($key, $ts), 'first_name' => 'Ariadna', 'last_name' => 'Perez Dagdug',
            'phone' => '9931231111', 'privacy' => '1', 'has_injury' => '0', 'id_doc_type' => 'ine', 'curp' => 'peda900315mtcrgr08',
            'ocr_fields' => json_encode(['first_name' => 'Ariadna', 'last_name' => 'Perez Dagdug', 'birth_date' => '1990-03-15', 'curp' => 'PEDA900315MTCRGR08'])];
        $page = $pub->get("/alta/$key");
        $this->assertTrue(str_contains($page->body, 'property="og:image"') && str_contains($page->body, "/alta/$key/og.png?v="), 'Etiquetas Open Graph');
        $og = $pub->get("/alta/$key/og.png");
        $this->assertSame([200, 'image/png', [1200, 630]], [$og->status, $og->headers['Content-Type'] ?? '', array_slice(getimagesizefromstring($og->body) ?: [0, 0], 0, 2)], 'Imagen para compartir 1200×630');
        $this->assertTrue(str_contains($page->body, 'Tu identificación') && str_contains((string) ($page->headers['Content-Security-Policy'] ?? ''), 'worker-src'), 'Formulario con identificación y lector');
        $bad = tempnam(sys_get_temp_dir(), 'txt');
        file_put_contents($bad, 'no soy imagen');
        $pub->post("/alta/$key", $form, ['id_doc' => ['name' => 'x.jpg', 'type' => 'image/jpeg', 'tmp_name' => $bad, 'error' => 0, 'size' => 13]]);
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM member_signups WHERE phone = '9931231111'"), 'Archivo inválido no guarda nada');
        $pub->post("/alta/$key", $form, ['photo' => $this->jpg(), 'id_doc' => $this->jpg()]);
        $s = $this->db->one("SELECT * FROM member_signups WHERE phone = '9931231111'");
        $this->assertTrue($s && $s['photo_path'] && $s['id_doc_path'] && $s['id_doc_type'] === 'ine' && $s['curp'] === 'PEDA900315MTCRGR08', 'Foto, INE y CURP guardadas');
        $this->assertTrue(str_starts_with($s['id_doc_path'], "signup-ids/$org/"), 'Guardada en carpeta privada de la empresa');
        $img = $a->get('/app/signups/' . $s['id'] . '/archivo?tipo=id');
        $this->assertSame([200, 'image/jpeg'], [$img->status, $img->headers['Content-Type'] ?? ''], 'El personal ve la identificación');
        $this->assertSame(404, $this->owner('b')->get('/app/signups/' . $s['id'] . '/archivo?tipo=id')->status, 'Otra empresa no la ve');
        $this->assertSame(302, $this->client('10.30.0.22')->get('/app/signups/' . $s['id'] . '/archivo?tipo=id')->status, 'Sin sesión no se ve');
        $this->assertTrue(str_contains($a->get('/app/signups/' . $s['id'])->body, 'Leído automáticamente'), 'Revisión muestra lo leído');
        $a->post('/app/signups/' . $s['id'] . '/approve', ['first_name' => 'Ariadna', 'last_name' => 'Pérez Dagdug', 'phone' => '9931231111', 'branch_id' => (string) $s['branch_id']]);
        $m = $this->db->one("SELECT * FROM members WHERE phone = '9931231111'");
        $this->assertSame($s['photo_path'], $m['photo_path'], 'La foto pasa al socio');
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM member_documents WHERE member_id = ? AND path = ?', [$m['id'], $s['id_doc_path']]), 'La INE queda en Documentos');
        $this->assertTrue(str_contains((string) $m['notes'], 'CURP: PEDA900315MTCRGR08'), 'CURP en observaciones');
        // Rechazo: borra archivos
        $pub->post("/alta/$key", ['phone' => '9931232222', 'curp' => ''] + $form, ['id_doc' => $this->jpg()]);
        $r = $this->db->one("SELECT * FROM member_signups WHERE phone = '9931232222'");
        $abs = $this->app->basePath . '/storage/app/private/' . $r['id_doc_path'];
        $this->assertTrue(is_file($abs), 'Archivo guardado');
        $a->post('/app/signups/' . $r['id'] . '/reject', ['reason' => 'Prueba']);
        $this->assertTrue(!is_file($abs) && $this->db->value('SELECT id_doc_path FROM member_signups WHERE id = ?', [$r['id']]) === null, 'Rechazar borra la identificación');
        $pub->post("/alta/$key", ['phone' => '9931233333', 'curp' => 'NOVALIDA'] + $form);
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM member_signups WHERE phone = '9931233333'"), 'CURP inválida se rechaza');
    }
}
