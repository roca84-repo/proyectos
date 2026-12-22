<?php
declare(strict_types=1);

namespace App\Http\Controllers\Gym;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Billing\BillingService;
use App\Domain\Cash\CashService;
use App\Domain\Inventory\InventoryService;
use App\Domain\Pos\PosService;

/** Punto de venta: vender, ventas del día, ticket y devoluciones. */
final class PosController extends GymController
{
    private function pos(): PosService
    {
        return $this->service(PosService::class);
    }

    private function inv(): InventoryService
    {
        return $this->service(InventoryService::class);
    }

    public function index(Request $r): Response
    {
        $branch = tenant()->branchId();
        $products = $branch ? $this->inv()->products($branch) : [];
        return view('gym/pos/sell', [
            'products' => array_map(fn ($p) => ['id' => (int) $p['id'], 'name' => $p['name'], 'sku' => $p['sku'], 'barcode' => $p['barcode'],
                'price' => (float) $p['price'], 'stock' => (int) $p['stock'], 'track' => (bool) $p['track_stock'], 'category' => $p['category']], $products),
            'methods' => $this->service(BillingService::class)->methods(), 'session' => $this->service(CashService::class)->openSession(),
            'idempotency' => bin2hex(random_bytes(16)), 'allowNegative' => InventoryService::allowNegative(), 'branch' => $branch,
        ]);
    }

    public function store(Request $r): Response
    {
        $d = $this->validate($r, ['items' => 'required|array', 'payment_method_id' => 'required|int', 'reference' => 'nullable|max:100',
            'discount' => 'nullable|numeric|min:0|max:9999999', 'discount_reason' => 'nullable|max:255', 'received' => 'nullable|numeric|min:0|max:9999999',
            'member_number' => 'nullable|int|min:1', 'customer_name' => 'nullable|max:150', 'coupon' => 'nullable|max:30', 'idempotency_key' => 'required|regex:/^[A-Za-z0-9-]{16,64}$/']);
        $memberId = null;
        if (!empty($d['member_number'])) {
            $memberId = (int) $this->t()->value('SELECT id FROM members WHERE organization_id = :org AND member_number = :n', ['n' => (int) $d['member_number']]);
            if (!$memberId) {
                throw new \App\Core\ValidationException(['member_number' => 'No existe un socio con ese número.'], $r->all());
            }
        }
        $items = array_map(fn ($it) => ['product_id' => (int) ($it['product_id'] ?? 0), 'quantity' => (int) ($it['quantity'] ?? 0)], array_values(array_filter((array) $d['items'], 'is_array')));
        $res = $this->pos()->sell($items, ['payment_method_id' => $d['payment_method_id'], 'reference' => $d['reference'], 'discount' => $d['discount'] ?? 0,
            'discount_reason' => $d['discount_reason'], 'received' => $d['received'], 'member_id' => $memberId, 'customer_name' => $d['customer_name'], 'coupon' => $d['coupon']], $d['idempotency_key']);
        if (!$res['duplicate']) {
            flash('success', 'Venta registrada.');
        }
        return redirect("/app/pos/sales/{$res['sale_id']}?nueva=1");
    }

    public function sales(Request $r): Response
    {
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('from')) ? $r->input('from') : today_local();
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('to')) ? $r->input('to') : today_local();
        $branch = (int) $r->input('branch') ?: null;
        if ($branch) {
            tenant()->assertBranch($branch);
        } elseif (!tenant()->hasAllBranches()) {
            $branch = tenant()->branchId();
        }
        $rows = $this->pos()->sales(['from' => $from, 'to' => $to, 'q' => trim((string) $r->input('q')), 'branch' => $branch]);
        if ($r->input('export') && can('pos.view') && can('reports.export')) {
            return $this->sheet("ventas_$from.xlsx", ['Folio', 'Fecha', 'Sucursal', 'Cliente', 'Piezas', 'Subtotal', 'Descuento', 'Total', 'Devuelto', 'Método', 'Vendió', 'Estado'],
                array_map(fn ($s) => [$s['folio'], local_dt($s['created_at']), $s['branch_name'], $s['member_name'] ?: ($s['customer_name'] ?: 'Público en general'),
                    (int) $s['units'], (float) $s['subtotal'], (float) $s['discount'], (float) $s['total'], (float) $s['refunded'], $s['method_name'], $s['seller'],
                    label('sale_status', $s['status'])], $rows));
        }
        return view('gym/pos/sales', ['rows' => $rows, 'from' => $from, 'to' => $to, 'q' => $r->input('q'), 'branch' => $branch, 'branches' => $this->allowedBranches()]);
    }

    public function show(Request $r, int $id): Response
    {
        $s = $this->pos()->sale($id);
        tenant()->assertBranch((int) $s['branch_id']);
        return view('gym/pos/show', ['s' => $s, 'session' => $this->service(CashService::class)->openSession(), 'isNew' => (bool) $r->input('nueva')]);
    }

    /** Ticket para impresora térmica de 58/80 mm (se imprime desde el navegador). */
    public function ticket(Request $r, int $id): Response
    {
        $s = $this->pos()->sale($id);
        tenant()->assertBranch((int) $s['branch_id']);
        return view('gym/pos/ticket', ['s' => $s, 'org' => tenant()->organization()]);
    }

    public function refund(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['reason' => 'required|max:255', 'qty' => 'nullable|array', 'restock' => 'nullable|array']);
        $lines = [];
        foreach ((array) $d['qty'] as $itemId => $q) {
            $lines[(int) $itemId] = ['quantity' => (int) $q, 'restock' => !empty(((array) $d['restock'])[$itemId])];
        }
        $this->pos()->returnItems($id, $lines, $d['reason']);
        flash('success', 'Devolución registrada.');
        return redirect("/app/pos/sales/$id");
    }

    /** Búsqueda exacta por código de barras o SKU (lector). */
    public function lookup(Request $r): Response
    {
        $p = $this->inv()->findByCode((string) $r->input('code'));
        return Response::json($p ? ['id' => (int) $p['id']] : ['id' => null], $p ? 200 : 404);
    }
}

/** Catálogo de productos y kardex. */
final class ProductController extends GymController
{
    private function inv(): InventoryService
    {
        return $this->service(InventoryService::class);
    }

    public function index(Request $r): Response
    {
        $branch = tenant()->branchId();
        $f = ['q' => trim((string) $r->input('q')), 'category' => (int) $r->input('category'), 'status' => $r->input('status') === 'inactive' ? 'inactive' : 'active',
            'low' => (bool) $r->input('low')];
        $rows = $branch ? $this->inv()->products($branch, $f) : [];
        if ($r->input('export') && can('inventory.export')) {
            return $this->sheet('productos_' . today_local() . '.xlsx', ['SKU', 'Código de barras', 'Producto', 'Categoría', 'Costo', 'Precio', 'Existencia', 'Mínimo', 'Valor al costo'],
                array_map(fn ($p) => [$p['sku'], $p['barcode'], $p['name'], $p['category'], (float) $p['cost'], (float) $p['price'],
                    $p['track_stock'] ? (int) $p['stock'] : '', $p['track_stock'] ? (int) $p['branch_min'] : '', $p['track_stock'] ? round((int) $p['stock'] * (float) $p['cost'], 2) : ''], $rows));
        }
        return view('gym/products/index', ['rows' => $rows, 'f' => $f, 'categories' => $this->inv()->categories(), 'branch' => $branch,
            'low' => $branch ? $this->inv()->lowStockCount($branch) : 0]);
    }

    public function importForm(Request $r): Response
    {
        return view('gym/products/import', ['result' => session()->getFlash('import_result'), 'branch' => tenant()->branchId()]);
    }

    public function import(Request $r): Response
    {
        $d = $this->validate($r, ['update' => 'nullable|in:1']);
        $f = $r->files['file'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || $f['size'] > \App\Support\SheetReader::MAX_BYTES) {
            throw new \DomainException('Selecciona un archivo de Excel (.xlsx) o CSV de hasta 5 MB.');
        }
        $ext = strtolower(pathinfo((string) $f['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'csv', 'xls'], true)) {
            throw new \DomainException('El archivo debe ser de Excel (.xlsx) o CSV.');
        }
        $rows = \App\Support\SheetReader::read($f['tmp_name'], (string) $f['name']);
        session()->flash('import_result', $this->inv()->importProducts($rows, !empty($d['update'])));
        return redirect('/app/products/import');
    }

    public function template(Request $r): Response
    {
        return $this->sheet('plantilla-productos.xlsx', InventoryService::IMPORT_COLUMNS, [
            ['PROT-001', '7501234567890', 'Proteína whey 2 lb', 'Suplementos', 'Sabor chocolate', 450, 690, 'SÍ', 10, 3],
            ['AGUA-600', '', 'Agua natural 600 ml', 'Bebidas', '', 6, 15, 'SÍ', 48, 12],
            ['TOALLA', '', 'Renta de toalla', 'Servicios', '', 0, 20, 'NO', '', ''],
        ]);
    }

    public function create(Request $r): Response
    {
        return view('gym/products/form', ['p' => null, 'categories' => $this->inv()->categories()]);
    }

    public function edit(Request $r, int $id): Response
    {
        return view('gym/products/form', ['p' => $this->inv()->product($id), 'categories' => $this->inv()->categories()]);
    }

    private function rules(): array
    {
        return ['sku' => 'required|max:40|regex:/^[A-Za-z0-9._-]+$/', 'barcode' => 'nullable|max:64|regex:/^[A-Za-z0-9._-]+$/', 'name' => 'required|max:150',
            'description' => 'nullable|max:500', 'category_id' => 'nullable|int', 'cost' => 'nullable|numeric|min:0|max:9999999',
            'price' => 'required|numeric|min:0|max:9999999', 'min_stock' => 'nullable|int|min:0|max:100000', 'track_stock' => 'nullable|in:1',
            'status' => 'nullable|in:active,inactive', 'initial_stock' => 'nullable|int|min:0|max:100000'];
    }

    public function store(Request $r): Response
    {
        $id = $this->inv()->saveProduct(null, $this->validate($r, $this->rules()));
        flash('success', 'Producto creado.');
        return redirect("/app/products/$id");
    }

    public function update(Request $r, int $id): Response
    {
        $d = $this->validate($r, $this->rules());
        unset($d['initial_stock']);
        $this->inv()->saveProduct($id, $d);
        flash('success', 'Producto actualizado.');
        return redirect("/app/products/$id");
    }

    public function show(Request $r, int $id): Response
    {
        $p = $this->inv()->product($id);
        $branch = (int) $r->input('branch') ?: (int) tenant()->branchId();
        if ($branch) {
            tenant()->assertBranch($branch);
        }
        return view('gym/products/show', ['p' => $p, 'branch' => $branch, 'kardex' => $branch ? $this->inv()->kardex($id, $branch) : [],
            'branches' => $this->allowedBranches()]);
    }

    public function movement(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['type' => 'required|in:in,out,adjustment', 'quantity' => 'required|int|min:-100000|max:100000', 'reason' => 'required|max:255']);
        $bal = $this->inv()->manual($id, $d['type'], (int) $d['quantity'], $d['reason']);
        flash('success', "Movimiento registrado. Existencia: $bal.");
        return redirect("/app/products/$id");
    }

    public function branchMin(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['branch_id' => 'required|int', 'min_stock' => 'nullable|int|min:0|max:100000']);
        $this->inv()->setBranchMin($id, (int) $d['branch_id'], $d['min_stock'] === null || $d['min_stock'] === '' ? null : (int) $d['min_stock']);
        flash('success', 'Mínimo de la sucursal actualizado.');
        return redirect("/app/products/$id");
    }

    public function category(Request $r): Response
    {
        $d = $this->validate($r, ['name' => 'required|max:80', 'id' => 'nullable|int']);
        $this->inv()->saveCategory((int) $d['id'] ?: null, $d['name']);
        flash('success', 'Categoría guardada.');
        return redirect('/app/products');
    }
}

/** Compras, traspasos e inventario físico. */
final class InventoryController extends GymController
{
    private function inv(): InventoryService
    {
        return $this->service(InventoryService::class);
    }

    private function catalog(): array
    {
        $branch = (int) tenant()->branchId();
        return array_map(fn ($p) => ['id' => (int) $p['id'], 'name' => $p['name'], 'sku' => $p['sku'], 'barcode' => $p['barcode'], 'cost' => (float) $p['cost'],
            'stock' => (int) $p['stock']], array_values(array_filter($branch ? $this->inv()->products($branch) : [], fn ($p) => (int) $p['track_stock'] === 1)));
    }

    public function index(Request $r): Response
    {
        $branch = tenant()->branchId();
        return view('gym/inventory/index', ['docs' => $branch ? $this->inv()->documents($branch) : ['purchases' => [], 'transfers' => [], 'counts' => []],
            'branch' => $branch, 'categories' => $this->inv()->categories()]);
    }

    public function purchaseForm(Request $r): Response
    {
        $this->inv()->branch();
        return view('gym/inventory/purchase', ['products' => $this->catalog(), 'suppliers' => $this->t()->all('SELECT * FROM suppliers WHERE organization_id = :org ORDER BY name'),
            'session' => $this->service(CashService::class)->openSession()]);
    }

    private function items(Request $r): array
    {
        return array_values(array_filter((array) $r->input('items'), 'is_array'));
    }

    public function purchase(Request $r): Response
    {
        $d = $this->validate($r, ['supplier_id' => 'nullable|int', 'supplier_invoice' => 'nullable|max:60', 'notes' => 'nullable|max:500',
            'expense' => 'nullable|in:1', 'method_kind' => 'nullable|in:cash,transfer,card,terminal,other', 'from_cash' => 'nullable|in:1']);
        if (!empty($d['expense']) && !can('expenses.create')) {
            throw new HttpException(403, 'No tienes permiso para registrar egresos.');
        }
        $id = $this->inv()->purchase($d + ['items' => $this->items($r)]);
        flash('success', 'Compra registrada y existencias actualizadas.');
        return redirect("/app/inventory/purchases/$id");
    }

    public function purchaseShow(Request $r, int $id): Response
    {
        $p = $this->inv()->purchaseDoc($id);
        tenant()->assertBranch((int) $p['branch_id']);
        return view('gym/inventory/purchase_show', ['p' => $p]);
    }

    public function transferForm(Request $r): Response
    {
        $from = $this->inv()->branch();
        return view('gym/inventory/transfer', ['products' => $this->catalog(),
            'branches' => array_values(array_filter($this->staff()->branches(), fn ($b) => (int) $b['id'] !== $from && ($b['status'] ?? 'active') === 'active'))]);
    }

    public function transfer(Request $r): Response
    {
        $d = $this->validate($r, ['to_branch_id' => 'required|int', 'notes' => 'nullable|max:500']);
        $this->inv()->transfer((int) $d['to_branch_id'], $this->items($r), $d['notes']);
        flash('success', 'Traspaso registrado: la mercancía ya aparece en la sucursal destino.');
        return redirect('/app/inventory');
    }

    public function openCount(Request $r): Response
    {
        $d = $this->validate($r, ['category_id' => 'nullable|int', 'notes' => 'nullable|max:500']);
        $id = $this->inv()->openCount((int) $d['category_id'] ?: null, $d['notes']);
        return redirect("/app/inventory/counts/$id");
    }

    public function count(Request $r, int $id): Response
    {
        return view('gym/inventory/count', ['c' => $this->inv()->count($id)]);
    }

    public function saveCount(Request $r, int $id): Response
    {
        $this->inv()->saveCount($id, (array) $r->input('counted'));
        if ($r->input('apply')) {
            $res = $this->inv()->applyCount($id);
            flash('success', "Inventario físico aplicado: {$res['adjusted']} producto(s) ajustado(s) de {$res['counted']} contado(s).");
            return redirect("/app/inventory/counts/$id");
        }
        flash('success', 'Conteo guardado.');
        return redirect("/app/inventory/counts/$id");
    }

    public function cancelCount(Request $r, int $id): Response
    {
        $this->inv()->cancelCount($id);
        flash('success', 'Inventario físico cancelado; no se ajustó nada.');
        return redirect('/app/inventory');
    }
}

/** Importación desde Excel de catálogos sencillos: categorías de productos, categorías de gastos y proveedores. */
final class CatalogController extends GymController
{
    private function kind(Request $r): string
    {
        $allowed = array_keys(array_filter(\App\Domain\Catalogs\CatalogImportService::KINDS, fn ($k) => can($k['perm'])));
        if (!$allowed) {
            throw new HttpException(403);
        }
        $kind = (string) $r->input('kind');
        if ($kind === '') {
            return $allowed[0];
        }
        if (!isset(\App\Domain\Catalogs\CatalogImportService::KINDS[$kind])) {
            throw new HttpException(404);
        }
        if (!in_array($kind, $allowed, true)) {
            throw new HttpException(403);
        }
        return $kind;
    }

    public function importForm(Request $r): Response
    {
        $kind = $this->kind($r);
        $result = session()->getFlash('catalog_import_result');
        return view('gym/catalogs/import', ['kind' => $kind, 'result' => $result && $result['kind'] === $kind ? $result : null,
            'kinds' => array_filter(\App\Domain\Catalogs\CatalogImportService::KINDS, fn ($k) => can($k['perm']))]);
    }

    public function import(Request $r): Response
    {
        $kind = $this->kind($r);
        $d = $this->validate($r, ['update' => 'nullable|in:1']);
        $f = $r->files['file'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || $f['size'] > \App\Support\SheetReader::MAX_BYTES) {
            throw new \DomainException('Selecciona un archivo de Excel (.xlsx) o CSV de hasta 5 MB.');
        }
        $ext = strtolower(pathinfo((string) $f['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'csv', 'xls'], true)) {
            throw new \DomainException('El archivo debe ser de Excel (.xlsx) o CSV.');
        }
        $rows = \App\Support\SheetReader::read($f['tmp_name'], (string) $f['name']);
        session()->flash('catalog_import_result', $this->service(\App\Domain\Catalogs\CatalogImportService::class)->import($kind, $rows, !empty($d['update'])));
        return redirect('/app/catalogs/import?kind=' . $kind);
    }

    public function template(Request $r): Response
    {
        $cfg = \App\Domain\Catalogs\CatalogImportService::KINDS[$this->kind($r)];
        $file = ['product_categories' => 'plantilla-categorias-productos.xlsx', 'expense_categories' => 'plantilla-categorias-gastos.xlsx',
            'suppliers' => 'plantilla-proveedores.xlsx'][$this->kind($r)];
        return $this->sheet($file, $cfg['columns'], $cfg['examples']);
    }
}
