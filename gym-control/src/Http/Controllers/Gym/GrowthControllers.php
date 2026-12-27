<?php
declare(strict_types=1);

namespace App\Http\Controllers\Gym;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Loyalty\LoyaltyService;
use App\Domain\Messaging\MessageService;
use App\Domain\Payments\OnlinePaymentService;
use App\Domain\Recovery\RecoveryService;

/** Fidelización: reglas, recompensas, cupones y canjes. */
final class LoyaltyController extends GymController
{
    private function l(): LoyaltyService
    {
        return $this->service(LoyaltyService::class);
    }

    public function index(Request $r): Response
    {
        $org = tenant()->id();
        $top = $this->t()->all('SELECT m.id, m.member_number, m.first_name, m.last_name, SUM(l.points) AS points FROM loyalty_ledger l JOIN members m ON m.id = l.member_id
            WHERE l.organization_id = :org GROUP BY m.id, m.member_number, m.first_name, m.last_name HAVING points > 0 ORDER BY points DESC LIMIT 10');
        return view('gym/loyalty/index', ['rules' => $this->l()->rules($org), 'rewards' => $this->l()->rewards($org), 'coupons' => $this->l()->coupons($org),
            'redemptions' => $this->l()->redemptions($org), 'top' => $top,
            'issued' => (int) $this->t()->value('SELECT COALESCE(SUM(points), 0) FROM loyalty_ledger WHERE organization_id = :org AND points > 0'),
            'outstanding' => (int) $this->t()->value('SELECT COALESCE(SUM(points), 0) FROM loyalty_ledger WHERE organization_id = :org')]);
    }

    public function rules(Request $r): Response
    {
        $this->l()->saveRules(tenant()->id(), $r->all());
        flash('success', 'Reglas de fidelización guardadas.');
        return redirect('/app/loyalty');
    }

    public function reward(Request $r): Response
    {
        $d = $this->validate($r, ['id' => 'nullable|int', 'name' => 'required|max:120', 'description' => 'nullable|max:500', 'points_cost' => 'required|int|min:1|max:10000000',
            'stock' => 'nullable|int|min:0|max:1000000', 'once_per_member' => 'nullable|in:1', 'valid_until' => 'nullable|date', 'redeem_days' => 'nullable|int|min:1|max:365',
            'status' => 'nullable|in:active,inactive']);
        $this->l()->saveReward(tenant()->id(), (int) $d['id'] ?: null, $d);
        flash('success', 'Recompensa guardada.');
        return redirect('/app/loyalty#recompensas');
    }

    public function coupon(Request $r): Response
    {
        $d = $this->validate($r, ['code' => 'required|max:30', 'description' => 'nullable|max:255', 'discount_type' => 'required|in:amount,percent',
            'value' => 'required|numeric|min:0.01|max:999999', 'max_uses' => 'nullable|int|min:1|max:1000000', 'per_member' => 'nullable|int|min:1|max:100',
            'valid_from' => 'nullable|date', 'valid_until' => 'nullable|date']);
        $this->l()->saveCoupon(tenant()->id(), $d);
        flash('success', 'Cupón creado. Se aplica en el punto de venta con su código.');
        return redirect('/app/loyalty#cupones');
    }

    public function toggleCoupon(Request $r, int $id): Response
    {
        $this->l()->toggleCoupon(tenant()->id(), $id);
        return redirect('/app/loyalty#cupones');
    }

    public function redeem(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['reward_id' => 'required|int']);
        $this->t()->findOrFail('members', $id);
        $res = $this->l()->redeem(tenant()->id(), $id, (int) $d['reward_id']);
        flash('success', "Canje registrado. Código de entrega: {$res['code']}.");
        return redirect("/app/members/$id?tab=puntos");
    }

    public function closeRedemption(Request $r, int $id): Response
    {
        $use = $r->input('action') === 'use';
        $this->l()->closeRedemption(tenant()->id(), $id, $use);
        flash('success', $use ? 'Recompensa entregada.' : 'Canje cancelado; los puntos regresaron al socio.');
        return back('/app/loyalty');
    }

    public function adjust(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['points' => 'required|int|min:-1000000|max:1000000', 'note' => 'required|max:255']);
        $this->l()->adjust(tenant()->id(), $id, (int) $d['points'], $d['note']);
        flash('success', 'Puntos ajustados.');
        return redirect("/app/members/$id?tab=puntos");
    }

    public function referral(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['referrer_number' => 'required|int|min:1']);
        $m = $this->t()->findOrFail('members', $id);
        $ref = $this->t()->one('SELECT id FROM members WHERE organization_id = :org AND member_number = :n', ['n' => (int) $d['referrer_number']])
            ?? throw new \DomainException('No existe un socio con ese número.');
        if ((int) $ref['id'] === $id) {
            throw new \DomainException('Un socio no puede recomendarse a sí mismo.');
        }
        if ($m['referred_by_member_id']) {
            throw new \DomainException('Este socio ya tiene registrado quién lo recomendó.');
        }
        if ((int) $this->t()->value("SELECT COUNT(*) FROM payments WHERE organization_id = :org AND member_id = :m AND status = 'confirmed'", ['m' => $id]) > 0) {
            throw new \DomainException('El referido se registra antes de su primer pago.');
        }
        $this->t()->update('members', ['referred_by_member_id' => $ref['id']], ['id' => $id]);
        app()->audit()->log('member.referred', 'member', $id, null, ['referred_by' => $ref['id']]);
        flash('success', 'Referido registrado: quien lo recomendó recibe sus puntos con el primer pago.');
        return redirect("/app/members/$id?tab=puntos");
    }
}

/** Recuperación de socios: por contactar, tareas y efectividad. */
final class RecoveryController extends GymController
{
    private function rs(): RecoveryService
    {
        return $this->service(RecoveryService::class);
    }

    public function index(Request $r): Response
    {
        $view = in_array($r->input('v'), ['tasks', 'report'], true) ? $r->input('v') : 'candidates';
        $data = ['view' => $view, 'users' => $this->t()->all("SELECT id, name FROM users WHERE organization_id = :org AND status = 'active' ORDER BY name")];
        if ($view === 'candidates') {
            $f = ['risk' => $r->input('risk'), 'reason' => $r->input('reason'), 'branch' => tenant()->hasAllBranches() ? (int) $r->input('branch') : (int) tenant()->branchId()];
            $data += ['rows' => $this->rs()->candidates($f), 'f' => $f];
            if ($r->input('export') && can('recovery.export')) {
                return $this->sheet('recuperacion_' . today_local() . '.xlsx', ['Número', 'Socio', 'Teléfono', 'Riesgo', 'Motivo', 'Vence', 'Días sin venir', 'Visitas 30 días', 'Saldo vencido'],
                    array_map(fn ($x) => [$x['member_number'], $x['first_name'] . ' ' . $x['last_name'], $x['whatsapp'] ?: $x['phone'], RecoveryService::RISK[$x['risk']],
                        RecoveryService::REASONS[$x['reason']], local_date($x['ends_on']), $x['days_absent'] ?? 'Nunca', (int) $x['visits30'], (float) $x['overdue']], $data['rows']));
            }
        } elseif ($view === 'tasks') {
            $data += ['rows' => $this->rs()->tasks(['status' => $r->input('status', 'open'), 'mine' => $r->input('mine')]), 'status' => $r->input('status', 'open'), 'mine' => (bool) $r->input('mine'),
                'waEnabled' => $this->service(\App\Domain\Integrations\IntegrationService::class)->enabled(tenant()->id(), 'whatsapp')];
        } else {
            $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('from')) ? $r->input('from') : (new \DateTimeImmutable(today_local()))->modify('first day of this month')->format('Y-m-d');
            $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('to')) ? $r->input('to') : today_local();
            $data += ['rep' => $this->rs()->effectiveness($from, $to), 'from' => $from, 'to' => $to];
        }
        return view('gym/recovery/index', $data);
    }

    public function create(Request $r): Response
    {
        $d = $this->validate($r, ['member_ids' => 'required|array', 'assigned_to' => 'nullable|int', 'due_days' => 'nullable|int|min:0|max:30']);
        $n = $this->rs()->createTasks((array) $d['member_ids'], (int) $d['assigned_to'] ?: null, (int) ($d['due_days'] ?? 2));
        flash('success', "$n tarea(s) de seguimiento creada(s).");
        return redirect('/app/recovery?v=tasks');
    }

    public function contact(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['channel' => 'required|in:' . implode(',', array_keys(RecoveryService::CHANNELS)),
            'result' => 'required|in:' . implode(',', array_keys(RecoveryService::RESULTS)), 'notes' => 'nullable|max:500', 'next_action' => 'nullable|max:255', 'next_action_on' => 'nullable|date']);
        $this->rs()->logContact($id, $d);
        flash('success', 'Contacto registrado.');
        return redirect('/app/recovery?v=tasks');
    }

    public function close(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['status' => 'required|in:done,discarded', 'outcome' => 'nullable|max:20']);
        $this->rs()->close($id, $d['status'], $d['outcome'] ?: ($d['status'] === 'discarded' ? 'descartada' : 'cerrada'));
        flash('success', 'Tarea cerrada.');
        return redirect('/app/recovery?v=tasks');
    }

    /** Envía por WhatsApp la plantilla de recuperación con la liga de pago (si WhatsApp está activo y el socio aceptó). */
    public function sendWhatsApp(Request $r, int $id): Response
    {
        $t = $this->t()->findOrFail('recovery_tasks', $id);
        tenant()->assertBranch((int) $t['branch_id']);
        $m = $this->t()->findOrFail('members', (int) $t['member_id']);
        $token = $this->service(OnlinePaymentService::class)->linkFor(tenant()->id(), (int) $m['id'], 'recuperacion');
        $msg = $this->service(MessageService::class)->enqueue(tenant()->id(), (int) $m['id'], 'recovery',
            ['vars' => [$m['first_name'], tenant()->organization()['name']], 'button' => $token, 'dedupe' => "recovery:$id", 'related' => ['recovery_task', $id]]);
        if (!$msg) {
            throw new \DomainException('No se pudo enviar: revisa que WhatsApp y la plantilla de recuperación estén activos, que el socio aceptó mensajes, o que no se le haya enviado ya.');
        }
        $this->rs()->logContact($id, ['channel' => 'whatsapp', 'result' => 'contactado', 'notes' => 'Mensaje automático de recuperación con liga de pago']);
        flash('success', 'Mensaje de recuperación en cola de envío.');
        return redirect('/app/recovery?v=tasks');
    }
}
