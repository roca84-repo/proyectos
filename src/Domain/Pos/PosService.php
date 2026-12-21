<?php
declare(strict_types=1);

namespace App\Domain\Pos;

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\Cash\CashService;
use App\Domain\Inventory\InventoryService;
use App\Domain\Tenancy\Sequence;
use App\Domain\Tenancy\TenantDb;

/**
 * Punto de venta. Una venta registra partidas, descuenta existencias (kardex) y entra a la caja abierta
 * en una sola transacción: si algo falla, no queda nada a medias.
 */
final class PosService
{
    public function __construct(private Database $db, private TenantDb $t, private Sequence $seq, private CashService $cash, private InventoryService $inv)
    {
    }

    private static function r(float $v): float
    {
        return round($v + 0.0, 2);
    }

    /**
     * @param list<array{product_id:int,quantity:int}> $items
     * @param array{discount?:float,discount_reason?:string,payment_method_id:int,reference?:string,received?:float,member_id?:int,customer_name?:string} $d
     * @return array{sale_id:int,duplicate:bool}
     */
    public function sell(array $items, array $d, string $idempotencyKey): array
    {
        if (!preg_match('/^[A-Za-z0-9-]{16,64}$/', $idempotencyKey)) {
            throw new HttpException(422, 'Formulario de venta inválido; vuelve a abrirlo.');
        }
        $existing = $this->t->value('SELECT id FROM sales WHERE organization_id = :org AND idempotency_key = :k', ['k' => $idempotencyKey]);
        if ($existing) {
            return ['sale_id' => (int) $existing, 'duplicate' => true];
        }
        // Agrupa por producto y ordena por id: bloqueos de existencia siempre en el mismo orden.
        $lines = [];
        foreach ($items as $it) {
            $pid = (int) ($it['product_id'] ?? 0);
            $qty = (int) ($it['quantity'] ?? 0);
            if (!$pid || $qty === 0) {
                continue;
            }
            if ($qty < 0 || $qty > 1000) {
                throw new \DomainException('Las cantidades deben ser mayores a cero.');
            }
            $lines[$pid] = ($lines[$pid] ?? 0) + $qty;
        }
        if (!$lines) {
            throw new \DomainException('Agrega al menos un producto a la venta.');
        }
        ksort($lines);
        $discount = self::r((float) ($d['discount'] ?? 0));
        if ($discount < 0) {
            throw new \DomainException('El descuento no puede ser negativo.');
        }
        $coupon = strtoupper(trim((string) ($d['coupon'] ?? '')));
        if ($coupon !== '' && $discount > 0) {
            throw new \DomainException('Usa el cupón o un descuento manual, no los dos.');
        }
        if ($discount > 0 && !can('discounts.authorize')) {
            throw new HttpException(403, 'No tienes permiso para aplicar descuentos.');
        }
        if ($discount > 0 && trim((string) ($d['discount_reason'] ?? '')) === '') {
            throw new \DomainException('Escribe el motivo del descuento.');
        }
        $method = $this->t->one('SELECT * FROM payment_methods WHERE id = :id AND organization_id = :org AND is_active = 1', ['id' => (int) $d['payment_method_id']])
            ?? throw new HttpException(422, 'Método de pago inválido.');
        $reference = trim((string) ($d['reference'] ?? '')) ?: null;
        if ($method['requires_reference'] && !$reference) {
            throw new \DomainException("El método «{$method['name']}» requiere referencia.");
        }
        $memberId = (int) ($d['member_id'] ?? 0) ?: null;
        if ($memberId) {
            $this->t->findOrFail('members', $memberId);
        }
        try {
            return $this->db->transaction(function () use ($lines, $discount, $d, $method, $reference, $memberId, $idempotencyKey, $coupon) {
                $session = $this->cash->requireOpenSession();
                $branch = (int) $session['branch_id'];
                $products = [];
                $subtotal = 0.0;
                foreach ($lines as $pid => $qty) {
                    $p = $this->t->one("SELECT * FROM products WHERE id = :id AND organization_id = :org", ['id' => $pid]) ?? throw new HttpException(422, 'Producto inválido.');
                    if ($p['status'] !== 'active') {
                        throw new \DomainException("«{$p['name']}» está inactivo y no se puede vender.");
                    }
                    $products[$pid] = $p;
                    $subtotal += $qty * (float) $p['price'];
                }
                $subtotal = self::r($subtotal);
                $cp = null;
                if ($coupon !== '') {
                    // El cupón ya está autorizado por quien lo creó: no requiere permiso de descuento.
                    $cp = app()->make(\App\Domain\Loyalty\LoyaltyService::class)->applyCoupon(tenant()->id(), $coupon, $memberId, $subtotal);
                    $discount = self::r($cp['discount']);
                    $d['discount_reason'] = 'Cupón ' . $coupon;
                }
                if ($discount > $subtotal) {
                    throw new \DomainException('El descuento no puede ser mayor que el subtotal.');
                }
                $total = self::r($subtotal - $discount);
                $received = null;
                if ($method['kind'] === 'cash' && isset($d['received']) && $d['received'] !== '' && $d['received'] !== null) {
                    $received = self::r((float) $d['received']);
                    if ($received < $total) {
                        throw new \DomainException('El efectivo recibido es menor que el total.');
                    }
                }
                $folio = $this->seq->folio(tenant()->id(), 'sale', 'V');
                $id = $this->t->insert('sales', ['branch_id' => $branch, 'folio' => $folio, 'member_id' => $memberId,
                    'customer_name' => $memberId ? null : (trim((string) ($d['customer_name'] ?? '')) ?: null),
                    'subtotal' => $subtotal, 'discount' => $discount, 'total' => $total, 'refunded' => 0, 'status' => 'completed',
                    'payment_method_id' => $method['id'], 'method_kind' => $method['kind'], 'reference' => $reference, 'received' => $received,
                    'cash_session_id' => $session['id'], 'sold_by' => auth()->id(), 'discount_authorized_by' => $discount > 0 && !$cp ? auth()->id() : null,
                    'coupon_id' => $cp['coupon_id'] ?? null,
                    'discount_reason' => $discount > 0 ? mb_substr(trim((string) $d['discount_reason']), 0, 255) : null,
                    'idempotency_key' => $idempotencyKey, 'created_at' => Database::now()]);
                foreach ($lines as $pid => $qty) {
                    $p = $products[$pid];
                    $this->t->insert('sale_items', ['sale_id' => $id, 'product_id' => $pid, 'description' => $p['name'], 'quantity' => $qty,
                        'unit_price' => $p['price'], 'unit_cost' => $p['cost'], 'total' => self::r($qty * (float) $p['price'])]);
                    $this->inv->move($pid, $branch, -$qty, 'sale', ['doc_type' => 'sale', 'doc_id' => $id, 'folio' => $folio, 'unit_cost' => (float) $p['cost']]);
                }
                if ($total > 0) {
                    $this->cash->record((int) $session['id'], 'sale', $method['kind'], $total, 'Venta ' . $folio, saleId: $id);
                }
                $loyalty = app()->make(\App\Domain\Loyalty\LoyaltyService::class);
                if ($cp) {
                    $loyalty->recordCouponUse(tenant()->id(), $cp['coupon_id'], $memberId, $id, $discount);
                }
                if ($memberId && $total > 0) {
                    $loyalty->onSale(tenant()->id(), $memberId, $id, $total);
                }
                app()->audit()->log($discount > 0 ? 'sale.created_with_discount' : 'sale.created', 'sale', $id, null,
                    ['folio' => $folio, 'total' => $total, 'discount' => $discount, 'reason' => $d['discount_reason'] ?? null, 'method' => $method['name'], 'items' => $lines]);
                return ['sale_id' => $id, 'duplicate' => false];
            });
        } catch (\PDOException $e) {
            if (str_contains($e->getMessage(), 'sale_idem_unique')) {
                return ['sale_id' => (int) $this->t->value('SELECT id FROM sales WHERE organization_id = :org AND idempotency_key = :k', ['k' => $idempotencyKey]), 'duplicate' => true];
            }
            throw $e;
        }
    }

    public function sale(int $id): array
    {
        $s = $this->t->one('SELECT s.*, pm.name AS method_name, u.name AS seller, b.name AS branch_name, cs.folio AS session_folio,
                CONCAT(m.first_name, \' \', m.last_name) AS member_name, m.member_number, a.name AS discount_by
            FROM sales s JOIN payment_methods pm ON pm.id = s.payment_method_id JOIN users u ON u.id = s.sold_by JOIN branches b ON b.id = s.branch_id
            JOIN cash_sessions cs ON cs.id = s.cash_session_id LEFT JOIN members m ON m.id = s.member_id LEFT JOIN users a ON a.id = s.discount_authorized_by
            WHERE s.id = :id AND s.organization_id = :org', ['id' => $id]) ?? throw new HttpException(404);
        $s['items'] = $this->t->all('SELECT si.*, p.sku FROM sale_items si JOIN products p ON p.id = si.product_id WHERE si.organization_id = :org AND si.sale_id = :s ORDER BY si.id', ['s' => $id]);
        $s['returns'] = $this->t->all('SELECT r.*, u.name AS user_name FROM sale_returns r JOIN users u ON u.id = r.created_by WHERE r.organization_id = :org AND r.sale_id = :s ORDER BY r.id', ['s' => $id]);
        return $s;
    }

    /** @param array{from?:string,to?:string,q?:string,branch?:int} $f */
    public function sales(array $f): array
    {
        $w = ['s.organization_id = :org', 's.created_at >= :from', 's.created_at < :to'];
        $tz = new \DateTimeZone(tenant()->organization()['timezone'] ?? 'America/Mexico_City');
        $from = (new \DateTimeImmutable(($f['from'] ?? today_local()) . ' 00:00:00', $tz))->setTimezone(new \DateTimeZone('UTC'));
        $to = (new \DateTimeImmutable(($f['to'] ?? today_local()) . ' 00:00:00', $tz))->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'));
        $p = ['from' => $from->format('Y-m-d H:i:s'), 'to' => $to->format('Y-m-d H:i:s')];
        if (!empty($f['branch'])) {
            $w[] = 's.branch_id = :b';
            $p['b'] = (int) $f['branch'];
        }
        if (!empty($f['q'])) {
            $w[] = '(s.folio = :q OR s.customer_name LIKE :ql OR CONCAT(m.first_name, \' \', m.last_name) LIKE :ql2)';
            $p['q'] = strtoupper(trim($f['q']));
            $p['ql'] = $p['ql2'] = '%' . trim($f['q']) . '%';
        }
        return $this->t->all('SELECT s.*, pm.name AS method_name, u.name AS seller, b.name AS branch_name, CONCAT(m.first_name, \' \', m.last_name) AS member_name,
                (SELECT SUM(quantity) FROM sale_items si WHERE si.organization_id = s.organization_id AND si.sale_id = s.id) AS units
            FROM sales s JOIN payment_methods pm ON pm.id = s.payment_method_id JOIN users u ON u.id = s.sold_by JOIN branches b ON b.id = s.branch_id
            LEFT JOIN members m ON m.id = s.member_id WHERE ' . implode(' AND ', $w) . ' ORDER BY s.id DESC LIMIT 500', $p);
    }

    /**
     * Devolución parcial o total. El reembolso sale de la caja abierta con el mismo método de la venta,
     * proporcional al descuento que tuvo la venta. Lo devuelto en buen estado regresa al inventario.
     * @param array<int,array{quantity:int,restock?:bool}> $lines sale_item_id => cantidad a devolver
     * @return int id de la devolución
     */
    public function returnItems(int $saleId, array $lines, string $reason): int
    {
        if (trim($reason) === '') {
            throw new \DomainException('Escribe el motivo de la devolución.');
        }
        return $this->db->transaction(function () use ($saleId, $lines, $reason) {
            $sale = $this->t->one('SELECT * FROM sales WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $saleId]) ?? throw new HttpException(404);
            tenant()->assertBranch((int) $sale['branch_id']);
            if ($sale['status'] === 'returned') {
                throw new \DomainException('Esta venta ya se devolvió completa.');
            }
            $session = $this->cash->requireOpenSession();
            if ((int) $session['branch_id'] !== (int) $sale['branch_id']) {
                throw new \DomainException('La devolución se hace en la sucursal donde se vendió.');
            }
            $items = [];
            foreach ($this->t->all('SELECT * FROM sale_items WHERE organization_id = :org AND sale_id = :s ORDER BY product_id, id FOR UPDATE', ['s' => $saleId]) as $it) {
                $items[(int) $it['id']] = $it;
            }
            $factor = (float) $sale['subtotal'] > 0 ? (float) $sale['total'] / (float) $sale['subtotal'] : 0.0;
            $todo = [];
            foreach ($lines as $itemId => $l) {
                $qty = (int) ($l['quantity'] ?? 0);
                if ($qty === 0) {
                    continue;
                }
                $it = $items[(int) $itemId] ?? throw new HttpException(422, 'Partida inválida.');
                $left = (int) $it['quantity'] - (int) $it['returned_qty'];
                if ($qty < 0 || $qty > $left) {
                    throw new \DomainException("De «{$it['description']}» solo quedan $left por devolver.");
                }
                $todo[(int) $itemId] = ['item' => $it, 'qty' => $qty, 'restock' => !empty($l['restock']), 'amount' => self::r($qty * (float) $it['unit_price'] * $factor)];
            }
            if (!$todo) {
                throw new \DomainException('Indica cuántas piezas se devuelven.');
            }
            // Si con esta devolución ya no queda nada por devolver, se reembolsa exactamente lo que falta (evita centavos sueltos).
            $remainingUnits = array_sum(array_map(fn ($it) => (int) $it['quantity'] - (int) $it['returned_qty'], $items)) - array_sum(array_column($todo, 'qty'));
            $amount = self::r(array_sum(array_column($todo, 'amount')));
            $refundable = self::r((float) $sale['total'] - (float) $sale['refunded']);
            if ($remainingUnits === 0 || $amount > $refundable) {
                $amount = $refundable;
            }
            if ($sale['method_kind'] === 'cash' && $amount > $this->cash->totals((int) $session['id'])['expected_cash']) {
                throw new \DomainException('No hay suficiente efectivo en caja para el reembolso.');
            }
            $folio = $this->seq->folio(tenant()->id(), 'sale_return', 'DV');
            $rid = $this->t->insert('sale_returns', ['sale_id' => $saleId, 'folio' => $folio, 'amount' => $amount, 'method_kind' => $sale['method_kind'],
                'reason' => mb_substr(trim($reason), 0, 255), 'cash_session_id' => $session['id'], 'created_by' => auth()->id(), 'created_at' => Database::now()]);
            foreach ($todo as $itemId => $x) {
                $this->t->insert('sale_return_items', ['sale_return_id' => $rid, 'sale_item_id' => $itemId, 'quantity' => $x['qty'], 'amount' => $x['amount'], 'restock' => $x['restock'] ? 1 : 0]);
                $this->t->update('sale_items', ['returned_qty' => (int) $x['item']['returned_qty'] + $x['qty']], ['id' => $itemId]);
                if ($x['restock']) {
                    $this->inv->move((int) $x['item']['product_id'], (int) $sale['branch_id'], $x['qty'], 'return',
                        ['doc_type' => 'sale_return', 'doc_id' => $rid, 'folio' => $folio, 'unit_cost' => (float) $x['item']['unit_cost'], 'reason' => $reason]);
                }
            }
            $refunded = self::r((float) $sale['refunded'] + $amount);
            $this->t->update('sales', ['refunded' => $refunded, 'status' => $remainingUnits === 0 ? 'returned' : 'partially_returned'], ['id' => $saleId]);
            if ($amount > 0) {
                $this->cash->record((int) $session['id'], 'sale_return', $sale['method_kind'], -$amount, "Devolución $folio de la venta {$sale['folio']}", saleId: $saleId, saleReturnId: $rid);
            }
            app()->audit()->log('sale.returned', 'sale', $saleId, ['refunded' => $sale['refunded']], ['folio' => $folio, 'amount' => $amount, 'reason' => $reason,
                'items' => array_map(fn ($x) => ['qty' => $x['qty'], 'restock' => $x['restock']], $todo)]);
            return $rid;
        });
    }
}
