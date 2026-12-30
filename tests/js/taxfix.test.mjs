import test from "node:test";
import assert from "node:assert/strict";
globalThis.window ??= { addEventListener() {}, dispatchEvent() {} };
const { plain, shown, state } = await import("../../public/taxfix.js");

test("Werte zum Einfügen ohne Tausenderpunkt und Einheit", () => {
  assert.equal(plain(6123456, "euro"), "61234,56");
  assert.equal(plain(1400.5, "km"), "1400,5");
  assert.equal(plain(203, "tage"), "203");
  assert.equal(shown(1, "fahrten"), "1 Fahrt");
});
test("Haken gilt nur für den abgehakten Wert", () => {
  const row = { key: "a", value: 203, unit: "tage" };
  assert.deepEqual(state({}, row), { on: false, changed: false });
  assert.deepEqual(state({ a: "203" }, row), { on: true, changed: false });
  assert.deepEqual(state({ a: "201" }, row), { on: false, changed: true });
});
