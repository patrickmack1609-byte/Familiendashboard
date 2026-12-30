import test from "node:test";
import assert from "node:assert/strict";

globalThis.window ??= globalThis;
globalThis.localStorage ??= { getItem: () => null };
globalThis.document ??= { documentElement: { dataset: {} }, addEventListener() {} };
const { countdown, merge, pieShare, slicePath } = await import("../../public/timer.js");

test("Restzeit mit und ohne Stunden", () => {
  assert.equal(countdown(180), "3:00");
  assert.equal(countdown(9), "0:09");
  assert.equal(countdown(3725), "1:02:05");
  assert.equal(countdown(-3), "0:00");
});

test("Abfrage: kleine Abweichung hüpft nicht, beendete bleiben weg", () => {
  const first = merge([], [{ id: 1, label: "", seconds: 180, remaining: 180 }], 1000);
  assert.equal(first[0].end, 181_000);
  assert.equal(merge(first, [{ id: 1, label: "", seconds: 180, remaining: 174 }], 6400)[0].end, 181_000);
  assert.equal(merge(first, [{ id: 1, label: "", seconds: 180, remaining: 100 }], 6000)[0].end, 106_000);
  assert.deepEqual(merge(first, [{ id: 1, label: "", seconds: 180, remaining: 170 }], 11000, new Set([1])), []);
  assert.deepEqual(merge(first, [], 6000), []);
});

test("Torte: voll am Anfang, leer am Ende, Farbe nach Anteil", () => {
  assert.deepEqual(pieShare(180, 180), { share: 1, tone: "calm" });
  assert.deepEqual(pieShare(90, 180), { share: 0.5, tone: "calm" });
  assert.deepEqual(pieShare(60, 180), { share: 0.333, tone: "soon" });
  assert.deepEqual(pieShare(18, 180), { share: 0.1, tone: "last" });
  assert.deepEqual(pieShare(0, 180), { share: 0, tone: "last" });
  assert.equal(pieShare(181, 180).share, 1);   // Uhr des Displays geht minimal nach
});

test("Tortenstück: ab 12 Uhr im Uhrzeigersinn leer", () => {
  assert.equal(slicePath(0), "");
  assert.equal(slicePath(0.75), "M50 50L96.00 50.00A46 46 0 1 1 50 4Z");   // ein Viertel weg: Kante bei 3 Uhr
  assert.equal(slicePath(0.25), "M50 50L4.00 50.00A46 46 0 0 1 50 4Z");    // nur noch 9 bis 12 Uhr
  assert.match(slicePath(1), /^M50 4A/);
});
