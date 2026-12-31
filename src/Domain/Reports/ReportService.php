<?php
declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Tenancy\TenantDb;

/**
 * Reportes de Fase 2. Cada reporte regresa columnas, filas y totales en el mismo formato
 * para mostrarse en pantalla o exportarse.
 * Distinción clave: cobrado (dinero recibido) ≠ devengado (servicio ya prestado) ≠ anticipos (cobrado sin aplicar).
 */
final class ReportService
{
    public const REPORTS = [
        'income' => ['Ingresos cobrados', 'Pagos recibidos por día y método, menos reversos.'],
        'accrual' => ['Cobrado vs. devengado', 'Lo cobrado, lo devengado por las membresías del periodo y los anticipos.'],
        'receivables' => ['Cartera (cuentas por cobrar)', 'Saldos pendientes por antigüedad.'],
        'cashflow' => ['Flujo de efectivo', 'Entradas y salidas por día.'],
        'expenses' => ['Egresos', 'Egresos por categoría y proveedor.'],
        'cash_sessions' => ['Cortes de caja', 'Turnos de caja con diferencias.'],
        'members' => ['Padrón de socios', 'Todos los socios con su estado y vigencia.'],
        'expiring' => ['Vencimientos próximos', 'Membresías que vencen en el periodo.'],
        'renewals' => ['Renovaciones', 'Renovaciones registradas en el periodo.'],
        'profit' => ['Utilidad operativa estimada', 'Ingresos cobrados menos egresos, por mes.'],
        'attendance' => ['Asistencias', 'Entradas por día y sucursal, con socios distintos y accesos rechazados.'],
        'classes' => ['Ocupación de clases', 'Por actividad: clases, lugares, reservas, asistencias, inasistencias y ocupación.'],
        'inactivity' => ['Socios sin asistir', 'Socios con membresía vigente que no han venido en el periodo.'],
        'sales' => ['Ventas', 'Tickets del punto de venta con descuentos, devoluciones y neto, por vendedor y método.'],
        'sales_products' => ['Productos vendidos', 'Piezas e importe por producto, con costo y utilidad bruta.'],
    ];
    /** Reportes que además requieren permiso del punto de venta. */
    public const POS_REPORTS = ['sales', 'sales_products'];

    public function __construct(private TenantDb $t)
    {
    }

    /** Rango local de fechas → límites UTC para columnas TIMESTAMP. */
    private function utc(string $from, string $to): array
    {
        $tz = new \DateTimeZone(tenant()->organization()['timezone']);
        $f = (new \DateTimeImmutable($from . ' 00:00:00', $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $t = (new \DateTimeImmutable($to . ' 23:59:59', $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        return [$f, $t];
    }

    private function offset(): string
    {
        $o = (new \DateTimeImmutable('now', new \DateTimeZone(tenant()->organization()['timezone'])))->format('P');
        return $o; // para CONVERT_TZ con desfase fijo (México ya no usa horario de verano)
    }

    private function branchSql(string $col, array $f, array &$p): string
    {
        if (!empty($f['branch_id'])) {
            tenant()->assertBranch((int) $f['branch_id']);
            $p['branch'] = (int) $f['branch_id'];
            return " AND $col = :branch";
        }
        if (!tenant()->hasAllBranches()) {
            return " AND $col IN (" . (implode(',', array_map('intval', tenant()->allowedBranchIds())) ?: '0') . ')';
        }
        return '';
    }

    public function run(string $key, array $f): array
    {
        $f['from'] ??= (new \DateTimeImmutable(today_local()))->modify('first day of this month')->format('Y-m-d');
        $f['to'] ??= today_local();
        return match ($key) {
            'income' => $this->income($f),
            'accrual' => $this->accrual($f),
            'receivables' => $this->receivables($f),
            'cashflow' => $this->cashflow($f),
            'expenses' => $this->expenses($f),
            'cash_sessions' => $this->cashSessions($f),
            'members' => $this->members($f),
            'expiring' => $this->expiring($f),
            'renewals' => $this->renewals($f),
            'profit' => $this->profit($f),
            'attendance' => $this->attendance($f),
            'inactivity' => $this->inactivity($f),
            'classes' => $this->classes($f),
            'sales' => $this->sales($f),
            'sales_products' => $this->salesProducts($f),
            default => throw new \App\Core\HttpException(404),
        };
    }

    private function income(array $f): array
    {
        [$a, $b] = $this->utc($f['from'], $f['to']);
        $p = ['a' => $a, 'b' => $b, 'off' => $this->offset()];
        $br = $this->branchSql('p.branch_id', $f, $p);
        $method = !empty($f['method']) ? ' AND p.method_kind = :mk' : '';
        if ($method) {
            $p['mk'] = $f['method'];
        }
        $user = !empty($f['user_id']) ? ' AND p.received_by = :uid' : '';
        if ($user) {
            $p['uid'] = (int) $f['user_id'];
        }
        $rows = $this->t->all("SELECT DATE(CONVERT_TZ(p.paid_at, '+00:00', :off)) AS day, pm.name AS method, COUNT(*) AS n, SUM(p.amount) AS gross
            FROM payments p JOIN payment_methods pm ON pm.id = p.payment_method_id
            WHERE p.organization_id = :org AND p.paid_at BETWEEN :a AND :b $br $method $user GROUP BY day, pm.name ORDER BY day, pm.name", $p);
        $p2 = ['a' => $a, 'b' => $b, 'off' => $this->offset()];
        $br2 = $this->branchSql('p.branch_id', $f, $p2);
        $rev = [];
        foreach ($this->t->all("SELECT DATE(CONVERT_TZ(r.created_at, '+00:00', :off)) AS day, pm.name AS method, SUM(p.amount) AS total
            FROM payment_reversals r JOIN payments p ON p.id = r.payment_id JOIN payment_methods pm ON pm.id = p.payment_method_id
            WHERE r.organization_id = :org AND r.created_at BETWEEN :a AND :b $br2 GROUP BY day, pm.name", $p2) as $r) {
            $rev[$r['day'] . '|' . $r['method']] = (float) $r['total'];
        }
        $out = [];
        $tot = ['n' => 0, 'gross' => 0.0, 'rev' => 0.0];
        foreach ($rows as $r) {
            $rv = $rev[$r['day'] . '|' . $r['method']] ?? 0.0;
            unset($rev[$r['day'] . '|' . $r['method']]);
            $out[] = [local_date($r['day']), $r['method'], (int) $r['n'], money($r['gross']), money($rv), money((float) $r['gross'] - $rv)];
            $tot['n'] += (int) $r['n'];
            $tot['gross'] += (float) $r['gross'];
            $tot['rev'] += $rv;
        }
        foreach ($rev as $k => $rv) {
            [$day, $m] = explode('|', $k);
            $out[] = [local_date($day), $m, 0, money(0), money($rv), money(-$rv)];
            $tot['rev'] += $rv;
        }
        return ['columns' => ['Fecha', 'Método', 'Pagos', 'Cobrado', 'Reversos', 'Neto'], 'rows' => $out,
            'totals' => ['Total', '', $tot['n'], money($tot['gross']), money($tot['rev']), money($tot['gross'] - $tot['rev'])]];
    }

    private function netCollected(array $f): float
    {
        [$a, $b] = $this->utc($f['from'], $f['to']);
        $p = ['a' => $a, 'b' => $b];
        $br = $this->branchSql('branch_id', $f, $p);
        $gross = (float) $this->t->value("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE organization_id = :org AND paid_at BETWEEN :a AND :b $br", $p);
        $p2 = ['a' => $a, 'b' => $b];
        $br2 = $this->branchSql('p.branch_id', $f, $p2);
        $rev = (float) $this->t->value("SELECT COALESCE(SUM(p.amount), 0) FROM payment_reversals r JOIN payments p ON p.id = r.payment_id
            WHERE r.organization_id = :org AND r.created_at BETWEEN :a AND :b $br2", $p2);
        return round($gross - $rev, 2);
    }

    private function accrual(array $f): array
    {
        $p = ['from' => $f['from'], 'to' => $f['to']];
        $br = $this->branchSql('mm.branch_id', $f, $p);
        $periods = $this->t->all("SELECT pr.starts_on, pr.ends_on, r.total, p.name AS plan FROM membership_periods pr
            JOIN member_memberships mm ON mm.id = pr.member_membership_id JOIN membership_plans p ON p.id = mm.membership_plan_id
            JOIN receivables r ON r.id = pr.receivable_id
            WHERE pr.organization_id = :org AND r.status <> 'cancelled' AND pr.ends_on IS NOT NULL AND pr.starts_on <= :to AND pr.ends_on >= :from $br", $p);
        $byPlan = [];
        $from = new \DateTimeImmutable($f['from']);
        $to = new \DateTimeImmutable($f['to']);
        foreach ($periods as $r) {
            $s = new \DateTimeImmutable($r['starts_on']);
            $e = new \DateTimeImmutable($r['ends_on']);
            $days = $s->diff($e)->days + 1;
            $os = max($s, $from);
            $oe = min($e, $to);
            $overlap = $os <= $oe ? $os->diff($oe)->days + 1 : 0;
            $byPlan[$r['plan']] = ($byPlan[$r['plan']] ?? 0) + (float) $r['total'] * $overlap / max(1, $days);
        }
        $rows = [];
        $accrued = 0.0;
        foreach ($byPlan as $plan => $v) {
            $rows[] = ['Devengado · ' . $plan, money($v)];
            $accrued += $v;
        }
        $collected = $this->netCollected($f);
        $advances = (float) $this->t->value("SELECT COALESCE(SUM(amount - applied_amount), 0) FROM payments WHERE organization_id = :org AND status = 'confirmed'");
        $rows[] = ['Total devengado en el periodo', money($accrued)];
        $rows[] = ['Total cobrado (neto) en el periodo', money($collected)];
        $rows[] = ['Anticipos vigentes (cobrado sin aplicar, a hoy)', money($advances)];
        return ['columns' => ['Concepto', 'Importe'], 'rows' => $rows, 'totals' => null,
            'note' => 'Devengado = parte proporcional, por días, de cada periodo de membresía que cae dentro del rango. Los paquetes sin vencimiento no se incluyen.'];
    }

    private function receivables(array $f): array
    {
        $p = ['today' => today_local()];
        $br = $this->branchSql('r.branch_id', $f, $p);
        $rows = $this->t->all("SELECT r.folio, r.description, r.total, r.paid, r.balance, r.due_on, DATEDIFF(:today, r.due_on) AS age,
                m.member_number, CONCAT(m.first_name, ' ', m.last_name) AS member
            FROM receivables r JOIN members m ON m.id = r.member_id
            WHERE r.organization_id = :org AND r.status IN ('pending','partial') $br ORDER BY r.due_on", $p);
        $buckets = ['Al corriente' => 0, '1–30 días' => 0, '31–60 días' => 0, '61–90 días' => 0, 'Más de 90 días' => 0];
        $out = [];
        foreach ($rows as $r) {
            $age = (int) $r['age'];
            $bucket = $age <= 0 ? 'Al corriente' : ($age <= 30 ? '1–30 días' : ($age <= 60 ? '31–60 días' : ($age <= 90 ? '61–90 días' : 'Más de 90 días')));
            $buckets[$bucket] += (float) $r['balance'];
            $out[] = [$r['folio'], '#' . $r['member_number'] . ' ' . $r['member'], $r['description'], local_date($r['due_on']), $bucket, money($r['total']), money($r['paid']), money($r['balance'])];
        }
        return ['columns' => ['Folio', 'Socio', 'Concepto', 'Vence', 'Antigüedad', 'Total', 'Pagado', 'Saldo'], 'rows' => $out,
            'totals' => ['', '', '', '', 'Total', '', '', money(array_sum($buckets))],
            'summary' => array_map(fn ($k, $v) => [$k, money($v)], array_keys($buckets), $buckets)];
    }

    private function cashflow(array $f): array
    {
        [$a, $b] = $this->utc($f['from'], $f['to']);
        $p = ['a' => $a, 'b' => $b, 'off' => $this->offset()];
        $br = $this->branchSql('cs.branch_id', $f, $p);
        $rows = $this->t->all("SELECT DATE(CONVERT_TZ(cm.created_at, '+00:00', :off)) AS day,
                SUM(CASE WHEN cm.amount > 0 AND cm.type <> 'opening' THEN cm.amount ELSE 0 END) AS ins,
                SUM(CASE WHEN cm.amount < 0 THEN -cm.amount ELSE 0 END) AS outs,
                SUM(CASE WHEN cm.method_kind = 'cash' AND cm.type <> 'opening' THEN cm.amount ELSE 0 END) AS cash_net
            FROM cash_movements cm JOIN cash_sessions cs ON cs.id = cm.cash_session_id
            WHERE cm.organization_id = :org AND cm.created_at BETWEEN :a AND :b $br GROUP BY day ORDER BY day", $p);
        $t = ['in' => 0, 'out' => 0, 'cash' => 0];
        $out = [];
        foreach ($rows as $r) {
            $out[] = [local_date($r['day']), money($r['ins']), money($r['outs']), money((float) $r['ins'] - (float) $r['outs']), money($r['cash_net'])];
            $t['in'] += (float) $r['ins'];
            $t['out'] += (float) $r['outs'];
            $t['cash'] += (float) $r['cash_net'];
        }
        return ['columns' => ['Fecha', 'Entradas', 'Salidas', 'Neto', 'Neto en efectivo'], 'rows' => $out,
            'totals' => ['Total', money($t['in']), money($t['out']), money($t['in'] - $t['out']), money($t['cash'])],
            'note' => 'Incluye cobros, reversos, entradas, retiros y egresos pagados desde caja. No incluye fondos iniciales.'];
    }

    private function expenses(array $f): array
    {
        $p = ['from' => $f['from'], 'to' => $f['to']];
        $br = $this->branchSql('e.branch_id', $f, $p);
        $rows = $this->t->all("SELECT e.expense_date, c.name AS category, s.name AS supplier, e.concept, e.method_kind, e.amount, e.status, u.name AS user_name
            FROM expenses e JOIN expense_categories c ON c.id = e.expense_category_id LEFT JOIN suppliers s ON s.id = e.supplier_id JOIN users u ON u.id = e.created_by
            WHERE e.organization_id = :org AND e.expense_date BETWEEN :from AND :to $br ORDER BY e.expense_date", $p);
        $total = 0.0;
        $out = [];
        foreach ($rows as $r) {
            $out[] = [local_date($r['expense_date']), $r['category'], $r['supplier'] ?? '—', $r['concept'], \App\Domain\Cash\CashService::KINDS[$r['method_kind']] ?? $r['method_kind'],
                $r['user_name'], $r['status'] === 'cancelled' ? 'Cancelado' : 'Activo', money($r['amount'])];
            if ($r['status'] === 'active') {
                $total += (float) $r['amount'];
            }
        }
        return ['columns' => ['Fecha', 'Categoría', 'Proveedor', 'Concepto', 'Método', 'Registró', 'Estado', 'Importe'], 'rows' => $out,
            'totals' => ['', '', '', '', '', '', 'Total activo', money($total)]];
    }

    private function sales(array $f): array
    {
        [$a, $b] = $this->utc($f['from'], $f['to']);
        $p = ['a' => $a, 'b' => $b];
        $w = $this->branchSql('s.branch_id', $f, $p);
        if (!empty($f['method'])) {
            $w .= ' AND s.method_kind = :mk';
            $p['mk'] = $f['method'];
        }
        if (!empty($f['user_id'])) {
            $w .= ' AND s.sold_by = :uid';
            $p['uid'] = (int) $f['user_id'];
        }
        $rows = $this->t->all("SELECT s.folio, s.created_at, s.customer_name, s.subtotal, s.discount, s.total, s.refunded, s.status, b.name AS branch_name, pm.name AS method_name,
                u.name AS seller, CONCAT(m.first_name, ' ', m.last_name) AS member_name,
                (SELECT SUM(quantity) FROM sale_items si WHERE si.organization_id = s.organization_id AND si.sale_id = s.id) AS units
            FROM sales s JOIN branches b ON b.id = s.branch_id JOIN payment_methods pm ON pm.id = s.payment_method_id JOIN users u ON u.id = s.sold_by
            LEFT JOIN members m ON m.id = s.member_id
            WHERE s.organization_id = :org AND s.created_at BETWEEN :a AND :b $w ORDER BY s.created_at", $p);
        $t = ['units' => 0, 'sub' => 0.0, 'disc' => 0.0, 'total' => 0.0, 'ref' => 0.0];
        $out = [];
        foreach ($rows as $r) {
            $net = (float) $r['total'] - (float) $r['refunded'];
            $out[] = [$r['folio'], local_dt($r['created_at']), $r['branch_name'], $r['member_name'] ?: ($r['customer_name'] ?: 'Público en general'), (int) $r['units'],
                money($r['subtotal']), money($r['discount']), money($r['total']), money($r['refunded']), money($net), $r['method_name'], $r['seller'], label('sale_status', $r['status'])];
            $t['units'] += (int) $r['units'];
            $t['sub'] += (float) $r['subtotal'];
            $t['disc'] += (float) $r['discount'];
            $t['total'] += (float) $r['total'];
            $t['ref'] += (float) $r['refunded'];
        }
        $n = count($rows);
        $net = $t['total'] - $t['ref'];
        return ['columns' => ['Folio', 'Fecha', 'Sucursal', 'Cliente', 'Piezas', 'Subtotal', 'Descuento', 'Total', 'Devuelto', 'Neto', 'Método', 'Vendió', 'Estado'],
            'rows' => $out, 'totals' => ['Total', '', '', '', $t['units'], money($t['sub']), money($t['disc']), money($t['total']), money($t['ref']), money($net), '', '', ''],
            'summary' => [['Ventas', (string) $n], ['Vendido', money($t['total'])], ['Devoluciones', money($t['ref'])], ['Neto', money($net)],
                ['Ticket promedio', money($n ? $net / $n : 0)]]];
    }

    private function salesProducts(array $f): array
    {
        [$a, $b] = $this->utc($f['from'], $f['to']);
        $p = ['a' => $a, 'b' => $b];
        $w = $this->branchSql('s.branch_id', $f, $p);
        if (!empty($f['user_id'])) {
            $w .= ' AND s.sold_by = :uid';
            $p['uid'] = (int) $f['user_id'];
        }
        $rows = $this->t->all("SELECT pr.name, pr.sku, SUM(si.quantity) AS sold, SUM(si.returned_qty) AS returned,
                SUM((si.quantity - si.returned_qty) * si.unit_price) AS amount, SUM((si.quantity - si.returned_qty) * si.unit_cost) AS cost
            FROM sale_items si JOIN sales s ON s.organization_id = si.organization_id AND s.id = si.sale_id JOIN products pr ON pr.id = si.product_id
            WHERE si.organization_id = :org AND s.created_at BETWEEN :a AND :b $w
            GROUP BY si.product_id, pr.name, pr.sku ORDER BY amount DESC, pr.name", $p);
        $t = ['sold' => 0, 'ret' => 0, 'amount' => 0.0, 'cost' => 0.0];
        $out = [];
        foreach ($rows as $r) {
            $netQty = (int) $r['sold'] - (int) $r['returned'];
            $out[] = [$r['name'], $r['sku'] ?: '—', (int) $r['sold'], (int) $r['returned'], $netQty, money($r['amount']), money($r['cost']), money((float) $r['amount'] - (float) $r['cost'])];
            $t['sold'] += (int) $r['sold'];
            $t['ret'] += (int) $r['returned'];
            $t['amount'] += (float) $r['amount'];
            $t['cost'] += (float) $r['cost'];
        }
        return ['columns' => ['Producto', 'SKU', 'Vendidas', 'Devueltas', 'Netas', 'Venta neta', 'Costo', 'Utilidad bruta'], 'rows' => $out,
            'totals' => ['Total', '', $t['sold'], $t['ret'], $t['sold'] - $t['ret'], money($t['amount']), money($t['cost']), money($t['amount'] - $t['cost'])],
            'summary' => [['Productos distintos', (string) count($rows)], ['Piezas netas', (string) ($t['sold'] - $t['ret'])], ['Venta neta', money($t['amount'])],
                ['Utilidad bruta', money($t['amount'] - $t['cost'])]],
            'note' => 'Importes por producto antes de los descuentos aplicados al ticket completo.'];
    }

    private function cashSessions(array $f): array
    {
        $rows = app()->make(\App\Domain\Cash\CashService::class)->sessions($f);
        $out = [];
        foreach ($rows as $s) {
            $out[] = [$s['folio'], $s['branch_name'], $s['register_name'], $s['opened_by_name'], local_dt($s['opened_at']), local_dt($s['closed_at']),
                $s['status'] === 'open' ? 'Abierta' : 'Cerrada', $s['expected_cash'] !== null ? money($s['expected_cash']) : '—',
                $s['counted_cash'] !== null ? money($s['counted_cash']) : '—', $s['difference'] !== null ? money($s['difference']) : '—'];
        }
        return ['columns' => ['Folio', 'Sucursal', 'Caja', 'Abrió', 'Apertura', 'Cierre', 'Estado', 'Efectivo esperado', 'Contado', 'Diferencia'], 'rows' => $out, 'totals' => null];
    }

    private function members(array $f): array
    {
        $p = [];
        $br = $this->branchSql('m.branch_id', $f, $p);
        $st = '';
        if (!empty($f['status'])) {
            $st = ' AND m.status = :st';
            $p['st'] = $f['status'];
        }
        $rows = $this->t->all("SELECT m.*, b.name AS branch_name,
                (SELECT MAX(x.ends_on) FROM member_memberships x WHERE x.member_id = m.id AND x.status IN ('active','frozen')) AS ends_on,
                (SELECT COALESCE(SUM(r.balance), 0) FROM receivables r WHERE r.member_id = m.id AND r.status IN ('pending','partial')) AS balance
            FROM members m JOIN branches b ON b.id = m.branch_id WHERE m.organization_id = :org $br $st ORDER BY m.member_number", $p);
        return ['columns' => ['Número', 'Nombre', 'Teléfono', 'Correo', 'Sucursal', 'Estado', 'Vigencia', 'Saldo', 'Alta'],
            'rows' => array_map(fn ($m) => [$m['member_number'], $m['first_name'] . ' ' . $m['last_name'], $m['phone'], $m['email'], $m['branch_name'],
                label('member_status', $m['status']), local_date($m['ends_on']), money($m['balance']), local_date($m['registered_on'])], $rows),
            'totals' => ['', count($rows) . ' socios', '', '', '', '', '', '', '']];
    }

    private function expiring(array $f): array
    {
        $p = ['from' => $f['from'], 'to' => $f['to']];
        $br = $this->branchSql('mm.branch_id', $f, $p);
        $rows = $this->t->all("SELECT mm.ends_on, p.name AS plan, m.member_number, CONCAT(m.first_name, ' ', m.last_name) AS member, m.phone, m.whatsapp
            FROM member_memberships mm JOIN members m ON m.id = mm.member_id JOIN membership_plans p ON p.id = mm.membership_plan_id
            WHERE mm.organization_id = :org AND mm.status = 'active' AND mm.ends_on BETWEEN :from AND :to $br ORDER BY mm.ends_on", $p);
        return ['columns' => ['Vence', 'Socio', 'Plan', 'Teléfono', 'WhatsApp'],
            'rows' => array_map(fn ($r) => [local_date($r['ends_on']), '#' . $r['member_number'] . ' ' . $r['member'], $r['plan'], $r['phone'], $r['whatsapp']], $rows),
            'totals' => null];
    }

    private function renewals(array $f): array
    {
        [$a, $b] = $this->utc($f['from'], $f['to']);
        $p = ['a' => $a, 'b' => $b];
        $br = $this->branchSql('mm.branch_id', $f, $p);
        $rows = $this->t->all("SELECT pr.created_at, pr.type, pr.starts_on, pr.ends_on, pr.price, p.name AS plan, m.member_number,
                CONCAT(m.first_name, ' ', m.last_name) AS member, r.status AS pay_status
            FROM membership_periods pr JOIN member_memberships mm ON mm.id = pr.member_membership_id JOIN members m ON m.id = mm.member_id
            JOIN membership_plans p ON p.id = mm.membership_plan_id LEFT JOIN receivables r ON r.id = pr.receivable_id
            WHERE pr.organization_id = :org AND pr.type IN ('renewal','early_renewal') AND pr.created_at BETWEEN :a AND :b $br ORDER BY pr.created_at", $p);
        return ['columns' => ['Fecha', 'Socio', 'Plan', 'Tipo', 'Nueva vigencia', 'Precio', 'Pago'],
            'rows' => array_map(fn ($r) => [local_dt($r['created_at']), '#' . $r['member_number'] . ' ' . $r['member'], $r['plan'],
                $r['type'] === 'early_renewal' ? 'Anticipada' : 'Normal', local_date($r['starts_on']) . ' – ' . local_date($r['ends_on']), money($r['price']),
                label('receivable_status', $r['pay_status'])], $rows),
            'totals' => ['', count($rows) . ' renovaciones', '', '', '', '', '']];
    }

    private function profit(array $f): array
    {
        $out = [];
        $start = (new \DateTimeImmutable($f['from']))->modify('first day of this month');
        $end = new \DateTimeImmutable($f['to']);
        $tc = $te = 0.0;
        for ($m = $start; $m <= $end; $m = $m->modify('+1 month')) {
            $from = max($m->format('Y-m-d'), $f['from']);
            $to = min($m->modify('last day of this month')->format('Y-m-d'), $f['to']);
            $collected = $this->netCollected(['from' => $from, 'to' => $to] + $f);
            $p = ['from' => $from, 'to' => $to];
            $br = $this->branchSql('branch_id', $f, $p);
            $exp = (float) $this->t->value("SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE organization_id = :org AND status = 'active' AND expense_date BETWEEN :from AND :to $br", $p);
            $out[] = [$m->format('m/Y'), money($collected), money($exp), money($collected - $exp)];
            $tc += $collected;
            $te += $exp;
        }
        return ['columns' => ['Mes', 'Ingresos cobrados', 'Egresos', 'Utilidad estimada'], 'rows' => $out,
            'totals' => ['Total', money($tc), money($te), money($tc - $te)],
            'note' => 'Estimación operativa sobre flujo cobrado; no sustituye la contabilidad fiscal.'];
    }

    /** Indicadores del dashboard del gimnasio. */
    private function attendance(array $f): array
    {
        [$a, $b] = $this->utc($f['from'], $f['to']);
        $p = ['a' => $a, 'b' => $b, 'off' => $this->offset()];
        $br = $this->branchSql('e.branch_id', $f, $p);
        $rows = $this->t->all("SELECT DATE(CONVERT_TZ(e.created_at, '+00:00', :off)) AS day, b.name AS branch,
                SUM(e.result IN ('granted','authorized')) AS entries, COUNT(DISTINCT CASE WHEN e.result IN ('granted','authorized') THEN e.member_id END) AS members,
                SUM(e.result = 'authorized') AS manual, SUM(e.result IN ('denied','review')) AS rejected
            FROM access_events e JOIN branches b ON b.id = e.branch_id
            WHERE e.organization_id = :org AND e.created_at BETWEEN :a AND :b $br GROUP BY day, b.name ORDER BY day, b.name", $p);
        $t = ['entries' => 0, 'manual' => 0, 'rejected' => 0];
        foreach ($rows as $r) {
            foreach ($t as $k => $_) {
                $t[$k] += (int) $r[$k];
            }
        }
        return ['columns' => ['Día', 'Sucursal', 'Entradas', 'Socios distintos', 'Autorizadas manualmente', 'Rechazos / revisión'],
            'rows' => array_map(fn ($r) => [local_date($r['day']), $r['branch'], (int) $r['entries'], (int) $r['members'], (int) $r['manual'], (int) $r['rejected']], $rows),
            'totals' => ['Total', '', $t['entries'], '', $t['manual'], $t['rejected']]];
    }

    private function classes(array $f): array
    {
        [$a, $b] = $this->utc($f['from'], $f['to']);
        $p = ['a' => $a, 'b' => $b];
        $br = $this->branchSql('s.branch_id', $f, $p);
        $rows = $this->t->all("SELECT a.name AS activity, COUNT(DISTINCT s.id) AS sessions, SUM(s.capacity) AS seats,
                (SELECT COUNT(*) FROM class_bookings k JOIN class_sessions x ON x.id = k.session_id WHERE x.activity_id = a.id AND x.organization_id = :org2 AND x.status = 'scheduled'
                    AND x.starts_at BETWEEN :a2 AND :b2 AND k.status IN ('booked','attended','no_show')) AS booked,
                (SELECT COUNT(*) FROM class_bookings k JOIN class_sessions x ON x.id = k.session_id WHERE x.activity_id = a.id AND x.organization_id = :org3 AND x.status = 'scheduled'
                    AND x.starts_at BETWEEN :a3 AND :b3 AND k.status = 'attended') AS attended,
                (SELECT COUNT(*) FROM class_bookings k JOIN class_sessions x ON x.id = k.session_id WHERE x.activity_id = a.id AND x.organization_id = :org4 AND x.status = 'scheduled'
                    AND x.starts_at BETWEEN :a4 AND :b4 AND k.status = 'no_show') AS no_show
            FROM class_sessions s JOIN activities a ON a.id = s.activity_id
            WHERE s.organization_id = :org AND s.status = 'scheduled' AND s.starts_at BETWEEN :a AND :b $br GROUP BY a.id, a.name ORDER BY a.name",
            $p + ['org2' => tenant()->id(), 'org3' => tenant()->id(), 'org4' => tenant()->id(), 'a2' => $a, 'b2' => $b, 'a3' => $a, 'b3' => $b, 'a4' => $a, 'b4' => $b]);
        $t = ['sessions' => 0, 'seats' => 0, 'booked' => 0, 'attended' => 0, 'no_show' => 0];
        $out = [];
        foreach ($rows as $r) {
            foreach ($t as $k => $_) {
                $t[$k] += (int) $r[$k];
            }
            $out[] = [$r['activity'], (int) $r['sessions'], (int) $r['seats'], (int) $r['booked'], (int) $r['attended'], (int) $r['no_show'],
                $r['seats'] ? round($r['booked'] / $r['seats'] * 100) . '%' : '—'];
        }
        return ['columns' => ['Actividad', 'Clases', 'Lugares', 'Reservas', 'Asistencias', 'Inasistencias', 'Ocupación'], 'rows' => $out,
            'totals' => ['Total', $t['sessions'], $t['seats'], $t['booked'], $t['attended'], $t['no_show'], $t['seats'] ? round($t['booked'] / $t['seats'] * 100) . '%' : '—']];
    }

    /** Clases de hoy para el dashboard. */
    public function classesToday(?int $branchId): array
    {
        [$a, $b] = $this->utc(today_local(), today_local());
        $p = ['a' => $a, 'b' => $b];
        $br = $this->branchSql('s.branch_id', $branchId ? ['branch_id' => $branchId] : [], $p);
        $r = $this->t->one("SELECT COUNT(*) AS sessions, COALESCE(SUM(s.capacity), 0) AS seats, COALESCE(SUM(s.booked_count), 0) AS booked
            FROM class_sessions s WHERE s.organization_id = :org AND s.status = 'scheduled' AND s.starts_at BETWEEN :a AND :b $br", $p);
        return ['sessions' => (int) $r['sessions'], 'seats' => (int) $r['seats'], 'booked' => (int) $r['booked']];
    }

    private function inactivity(array $f): array
    {
        [$a] = $this->utc($f['from'], $f['to']);
        $p = ['a' => $a, 'today' => today_local()];
        $br = $this->branchSql('m.branch_id', $f, $p);
        $rows = $this->t->all("SELECT m.member_number, CONCAT(m.first_name, ' ', m.last_name) AS member, m.phone, m.whatsapp, b.name AS branch,
                (SELECT MAX(e.created_at) FROM access_events e WHERE e.member_id = m.id AND e.result IN ('granted','authorized')) AS last_visit,
                (SELECT MAX(x.ends_on) FROM member_memberships x WHERE x.member_id = m.id AND x.status = 'active') AS ends_on
            FROM members m JOIN branches b ON b.id = m.branch_id
            WHERE m.organization_id = :org AND m.status = 'active' $br
              AND EXISTS (SELECT 1 FROM member_memberships x WHERE x.member_id = m.id AND x.status = 'active' AND x.ends_on >= :today)
              AND NOT EXISTS (SELECT 1 FROM access_events e WHERE e.member_id = m.id AND e.result IN ('granted','authorized') AND e.created_at >= :a)
            ORDER BY last_visit IS NOT NULL, last_visit, m.member_number", $p);
        return ['columns' => ['Socio', 'Sucursal', 'Última asistencia', 'Vigente hasta', 'Teléfono', 'WhatsApp'],
            'rows' => array_map(fn ($r) => ['#' . $r['member_number'] . ' ' . $r['member'], $r['branch'], $r['last_visit'] ? local_dt($r['last_visit']) : 'Nunca',
                local_date($r['ends_on']), $r['phone'], $r['whatsapp']], $rows),
            'totals' => [count($rows) . ' socios', '', '', '', '', '']];
    }

    /** Asistencias para el dashboard. */
    public function attendanceDashboard(?int $branchId): array
    {
        $today = today_local();
        $f = $branchId ? ['branch_id' => $branchId] : [];
        $from = (new \DateTimeImmutable($today))->modify('-13 days')->format('Y-m-d');
        [$a, $b] = $this->utc($from, $today);
        $p = ['a' => $a, 'b' => $b, 'off' => $this->offset()];
        $br = $this->branchSql('e.branch_id', $f, $p);
        $byDay = [];
        foreach ($this->t->all("SELECT DATE(CONVERT_TZ(e.created_at, '+00:00', :off)) AS day, COUNT(*) AS n FROM access_events e
            WHERE e.organization_id = :org AND e.result IN ('granted','authorized') AND e.created_at BETWEEN :a AND :b $br GROUP BY day", $p) as $r) {
            $byDay[$r['day']] = (int) $r['n'];
        }
        $days = [];
        for ($d = new \DateTimeImmutable($from); $d->format('Y-m-d') <= $today; $d = $d->modify('+1 day')) {
            $days[] = ['label' => $d->format('d/m'), 'value' => $byDay[$d->format('Y-m-d')] ?? 0];
        }
        [$ta, $tb] = $this->utc($today, $today);
        $pT = ['a' => $ta, 'b' => $tb];
        $brT = $this->branchSql('e.branch_id', $f, $pT);
        $todayRow = $this->t->one("SELECT SUM(e.result IN ('granted','authorized')) AS entries, COUNT(DISTINCT CASE WHEN e.result IN ('granted','authorized') THEN e.member_id END) AS members,
            SUM(e.result IN ('denied','review')) AS rejected FROM access_events e WHERE e.organization_id = :org AND e.created_at BETWEEN :a AND :b $brT", $pT);
        [$ia] = $this->utc((new \DateTimeImmutable($today))->modify('-14 days')->format('Y-m-d'), $today);
        $pI = ['a' => $ia, 'today' => $today];
        $brI = $this->branchSql('m.branch_id', $f, $pI);
        $inactive = (int) $this->t->value("SELECT COUNT(*) FROM members m WHERE m.organization_id = :org AND m.status = 'active' $brI
            AND EXISTS (SELECT 1 FROM member_memberships x WHERE x.member_id = m.id AND x.status = 'active' AND x.ends_on >= :today)
            AND NOT EXISTS (SELECT 1 FROM access_events e WHERE e.member_id = m.id AND e.result IN ('granted','authorized') AND e.created_at >= :a)", $pI);
        return ['today' => (int) ($todayRow['entries'] ?? 0), 'today_members' => (int) ($todayRow['members'] ?? 0),
            'today_rejected' => (int) ($todayRow['rejected'] ?? 0), 'inactive_14' => $inactive, 'by_day' => $days];
    }

    public function dashboard(?int $branchId): array
    {
        $today = today_local();
        $monthStart = (new \DateTimeImmutable($today))->modify('first day of this month')->format('Y-m-d');
        $f = $branchId ? ['branch_id' => $branchId] : [];
        $p = [];
        $brM = $this->branchSql('m.branch_id', $f, $p);
        $count = fn (string $where, array $extra = []) => (int) $this->t->value("SELECT COUNT(*) FROM members m WHERE m.organization_id = :org $brM AND $where", $p + $extra);
        $soon = (new \DateTimeImmutable($today))->modify('+7 days')->format('Y-m-d');
        $pR = ['today' => $today];
        $brR = $this->branchSql('r.branch_id', $f, $pR);
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $m = (new \DateTimeImmutable($monthStart))->modify("-$i months");
            $months[] = ['label' => $m->format('m/Y'), 'value' => $this->netCollected(['from' => $m->format('Y-m-d'), 'to' => $m->modify('last day of this month')->format('Y-m-d')] + $f)];
        }
        [$ta, $tb] = $this->utc($today, $today);
        $pT = ['a' => $ta, 'b' => $tb];
        $brT = $this->branchSql('p.branch_id', $f, $pT);
        $paymentsToday = (int) $this->t->value("SELECT COUNT(*) FROM payments p WHERE p.organization_id = :org AND p.status = 'confirmed' AND p.paid_at BETWEEN :a AND :b $brT", $pT);
        [$a, $b] = $this->utc($monthStart, $today);
        $pM = ['a' => $a, 'b' => $b];
        $brP = $this->branchSql('p.branch_id', $f, $pM);
        $pD = [];
        $brD = $this->branchSql('mm.branch_id', $f, $pD);
        return [
            'active' => $count("m.status = 'active'"),
            'new_month' => $count('m.registered_on >= :ms', ['ms' => $monthStart]),
            'expired' => $count("m.status = 'expired'"),
            'expiring' => $count("EXISTS (SELECT 1 FROM member_memberships x WHERE x.member_id = m.id AND x.status = 'active' AND x.ends_on BETWEEN :t AND :s)", ['t' => $today, 's' => $soon]),
            'income_today' => $this->netCollected(['from' => $today, 'to' => $today] + $f),
            'income_month' => $this->netCollected(['from' => $monthStart, 'to' => $today] + $f),
            'payments_today' => $paymentsToday,
            'overdue' => (float) $this->t->value("SELECT COALESCE(SUM(r.balance), 0) FROM receivables r WHERE r.organization_id = :org AND r.status IN ('pending','partial') AND r.due_on < :today $brR", $pR),
            'income_by_month' => $months,
            'by_method' => $this->t->all("SELECT pm.name, SUM(p.amount) AS total FROM payments p JOIN payment_methods pm ON pm.id = p.payment_method_id
                WHERE p.organization_id = :org AND p.status = 'confirmed' AND p.paid_at BETWEEN :a AND :b $brP GROUP BY pm.name ORDER BY total DESC", $pM),
            'by_plan' => $this->t->all("SELECT p.name, COUNT(*) AS total FROM member_memberships mm JOIN membership_plans p ON p.id = mm.membership_plan_id
                WHERE mm.organization_id = :org AND mm.status IN ('active','frozen') $brD GROUP BY p.name ORDER BY total DESC", $pD),
        ];
    }
}
