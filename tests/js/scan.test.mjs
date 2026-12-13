// Blatt im Foto finden (ohne Browser, mit künstlichen Bildern):  node --test tests/js/
import { test } from "node:test";
import assert from "node:assert/strict";
import { findPaper, textIsVertical, otsu } from "../../public/scan.js";

/** Bild w×h: Holz-Hintergrund, darauf ein helles Viereck (Ecken q) mit dunklen Textzeilen. */
function photo(w, h, q, { lines = true, shadow = false } = {}) {
  const rgba = new Uint8ClampedArray(w * h * 4);
  const inside = (x, y) => {
    let sign = 0;
    for (let i = 0; i < 4; i++) {
      const [ax, ay] = q[i], [bx, by] = q[(i + 1) % 4];
      const c = (bx - ax) * (y - ay) - (by - ay) * (x - ax);
      if (c !== 0) { if (sign && Math.sign(c) !== sign) return false; sign = Math.sign(c); }
    }
    return true;
  };
  for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) {
    const i = (y * w + x) * 4;
    let [r, g, b] = [130 + ((x * 7 + y * 3) % 20), 90, 55];
    if (inside(x, y)) {
      const v = shadow ? 235 - Math.round(110 * (1 - x / w)) : 235;
      [r, g, b] = lines && y % 12 < 3 && (x % 40) < 30 ? [40, 40, 40] : [v, v, v - 4];
    }
    rgba.set([r, g, b, 255], i);
  }
  return rgba;
}

const near = (a, b, tol) => Math.abs(a[0] - b[0]) <= tol && Math.abs(a[1] - b[1]) <= tol;

test("Schräg liegendes Blatt auf dem Tisch: vier Ecken", () => {
  const q = [[60, 40], [300, 55], [320, 400], [40, 380]];
  const f = findPaper(photo(380, 450, q), 380, 450);
  assert.ok(f, "Blatt gefunden");
  f.corners.forEach((c, i) => assert.ok(near(c, q[i], 8), `Ecke ${i}: ${c} statt ${q[i]}`));
});

test("Blatt mit Schatten auf einer Hälfte wird ganz gefunden", () => {
  const q = [[50, 50], [330, 50], [330, 420], [50, 420]];
  const f = findPaper(photo(380, 450, q, { shadow: true }), 380, 450);
  assert.ok(f);
  f.corners.forEach((c, i) => assert.ok(near(c, q[i], 10), `Ecke ${i}: ${c} statt ${q[i]}`));
});

test("Kein Blatt im Bild", () => {
  const empty = photo(200, 200, [[-10, -10], [-5, -10], [-5, -5], [-10, -5]]);
  assert.equal(findPaper(empty, 200, 200), null);
});

test("Textzeilen waagerecht oder senkrecht", () => {
  const w = 200, h = 200;
  const page = (vertical) => {
    const rgba = new Uint8ClampedArray(w * h * 4).fill(240);
    for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) {
      const [a, b] = vertical ? [x, y] : [y, x];
      if (a % 12 < 3 && b % 40 < 30) rgba.set([30, 30, 30, 255], (y * w + x) * 4);
    }
    return rgba;
  };
  assert.equal(textIsVertical(page(false), w, h), false);
  assert.equal(textIsVertical(page(true), w, h), true);
});

test("Otsu trennt zwei Helligkeiten", () => {
  const hist = new Uint32Array(256);
  hist[40] = 500; hist[220] = 500;
  const t = otsu(hist, 1000);
  assert.ok(t >= 40 && t < 220);
});
