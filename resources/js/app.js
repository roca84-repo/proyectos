// GYM CONTROL · comportamiento de interfaz (sin JavaScript en línea, compatible con la CSP).
import qrcode from 'qrcode-generator';
import { parseId, shrink, readText } from './idscan.js';
import { cameraSupported, openStream, guideToVideo, measure, motion, crop } from './idcamera.js';
import { Chart, BarController, BarElement, CategoryScale, LinearScale, DoughnutController, ArcElement, Tooltip, Legend } from 'chart.js';

Chart.register(BarController, BarElement, CategoryScale, LinearScale, DoughnutController, ArcElement, Tooltip, Legend);

// Estado del layout (Alpine se carga después y lee este componente).
document.addEventListener('alpine:init', () => {
  // Pre-registro público: foto e identificación con lectura automática de datos.
  window.Alpine.data('signupForm', (cfg) => ({
    docType: 'ine', idPreview: null, photoPreview: null, scanning: false, progress: 0, read: null, readError: null,
    tick: 0,
    emailDomain() { this.tick; const v = (this.$root.querySelector('[name="email"]') || {}).value || ''; return v.includes('@') ? v.split('@')[1].toLowerCase() : ''; },
    // Etiquetas de correo: completan «@gmail.com», etc.; «Otro» deja escribir la terminación.
    setDomain(dom) {
      const el = this.$root.querySelector('[name="email"]');
      const user = el.value.split('@')[0].trim().replace(/\s+/g, '');
      el.value = dom ? `${user}@${dom}` : `${user}@`;
      this.tick++;
      el.focus();
      // Sin usuario escrito, el cursor queda antes de la «@» para escribirlo; con «Otro», al final.
      const at = !dom ? el.value.length : (user ? el.value.length : 0);
      try { el.setSelectionRange(at, at); } catch (_) { /* navegador sin soporte */ }
    },
    async setFile(input, file) {
      const dt = new DataTransfer(); dt.items.add(file); input.files = dt.files;
    },
    async onPhoto(e) {
      const f = e.target.files[0]; if (!f) return;
      try { const { file, canvas } = await shrink(f, 1000); await this.setFile(e.target, file); this.photoPreview = canvas.toDataURL('image/jpeg', 0.7); } catch (_) { this.photoPreview = null; }
    },
    async onId(e) {
      const f = e.target.files[0]; if (!f) return;
      await this.processId(f, e.target, false);
    },
    // Procesa la foto de la credencial (de la cámara del formulario o de la galería): vista previa, subida y lectura.
    async processId(f, input, alreadyCropped) {
      this.read = null; this.readError = null;
      let canvas;
      try { const r = await shrink(f, alreadyCropped ? 2400 : 1800, 0.9); await this.setFile(input, r.file); canvas = r.canvas; this.idPreview = canvas.toDataURL('image/jpeg', 0.7); }
      catch (_) { this.readError = 'No pudimos abrir la imagen. Toma la foto otra vez.'; return; }
      if (this.docType === 'otra') return;
      this.scanning = true; this.progress = 0;
      try {
        const text = await readText(f, cfg.ocr, (p) => { this.progress = p; }, this.docType);
        window.__ocrText = text;
        const data = parseId(text, this.docType);
        this.fill(data);
      } catch (_) {
        this.readError = 'No pudimos leer la credencial automáticamente. Llena tus datos a mano.';
      } finally { this.scanning = false; }
    },

    // ----- Cámara con marco y disparo automático -----
    cam: { open: false, status: 'aim', msg: '', steady: 0, flash: false, portrait: false },
    hasCamera: cameraSupported(),
    async openCamera() {
      this.cam = { open: true, status: 'start', msg: 'Abriendo la cámara…', steady: 0, flash: false, portrait: false };
      document.documentElement.classList.add('overflow-hidden');
      try {
        this._stream = await openStream();
        const v = this.$refs.camVideo;
        v.srcObject = this._stream;
        await v.play();
        this.cam.status = 'aim'; this.cam.msg = 'Coloca el frente de tu credencial dentro del marco';
        this.camLoop();
      } catch (err) {
        this.closeCamera();
        this.readError = err && err.name === 'NotAllowedError'
          ? 'No diste permiso para usar la cámara. Puedes subir una foto desde tu galería.'
          : 'No pudimos abrir la cámara. Sube una foto desde tu galería.';
      }
    },
    closeCamera() {
      clearTimeout(this._camTimer);
      if (this._stream) this._stream.getTracks().forEach((t) => t.stop());
      this._stream = null;
      this.cam.open = false;
      document.documentElement.classList.remove('overflow-hidden');
    },
    camLoop() {
      const v = this.$refs.camVideo; const guide = this.$refs.camGuide;
      const work = document.createElement('canvas');
      // Tolerante al pulso: los puntos suben con cada cuadro bueno y bajan poco con uno malo (no se reinician).
      // Se dispara al juntar GOAL puntos, con el cuadro más nítido de los últimos instantes.
      const GOAL = 6;
      let prev = null; let score = 0; let calm = 0; const t0 = Date.now();
      const recent = []; // nitidez de los últimos ~2 s
      let shownMsg = ''; let pending = ''; let pendingN = 0;
      const say = (m) => { // evita que el mensaje parpadee: cambia solo si se repite 3 veces
        if (m === shownMsg) { pendingN = 0; return; }
        if (m === pending) { if (++pendingN >= 3) { shownMsg = m; this.cam.msg = m; pendingN = 0; } } else { pending = m; pendingN = 1; }
      };
      const tick = () => {
        if (!this.cam.open) return;
        if (v.readyState >= 2 && v.videoWidth) {
          const r = guideToVideo(v, guide);
          const m = measure(v, r, work);
          const mo = motion(prev && prev.gray, m.gray);
          prev = m;
          recent.push(m.sharp); if (recent.length > 16) recent.shift();
          const peak = Math.max(...recent);
          calm = mo < 18 ? calm + 1 : 0;
          let ok = false;
          if (m.bright < 40) say('Necesitamos más luz');
          else if (m.bright > 238) say('Hay mucho reflejo; inclina un poco la credencial');
          else if (mo >= 30) say('Mantén el celular un poco más quieto');
          else if (m.sharp < 25 || Date.now() - t0 < 700) say('Enfocando…');
          else if (m.sharp >= peak * 0.7 && calm >= 2) { ok = true; say('¡Bien! Mantén así…'); }
          else say('Enfocando…');
          score = ok ? score + 1 : Math.max(0, score - 0.5);
          this.cam.steady = score;
          this.cam.status = score > 0 ? 'hold' : 'aim';
          // Dispara con un cuadro casi tan nítido como el mejor reciente.
          if (score >= GOAL && m.sharp >= peak * 0.85) { this.snap(); return; }
        }
        this._camTimer = setTimeout(tick, 110);
      };
      this.cam.msg = 'Coloca el frente de tu credencial dentro del marco';
      tick();
    },
    async snap() {
      const v = this.$refs.camVideo;
      if (!v.videoWidth) return;
      const c = crop(v, guideToVideo(v, this.$refs.camGuide));
      this.cam.flash = true; this.cam.status = 'shot'; this.cam.msg = '¡Listo!';
      if (navigator.vibrate) navigator.vibrate(60);
      const blob = await new Promise((res) => c.toBlob(res, 'image/jpeg', 0.92));
      setTimeout(() => this.closeCamera(), 250);
      const file = new File([blob], 'credencial.jpg', { type: 'image/jpeg' });
      await this.processId(file, this.$root.querySelector('input[name="id_doc"]'), true);
    },
    fill(data) {
      const form = this.$root;
      const labels = { first_name: 'Nombre(s)', last_name: 'Apellidos', birth_date: 'Fecha de nacimiento', address: 'Dirección', curp: 'CURP' };
      const got = [];
      for (const [k, v] of Object.entries(data)) {
        const el = form.querySelector(`[name="${k}"]`);
        if (!el || !v) continue;
        if (!el.value || el.dataset.auto === '1') { el.value = v; el.dataset.auto = '1'; el.classList.add('ring-2', 'ring-amber-300'); }
        got.push(labels[k] ? `${labels[k]}: ${k === 'birth_date' ? v.split('-').reverse().join('/') : v}` : null);
      }
      form.querySelector('[name="ocr_fields"]').value = JSON.stringify(data);
      this.read = got.filter(Boolean);
      if (!this.read.length) this.readError = 'No pudimos leer tus datos en la foto. Acerca el celular para que la credencial ocupe casi toda la foto, sin reflejos ni sombras, y vuelve a intentarlo. También puedes llenar tus datos a mano.';
    },
  }));

  const mxn = new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' });
  // Pantalla de cobro: total seleccionado, pago parcial/anticipo y referencia obligatoria por método.
  window.Alpine.data('cobro', (cfg) => ({
    recs: cfg.recs, selected: cfg.selected, methods: cfg.methods, method: cfg.methods[0]?.id ?? null, amount: '',
    plans: cfg.sale?.plans || [], sale: { on: !!cfg.sale?.on, plan: cfg.sale?.plan || null, start: cfg.sale?.start || '', discount: cfg.sale?.discount || '' },
    init() {
      const sync = () => { const t = this.dueTotal(); this.amount = t > 0 ? t.toFixed(2) : ''; };
      sync();
      this.$watch('selected', sync); this.$watch('sale', sync, { deep: true });
    },
    selectedTotal() { return this.recs.filter((r) => this.selected.includes(r.id)).reduce((a, r) => a + r.balance, 0); },
    plan() { return this.plans.find((p) => p.id === Number(this.sale.plan)); },
    saleTotal() { const p = this.sale.on && this.plan(); return p ? Math.max(0, p.price - (Number(this.sale.discount) || 0)) : 0; },
    dueTotal() { return this.selectedTotal() + this.saleTotal(); },
    // Misma regla que MembershipService::endDate.
    saleEnd() {
      const p = this.plan(); if (!p || !/^\d{4}-\d{2}-\d{2}$/.test(this.sale.start)) return '';
      const [y, m, d] = this.sale.start.split('-').map(Number);
      const addMonths = (n) => new Date(Date.UTC(y, m - 1 + n, d));
      const day = (base, n) => new Date(base.getTime() + n * 86400000);
      const s = new Date(Date.UTC(y, m - 1, d));
      const end = { daily: s, weekly: day(s, 6), biweekly: day(s, 14), monthly: day(addMonths(1), -1), quarterly: day(addMonths(3), -1),
        semiannual: day(addMonths(6), -1), annual: day(addMonths(12), -1) }[p.type] ?? (p.days ? day(s, p.days - 1) : null);
      return end ? end.toLocaleDateString('es-MX', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' }) : '';
    },
    needsRef() { return !!this.methods.find((m) => m.id === this.method)?.ref; },
    fmt(v) { return mxn.format(Number(v) || 0); },
  }));
  // Recepción: lector USB (teclado) o cámara, búsqueda manual y semáforo.
  // Recibos y documentos dentro de la app: regresar sin salir y compartir el PDF (WhatsApp, correo, impresora…).
  window.Alpine.data('shareFile', (cfg) => ({
    canShare: false, busy: false, err: '', file: null,
    async init() {
      if (!navigator.share || !navigator.canShare) return;
      try {
        const res = await fetch(cfg.url, { credentials: 'same-origin' });
        if (!res.ok) return;
        this.file = new File([await res.blob()], cfg.name, { type: 'application/pdf' });
        this.canShare = navigator.canShare({ files: [this.file] });
      } catch (e) { this.canShare = false; }
    },
    async share() {
      this.err = '';
      try { await navigator.share({ files: [this.file], title: cfg.name }); } catch (e) { if (e.name !== 'AbortError') this.err = 'No se pudo compartir; usa el botón PDF.'; }
    },
    back(ev) {
      if (document.referrer && new URL(document.referrer).origin === window.location.origin && window.history.length > 1) { ev.preventDefault(); window.history.back(); }
    },
  }));
  // Filtros que se aplican mientras escribes: pide la misma página y reemplaza solo los resultados.
  window.Alpine.data('liveFilter', (target) => ({
    busy: false, ctl: null,
    async run() {
      const url = new URL(window.location.pathname, window.location.origin);
      for (const [k, v] of new FormData(this.$el)) { if (String(v).trim() !== '') url.searchParams.append(k, v); }
      if (this.ctl) this.ctl.abort();
      this.ctl = new AbortController(); this.busy = true;
      try {
        const res = await fetch(url, { signal: this.ctl.signal, credentials: 'same-origin', headers: { Accept: 'text/html' } });
        if (!res.ok) throw new Error(String(res.status));
        const fresh = new DOMParser().parseFromString(await res.text(), 'text/html').getElementById(target);
        const cur = document.getElementById(target);
        if (fresh && cur) cur.replaceWith(fresh);
        window.history.replaceState(null, '', url);
      } catch (e) {
        if (e.name !== 'AbortError') window.location.assign(url); // si algo falla, carga la página normal
      } finally { this.busy = false; }
    },
  }));
  // Avisos del navegador (Windows, Android, Mac): vencimientos y cumpleaños aunque GYM CONTROL esté cerrado.
  window.Alpine.data('pushSetup', (cfg) => ({
    supported: false, permission: 'default', subscribed: false, busy: false, msg: '', err: '',
    async init() {
      this.supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window && window.isSecureContext;
      if (!this.supported) return;
      this.permission = Notification.permission;
      try {
        const reg = await navigator.serviceWorker.register(cfg.sw, { scope: '/', updateViaCache: 'none' });
        this.subscribed = !!(await reg.pushManager.getSubscription()) && this.permission === 'granted';
      } catch (e) { this.supported = false; }
    },
    key() {
      const b = cfg.key.replace(/-/g, '+').replace(/_/g, '/'); const raw = atob(b + '='.repeat((4 - b.length % 4) % 4));
      return Uint8Array.from(raw, (c) => c.charCodeAt(0));
    },
    async post(url, body) {
      const res = await fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json',
        'X-CSRF-Token': document.querySelector('meta[name=csrf-token]')?.content || '' }, body: JSON.stringify(body || {}) });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(res.status === 419 ? 'La sesión expiró: recarga la página.' : (data.message || data.error || 'No se pudo guardar.'));
      return data;
    },
    async enable() {
      this.busy = true; this.err = ''; this.msg = '';
      try {
        this.permission = await Notification.requestPermission();
        if (this.permission !== 'granted') { this.err = 'El navegador no dio permiso. Actívalo en el candado junto a la dirección › Notificaciones › Permitir.'; return; }
        const reg = await navigator.serviceWorker.ready;
        const sub = (await reg.pushManager.getSubscription()) || await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: this.key() });
        await this.post(cfg.subscribe, { endpoint: sub.endpoint });
        this.subscribed = true; this.msg = 'Listo: este equipo recibirá los avisos. Prueba con «Enviar aviso de prueba».';
      } catch (e) { this.err = e.message || 'No se pudo activar.'; } finally { this.busy = false; }
    },
    async disable() {
      this.busy = true; this.err = ''; this.msg = '';
      try {
        const reg = await navigator.serviceWorker.ready; const sub = await reg.pushManager.getSubscription();
        if (sub) { await this.post(cfg.unsubscribe, { endpoint: sub.endpoint }); await sub.unsubscribe(); }
        this.subscribed = false; this.msg = 'Este equipo ya no recibirá avisos.';
      } catch (e) { this.err = e.message || 'No se pudo desactivar.'; } finally { this.busy = false; }
    },
    async test() {
      this.busy = true; this.err = ''; this.msg = '';
      try { const d = await this.post(cfg.test); this.msg = d.message; } catch (e) { this.err = e.message; } finally { this.busy = false; }
    },
  }));
  window.Alpine.data('reception', (cfg) => ({
    code: '', q: '', results: [], result: null, recent: cfg.recent || [], busy: false, error: '',
    camera: false, stream: null, detector: null, authOpen: false, reason: '', lastCode: '', lastAt: 0, clearTimer: null,
    token() { return document.querySelector('meta[name=csrf-token]')?.content || ''; },
    async call(url, body) {
      this.busy = true; this.error = '';
      try {
        const res = await fetch(url, {
          method: body ? 'POST' : 'GET', credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.token(), Accept: 'application/json' },
          body: body ? JSON.stringify(body) : undefined,
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) { this.error = data.error === undefined ? 'No se pudo completar la operación.' : (data.message || data.error); if (res.status === 419) this.error = 'La sesión expiró: recarga la página.'; return null; }
        return data;
      } catch (e) { this.error = 'Sin conexión con el servidor.'; return null; } finally { this.busy = false; }
    },
    show(data) {
      if (!data) return;
      this.result = data;
      if (data.recent) this.recent = data.recent;
      this.beep(data.color);
      clearTimeout(this.clearTimer);
      this.clearTimer = setTimeout(() => { this.result = null; }, 12000);
      this.$nextTick(() => this.$refs.code?.focus());
    },
    beep(color) {
      try {
        const ctx = new (window.AudioContext || window.webkitAudioContext)();
        const o = ctx.createOscillator(); const g = ctx.createGain();
        o.frequency.value = color === 'green' ? 880 : (color === 'yellow' ? 520 : 220);
        g.gain.value = 0.08; o.connect(g); g.connect(ctx.destination); o.start(); o.stop(ctx.currentTime + (color === 'green' ? 0.15 : 0.4));
      } catch (e) { /* sin audio */ }
    },
    async submitCode(raw) {
      const code = (raw ?? this.code).trim();
      this.code = '';
      if (!code || this.busy) return;
      // La cámara lee el mismo código varias veces por segundo: se ignora la repetición inmediata.
      if (code === this.lastCode && Date.now() - this.lastAt < 4000) return;
      this.lastCode = code; this.lastAt = Date.now();
      this.show(await this.call(cfg.scanUrl, { code }));
    },
    async search() {
      if (this.q.trim().length < 2) { this.results = []; return; }
      const data = await this.call(cfg.searchUrl + '?q=' + encodeURIComponent(this.q.trim()));
      this.results = data ? data.results : [];
    },
    async pick(id) {
      this.results = []; this.q = '';
      const data = await this.call(cfg.memberUrl.replace('{id}', id));
      if (data) { this.result = data; clearTimeout(this.clearTimer); }
    },
    async checkin() {
      if (!this.result?.member) return;
      this.show(await this.call(cfg.memberUrl.replace('{id}', this.result.member.id) + '/checkin', {}));
    },
    async authorize() {
      if (!this.result?.member) return;
      const data = await this.call(cfg.memberUrl.replace('{id}', this.result.member.id) + '/authorize', { reason: this.reason });
      if (data) { this.authOpen = false; this.reason = ''; this.show(data); }
    },
    async startCamera() {
      this.error = '';
      try {
        this.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false });
      } catch (e) { this.error = 'No se pudo abrir la cámara. Revisa los permisos del navegador.'; return; }
      this.camera = true;
      await this.$nextTick();
      const video = this.$refs.video;
      video.srcObject = this.stream; await video.play();
      if ('BarcodeDetector' in window) {
        try { this.detector = new window.BarcodeDetector({ formats: ['qr_code'] }); } catch (e) { this.detector = null; }
      }
      if (!this.detector && !window.jsQR) {
        await new Promise((ok, fail) => { const s = document.createElement('script'); s.src = cfg.jsqrUrl; s.onload = ok; s.onerror = fail; document.head.appendChild(s); }).catch(() => {});
      }
      const canvas = document.createElement('canvas'); const ctx = canvas.getContext('2d', { willReadFrequently: true });
      const tick = async () => {
        if (!this.camera) return;
        if (video.readyState >= 2 && !this.busy) {
          let value = null;
          if (this.detector) {
            const codes = await this.detector.detect(video).catch(() => []);
            value = codes[0]?.rawValue || null;
          } else if (window.jsQR) {
            canvas.width = video.videoWidth; canvas.height = video.videoHeight;
            ctx.drawImage(video, 0, 0);
            const img = ctx.getImageData(0, 0, canvas.width, canvas.height);
            value = window.jsQR(img.data, img.width, img.height, { inversionAttempts: 'dontInvert' })?.data || null;
          }
          if (value) await this.submitCode(value);
        }
        setTimeout(tick, 250);
      };
      tick();
    },
    stopCamera() {
      this.camera = false;
      this.stream?.getTracks().forEach((t) => t.stop());
      this.stream = null;
    },
    init() { this.$refs.code?.focus(); window.addEventListener('beforeunload', () => this.stopCamera()); },
  }));

  // Credencial digital del socio: QR que se renueva solo.
  window.Alpine.data('credential', (cfg) => ({
    svg: '', left: 0, error: '', timer: null, exp: 0,
    async refresh() {
      try {
        const res = await fetch(cfg.codeUrl, { credentials: 'same-origin', cache: 'no-store' });
        const data = await res.json();
        if (!res.ok) { this.error = data.error || data.message || 'No se pudo generar el código.'; this.svg = ''; return; }
        const qr = qrcode(0, 'M'); qr.addData(data.code); qr.make();
        this.svg = qr.createSvgTag({ cellSize: 6, margin: 2, scalable: true });
        this.exp = Date.now() + data.expires_in * 1000; this.error = '';
      } catch (e) { this.error = 'Sin conexión. Revisa tus datos o wifi.'; }
    },
    init() {
      this.refresh();
      this.timer = setInterval(() => {
        this.left = Math.max(0, Math.round((this.exp - Date.now()) / 1000));
        if (this.left <= 15 && !document.hidden) { this.exp = Date.now() + 60000; this.refresh(); }
      }, 1000);
      document.addEventListener('visibilitychange', () => { if (!document.hidden) this.refresh(); });
    },
  }));

  // Pantalla de registro de entrada (kiosco): QR rotativo, teclado de teléfono y avisos de bienvenida.
  window.Alpine.data('kiosk', (cfg) => ({
    svg: '', left: cfg.period, period: cfg.period, exp: 0, offline: false, lastId: cfg.lastId,
    keypad: false, phone: '', choices: [], busy: false, msg: '', overlay: null, overlayTimer: null, idleTimer: null, full: false,
    async refresh() {
      try {
        const res = await fetch(cfg.codeUrl, { cache: 'no-store', credentials: 'omit' });
        if (res.status === 404) { this.msg = 'Esta pantalla fue desactivada.'; this.svg = ''; return; }
        const d = await res.json();
        const qr = qrcode(0, 'M'); qr.addData(d.url); qr.make();
        this.svg = qr.createSvgTag({ cellSize: 8, margin: 0, scalable: true });
        this.period = d.period; this.exp = Date.now() + d.expires_in * 1000; this.offline = false;
        setTimeout(() => this.refresh(), Math.max(1000, d.expires_in * 1000 + 300));
      } catch (e) { this.offline = true; setTimeout(() => this.refresh(), 5000); }
    },
    async poll() {
      try {
        const d = await fetch(cfg.eventsUrl + '&after=' + this.lastId, { cache: 'no-store', credentials: 'omit' }).then((r) => r.json());
        if (d.events && d.events.length) this.show(d.events[d.events.length - 1]);
        if (d.last_id) this.lastId = Math.max(this.lastId, d.last_id);
        this.offline = false;
      } catch (e) { this.offline = true; }
      setTimeout(() => this.poll(), 2500);
    },
    show(r) {
      this.overlay = r;
      try {
        const ctx = new (window.AudioContext || window.webkitAudioContext)(); const o = ctx.createOscillator(); const g = ctx.createGain();
        o.frequency.value = r.color === 'green' ? 880 : 300; g.gain.value = 0.08; o.connect(g); g.connect(ctx.destination); o.start(); o.stop(ctx.currentTime + 0.25);
      } catch (e) { /* sin audio */ }
      clearTimeout(this.overlayTimer);
      this.overlayTimer = setTimeout(() => { this.overlay = null; }, r.color === 'green' ? 4500 : 8000);
    },
    openPad() { this.keypad = true; this.phone = ''; this.choices = []; this.msg = ''; this.touch(); },
    closePad() { this.keypad = false; this.phone = ''; this.choices = []; this.msg = ''; },
    touch() { clearTimeout(this.idleTimer); this.idleTimer = setTimeout(() => this.closePad(), 30000); },
    press(n) { this.touch(); this.msg = ''; if (this.phone.length < 10) this.phone += n; },
    back() { this.touch(); this.phone = this.phone.slice(0, -1); },
    get phoneText() { const p = this.phone.padEnd(10, '·'); return p.slice(0, 2) + ' ' + p.slice(2, 6) + ' ' + p.slice(6); },
    async send(memberId) {
      if (this.phone.length !== 10 || this.busy) { this.msg = 'Escribe tu número a 10 dígitos.'; return; }
      this.busy = true; this.touch();
      try {
        const res = await fetch(cfg.checkinUrl, { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ k: cfg.token, phone: this.phone, member_id: memberId || null }) });
        const d = await res.json().catch(() => ({}));
        if (d.choose) { this.choices = d.choose; return; }
        if (d.error) { this.msg = d.error; return; }
        this.closePad();
        this.show({ color: d.color, label: d.color === 'green' ? (d.result === 'duplicate' ? 'Tu entrada ya estaba registrada' : '¡Bienvenido!') : 'Pasa a recepción', name: d.name, reasons: d.reasons });
      } catch (e) { this.msg = 'Sin conexión. Intenta de nuevo.'; } finally { this.busy = false; }
    },
    fullscreen() {
      if (document.fullscreenElement) document.exitFullscreen(); else document.documentElement.requestFullscreen?.();
    },
    async init() {
      this.refresh(); this.poll();
      setInterval(() => { this.left = Math.max(0, (this.exp - Date.now()) / 1000); }, 200);
      document.addEventListener('fullscreenchange', () => { this.full = !!document.fullscreenElement; });
      const lock = async () => { try { await navigator.wakeLock?.request('screen'); } catch (e) { /* no disponible */ } };
      lock(); document.addEventListener('visibilitychange', () => { if (!document.hidden) lock(); });
    },
  }));

  // Portal del socio: instalar como app (Android: aviso nativo; iPhone: pasos de «Agregar a inicio»).
  window.Alpine.data('installApp', (cfg) => ({
    sheet: false, deferred: null, dismissed: false, platform: 'other', safari: true, standalone: false,
    get canOffer() { return !this.standalone && this.platform !== 'other'; },
    init() {
      const ua = navigator.userAgent;
      this.standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
      this.platform = /iPhone|iPad|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1) ? 'ios' : (/Android/.test(ua) ? 'android' : 'other');
      this.safari = !/CriOS|FxiOS|EdgiOS|FBAN|FBAV|Instagram|WhatsApp|GSA/.test(ua);
      try { this.dismissed = localStorage.getItem('gc-install-dismissed') === '1'; } catch (e) { /* sin almacenamiento */ }
      this.deferred = window.__gcInstallPrompt || null;
      window.addEventListener('gc-install-ready', () => { this.deferred = window.__gcInstallPrompt; });
      window.addEventListener('appinstalled', () => { this.sheet = false; this.standalone = true; });
      if (this.platform === 'ios' && !this.standalone && cfg.appLink) {
        // iPhone guarda la app aparte del navegador: el acceso directo debe abrir el enlace personal.
        try { history.replaceState(null, '', cfg.appLink); } catch (e) { /* sin historial */ }
      }
      if (cfg.open && this.canOffer && !this.dismissed) setTimeout(() => this.start(), 400);
    },
    start() { if (this.platform === 'android' && this.deferred) { this.promptInstall(); } else { this.sheet = true; } },
    async promptInstall() {
      if (!this.deferred) { this.sheet = true; return; }
      this.deferred.prompt();
      const choice = await this.deferred.userChoice.catch(() => null);
      window.__gcInstallPrompt = null; this.deferred = null; this.sheet = false;
      if (choice && choice.outcome === 'accepted') this.standalone = true;
    },
    later() { this.sheet = false; },
    dismiss() { this.dismissed = true; try { localStorage.setItem('gc-install-dismissed', '1'); } catch (e) { /* sin almacenamiento */ } },
  }));

  // Punto de venta: búsqueda, lector de código de barras (teclado), carrito, descuento y cambio.
  window.Alpine.data('posCart', (cfg) => ({
    products: cfg.products, methods: cfg.methods, method: cfg.methods[0]?.id ?? null, allowNegative: cfg.allowNegative,
    q: '', lines: [], discount: '', received: '', notice: '',
    get results() {
      const q = this.q.trim().toLowerCase();
      if (!q) return this.products.slice(0, 24);
      return this.products.filter((p) => p.name.toLowerCase().includes(q) || p.sku.toLowerCase() === q || (p.barcode || '').toLowerCase() === q).slice(0, 24);
    },
    get subtotal() { return this.lines.reduce((a, l) => a + l.qty * l.price, 0); },
    get total() { return Math.max(0, this.subtotal - (Number(this.discount) || 0)); },
    get change() { const r = Number(this.received) || 0; return r > 0 ? r - this.total : 0; },
    get kind() { return this.methods.find((m) => m.id === this.method)?.kind; },
    needsRef() { return !!this.methods.find((m) => m.id === this.method)?.ref; },
    inCart(id) { return this.lines.find((l) => l.id === id)?.qty || 0; },
    short(p, extra = 1) { return p.track && !this.allowNegative && this.inCart(p.id) + extra > p.stock; },
    add(p) {
      this.notice = '';
      if (this.short(p)) { this.notice = `No hay más existencia de «${p.name}» (quedan ${p.stock}).`; return; }
      const l = this.lines.find((x) => x.id === p.id);
      if (l) l.qty++; else this.lines.push({ id: p.id, name: p.name, price: p.price, qty: 1 });
    },
    setQty(l, v) {
      const p = this.products.find((x) => x.id === l.id);
      let n = Math.max(0, parseInt(v, 10) || 0);
      if (p && p.track && !this.allowNegative && n > p.stock) { n = p.stock; this.notice = `Solo hay ${p.stock} de «${p.name}».`; }
      l.qty = n;
      if (n === 0) this.lines = this.lines.filter((x) => x !== l);
    },
    scan() {
      const code = this.q.trim().toLowerCase();
      if (!code) return;
      const p = this.products.find((x) => (x.barcode || '').toLowerCase() === code || x.sku.toLowerCase() === code);
      if (p) { this.add(p); this.q = ''; return; }
      const r = this.results;
      if (r.length === 1) { this.add(r[0]); this.q = ''; }
    },
    fmt(v) { return mxn.format(Number(v) || 0); },
  }));
  // Compras y traspasos: elegir productos con cantidad (y costo en compras).
  window.Alpine.data('itemPicker', (cfg) => ({
    products: cfg.products, withCost: !!cfg.withCost, q: '', lines: [],
    get results() {
      const q = this.q.trim().toLowerCase();
      const used = this.lines.map((l) => l.id);
      return this.products.filter((p) => !used.includes(p.id) && (!q || p.name.toLowerCase().includes(q) || p.sku.toLowerCase() === q || (p.barcode || '').toLowerCase() === q)).slice(0, 12);
    },
    add(p) { this.lines.push({ id: p.id, name: p.name, sku: p.sku, stock: p.stock, qty: 1, cost: p.cost }); this.q = ''; },
    scan() {
      const code = this.q.trim().toLowerCase();
      const p = this.products.find((x) => (x.barcode || '').toLowerCase() === code || x.sku.toLowerCase() === code);
      if (p) { const l = this.lines.find((x) => x.id === p.id); if (l) { l.qty++; this.q = ''; } else this.add(p); return; }
      if (this.results.length === 1) this.add(this.results[0]);
    },
    remove(l) { this.lines = this.lines.filter((x) => x !== l); },
    get total() { return this.lines.reduce((a, l) => a + (Number(l.qty) || 0) * (Number(l.cost) || 0), 0); },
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

  // Ticket: imprime al abrir y los botones [data-print] vuelven a imprimir.
  document.querySelectorAll('[data-print]').forEach((b) => b.addEventListener('click', () => window.print()));
  // En el celular no se abre el diálogo de impresión solo: se imprime con el botón.
  if (document.body.hasAttribute('data-autoprint') && !window.matchMedia('(pointer: coarse)').matches) setTimeout(() => window.print(), 300);
  // [data-back]: regresa a la pantalla anterior de la app (o al enlace, si se abrió directo).
  document.querySelectorAll('[data-back]').forEach((a) => a.addEventListener('click', (ev) => {
    if (document.referrer && new URL(document.referrer).origin === window.location.origin && window.history.length > 1) { ev.preventDefault(); window.history.back(); }
  }));

  // Botones «Copiar»: data-copy="#id-del-campo".
  document.querySelectorAll('[data-copy]').forEach((b) => b.addEventListener('click', async () => {
    const el = document.querySelector(b.dataset.copy);
    if (!el) return;
    try { await navigator.clipboard.writeText(el.value || el.textContent); } catch (e) { el.select?.(); document.execCommand('copy'); }
    const t = b.textContent; b.textContent = 'Copiado'; setTimeout(() => { b.textContent = t; }, 1500);
  }));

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

// Android/Chrome avisa cuando la app se puede instalar: se guarda el aviso para mostrarlo con nuestro botón.
window.addEventListener('beforeinstallprompt', (e) => {
  e.preventDefault();
  window.__gcInstallPrompt = e;
  window.dispatchEvent(new Event('gc-install-ready'));
});

// Portal del socio: instalable como app (PWA).
document.addEventListener('DOMContentLoaded', () => {
  const sw = document.querySelector('meta[name=portal-sw]');
  if (sw && 'serviceWorker' in navigator) {
    navigator.serviceWorker.register(sw.content, { scope: sw.dataset.scope }).catch(() => { /* sin soporte */ });
  }
});
