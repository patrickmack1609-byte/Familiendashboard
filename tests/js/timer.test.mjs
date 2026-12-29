import test from "node:test";
import assert from "node:assert/strict";

globalThis.window ??= globalThis;
globalThis.localStorage ??= { getItem: () => null };
globalThis.document ??= { documentElement: { dataset: {} }, addEventListener() {} };
const { countdown, merge } = await import("../../public/timer.js");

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
