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
export function findCurp(text) {
  const compact = clean(text).replace(/\s/g, '');
  const toDigit = { O: '0', Q: '0', D: '0', I: '1', L: '1', Z: '2', S: '5', B: '8', G: '6', T: '7' };
  const toAlpha = { 0: 'O', 1: 'I', 4: 'A', 5: 'S', 8: 'B', 2: 'Z', 6: 'G' };
  let fallback = null;
  for (let i = 0; i + 18 <= compact.length; i++) {
    const raw = compact.slice(i, i + 18);
    const c = raw.split('');
    const fix = (idx, map) => { if (map[c[idx]]) c[idx] = map[c[idx]]; };
    [0, 1, 2, 3, 10, 11, 12, 13, 14, 15].forEach((k) => fix(k, toAlpha));
    [4, 5, 6, 7, 8, 9].forEach((k) => fix(k, toDigit));
    // Posición 17: dígito si nació antes del 2000, letra después. Solo valen lecturas con fecha de nacimiento posible.
    const p16 = [...new Set([c[16], toDigit[c[16]], toAlpha[c[16]]].filter(Boolean))]
      .filter((v) => CURP_RE.test(c.slice(0, 16).join('') + v + '0') && birthFromCurp(c.slice(0, 16).join('') + v + '0'));
    const last = toDigit[c[17]] || c[17];
    for (const v of p16) {
      const head = c.slice(0, 16).join('') + v;
      if (last === curpCheck(head)) return head + last;
    }
    for (const v of p16) {
      const head = c.slice(0, 16).join('') + v;
      // El último carácter mal leído (S, B, O…) se corrige con el verificador.
      if (!/\d/.test(raw[17]) || toDigit[raw[17]]) return head + curpCheck(head);
      fallback = fallback || head + last;
    }
  }
  return fallback;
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

/**
 * Saca nombre, apellidos, fecha de nacimiento, CURP y domicilio del texto leído.
 * INE: después de «NOMBRE» vienen apellido paterno, apellido materno y nombre(s), un renglón cada uno.
 */
export function parseId(text, type) {
  const lines = text.split(/\n+/).map(clean).filter(Boolean);
  const out = {};
  const curp = findCurp(text);
  if (curp) {
    out.curp = curp;
    out.birth_date = birthFromCurp(curp);
  }
  out.birth_date = out.birth_date || findDate(text, /NACIMIENTO|NAC\b/);

  const iName = lines.findIndex((l) => /\bNOMBRE\b/.test(l));
  let nameLines = [];
  if (iName >= 0) {
    const sameLine = nameWords(lines[iName].split(/\bNOMBRE\b/)[1] || '');
    if (sameLine.length) nameLines.push(sameLine.join(' '));
    for (let i = iName + 1; i < lines.length && nameLines.length < 4; i++) {
      if (/DOMICILIO|CLAVE|CURP|MATR[IÍ]CULA|CARRERA|VIGENCIA/.test(lines[i])) break;
      const w = nameWords(lines[i]);
      if (w.length && !INSTITUTION.test(lines[i])) nameLines.push(w.join(' '));
    }
  } else if (type !== 'ine') {
    // Credenciales sin etiqueta: el renglón más largo con 2 a 5 palabras y sin nombre de institución.
    const cand = lines.filter((l) => !INSTITUTION.test(l) && !/\d/.test(l)).map(nameWords).filter((w) => w.length >= 2 && w.length <= 5);
    cand.sort((a, b) => b.join(' ').length - a.join(' ').length);
    if (cand[0]) nameLines = [cand[0].join(' ')];
  }
  if (type === 'ine' && nameLines.length >= 3) {
    out.last_name = title(`${nameLines[0]} ${nameLines[1]}`);
    out.first_name = title(nameLines.slice(2).join(' '));
  } else if (nameLines.length >= 2) {
    out.last_name = title(nameLines.slice(0, -1).join(' '));
    out.first_name = title(nameLines[nameLines.length - 1]);
  } else if (nameLines.length === 1) {
    // Un solo renglón (credencial escolar): «NOMBRE(S) APELLIDO APELLIDO».
    const w = nameLines[0].split(' ');
    if (w.length >= 3) {
      out.first_name = title(w.slice(0, w.length - 2).join(' '));
      out.last_name = title(w.slice(-2).join(' '));
    } else if (w.length === 2) {
      out.first_name = title(w[0]);
      out.last_name = title(w[1]);
    }
  }

  const iDom = lines.findIndex((l) => /\bDOMICILIO\b/.test(l));
  if (iDom >= 0) {
    const dom = [];
    const first = lines[iDom].split(/\bDOMICILIO\b/)[1];
    if (first && first.trim().length > 3) dom.push(first.trim());
    for (let i = iDom + 1; i < lines.length && dom.length < 3; i++) {
      if (/CLAVE|CURP|ELECTOR|REGISTRO|SECCI|VIGENCIA|FECHA/.test(lines[i])) break;
      dom.push(lines[i]);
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

/** OCR en el navegador. Escala de grises y contraste ayudan mucho con fotos tomadas con el celular. */
export async function readText(canvas, base, onProgress) {
  const T = await loadTesseract(base);
  const g = document.createElement('canvas');
  const k = Math.max(1, 1800 / Math.max(canvas.width, canvas.height));
  g.width = Math.round(canvas.width * k); g.height = Math.round(canvas.height * k);
  const ctx = g.getContext('2d');
  ctx.filter = 'grayscale(1) contrast(1.35)';
  ctx.drawImage(canvas, 0, 0, g.width, g.height);
  const worker = await T.createWorker('spa', 1, {
    workerPath: base + '/worker.min.js', corePath: base, langPath: base + '/lang', gzip: false, workerBlobURL: false,
    logger: (m) => onProgress && m.status === 'recognizing text' && onProgress(Math.round(m.progress * 100)),
  });
  try {
    const { data } = await worker.recognize(g, { rotateAuto: true });
    return data.text || '';
  } finally {
    await worker.terminate();
  }
}
