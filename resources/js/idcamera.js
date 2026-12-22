// Cámara para fotografiar la credencial: marco del tamaño de una credencial (85.6 × 54 mm) y disparo automático
// cuando la imagen dentro del marco está nítida y el celular quieto (el enfoque ya se asentó). El navegador no
// informa cuándo terminó de enfocar, así que se mide la nitidez (varianza del laplaciano) y el movimiento.

export const CARD_RATIO = 85.6 / 54;

export function cameraSupported() {
  return !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia && window.isSecureContext);
}

export async function openStream() {
  const stream = await navigator.mediaDevices.getUserMedia({
    audio: false,
    video: { facingMode: { ideal: 'environment' }, width: { ideal: 2560 }, height: { ideal: 1440 } },
  });
  const track = stream.getVideoTracks()[0];
  try {
    const caps = track.getCapabilities ? track.getCapabilities() : {};
    const adv = {};
    if (caps.focusMode && caps.focusMode.includes('continuous')) adv.focusMode = 'continuous';
    if (caps.exposureMode && caps.exposureMode.includes('continuous')) adv.exposureMode = 'continuous';
    if (Object.keys(adv).length) await track.applyConstraints({ advanced: [adv] });
  } catch (_) { /* sin control de enfoque: se usa el automático del teléfono */ }
  return stream;
}

/** Rectángulo del marco en pixeles del video, considerando que el video se muestra con object-fit: cover. */
export function guideToVideo(video, guide) {
  const vr = video.getBoundingClientRect();
  const gr = guide.getBoundingClientRect();
  const vw = video.videoWidth;
  const vh = video.videoHeight;
  const scale = Math.max(vr.width / vw, vr.height / vh);
  const offX = (vr.width - vw * scale) / 2;
  const offY = (vr.height - vh * scale) / 2;
  const x = (gr.left - vr.left - offX) / scale;
  const y = (gr.top - vr.top - offY) / scale;
  return { x, y, w: gr.width / scale, h: gr.height / scale };
}

/** Nitidez, brillo y una miniatura en grises de la zona del marco. */
export function measure(video, rect, work) {
  const W = 240;
  const H = Math.round(W / CARD_RATIO);
  work.width = W; work.height = H;
  const ctx = work.getContext('2d', { willReadFrequently: true });
  ctx.drawImage(video, rect.x, rect.y, rect.w, rect.h, 0, 0, W, H);
  const d = ctx.getImageData(0, 0, W, H).data;
  const g = new Float32Array(W * H);
  let sum = 0;
  for (let i = 0, j = 0; i < d.length; i += 4, j++) {
    g[j] = 0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2];
    sum += g[j];
  }
  let lsum = 0; let lsq = 0; let n = 0;
  for (let y = 1; y < H - 1; y++) {
    for (let x = 1; x < W - 1; x++) {
      const k = y * W + x;
      const l = 4 * g[k] - g[k - 1] - g[k + 1] - g[k - W] - g[k + W];
      lsum += l; lsq += l * l; n++;
    }
  }
  const mean = lsum / n;
  return { sharp: lsq / n - mean * mean, bright: sum / g.length, gray: g };
}

export function motion(a, b) {
  if (!a || !b || a.length !== b.length) return 999;
  let s = 0;
  for (let i = 0; i < a.length; i += 3) s += Math.abs(a[i] - b[i]);
  return s / (a.length / 3);
}

/** Recorta el marco (con un margen de 4 %) a resolución completa. */
export function crop(video, rect) {
  const m = 0.04;
  const x = Math.max(0, rect.x - rect.w * m);
  const y = Math.max(0, rect.y - rect.h * m);
  const w = Math.min(video.videoWidth - x, rect.w * (1 + 2 * m));
  const h = Math.min(video.videoHeight - y, rect.h * (1 + 2 * m));
  const c = document.createElement('canvas');
  c.width = Math.round(w); c.height = Math.round(h);
  c.getContext('2d').drawImage(video, x, y, w, h, 0, 0, c.width, c.height);
  return c;
}
