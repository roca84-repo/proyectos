// Lectura de identificaciones en el celular: comprime la imagen, la pasa por OCR (Tesseract, servido por el propio
// sistema) y saca los datos que se puedan. Nada sale del teléfono hasta que la persona envía el formulario.

const MONTHS = { ENE: 1, FEB: 2, MAR: 3, ABR: 4, MAY: 5, JUN: 6, JUL: 7, AGO: 8, SEP: 9, SEPT: 9, OCT: 10, NOV: 11, DIC: 12 };
const STOP = new Set(['NOMBRE', 'FECHA', 'DE', 'NACIMIENTO', 'SEXO', 'H', 'M', 'DOMICILIO', 'CLAVE', 'ELECTOR', 'CURP', 'VIGENCIA',
  'REGISTRO', 'ANO', 'AÑO', 'EMISION', 'EMISIÓN', 'SECCION', 'SECCIÓN', 'ESTADO', 'MUNICIPIO', 'LOCALIDAD', 'MEXICO', 'MÉXICO']);
const INSTITUTION = /(INSTITUTO|NACIONAL|ELECTORAL|CREDENCIAL|VOTAR|UNIVERSIDAD|ESCUELA|COLEGIO|TECNOL|PREPARATORIA|BACHILLERES|SECUNDARIA|FACULTAD|ALUMNO|ESTUDIANTE|MATR[IÍ]CULA|CARRERA|SEMESTRE|GRUPO|CICLO|ESCOLAR|VIGENCIA|FIRMA|CETIS|CBTIS|CONALEP|PLANTEL)/;

const clean = (s) => s.toUpperCase().normalize('NFC').replace(/[|“”"'`´·•_~]/g, ' ').replace(/\s+/g, ' ').trim();
const title = (s) => s.toLowerCase().replace(/(^|[\s-])(\p{L})/gu, (m, a, b) => a + b.toUpperCase()).replace(/\b(De|Del|La|Las|Los|Y)\b/g, (w) => w.toLowerCase()).replace(/^./, (c) => c.toUpperCase());
const pad = (n) => String(n).padStart(2, '0');

function validDate(y, m, d) {
  const dt = new Date(Date.UTC(y, m - 1, d));
  const now = new Date();
  return dt.getUTCFullYear() === y && dt.getUTCMonth() === m - 1 && dt.getUTCDate() === d && y > now.getFullYear() - 100 && dt < now;
}

const CURP_RE = /^[A-Z][AEIOUX][A-Z]{2}\d{6}[HMX](AS|BC|BS|CC|CL|CM|CS|CH|DF|DG|GT|GR|HG|JC|MC|MN|MS|NT|NL|OC|PL|QT|QR|SP|SL|SR|TC|TS|TL|VZ|YN|ZS|NE)[B-DF-HJ-NP-TV-Z]{3}[0-9A-Z]\d$/;

/** Dígito verificador oficial de la CURP (posición 18). */
export function curpCheck(c17) {
  const dict = '0123456789ABCDEFGHIJKLMNÑOPQRSTUVWXYZ';
  let sum = 0;
  for (let i = 0; i < 17; i++) sum += dict.indexOf(c17[i]) * (18 - i);
  return String((10 - (sum % 10)) % 10);
}

/** CURP con correcciones típicas del OCR (O→0 en posiciones numéricas, 0→O en letras) y verificación con su dígito. */
export function findCurp(text, preferDate = null) {
  const compact = clean(text).replace(/\s/g, '');
  const toDigit = { O: '0', Q: '0', D: '0', U: '0', I: '1', L: '1', Z: '2', S: '5', B: '8', G: '6', T: '7' };
  const toAlpha = { 0: 'O', 1: 'I', 4: 'A', 5: 'S', 8: 'B', 2: 'Z', 6: 'G' };
  // Dígitos que el OCR confunde entre sí; se prueban si el verificador no cuadra.
  const near = { 0: '869', 1: '74', 3: '8', 5: '6', 6: '58', 7: '1', 8: '036', 9: '0' };
  const cands = [];
  for (let i = 0; i + 18 <= compact.length; i++) {
    const raw = compact.slice(i, i + 18);
    const c = raw.split('');
    const fix = (idx, map) => { if (map[c[idx]]) c[idx] = map[c[idx]]; };
    [0, 1, 2, 3, 10, 11, 12, 13, 14, 15].forEach((k) => fix(k, toAlpha));
    [4, 5, 6, 7, 8, 9, 17].forEach((k) => fix(k, toDigit));
    if (!/^[A-Z]{4}\d{6}[HMX][A-Z]{5}/.test(c.slice(0, 16).join(''))) continue;
    const p16 = [...new Set([raw[16], toDigit[raw[16]], toAlpha[raw[16]]].filter(Boolean))];
    const tryOne = (arr, score) => {
      for (const v of p16) {
        const head = arr.slice(0, 16).join('') + v;
        const full = head + curpCheck(head);
        if (!CURP_RE.test(full) || !birthFromCurp(full)) continue;
        const okCheck = c[17] === curpCheck(head);
        cands.push({ curp: full, score: score + (okCheck ? 0 : 3) + (preferDate && birthFromCurp(full) === preferDate ? -2 : 0) });
      }
    };
    tryOne(c, 0);
    // Una o dos sustituciones en la fecha (posiciones 5 a 10) que hagan cuadrar el verificador.
    for (let a = 4; a <= 9; a++) {
      for (const da of near[c[a]] || '') {
        const c1 = [...c]; c1[a] = da;
        tryOne(c1, 1);
        for (let b = a + 1; b <= 9; b++) for (const db of near[c[b]] || '') { const c2 = [...c1]; c2[b] = db; tryOne(c2, 2); }
      }
    }
  }
  if (!cands.length) return null;
  // Solo cuentan las que cuadran con su dígito verificador (score < 3) o, si ninguna, la lectura directa.
  cands.sort((x, y) => x.score - y.score);
  const exact = cands.filter((x) => {
    const h = x.curp.slice(0, 17);
    return curpCheck(h) === x.curp[17];
  });
  return (exact[0] || cands[0]).curp;
}

export function birthFromCurp(curp) {
  const yy = +curp.slice(4, 6); const m = +curp.slice(6, 8); const d = +curp.slice(8, 10);
  const y = (/\d/.test(curp[16]) ? 1900 : 2000) + yy;
  return validDate(y, m, d) ? `${y}-${pad(m)}-${pad(d)}` : null;
}

function findDate(text, nearLabel) {
  const t = clean(text);
  const re = /\b(\d{1,2})\s*[/\-.]\s*(\d{1,2}|[A-Z]{3,4})\s*[/\-.]\s*(\d{4})\b/g;
  const found = [];
  let m;
  while ((m = re.exec(t))) {
    const mo = /\d/.test(m[2]) ? +m[2] : MONTHS[m[2]];
    if (mo && validDate(+m[3], mo, +m[1])) found.push({ at: m.index, iso: `${m[3]}-${pad(mo)}-${pad(+m[1])}` });
  }
  if (!found.length) return null;
  const label = nearLabel ? t.search(nearLabel) : -1;
  if (label >= 0) found.sort((a, b) => Math.abs(a.at - label) - Math.abs(b.at - label));
  return found[0].iso;
}

const nameWords = (line) => clean(line).replace(/[^A-ZÑÁÉÍÓÚÜ\s]/g, ' ').split(/\s+/).filter((w) => w.length > 1 && !STOP.has(w));
const NAME_LABEL = /^\W*(N[O0]M[B8E]R[E3]|NOMBRE|N[O0]MBRE)\b/;
const strip = (s) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '');

/** Nombre a partir de las iniciales de la CURP: apellido paterno, materno y nombre en renglones seguidos. */
function nameFromCurp(lines, curp) {
  const rows = lines.map((l) => (INSTITUTION.test(l) ? [] : nameWords(l))).map((w) => w.join(' '));
  for (let i = 0; i + 2 < rows.length; i++) {
    const [p, m, n] = [rows[i], rows[i + 1], rows[i + 2]];
    if (!p || !m || !n || p.includes(' ') && p.split(' ').length > 3) continue;
    if (strip(p)[0] === curp[0] && strip(m)[0] === curp[2] && strip(n)[0] === curp[3]) return { last: `${p} ${m}`, first: n, end: i + 2 };
  }
  return null;
}

/**
 * Saca nombre, apellidos, fecha de nacimiento, CURP y domicilio del texto leído.
 * INE: después de «NOMBRE» vienen apellido paterno, apellido materno y nombre(s), un renglón cada uno.
 */
export function parseId(text, type) {
  const lines = text.split(/\n+/).map(clean).filter(Boolean);
  const out = {};
  const labelled = findDate(text, /NACIMIENTO|NAC\b/);
  const curp = findCurp(text, labelled);
  if (curp) out.curp = curp;
  const curpOk = curp && curpCheck(curp.slice(0, 17)) === curp[17];
  out.birth_date = curpOk ? birthFromCurp(curp) : (labelled || (curp ? birthFromCurp(curp) : null));

  let nameLines = [];
  let nameEnd = -1;
  const iName = lines.findIndex((l) => NAME_LABEL.test(l));
  if (iName >= 0) {
    const sameLine = nameWords(lines[iName].replace(NAME_LABEL, ''));
    if (sameLine.length) nameLines.push(sameLine.join(' '));
    for (let i = iName + 1; i < lines.length && nameLines.length < 4; i++) {
      if (/D[O0]MICILI|CLAVE|CURP|MATR[IÍ]CULA|CARRERA|VIGENCIA|SECCI/.test(lines[i])) break;
      const w = nameWords(lines[i]);
      if (w.length && !INSTITUTION.test(lines[i])) { nameLines.push(w.join(' ')); nameEnd = i; }
    }
  } else if (type !== 'ine') {
    // Credenciales sin etiqueta: el renglón más largo con 2 a 5 palabras y sin nombre de institución.
    const cand = lines.filter((l) => !INSTITUTION.test(l) && !/\d/.test(l)).map(nameWords).filter((w) => w.length >= 2 && w.length <= 5);
    cand.sort((a, b) => b.join(' ').length - a.join(' ').length);
    if (cand[0]) nameLines = [cand[0].join(' ')];
  }
  if (type === 'ine' && nameLines.length >= 3) {
    out.last_name = `${nameLines[0]} ${nameLines[1]}`;
    out.first_name = nameLines.slice(2).join(' ');
  } else if (nameLines.length >= 2) {
    out.last_name = nameLines.slice(0, -1).join(' ');
    out.first_name = nameLines[nameLines.length - 1];
  } else if (nameLines.length === 1) {
    // Un solo renglón (credencial escolar): «NOMBRE(S) APELLIDO APELLIDO».
    const w = nameLines[0].split(' ');
    if (w.length >= 3) {
      out.first_name = w.slice(0, w.length - 2).join(' ');
      out.last_name = w.slice(-2).join(' ');
    } else if (w.length === 2) {
      [out.first_name, out.last_name] = w;
    }
  }
  // Si la CURP se leyó mal, sus primeras 4 letras (iniciales) casi siempre salen bien.
  const initials = curp || (lines.map((l) => l.split(' ').find((t) => /^[A-Z]{4}[0-9OIS]{2}/.test(t))).find(Boolean) || '').slice(0, 4);
  if (!curp && initials.length === 4 && type === 'ine' && !(out.last_name && strip(out.last_name)[0] === initials[0])) {
    const byInitials = nameFromCurp(lines, initials);
    if (byInitials) { out.last_name = title(byInitials.last); out.first_name = title(byInitials.first); nameEnd = byInitials.end; }
  }
  // La CURP confirma (o corrige) el nombre con sus iniciales.
  if (curp) {
    const ok = out.last_name && out.first_name && strip(out.last_name)[0] === curp[0] && strip(out.first_name)[0] === curp[3];
    if (!ok) {
      const byCurp = nameFromCurp(lines, curp);
      if (byCurp) { out.last_name = byCurp.last; out.first_name = byCurp.first; nameEnd = byCurp.end; }
      else if (out.last_name && !ok) { delete out.last_name; delete out.first_name; }
    }
  }
  if (out.first_name) out.first_name = title(out.first_name);
  if (out.last_name) out.last_name = title(out.last_name);

  const iDom = lines.findIndex((l) => /^\W*D[O0]MICILI[O0]\b/.test(l));
  if (iDom >= 0) {
    const dom = [];
    const first = lines[iDom].replace(/^\W*D[O0]MICILI[O0]\b/, '');
    if (first && first.trim().length > 3) dom.push(first.trim());
    for (let i = iDom + 1; i < lines.length && dom.length < 3; i++) {
      if (/CLAVE|CURP|ELECTOR|REGISTRO|SECCI|VIGENCIA|FECHA/.test(lines[i]) || NAME_LABEL.test(lines[i])) break;
      dom.push(lines[i]);
    }
    const addr = dom.join(', ').replace(/[^\p{L}\p{N}\s.,#-]/gu, '').replace(/\s+/g, ' ').trim();
    if (addr.length > 8) out.address = title(addr).replace(/\bC\.?p\b/gi, 'C.P.');
  } else if (type === 'ine' && nameEnd >= 0) {
    // Sin la etiqueta «DOMICILIO» (es chica y gris): los renglones entre el nombre y la clave de elector o la CURP.
    const dom = [];
    for (let i = nameEnd + 1; i < lines.length && dom.length < 3; i++) {
      if (/CLAVE|CURP|ELECTOR|REGISTRO|SECCI|VIGENCIA|FECHA|SEXO/.test(lines[i]) || /[A-Z0-9]{16,}/.test(lines[i].replace(/\s/g, '')) && /\d{6}/.test(lines[i])) break;
      if (/[A-Z]{2}/.test(lines[i])) dom.push(lines[i].replace(/^\W*D[O0]MICILI[O0]\b/, '').trim());
    }
    const addr = dom.join(', ').replace(/[^\p{L}\p{N}\s.,#-]/gu, '').replace(/\s+/g, ' ').trim();
    if (addr.length > 8) out.address = title(addr).replace(/\bC\.?p\b/gi, 'C.P.');
  }
  for (const k of Object.keys(out)) if (!out[k]) delete out[k];
  return out;
}

/** Reduce la imagen a lo ancho/alto indicado y la regresa como JPEG (para subir rápido y leer mejor). */
export async function shrink(file, max = 1600, quality = 0.85) {
  const url = URL.createObjectURL(file);
  try {
    const img = await new Promise((res, rej) => { const i = new Image(); i.onload = () => res(i); i.onerror = rej; i.src = url; });
    const k = Math.min(1, max / Math.max(img.naturalWidth, img.naturalHeight));
    const c = document.createElement('canvas');
    c.width = Math.round(img.naturalWidth * k); c.height = Math.round(img.naturalHeight * k);
    c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
    const blob = await new Promise((res) => c.toBlob(res, 'image/jpeg', quality));
    return { file: new File([blob], (file.name || 'imagen').replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }), canvas: c };
  } finally {
    URL.revokeObjectURL(url);
  }
}

let tesseractLoading = null;
function loadTesseract(base) {
  if (window.Tesseract) return Promise.resolve(window.Tesseract);
  tesseractLoading = tesseractLoading || new Promise((res, rej) => {
    const s = document.createElement('script');
    s.src = base + '/tesseract.min.js'; s.onload = () => res(window.Tesseract); s.onerror = rej;
    document.head.appendChild(s);
  });
  return tesseractLoading;
}

async function toCanvas(file, max, min = 2000) {
  const url = URL.createObjectURL(file);
  try {
    const img = await new Promise((res, rej) => { const i = new Image(); i.onload = () => res(i); i.onerror = rej; i.src = url; });
    const side = Math.max(img.naturalWidth, img.naturalHeight);
    // Fotos chicas (recorte de la cámara) se amplían: el lector necesita letras de ~30 px de alto.
    const k = side < min ? min / side : Math.min(1, max / side);
    const c = document.createElement('canvas');
    c.width = Math.round(img.naturalWidth * k); c.height = Math.round(img.naturalHeight * k);
    c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
    return c;
  } finally { URL.revokeObjectURL(url); }
}

function filtered(src, filter) {
  const g = document.createElement('canvas');
  g.width = src.width; g.height = src.height;
  const ctx = g.getContext('2d');
  ctx.filter = filter;
  ctx.drawImage(src, 0, 0);
  return g;
}

/**
 * OCR en el navegador sobre la foto ORIGINAL (hasta 3200 px): en una foto de celular la credencial ocupa
 * solo una parte y, reducida, las letras quedan demasiado chicas. Se hacen hasta tres lecturas (normal,
 * texto disperso y alto contraste) y se juntan; se detiene en cuanto ya hay nombre y CURP o fecha.
 */
export async function readText(file, base, onProgress, type = 'ine') {
  const T = await loadTesseract(base);
  const src = await toCanvas(file, 3200);
  const worker = await T.createWorker('spa', 1, {
    workerPath: base + '/worker.min.js', corePath: base, langPath: base + '/lang', gzip: false, workerBlobURL: false,
    logger: (m) => onProgress && m.status === 'recognizing text' && onProgress(Math.round((pass * 100 + m.progress * 100) / passes.length)),
  });
  const passes = [
    { img: () => filtered(src, 'grayscale(1) contrast(1.4)'), psm: '3' },
    { img: () => filtered(src, 'grayscale(1) contrast(1.4)'), psm: '11' },
    { img: () => filtered(src, 'grayscale(1) contrast(2.2) brightness(1.1)'), psm: '6' },
  ];
  let pass = 0;
  let text = '';
  try {
    for (; pass < passes.length; pass++) {
      await worker.setParameters({ tessedit_pageseg_mode: passes[pass].psm, preserve_interword_spaces: '1' });
      const { data } = await worker.recognize(passes[pass].img(), { rotateAuto: true });
      text += '\n' + (data.text || '');
      const got = parseId(text, type);
      if (got.first_name && got.last_name && (got.curp || got.birth_date)) break;
    }
    return text;
  } finally {
    await worker.terminate();
  }
}
