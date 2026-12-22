import test from "node:test";
import assert from "node:assert/strict";
import { rechenaufgabe, buchstabenaufgabe, antworten, naechsterStand, wortSauber, wortSprechen, menge } from "../../public/spiele-aufgaben.js";
import { RAETSEL, raetselaufgabe, PAARE, SZENEN } from "../../public/raetsel-aufgaben.js";
import { UHR, UHR_STUFEN, uhraufgabe, zeitSagen, zeitZiffern, zeitAusWinkel } from "../../public/uhr-aufgaben.js";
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

test("Rätsel: genau eine richtige Antwort, keine doppelten, nichts Undefiniertes", () => {
  for (const art of Object.keys(RAETSEL)) for (const level of [1, 2]) for (let i = 0; i < 400; i++) {
    const a = raetselaufgabe(art, level);
    assert.ok(!/undefined|NaN/.test(JSON.stringify(a) + a.frage + (a.satz ?? "")), art);
    if (!a.auswahl) continue;
    assert.equal(new Set(a.auswahl).size, a.auswahl.length, art);
    assert.ok(a.auswahl.includes(a.richtig), art);
    for (const w of a.auswahl) assert.ok(!/undefined/.test(a.falsch(w)), art);
  }
});

test("Zahlenreihen haben gleiche Schritte und bleiben im Zahlenraum", () => {
  for (const level of [1, 2]) for (let i = 0; i < 500; i++) {
    const { zahlen, luecke, richtig } = raetselaufgabe("reihe", level);
    assert.ok(zahlen.every((z, n) => n < 2 || z - zahlen[n - 1] === zahlen[1] - zahlen[0]));
    assert.ok(Math.min(...zahlen) >= 1 && Math.max(...zahlen) <= (level > 1 ? 20 : 10), zahlen.join());
    assert.equal(zahlen[luecke], richtig);
  }
});

test("Muster geht mit der richtigen Antwort weiter und ist zweimal ganz zu sehen", () => {
  for (const level of [1, 2]) for (let i = 0; i < 300; i++) {
    const { form, folge, richtig } = raetselaufgabe("muster", level);
    const ganz = [...folge, richtig];
    assert.ok(folge.length >= 2 * form.length);
    assert.ok(ganz.every((b, n) => n < form.length || b === ganz[n - form.length]));
  }
});

test("Was fehlt: das fehlende Bild wurde gezeigt, die falschen nicht", () => {
  for (let i = 0; i < 300; i++) {
    const a = raetselaufgabe("fehlt", 2);
    assert.equal(a.rest.length, a.gezeigt.length - 1);
    assert.ok(a.gezeigt.includes(a.richtig) && !a.rest.includes(a.richtig));
    assert.ok(a.auswahl.every((b) => b === a.richtig || !a.gezeigt.includes(b)));
  }
});

test("Fehlerbild: angegebene Zahl der Unterschiede, Paare eindeutig", () => {
  for (const level of [1, 2]) for (let i = 0; i < 300; i++) {
    const a = raetselaufgabe("fehler", level);
    assert.equal(a.dinge.filter((d) => d.art).length, a.anzahl);
    assert.ok(a.dinge.every((d) => (d.art === "farbe" || !d.art) === (d.bild === d.rechts)));
  }
  assert.equal(new Set(PAARE.map((p) => p[2])).size, PAARE.length);
  for (const s of Object.values(SZENEN)) assert.equal(s.length, 10);
});

test("Uhrzeiten sagen und zeigen", () => {
  const soll = { 0: "zwölf Uhr", 60: "ein Uhr", 180: "drei Uhr", 195: "viertel vier", 210: "halb vier", 225: "dreiviertel vier", 690: "halb zwölf", 30: "halb eins", 705: "dreiviertel zwölf", 15: "viertel eins", 750: "halb eins" };
  for (const [t, text] of Object.entries(soll)) assert.equal(zeitSagen(Number(t)), text);
  assert.equal(zeitZiffern(0), "12:00");
  assert.equal(zeitZiffern(210), "3:30");
});

test("Zeiger drehen rastet ein, auch über die Zwölf", () => {
  assert.equal(zeitAusWinkel(92, 60), 180);
  assert.equal(zeitAusWinkel(104, 30), 210);
  assert.equal(zeitAusWinkel(358, 60), 0);
});

test("Uhr-Aufgaben: Raster je Stufe, eindeutige Antworten, Stellen beginnt nie auf der Lösung", () => {
  for (const art of Object.keys(UHR)) for (let level = 1; level <= UHR_STUFEN[art]; level++) for (let i = 0; i < 500; i++) {
    const a = uhraufgabe(art, level);
    assert.ok(!/undefined|NaN/.test(JSON.stringify(a) + a.frage + a.satz), art);
    if (art !== "uhrtag") assert.equal(a.zeit % [60, 30, 15][level - 1], 0);
    if (art === "uhrstellen") { assert.notEqual(a.start, a.richtig); assert.equal(a.start % 60, 0); continue; }
    assert.ok(a.auswahl.length >= 3 && new Set(a.auswahl).size === a.auswahl.length && a.auswahl.includes(a.richtig), art);
    for (const w of a.auswahl) assert.ok(a.namen[w] && !/undefined/.test(a.falsch(w)));
  }
});
