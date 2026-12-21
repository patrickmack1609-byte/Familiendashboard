import test from "node:test";
import assert from "node:assert/strict";
import { rechenaufgabe, buchstabenaufgabe, antworten, naechsterStand, wortSauber, wortSprechen, menge } from "../../public/spiele-aufgaben.js";
import { STROKES, LETTERS, DIGITS, ANLAUT, WORDS } from "../../public/buchstaben.js";

test("Rechenaufgaben stimmen und bleiben im Zahlenraum", () => {
  const soll = { zaehlen: (a) => a.a, plus: (a) => a.a + a.b, minus: (a) => a.a - a.b, mal: (a) => a.a * a.b, teilen: (a) => a.a / a.b };
  const grenze = { zaehlen: [5, 10], plus: [5, 10], minus: [5, 10], mal: [8, 12], teilen: [8, 12] };
  for (const art of Object.keys(soll)) for (const level of [1, 2]) for (let i = 0; i < 500; i++) {
    const a = rechenaufgabe(art, level);
    assert.equal(a.richtig, soll[art](a));
    assert.ok(a.richtig >= 1 && Math.max(a.a, a.richtig) <= grenze[art][level - 1], `${art} ${a.term}`);
    assert.equal(new Set(a.auswahl).size, 3);
    assert.ok(a.auswahl.includes(a.richtig));
    assert.ok(!/undefined|NaN/.test(a.frage), a.frage);
  }
});

test("Antworten an den Rändern", () => {
  for (const n of [0, 1, 12]) { const w = antworten(n); assert.equal(w.length, 3); assert.ok(w.every((x) => x >= 0 && x <= 12)); }
});

test("Buchstaben finden: richtige Antwort dabei, nichts Gleichklingendes", () => {
  for (let i = 0; i < 1000; i++) {
    const a = buchstabenaufgabe(2);
    assert.equal(a.auswahl.length, 5);
    assert.equal(new Set(a.auswahl).size, 5);
    assert.ok(a.auswahl.includes(a.richtig));
    if (a.richtig === "F") assert.ok(!a.auswahl.includes("W"));
  }
});

test("Stufe steigt nach fünf Treffern und sinkt nach drei Fehlern", () => {
  let s;
  for (let i = 0; i < 5; i++) s = naechsterStand(s, true);
  assert.deepEqual(s, { level: 2, serie: 0 });
  for (let i = 0; i < 3; i++) s = naechsterStand(s, false);
  assert.deepEqual(s, { level: 1, serie: 0 });
});

test("Jeder Buchstabe, jede Ziffer und jedes Wort lässt sich schreiben", () => {
  for (const z of [...LETTERS, ...DIGITS]) assert.ok(STROKES[z]?.length, z);
  for (const b of LETTERS) assert.equal(ANLAUT[b][1][0], b);
  for (const [, w] of WORDS) for (const b of w.toUpperCase()) assert.ok(STROKES[b], w);
});

test("Wörter säubern und sprechen", () => {
  assert.equal(wortSauber("Käse 3!"), "KÄSE");
  assert.equal(wortSprechen("OMA"), "Oma");
  assert.equal(menge(1, ["🍓", "Erdbeere", "Erdbeeren", "f"]), "eine Erdbeere");
});
