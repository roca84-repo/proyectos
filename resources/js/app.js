// GYM CONTROL · comportamiento de interfaz (sin JavaScript en línea, compatible con la CSP).
import qrcode from 'qrcode-generator';
import { Chart, BarController, BarElement, CategoryScale, LinearScale, DoughnutController, ArcElement, Tooltip, Legend } from 'chart.js';

Chart.register(BarController, BarElement, CategoryScale, LinearScale, DoughnutController, ArcElement, Tooltip, Legend);

// Estado del layout (Alpine se carga después y lee este componente).
document.addEventListener('alpine:init', () => {
  const mxn = new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' });
  // Pantalla de cobro: total seleccionado, pago parcial/anticipo y referencia obligatoria por método.
  window.Alpine.data('cobro', (cfg) => ({
    recs: cfg.recs, selected: cfg.selected, methods: cfg.methods, method: cfg.methods[0]?.id ?? null, amount: '',
    init() { const t = this.selectedTotal(); this.amount = t > 0 ? t.toFixed(2) : ''; this.$watch('selected', () => { const s = this.selectedTotal(); if (s > 0) this.amount = s.toFixed(2); }); },
    selectedTotal() { return this.recs.filter((r) => this.selected.includes(r.id)).reduce((a, r) => a + r.balance, 0); },
    needsRef() { return !!this.methods.find((m) => m.id === this.method)?.ref; },
    fmt(v) { return mxn.format(Number(v) || 0); },
  }));
  window.Alpine.data('layout', () => ({
    mobileOpen: false,
    collapsed: (() => { try { return localStorage.getItem('gc.sidebar') === '1'; } catch (e) { return false; } })(),
    confirm: { open: false, message: '', form: null },
    toggleCollapse() {
      this.collapsed = !this.collapsed;
      try { localStorage.setItem('gc.sidebar', this.collapsed ? '1' : '0'); } catch (e) { /* sin almacenamiento */ }
    },
    accept() {
      const f = this.confirm.form;
      this.confirm.open = false;
      if (f) { f.dataset.confirmed = '1'; f.requestSubmit ? f.requestSubmit() : f.submit(); }
    },
    init() {
      document.addEventListener('submit', (ev) => {
        const f = ev.target;
        if (f.dataset.confirm && f.dataset.confirmed !== '1') {
          ev.preventDefault();
          this.confirm = { open: true, message: f.dataset.confirm, form: f };
        }
      }, true);
    },
  }));
});

document.addEventListener('DOMContentLoaded', () => {
  // Fuera del layout principal (páginas de acceso), confirmación nativa.
  if (!document.body.hasAttribute('x-data')) {
    document.addEventListener('submit', (ev) => {
      const f = ev.target;
      if (f.dataset.confirm && !window.confirm(f.dataset.confirm)) ev.preventDefault();
    }, true);
  }

  // Evita doble envío y muestra estado de carga.
  document.addEventListener('submit', (ev) => {
    const f = ev.target;
    if (ev.defaultPrevented) return;
    if (f.dataset.confirm && f.dataset.confirmed !== '1' && document.body.hasAttribute('x-data')) return;
    if (f.dataset.submitting === '1') { ev.preventDefault(); return; }
    f.dataset.submitting = '1';
    f.querySelectorAll('button[type=submit]').forEach((b) => { b.classList.add('is-loading'); b.setAttribute('aria-busy', 'true'); });
  });

  // Selector de sucursal: envía al cambiar.
  document.querySelectorAll('form[data-autosubmit] select').forEach((s) => s.addEventListener('change', () => s.form.submit()));

  // Código QR para la app autenticadora (se genera en el navegador; el secreto no sale a terceros).
  document.querySelectorAll('[data-qr]').forEach((el) => {
    const qr = qrcode(0, 'M');
    qr.addData(el.dataset.qr);
    qr.make();
    el.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 0, scalable: true });
  });

  // Gráficas: <canvas data-chart="bar|doughnut" data-source="id-del-json">
  const palette = ['#163a85', '#2f6fe8', '#93b8fd', '#0ea5e9', '#64748b', '#16a34a'];
  document.querySelectorAll('canvas[data-chart]').forEach((c) => {
    const src = document.getElementById(c.dataset.source);
    if (!src) return;
    const data = JSON.parse(src.textContent);
    const type = c.dataset.chart;
    data.datasets = data.datasets.map((d, i) => ({
      ...d,
      backgroundColor: type === 'doughnut' ? palette : (d.color || palette[i]),
      borderRadius: type === 'bar' ? 4 : 0,
    }));
    new Chart(c, {
      type,
      data,
      options: {
        responsive: true, maintainAspectRatio: false,
        plugins: { legend: { position: 'bottom' } },
        scales: type === 'bar' ? { y: { beginAtZero: true, ticks: { precision: 0 } } } : {},
      },
    });
  });
});
