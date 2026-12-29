import test from "node:test";
import assert from "node:assert/strict";

// Nur so viel Browser, dass public/ui.js in Node läuft
globalThis.window ??= globalThis;
globalThis.localStorage ??= { getItem: () => null };
globalThis.document ??= {
  documentElement: { dataset: {} }, addEventListener() {},
  createElementNS: () => ({ parts: [], setAttribute() {}, append(...x) { this.parts.push(...x); }, get text() { return this.parts.map((p) => p.text ?? p).join(" ").trim(); } }),
};
const { dateIcon } = await import("../../public/ui.js");

test("Kalenderblatt: Datum, Abbuchungstag ohne Jahr und unlesbares Datum", () => {
  assert.equal(dateIcon("2026-12-24T12:00").text, "DEZ 24");
  assert.equal(dateIcon("11-15").text, "NOV 15");
  assert.equal(dateIcon("02-29").text, "FEB 29");
  assert.equal(dateIcon("2027-03-01").text, "MÄR 1");
  // darf nie eine ganze Liste abbrechen (Fixkosten nach dem ersten Posten mit Abbuchungsdatum)
  assert.doesNotThrow(() => dateIcon("kaputt"));
});
