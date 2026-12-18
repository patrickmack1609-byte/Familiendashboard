// Fotografiertes Blatt (Kassenzettel, Rechnung, Verdienstnachweis) zuschneiden und gerade ziehen,
// wie eine Scanner-App, aber ohne Zusatzbibliothek und nur im Browser:
// 1. Blatt finden: hell und farblos gegen den Hintergrund (Tisch, Ordner), größte zusammenhängende Fläche,
//    vier Ecken daraus. 2. Ecken lassen sich von Hand verschieben. 3. Perspektive entzerren (Homographie),
//    Schrift aufrecht drehen (Zeilen liegen waagerecht). Ergebnis: JPEG.

const WORK = 480;   // Kantenlänge für die Suche (klein = schnell)

/** Bild (Blob/File) laden. */
async function bitmapOf(blob) {
  return createImageBitmap(blob, { imageOrientation: "from-image" }).catch(() => createImageBitmap(blob));
}

function smallCanvas(bitmap, max = WORK) {
  const s = Math.min(1, max / Math.max(bitmap.width, bitmap.height));
  const c = document.createElement("canvas");
  c.width = Math.max(1, Math.round(bitmap.width * s));
  c.height = Math.max(1, Math.round(bitmap.height * s));
  c.getContext("2d").drawImage(bitmap, 0, 0, c.width, c.height);
  return { canvas: c, scale: s };
}

/** Schwelle nach Otsu auf einem Histogramm (256 Stufen). */
export function otsu(hist, total) {
  let sum = 0;
  for (let i = 0; i < 256; i++) sum += i * hist[i];
  let sumB = 0, wB = 0, best = 0, threshold = 128;
  for (let t = 0; t < 256; t++) {
    wB += hist[t];
    if (!wB) continue;
    const wF = total - wB;
    if (!wF) break;
    sumB += t * hist[t];
    const mB = sumB / wB, mF = (sum - sumB) / wF;
    const between = wB * wF * (mB - mF) ** 2;
    if (between > best) { best = between; threshold = t; }
  }
  return threshold;
}

/**
 * Ecken des Blatts in einem RGBA-Bild (w × h). Papier = hell und wenig Farbe.
 * @returns {{corners: [number, number][], share: number} | null} Ecken oben-links, oben-rechts, unten-rechts, unten-links
 */
export function findPaper(rgba, w, h) {
  const n = w * h;
  // Papier ist farblos (weiß bis grau im Schatten), Tisch und Teppich haben Farbe, Ordner sind dunkel.
  // Schwelle für die Helligkeit nach Otsu nur über die farblosen Pixel: trennt Papier (auch im Schatten) von Schwarz.
  const gray = new Uint8Array(n), plain = new Uint8Array(n);
  const hist = new Uint32Array(256);
  let count = 0;
  for (let i = 0; i < n; i++) {
    const r = rgba[i * 4], g = rgba[i * 4 + 1], b = rgba[i * 4 + 2];
    const max = Math.max(r, g, b), min = Math.min(r, g, b);
    gray[i] = (r + g + b) / 3;
    if (max - min < Math.max(28, max * 0.16)) { plain[i] = 1; hist[gray[i]]++; count++; }
  }
  // Schatten auf dem Blatt: nicht nach Otsu (trennt sonst Licht und Schatten), sondern relativ zum hellsten Papier
  let acc = 0, p90 = 255;
  for (let v = 255; v >= 0; v--) { acc += hist[v]; if (acc >= count * 0.1) { p90 = v; break; } }
  const t = Math.max(55, Math.round(p90 * 0.42));
  const mask = new Uint8Array(n);
  for (let i = 0; i < n; i++) mask[i] = plain[i] && gray[i] > t ? 1 : 0;
  // Schrift (dunkle Punkte im Blatt) schließen: 2× dehnen, 2× schrumpfen
  const morph = (src, grow) => {
    const out = new Uint8Array(n);
    for (let y = 0; y < h; y++) {
      for (let x = 0; x < w; x++) {
        let hit = grow ? 0 : 1;
        for (let dy = -1; dy <= 1 && hit === (grow ? 0 : 1); dy++) {
          const yy = y + dy;
          if (yy < 0 || yy >= h) { if (!grow) hit = 0; continue; }
          for (let dx = -1; dx <= 1; dx++) {
            const xx = x + dx;
            if (xx < 0 || xx >= w) { if (!grow) { hit = 0; break; } continue; }
            const v = src[yy * w + xx];
            if (grow && v) { hit = 1; break; }
            if (!grow && !v) { hit = 0; break; }
          }
        }
        out[y * w + x] = hit;
      }
    }
    return out;
  };
  let m = morph(morph(mask, true), true);
  m = morph(morph(m, false), false);
  // größte zusammenhängende Fläche
  const label = new Int32Array(n).fill(-1);
  let bestId = -1, bestSize = 0;
  const stack = new Int32Array(n);
  for (let i = 0, id = 0; i < n; i++) {
    if (!m[i] || label[i] >= 0) continue;
    let top = 0, size = 0;
    stack[top++] = i; label[i] = id;
    while (top) {
      const p = stack[--top]; size++;
      const x = p % w, y = (p - x) / w;
      if (x > 0 && m[p - 1] && label[p - 1] < 0) { label[p - 1] = id; stack[top++] = p - 1; }
      if (x < w - 1 && m[p + 1] && label[p + 1] < 0) { label[p + 1] = id; stack[top++] = p + 1; }
      if (y > 0 && m[p - w] && label[p - w] < 0) { label[p - w] = id; stack[top++] = p - w; }
      if (y < h - 1 && m[p + w] && label[p + w] < 0) { label[p + w] = id; stack[top++] = p + w; }
    }
    if (size > bestSize) { bestSize = size; bestId = id; }
    id++;
  }
  const share = bestSize / n;
  if (bestId < 0 || share < 0.08) return null;
  const quad = fitEdges(gray, m, w, h);
  if (quad) return { corners: quad, share };
  // Ecken: Punkte der Fläche mit kleinstem/größtem x+y bzw. x−y
  let tl = [0, 0], tr = [0, 0], br = [0, 0], bl = [0, 0];
  let sMin = Infinity, sMax = -Infinity, dMin = Infinity, dMax = -Infinity;
  for (let p = 0; p < n; p++) {
    if (label[p] !== bestId) continue;
    const x = p % w, y = (p - x) / w;
    const s = x + y, d = x - y;
    if (s < sMin) { sMin = s; tl = [x, y]; }
    if (s > sMax) { sMax = s; br = [x + 1, y + 1]; }
    if (d > dMax) { dMax = d; tr = [x + 1, y]; }
    if (d < dMin) { dMin = d; bl = [x, y + 1]; }
  }
  return { corners: [tl, tr, br, bl], share };
}

/**
 * Vier Kanten des Blatts per Hough-Transformation: kräftige, fast waagerechte bzw. senkrechte Linien.
 * Aus je bis zu 6 Kandidaten wird das Viereck gewählt, das möglichst groß ist, fast nur Papier enthält
 * und an echten Kanten liegt. So stören Papier dahinter (Ordner, Stapel) oder Schatten weniger.
 * @returns Ecken oder null
 */
export function fitEdges(gray, paper, w, h) {
  // Sobel auf leicht geglättetem Bild
  const g = new Float32Array(w * h);
  for (let y = 1; y < h - 1; y++) for (let x = 1; x < w - 1; x++) {
    let s = 0;
    for (let dy = -1; dy <= 1; dy++) for (let dx = -1; dx <= 1; dx++) s += gray[(y + dy) * w + x + dx];
    g[y * w + x] = s / 9;
  }
  const mag = new Float32Array(w * h), ang = new Float32Array(w * h);
  const mags = [];
  for (let y = 2; y < h - 2; y++) for (let x = 2; x < w - 2; x++) {
    const i = y * w + x;
    const gx = g[i - w + 1] + 2 * g[i + 1] + g[i + w + 1] - g[i - w - 1] - 2 * g[i - 1] - g[i + w - 1];
    const gy = g[i + w - 1] + 2 * g[i + w] + g[i + w + 1] - g[i - w - 1] - 2 * g[i - w] - g[i - w + 1];
    mag[i] = Math.hypot(gx, gy); ang[i] = Math.atan2(gy, gx);
    // Rand der Papierfläche zählt mit, auch wo der Helligkeitssprung schwach ist (Schatten)
    const px = paper[i - w + 1] + 2 * paper[i + 1] + paper[i + w + 1] - paper[i - w - 1] - 2 * paper[i - 1] - paper[i + w - 1];
    const py = paper[i + w - 1] + 2 * paper[i + w] + paper[i + w + 1] - paper[i - w - 1] - 2 * paper[i - w] - paper[i - w + 1];
    if (px || py) {
      const pm = Math.hypot(px, py) * 120;
      if (pm > mag[i]) { mag[i] = pm; ang[i] = Math.atan2(py, px); }
    }
    if (mag[i] > 0) mags.push(mag[i]);
  }
  if (mags.length < 100) return null;
  mags.sort((a, b) => a - b);
  const minMag = mags[Math.floor(mags.length * 0.85)];
  const diag = Math.ceil(Math.hypot(w, h));
  const SPAN = 25;   // Grad Abweichung von waagerecht/senkrecht
  // Linien: rho = x·cosθ + y·sinθ; senkrecht θ≈0°, waagerecht θ≈90°
  const lines = (base) => {
    const thetas = [];
    for (let d = -SPAN; d <= SPAN; d++) thetas.push(((base + d) * Math.PI) / 180);
    const acc = new Float32Array(thetas.length * (2 * diag + 1));
    for (let y = 2; y < h - 2; y++) for (let x = 2; x < w - 2; x++) {
      const i = y * w + x;
      if (mag[i] < minMag) continue;
      thetas.forEach((t, k) => {
        // Kante muss quer zur Linie verlaufen (Gradient ≈ Normale der Linie)
        let diff = Math.abs(ang[i] - t) % Math.PI;
        diff = Math.min(diff, Math.PI - diff);
        if (diff > 0.35) return;
        const rho = Math.round(x * Math.cos(t) + y * Math.sin(t)) + diag;
        acc[k * (2 * diag + 1) + rho] += mag[i];
      });
    }
    // stärkste Spitzen, Nachbarn unterdrücken
    const peaks = [];
    const used = new Uint8Array(acc.length);
    for (let round = 0; round < 20; round++) {
      let best = -1, bv = 0;
      for (let j = 0; j < acc.length; j++) if (!used[j] && acc[j] > bv) { bv = acc[j]; best = j; }
      if (best < 0) break;
      const k = Math.floor(best / (2 * diag + 1)), rho = (best % (2 * diag + 1)) - diag;
      peaks.push({ t: thetas[k], rho, v: bv });
      for (let kk = Math.max(0, k - 5); kk <= Math.min(thetas.length - 1, k + 5); kk++) {
        for (let r = rho - 8; r <= rho + 8; r++) { const jj = kk * (2 * diag + 1) + r + diag; if (jj >= 0 && jj < acc.length) used[jj] = 1; }
      }
    }
    // Nur Linien am Rand der Papierfläche: auf einer Seite Papier, auf der anderen nicht (Textzeilen und
    // Tabellenlinien haben beidseits Papier). Außerhalb des Bildes zählt als „kein Papier“.
    return peaks.filter((l) => {
      const c = Math.cos(l.t), sn = Math.sin(l.t);
      let a = 0, b = 0, cnt = 0;
      for (let u = -diag; u <= diag; u += 3) {
        const x0 = l.rho * c - u * sn, y0 = l.rho * sn + u * c;
        if (x0 < 0 || y0 < 0 || x0 >= w || y0 >= h) continue;
        const side = (o) => { const x = Math.round(x0 + o * c), y = Math.round(y0 + o * sn); return x >= 0 && y >= 0 && x < w && y < h && paper[y * w + x] ? 1 : 0; };
        a += side(5); b += side(-5); cnt++;
      }
      return cnt > 10 && Math.abs(a - b) / cnt > 0.25;
    });
  };
  const vert = lines(0), horiz = lines(90);
  if (vert.length < 2 || horiz.length < 2) return null;
  const cross = (a, b) => {
    const det = Math.cos(a.t) * Math.sin(b.t) - Math.sin(a.t) * Math.cos(b.t);
    if (Math.abs(det) < 1e-6) return null;
    return [(a.rho * Math.sin(b.t) - b.rho * Math.sin(a.t)) / det, (b.rho * Math.cos(a.t) - a.rho * Math.cos(b.t)) / det];
  };
  const xAt = (l, y) => (l.rho - y * Math.sin(l.t)) / Math.cos(l.t);
  const yAt = (l, x) => (l.rho - x * Math.cos(l.t)) / Math.sin(l.t);
  const maxV = Math.max(...vert.map((l) => l.v), ...horiz.map((l) => l.v));
  let best = null, bestScore = 0;
  for (const L of vert) for (const R of vert) {
    if (xAt(L, h / 2) >= xAt(R, h / 2) - w * 0.25) continue;
    for (const T of horiz) for (const B of horiz) {
      if (yAt(T, w / 2) >= yAt(B, w / 2) - h * 0.25) continue;
      const q = [cross(L, T), cross(R, T), cross(R, B), cross(L, B)];
      if (q.some((p) => !p || p[0] < -w * 0.05 || p[0] > w * 1.05 || p[1] < -h * 0.05 || p[1] > h * 1.05)) continue;
      // Anteil Papier im Viereck (Stichproben)
      let inside = 0, total = 0;
      for (let a = 0.04; a < 1; a += 0.06) for (let b = 0.04; b < 1; b += 0.06) {
        const top = [q[0][0] + (q[1][0] - q[0][0]) * a, q[0][1] + (q[1][1] - q[0][1]) * a];
        const bot = [q[3][0] + (q[2][0] - q[3][0]) * a, q[3][1] + (q[2][1] - q[3][1]) * a];
        const x = Math.round(top[0] + (bot[0] - top[0]) * b), y = Math.round(top[1] + (bot[1] - top[1]) * b);
        total++;
        if (x >= 0 && y >= 0 && x < w && y < h && paper[y * w + x]) inside++;
      }
      const frac = inside / total;
      if (frac < 0.7) continue;
      const area = Math.abs((q[0][0] * q[1][1] - q[1][0] * q[0][1]) + (q[1][0] * q[2][1] - q[2][0] * q[1][1])
        + (q[2][0] * q[3][1] - q[3][0] * q[2][1]) + (q[3][0] * q[0][1] - q[0][0] * q[3][1])) / 2 / (w * h);
      const edge = (L.v + R.v + T.v + B.v) / (4 * maxV);
      // Gegenüberliegende Kanten sind fast parallel (leichte Schräge durch die Perspektive ist erlaubt)
      const tilt = (Math.abs(L.t - R.t) + Math.abs(T.t - B.t)) * 180 / Math.PI;
      const score = area * frac ** 6 * (0.3 + edge) / (1 + (tilt / 15) ** 2);
      if (score > bestScore) { bestScore = score; best = q; }
    }
  }
  if (!best || bestScore < 0.05) return null;
  return best.map(([x, y]) => [Math.max(0, Math.min(w, x)), Math.max(0, Math.min(h, y))]);
}

/** Blatt im Foto suchen. Ecken in Pixeln des Originals; ohne Treffer: ganzes Bild. */
export async function detectPaper(blob) {
  const bitmap = await bitmapOf(blob);
  const { canvas, scale } = smallCanvas(bitmap);
  const data = canvas.getContext("2d").getImageData(0, 0, canvas.width, canvas.height).data;
  const found = findPaper(data, canvas.width, canvas.height);
  const W = bitmap.width, H = bitmap.height;
  const whole = [[0, 0], [W, 0], [W, H], [0, H]];
  const corners = found && found.share < 0.97 ? found.corners.map(([x, y]) => [Math.min(W, x / scale), Math.min(H, y / scale)]) : whole;
  return { bitmap, corners, found: !!found && found.share < 0.97 };
}

/** Homographie, die das Einheitsquadrat (0,0),(1,0),(1,1),(0,1) auf die vier Punkte abbildet. */
function squareToQuad([[x0, y0], [x1, y1], [x2, y2], [x3, y3]]) {
  const dx1 = x1 - x2, dx2 = x3 - x2, dx3 = x0 - x1 + x2 - x3;
  const dy1 = y1 - y2, dy2 = y3 - y2, dy3 = y0 - y1 + y2 - y3;
  let g = 0, hh = 0;
  if (dx3 !== 0 || dy3 !== 0) {
    const det = dx1 * dy2 - dx2 * dy1;
    g = (dx3 * dy2 - dx2 * dy3) / det;
    hh = (dx1 * dy3 - dx3 * dy1) / det;
  }
  return [x1 - x0 + g * x1, x3 - x0 + hh * x3, x0, y1 - y0 + g * y1, y3 - y0 + hh * y3, y0, g, hh];
}

const dist = (a, b) => Math.hypot(a[0] - b[0], a[1] - b[1]);

/**
 * Blatt entzerren: die vier Ecken werden zu einem Rechteck (Größe aus den Kantenlängen, längste Seite höchstens max).
 * @returns HTMLCanvasElement
 */
export function warp(bitmap, corners, max = 2200) {
  const [tl, tr, br, bl] = corners;
  let w = (dist(tl, tr) + dist(bl, br)) / 2;
  let h = (dist(tl, bl) + dist(tr, br)) / 2;
  const s = Math.min(1, max / Math.max(w, h));
  w = Math.max(1, Math.round(w * s)); h = Math.max(1, Math.round(h * s));
  // Quelle als Pixel (nur der Ausschnitt um das Blatt, spart Speicher)
  const minX = Math.max(0, Math.floor(Math.min(tl[0], tr[0], br[0], bl[0])));
  const minY = Math.max(0, Math.floor(Math.min(tl[1], tr[1], br[1], bl[1])));
  const maxX = Math.min(bitmap.width, Math.ceil(Math.max(tl[0], tr[0], br[0], bl[0])));
  const maxY = Math.min(bitmap.height, Math.ceil(Math.max(tl[1], tr[1], br[1], bl[1])));
  const sw = Math.max(1, maxX - minX), sh = Math.max(1, maxY - minY);
  const src = document.createElement("canvas");
  src.width = sw; src.height = sh;
  src.getContext("2d").drawImage(bitmap, minX, minY, sw, sh, 0, 0, sw, sh);
  const sp = src.getContext("2d").getImageData(0, 0, sw, sh).data;
  const out = document.createElement("canvas");
  out.width = w; out.height = h;
  const ctx = out.getContext("2d");
  const img = ctx.createImageData(w, h);
  const d = img.data;
  const [a, b, c, dd, e, f, g, hh] = squareToQuad(corners);
  for (let y = 0; y < h; y++) {
    const v = (y + 0.5) / h;
    for (let x = 0; x < w; x++) {
      const u = (x + 0.5) / w;
      const z = g * u + hh * v + 1;
      let sx = (a * u + b * v + c) / z - minX - 0.5;
      let sy = (dd * u + e * v + f) / z - minY - 0.5;
      sx = Math.max(0, Math.min(sw - 1.001, sx)); sy = Math.max(0, Math.min(sh - 1.001, sy));
      const x0 = sx | 0, y0 = sy | 0, fx = sx - x0, fy = sy - y0;
      const i00 = (y0 * sw + x0) * 4, i10 = i00 + 4, i01 = i00 + sw * 4, i11 = i01 + 4;
      const o = (y * w + x) * 4;
      for (let k = 0; k < 3; k++) {
        d[o + k] = (sp[i00 + k] * (1 - fx) + sp[i10 + k] * fx) * (1 - fy) + (sp[i01 + k] * (1 - fx) + sp[i11 + k] * fx) * fy;
      }
      d[o + 3] = 255;
    }
  }
  ctx.putImageData(img, 0, 0);
  return out;
}

/** Um Vierteldrehungen im Uhrzeigersinn drehen. */
export function rotate(canvas, quarters) {
  const q = ((quarters % 4) + 4) % 4;
  if (!q) return canvas;
  const out = document.createElement("canvas");
  out.width = q % 2 ? canvas.height : canvas.width;
  out.height = q % 2 ? canvas.width : canvas.height;
  const ctx = out.getContext("2d");
  ctx.translate(out.width / 2, out.height / 2);
  ctx.rotate((q * Math.PI) / 2);
  ctx.drawImage(canvas, -canvas.width / 2, -canvas.height / 2);
  return out;
}

/**
 * Liegen die Textzeilen waagerecht? Vergleicht, wie stark sich dunkle Pixel zeilen- bzw. spaltenweise
 * bündeln (Textzeilen ergeben ein ausgeprägtes Streifenmuster). true = um 90° drehen.
 */
export function textIsVertical(rgba, w, h) {
  const rows = new Float64Array(h), cols = new Float64Array(w);
  let sum = 0;
  for (let i = 0; i < w * h; i++) sum += rgba[i * 4] + rgba[i * 4 + 1] + rgba[i * 4 + 2];
  const mean = sum / (w * h);
  for (let y = 0; y < h; y++) {
    for (let x = 0; x < w; x++) {
      const i = (y * w + x) * 4;
      if (rgba[i] + rgba[i + 1] + rgba[i + 2] < mean * 0.75) { rows[y]++; cols[x]++; }
    }
  }
  // Streifigkeit: mittlerer Unterschied benachbarter Werte, bezogen auf die Länge
  const stripes = (arr, len) => { let s = 0; for (let i = 1; i < arr.length; i++) s += Math.abs(arr[i] - arr[i - 1]); return s / Math.max(1, len) / Math.max(1, arr.length); };
  return stripes(cols, h) > stripes(rows, w) * 1.15;
}

function pixels(canvas, max = 700) {
  const s = Math.min(1, max / Math.max(canvas.width, canvas.height));
  const c = document.createElement("canvas");
  c.width = Math.max(1, Math.round(canvas.width * s)); c.height = Math.max(1, Math.round(canvas.height * s));
  c.getContext("2d").drawImage(canvas, 0, 0, c.width, c.height);
  return { data: c.getContext("2d").getImageData(0, 0, c.width, c.height).data, w: c.width, h: c.height };
}

/**
 * Ungleichmäßiges Licht ausgleichen (Schatten von Hand oder Ordner): Hintergrund = helles Papier,
 * grob geschätzt (Schrift per Maximum-Filter entfernt, dann weichgezeichnet); jedes Pixel wird durch ihn geteilt.
 * Papier wird gleichmäßig hell, Schrift bleibt dunkel. Hilft der Texterkennung und macht das PDF lesbarer.
 */
export function evenLight(canvas) {
  const W = canvas.width, H = canvas.height;
  const k = Math.max(8, Math.round(Math.max(W, H) / 60));   // ein Feld ≈ 1/60 der Seite (größer als Schrift)
  const sw = Math.ceil(W / k), sh = Math.ceil(H / k);
  const src = canvas.getContext("2d").getImageData(0, 0, W, H);
  const d = src.data;
  // hellster Wert je Feld
  let bg = new Float32Array(sw * sh);
  for (let y = 0; y < H; y++) for (let x = 0; x < W; x++) {
    const i = (y * W + x) * 4, v = (d[i] + d[i + 1] + d[i + 2]) / 3, j = ((y / k) | 0) * sw + ((x / k) | 0);
    if (v > bg[j]) bg[j] = v;
  }
  // Maximum der Nachbarn (Lücken durch fette Schrift, Balken), dann zweimal glätten
  const pass = (a, fn) => {
    const out = new Float32Array(sw * sh);
    for (let y = 0; y < sh; y++) for (let x = 0; x < sw; x++) {
      const vals = [];
      for (let dy = -1; dy <= 1; dy++) for (let dx = -1; dx <= 1; dx++) {
        const yy = Math.min(sh - 1, Math.max(0, y + dy)), xx = Math.min(sw - 1, Math.max(0, x + dx));
        vals.push(a[yy * sw + xx]);
      }
      out[y * sw + x] = fn(vals);
    }
    return out;
  };
  const max = (v) => Math.max(...v), mean = (v) => v.reduce((s, x) => s + x, 0) / v.length;
  bg = pass(pass(bg, max), max);
  bg = pass(pass(bg, mean), mean);
  for (let y = 0; y < H; y++) {
    const fy = Math.min(sh - 1.001, Math.max(0, y / k - 0.5)), y0 = fy | 0, ty = fy - y0;
    for (let x = 0; x < W; x++) {
      const fx = Math.min(sw - 1.001, Math.max(0, x / k - 0.5)), x0 = fx | 0, tx = fx - x0;
      const b = (bg[y0 * sw + x0] * (1 - tx) + bg[y0 * sw + x0 + 1] * tx) * (1 - ty)
        + (bg[(y0 + 1) * sw + x0] * (1 - tx) + bg[(y0 + 1) * sw + x0 + 1] * tx) * ty;
      const f = 245 / Math.max(40, b);
      const i = (y * W + x) * 4;
      d[i] = Math.min(255, d[i] * f); d[i + 1] = Math.min(255, d[i + 1] * f); d[i + 2] = Math.min(255, d[i + 2] * f);
    }
  }
  canvas.getContext("2d").putImageData(src, 0, 0);
  return canvas;
}

/** Entzerren und Schrift waagerecht legen (ob oben oder unten, klärt danach die Texterkennung). */
export function straighten(bitmap, corners, turns = null) {
  const flat = evenLight(warp(bitmap, corners));
  if (turns === null) {
    const { data, w, h } = pixels(flat);
    turns = textIsVertical(data, w, h) ? 1 : 0;
  }
  return { canvas: rotate(flat, turns), turns };
}

export const toJpeg = (canvas, quality = 0.9) => new Promise((r) => canvas.toBlob((b) => r(b), "image/jpeg", quality));

/**
 * Text liegt auf dem Kopf? Wenige erkannte Wörter deuten darauf hin; dann 180° gedreht erneut erkennen.
 * @param ocr (blob) → Text
 */
export async function readUpright(blob, ocr, enough = 12) {
  const words = (t) => (t.match(/[A-Za-zÄÖÜäöüß]{4,}/g) || []).length;
  const text = await ocr(blob);
  if (words(text) >= enough) return { text, blob };
  const turned = await toJpeg(rotate(await toCanvas(blob), 2));
  const text2 = await ocr(turned);
  return words(text2) > words(text) ? { text: text2, blob: turned } : { text, blob };
}

async function toCanvas(blob) {
  const bm = await bitmapOf(blob);
  const c = document.createElement("canvas");
  c.width = bm.width; c.height = bm.height;
  c.getContext("2d").drawImage(bm, 0, 0);
  return c;
}

/**
 * Zuschneiden mit Kontrolle: Ecken werden gefunden und können verschoben werden; danach Ergebnis mit „↻ Drehen“.
 * @returns Blob (JPEG, zugeschnitten) | das Original („Ganzes Foto“) | null (Abbrechen)
 */
export function cropDialog(blob, { title = "Blatt zuschneiden" } = {}) {
  return new Promise(async (resolve) => {
    const { bitmap, corners, found } = await detectPaper(blob);
    const overlay = document.createElement("div");
    overlay.className = "scan";
    overlay.setAttribute("role", "dialog");
    overlay.setAttribute("aria-label", title);
    const close = (result) => { overlay.remove(); document.removeEventListener("keydown", onKey); resolve(result); };
    const onKey = (e) => { if (e.key === "Escape") close(null); };
    document.addEventListener("keydown", onKey);
    const button = (label, cls, fn) => { const b = document.createElement("button"); b.type = "button"; b.className = cls; b.textContent = label; b.onclick = fn; return b; };
    const head = document.createElement("p");
    head.className = "scan-hint";
    const stage = document.createElement("div");
    stage.className = "scan-stage";
    const bar = document.createElement("div");
    bar.className = "scan-bar";
    overlay.append(head, stage, bar);
    document.body.append(overlay);

    let pts = corners.map((p) => [...p]);
    let turns = null;

    // --- Schritt 1: Ecken ---
    const editCorners = () => {
      head.textContent = found ? "Ecken des Blatts prüfen – bei Bedarf an den Punkten ziehen." : "Kein Blatt erkannt – Ecken an die Ränder des Blatts ziehen.";
      const view = document.createElement("canvas");
      const box = stage.getBoundingClientRect();
      const s = Math.min((box.width || innerWidth) / bitmap.width, (box.height || innerHeight * 0.7) / bitmap.height);
      view.width = Math.round(bitmap.width * s); view.height = Math.round(bitmap.height * s);
      const ctx = view.getContext("2d");
      const draw = () => {
        ctx.drawImage(bitmap, 0, 0, view.width, view.height);
        ctx.fillStyle = "rgba(0,0,0,.45)";
        ctx.beginPath();
        ctx.rect(0, 0, view.width, view.height);
        pts.forEach(([x, y], i) => (i ? ctx.lineTo(x * s, y * s) : ctx.moveTo(x * s, y * s)));
        ctx.closePath();
        ctx.fill("evenodd");
        ctx.strokeStyle = "#4f7cff"; ctx.lineWidth = 3;
        ctx.beginPath();
        pts.forEach(([x, y], i) => (i ? ctx.lineTo(x * s, y * s) : ctx.moveTo(x * s, y * s)));
        ctx.closePath(); ctx.stroke();
        for (const [x, y] of pts) {
          ctx.beginPath(); ctx.arc(x * s, y * s, 12, 0, Math.PI * 2);
          ctx.fillStyle = "rgba(255,255,255,.9)"; ctx.fill(); ctx.stroke();
        }
      };
      let drag = -1;
      const at = (ev) => { const r = view.getBoundingClientRect(); return [(ev.clientX - r.left) * (view.width / r.width) / s, (ev.clientY - r.top) * (view.height / r.height) / s]; };
      view.addEventListener("pointerdown", (ev) => {
        const p = at(ev);
        let best = -1, bd = Infinity;
        pts.forEach((q, i) => { const d0 = dist(p, q) * s; if (d0 < bd) { bd = d0; best = i; } });
        if (bd < 48) { drag = best; view.setPointerCapture(ev.pointerId); ev.preventDefault(); }
      });
      view.addEventListener("pointermove", (ev) => {
        if (drag < 0) return;
        const [x, y] = at(ev);
        pts[drag] = [Math.max(0, Math.min(bitmap.width, x)), Math.max(0, Math.min(bitmap.height, y))];
        draw();
      });
      view.addEventListener("pointerup", () => { drag = -1; });
      view.style.touchAction = "none";
      stage.replaceChildren(view);
      draw();
      bar.replaceChildren(
        button("Abbrechen", "btn secondary", () => close(null)),
        button("Ganzes Foto", "btn secondary", () => close(blob)),
        button("Zuschneiden", "btn", () => result()));
    };

    // --- Schritt 2: Ergebnis ---
    let flat = null;
    const result = () => {
      head.textContent = "So wird das Blatt gespeichert. Steht es auf dem Kopf oder quer: drehen.";
      const r = straighten(bitmap, pts, turns);
      turns = r.turns;
      flat = r.canvas;
      const show = () => {
        const img = document.createElement("img");
        img.alt = "Zugeschnittenes Blatt";
        img.src = flat.toDataURL("image/jpeg", 0.7);
        stage.replaceChildren(img);
      };
      show();
      bar.replaceChildren(
        button("Ecken ändern", "btn secondary", () => { turns = null; editCorners(); }),
        button("↻ Drehen", "btn secondary", () => { flat = rotate(flat, 1); turns = (turns + 1) % 4; show(); }),
        button("Übernehmen", "btn", async () => close(await toJpeg(flat))));
    };

    // Erkannt: gleich das Ergebnis zeigen, sonst erst die Ecken
    // Immer erst die Ecken zeigen: bei Ordnern oder Stapeln kann Papier dahinter mit erkannt werden
    requestAnimationFrame(() => editCorners());
  });
}
