<?php
declare(strict_types=1);

namespace App\Http\Controllers\Gym;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Billing\BillingService;
use App\Domain\Billing\Receipt;
use App\Domain\Cash\CashService;
use App\Domain\Members\MemberService;
use App\Domain\Memberships\MembershipService;
use App\Domain\Reports\ReportService;

final class PaymentController extends GymController
{
    private function b(): BillingService
    {
        return $this->service(BillingService::class);
    }

    /** Pantalla de cobro: rápida y con pocos pasos. */
    public function create(Request $r): Response
    {
        $memberId = (int) $r->input('member_id');
        $member = $memberId ? $this->service(MemberService::class)->find($memberId) : null;
        $found = [];
        if (!$member && ($q = trim((string) $r->input('q'))) !== '') {
            $found = $this->service(MemberService::class)->search(['q' => $q], 1, 10)['rows'];
        }
        $sale = $member && can('memberships.create') ? $this->saleDefaults($memberId) : null;
        return view('gym/payments/create', [
            'member' => $member, 'found' => $found, 'q' => (string) $r->input('q'), 'sale' => $sale,
            'receivables' => $member ? $this->b()->openReceivables($memberId) : [],
            'balance' => $member ? $this->b()->memberBalance($memberId) : null,
            'preselect' => (int) $r->input('receivable_id'),
            'methods' => $this->b()->methods(),
            'session' => $this->service(CashService::class)->openSession(),
            'idempotency' => bin2hex(random_bytes(16)),
        ]);
    }

    /**
     * Planes activos y sugerencias para vender membresía desde Cobrar: el plan de su última membresía
     * y como inicio el día siguiente a su vencimiento (si sigue vigente) o hoy.
     */
    private function saleDefaults(int $memberId): array
    {
        $plans = array_values(array_filter($this->service(MembershipService::class)->plans(true), fn ($p) => $p['status'] === 'active'));
        $last = $this->t()->one("SELECT membership_plan_id, ends_on, status FROM member_memberships WHERE member_id = :m AND organization_id = :org
            AND status IN ('active','frozen','expired') ORDER BY COALESCE(ends_on, '9999-12-31') DESC, id DESC LIMIT 1", ['m' => $memberId]);
        $today = today_local();
        $start = $last && $last['ends_on'] && $last['ends_on'] >= $today && $last['status'] !== 'expired'
            ? (new \DateTimeImmutable($last['ends_on']))->modify('+1 day')->format('Y-m-d') : $today;
        $planIds = array_map(fn ($p) => (int) $p['id'], $plans);
        return ['plans' => $plans, 'plan_id' => $last && in_array((int) $last['membership_plan_id'], $planIds, true) ? (int) $last['membership_plan_id'] : null,
            'starts_on' => $start, 'current_end' => $last['ends_on'] ?? null, 'current_status' => $last['status'] ?? null];
    }

    public function store(Request $r): Response
    {
        $d = $this->validate($r, ['member_id' => 'required|int', 'amount' => 'required|numeric|min:0.01|max:999999',
            'payment_method_id' => 'required|int', 'reference' => 'nullable|max:100', 'receivable_ids' => 'nullable|array',
            'idempotency_key' => 'required|regex:/^[A-Za-z0-9-]{16,64}$/', 'notes' => 'nullable|max:255',
            'sell' => 'nullable|in:1', 'membership_plan_id' => 'nullable|int', 'starts_on' => 'nullable|date',
            'discount' => 'nullable|numeric|min:0', 'discount_reason' => 'nullable|max:255']);
        $ids = array_map('intval', (array) $d['receivable_ids']);
        if (empty($d['sell'])) {
            $res = $this->b()->pay($d['member_id'], (float) $d['amount'], $d['payment_method_id'], $d['reference'], $ids, $d['idempotency_key'], $d['notes']);
        } else {
            // Venta de membresía y cobro en un solo paso: si el pago falla, la venta también se deshace.
            if (!can('memberships.create')) {
                throw new HttpException(403, 'No tienes permiso para vender membresías.');
            }
            $err = [];
            if (!$d['membership_plan_id']) {
                $err['membership_plan_id'] = 'Elige el plan.';
            }
            if (!$d['starts_on']) {
                $err['starts_on'] = 'Indica la fecha de inicio.';
            }
            if ((float) $d['discount'] > 0 && !$d['discount_reason']) {
                $err['discount_reason'] = 'Indica el motivo del descuento.';
            }
            if ($err) {
                throw new \App\Core\ValidationException($err, $r->all());
            }
            $dup = $this->t()->value('SELECT id FROM payments WHERE organization_id = :org AND idempotency_key = :k', ['k' => $d['idempotency_key']]);
            try {
                $res = $dup ? ['payment_id' => (int) $dup, 'duplicate' => true] : db()->transaction(function () use ($d, $ids) {
                $sale = $this->service(MembershipService::class)->sell($d['member_id'], $d['membership_plan_id'], $d['starts_on'], (float) $d['discount'], $d['discount_reason']);
                $ids[] = (int) $sale['receivable_id'];
                $paid = $this->b()->pay($d['member_id'], (float) $d['amount'], $d['payment_method_id'], $d['reference'], $ids, $d['idempotency_key'], $d['notes']);
                if ($paid['duplicate']) {
                    // Otro envío simultáneo ya registró este cobro: se deshace esta venta repetida.
                    throw new DuplicateSale($paid);
                }
                return $paid;
            });
            } catch (DuplicateSale $e) {
                $res = $e->res;
            }
        }
        flash($res['duplicate'] ? 'warning' : 'success', $res['duplicate'] ? 'Este pago ya estaba registrado; no se cobró dos veces.'
            : (empty($d['sell']) ? 'Pago registrado.' : 'Membresía vendida y pago registrado.'));
        return redirect('/app/payments/' . $res['payment_id']);
    }

    public function index(Request $r): Response
    {
        $sql = "SELECT p.*, pm.name AS method_name, CONCAT(m.first_name, ' ', m.last_name) AS member_name, m.member_number, u.name AS user_name
                FROM payments p JOIN payment_methods pm ON pm.id = p.payment_method_id JOIN members m ON m.id = p.member_id JOIN users u ON u.id = p.received_by
                WHERE p.organization_id = :org";
        $prm = [];
        if (!tenant()->hasAllBranches()) {
            $sql .= ' AND p.branch_id IN (' . (implode(',', array_map('intval', tenant()->allowedBranchIds())) ?: '0') . ')';
        }
        foreach (['status' => 'p.status', 'method_kind' => 'p.method_kind'] as $k => $col) {
            if ($v = $r->input($k)) {
                $sql .= " AND $col = :$k";
                $prm[$k] = $v;
            }
        }
        if ($v = $r->input('q')) {
            $sql .= " AND (p.folio = :folio OR CONCAT(m.first_name, ' ', m.last_name) LIKE :q)";
            $prm['folio'] = $v;
            $prm['q'] = '%' . $v . '%';
        }
        $page = max(1, (int) $r->input('page', 1));
        $rows = $this->t()->all($sql . ' ORDER BY p.id DESC LIMIT 51 OFFSET ' . (($page - 1) * 50), $prm);
        return view('gym/payments/index', ['payments' => array_slice($rows, 0, 50), 'hasMore' => count($rows) > 50, 'page' => $page]);
    }

    public function show(Request $r, int $id): Response
    {
        return view('gym/payments/show', ['p' => $this->b()->payment($id), 'session' => $this->service(CashService::class)->openSession()]);
    }

    /** Recibo dentro de la aplicación (en el celular instalado como app no hay botón para regresar de un PDF). */
    public function receiptView(Request $r, int $id): Response
    {
        $p = $this->b()->payment($id);
        $org = db()->one('SELECT * FROM organizations WHERE id = ?', [tenant()->id()]);
        return view('gym/payments/receipt', ['p' => $p, 'org' => $org]);
    }

    public function receipt(Request $r, int $id): Response
    {
        $p = $this->b()->payment($id);
        $org = db()->one('SELECT * FROM organizations WHERE id = ?', [tenant()->id()]);
        return new Response(Receipt::render($p, $org), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="recibo-' . $p['folio'] . '.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    public function reverse(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['reason' => 'required|min:5|max:255']);
        $this->b()->reverse($id, $d['reason']);
        flash('success', 'Pago reversado. Las cuentas recuperaron su saldo y la salida quedó en la caja.');
        return redirect("/app/payments/$id");
    }

    public function applyCredit(Request $r, int $memberId): Response
    {
        $n = $this->b()->applyCredit($memberId);
        flash($n > 0 ? 'success' : 'warning', $n > 0 ? 'Se aplicaron ' . money($n) . ' de saldo a favor.' : 'No había saldo a favor o cuentas pendientes.');
        return redirect("/app/members/$memberId?tab=cuentas");
    }
}

/** @internal Señal para deshacer una venta cuando el cobro resultó repetido. */
final class DuplicateSale extends \RuntimeException
{
    public function __construct(public readonly array $res)
    {
        parent::__construct('duplicate');
    }
}

final class ReceivableController extends GymController
{
    public function index(Request $r): Response
    {
        $rep = $this->service(ReportService::class)->run('receivables', ['branch_id' => $r->input('branch_id')]);
        return view('gym/receivables/index', ['rep' => $rep, 'branches' => $this->staff()->branches()]);
    }

    public function charge(Request $r, int $memberId): Response
    {
        $this->service(MemberService::class)->find($memberId);
        $d = $this->validate($r, ['description' => 'required|max:200', 'amount' => 'required|numeric|min:0.01|max:999999',
            'discount' => 'nullable|numeric|min:0', 'discount_reason' => 'nullable|max:255']);
        $this->service(BillingService::class)->createReceivable($memberId, 'other', $d['description'], (float) $d['amount'], (float) $d['discount'], $d['discount_reason']);
        flash('success', 'Cargo agregado a la cuenta del socio.');
        return redirect("/app/members/$memberId?tab=cuentas");
    }

    public function cancel(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['reason' => 'required|max:255']);
        $rec = $this->t()->findOrFail('receivables', $id);
        $this->service(BillingService::class)->cancelReceivable($id, $d['reason']);
        flash('success', 'Cargo cancelado.');
        return redirect("/app/members/{$rec['member_id']}?tab=cuentas");
    }
}

final class CashController extends GymController
{
    private function c(): CashService
    {
        return $this->service(CashService::class);
    }

    public function index(Request $r): Response
    {
        $open = $this->c()->openSession();
        return view('gym/cash/index', [
            'open' => $open ? $this->c()->session((int) $open['id']) : null,
            'registers' => $this->c()->registers(tenant()->branchId()),
            'sessions' => $this->c()->sessions(['branch_id' => tenant()->branchId()]),
        ]);
    }

    public function open(Request $r): Response
    {
        $d = $this->validate($r, ['cash_register_id' => 'required|int', 'opening_amount' => 'required|numeric|min:0|max:999999']);
        $this->c()->open($d['cash_register_id'], (float) $d['opening_amount']);
        flash('success', 'Caja abierta.');
        return redirect('/app/cash');
    }

    public function movement(Request $r): Response
    {
        $d = $this->validate($r, ['type' => 'required|in:income,withdrawal', 'amount' => 'required|numeric|min:0.01|max:999999', 'description' => 'required|max:255']);
        $this->c()->manualMovement($d['type'], (float) $d['amount'], $d['description']);
        flash('success', $d['type'] === 'income' ? 'Entrada registrada.' : 'Retiro registrado.');
        return redirect('/app/cash');
    }

    public function count(Request $r): Response
    {
        $d = $this->validate($r, ['counted' => 'required|numeric|min:0|max:9999999', 'notes' => 'nullable|max:255']);
        $res = $this->c()->count((float) $d['counted'], $d['notes']);
        flash($res['difference'] == 0.0 ? 'success' : 'warning', 'Arqueo registrado. Esperado ' . money($res['expected']) . ', diferencia ' . money($res['difference']) . '.');
        return redirect('/app/cash');
    }

    public function close(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['counted' => 'required|numeric|min:0|max:9999999', 'notes' => 'nullable|max:500']);
        $res = $this->c()->close($id, (float) $d['counted'], $d['notes']);
        flash($res['difference'] == 0.0 ? 'success' : 'warning', 'Corte cerrado. Diferencia en efectivo: ' . money($res['difference']) . '.');
        return redirect("/app/cash/sessions/$id");
    }

    public function show(Request $r, int $id): Response
    {
        $s = $this->c()->session($id);
        tenant()->assertBranch((int) $s['branch_id']);
        return view('gym/cash/show', ['s' => $s]);
    }
}

final class ExpenseController extends GymController
{
    public function index(Request $r): Response
    {
        $from = $r->input('from') ?: (new \DateTimeImmutable(today_local()))->modify('first day of this month')->format('Y-m-d');
        $to = $r->input('to') ?: today_local();
        $rows = $this->t()->all('SELECT e.*, c.name AS category, s.name AS supplier, u.name AS user_name, b.name AS branch_name FROM expenses e
            JOIN expense_categories c ON c.id = e.expense_category_id LEFT JOIN suppliers s ON s.id = e.supplier_id JOIN users u ON u.id = e.created_by
            JOIN branches b ON b.id = e.branch_id WHERE e.organization_id = :org AND e.expense_date BETWEEN :f AND :t ORDER BY e.expense_date DESC, e.id DESC',
            ['f' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : today_local(), 't' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? $to : today_local()]);
        return view('gym/expenses/index', ['rows' => $rows, 'from' => $from, 'to' => $to,
            'categories' => $this->t()->all('SELECT * FROM expense_categories WHERE organization_id = :org ORDER BY name'),
            'suppliers' => $this->t()->all('SELECT * FROM suppliers WHERE organization_id = :org ORDER BY name'),
            'session' => $this->service(CashService::class)->openSession()]);
    }

    public function store(Request $r): Response
    {
        $d = $this->validate($r, ['expense_category_id' => 'required|int', 'supplier_id' => 'nullable|int', 'concept' => 'required|max:200',
            'amount' => 'required|numeric|min:0.01|max:9999999', 'expense_date' => 'required|date', 'method_kind' => 'required|in:cash,transfer,card,terminal,other',
            'from_cash' => 'nullable|in:1']);
        if ($d['expense_date'] > today_local()) {
            throw new \App\Core\ValidationException(['expense_date' => 'La fecha no puede ser futura.'], $r->all());
        }
        $this->service(CashService::class)->createExpense($d, $r->files['receipt'] ?? null);
        flash('success', 'Egreso registrado.');
        return redirect('/app/expenses');
    }

    public function cancel(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['reason' => 'required|max:255']);
        $this->service(CashService::class)->cancelExpense($id, $d['reason']);
        flash('success', 'Egreso cancelado.');
        return redirect('/app/expenses');
    }

    public function receipt(Request $r, int $id): Response
    {
        $e = $this->t()->findOrFail('expenses', $id);
        $file = $e['receipt_path'] ? app()->basePath . '/storage/app/private/' . $e['receipt_path'] : null;
        if (!$file || !is_file($file)) {
            throw new HttpException(404);
        }
        return new Response((string) file_get_contents($file), 200, ['Content-Type' => (new \finfo(FILEINFO_MIME_TYPE))->file($file), 'Cache-Control' => 'private']);
    }

    public function catalog(Request $r): Response
    {
        $d = $this->validate($r, ['kind' => 'required|in:category,supplier', 'name' => 'required|max:150', 'rfc' => 'nullable|rfc', 'phone' => 'nullable|phone']);
        $table = $d['kind'] === 'category' ? 'expense_categories' : 'suppliers';
        if ($this->t()->value("SELECT id FROM $table WHERE organization_id = :org AND name = :n", ['n' => $d['name']])) {
            throw new \DomainException('Ya existe con ese nombre.');
        }
        $this->t()->insert($table, $d['kind'] === 'category' ? ['name' => $d['name']] : ['name' => $d['name'], 'rfc' => $d['rfc'], 'phone' => $d['phone']]);
        flash('success', $d['kind'] === 'category' ? 'Categoría agregada.' : 'Proveedor agregado.');
        return redirect('/app/expenses');
    }
}

final class ReportController extends GymController
{
    public function index(Request $r): Response
    {
        $reports = ReportService::REPORTS;
        if (!can('pos.view')) {
            $reports = array_diff_key($reports, array_flip(ReportService::POS_REPORTS));
        }
        return view('gym/reports/index', ['reports' => $reports]);
    }

    public function show(Request $r): Response
    {
        return $this->render($r, (string) $r->input('r'), false);
    }

    public function export(Request $r): Response
    {
        return $this->render($r, (string) $r->input('r'), true);
    }

    private function render(Request $r, string $key, bool $export): Response
    {
        if (!isset(ReportService::REPORTS[$key])) {
            throw new HttpException(404);
        }
        if (in_array($key, ReportService::POS_REPORTS, true) && !can('pos.view')) {
            throw new HttpException(403);
        }
        $f = [];
        foreach (['from', 'to'] as $k) {
            $v = (string) $r->input($k);
            if ($v !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                $f[$k] = $v;
            }
        }
        foreach (['branch_id', 'user_id'] as $k) {
            if ($v = (int) $r->input($k)) {
                $f[$k] = $v;
            }
        }
        if (($m = $r->input('method')) && isset(CashService::KINDS[$m])) {
            $f['method'] = $m;
        }
        if (($s = $r->input('status')) && array_key_exists($s, app()->config('labels.member_status'))) {
            $f['status'] = $s;
        }
        $rep = $this->service(ReportService::class)->run($key, $f);
        if ($export) {
            if (!can('reports.export')) {
                throw new HttpException(403);
            }
            app()->audit()->log('report.exported', null, null, null, ['report' => $key] + $f);
            return $this->sheet($key . '-' . today_local() . '.xlsx', $rep['columns'], array_merge($rep['rows'], $rep['totals'] ? [$rep['totals']] : []));
        }
        return view('gym/reports/show', ['key' => $key, 'meta' => ReportService::REPORTS[$key], 'rep' => $rep, 'f' => $f + [
            'from' => (new \DateTimeImmutable(today_local()))->modify('first day of this month')->format('Y-m-d'), 'to' => today_local()],
            'branches' => $this->staff()->branches(), 'users' => $this->t()->all("SELECT id, name FROM users WHERE organization_id = :org ORDER BY name")]);
    }
}
