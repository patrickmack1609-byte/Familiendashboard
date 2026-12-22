// KiTa-Speiseplan lesen:  node --test tests/js/kita-plan.test.mjs
// Positionen wie in echten Speiseplänen (Wochenblatt und Tabelle), von PDF.js geliefert.
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const source = readFileSync(new URL("../../public/kita-plan.js", import.meta.url), "utf8");
const { parseKitaPage } = await import(`data:text/javascript;base64,${Buffer.from(source).toString("base64")}`);

const TODAY = new Date("2026-12-21T12:00:00Z");
const parts = (rows) => rows.map(([x, y, w, s]) => ({ x, y, w, s }));

const HEAD = [[193, 457, 31, "Montag"], [301, 457, 37, "Dienstag"], [411, 457, 36, "Mittwoch"], [516, 457, 48, "Donnerstag"], [635, 457, 29, "Freitag"]];
const TABLE = parts([...HEAD,
  [88, 319, 28, "KW 51"], [73, 308, 57, "14.12 - 18.12"],
  [178, 338, 58, "Feine Kartoffel-"], [176, 326, 53, "Gemüsesuppe"], [232, 326, 7, "(G)"],
  [162, 314, 91, "Semmel vom Bio Bäcker"], [178, 302, 30, "Wagner"], [210, 302, 27, "(A,Weizen)"], [176, 290, 63, "Gemischtes Obst"],
  [272, 326, 95, "mit Schinken-Sahne Soße"], [276, 338, 57, "Gabelspaghetti"], [335, 338, 27, "(A,Weizen)"], [315, 314, 7, "(G)"],
  [287, 302, 63, "Gemischtes Obst"], [289, 290, 50, "Veggie: Sahne-Soße"], [341, 290, 7, "(G)"],
  [88, 236, 28, "KW 52"], [73, 225, 57, "21.12 - 25.12"],
  [194, 265, 27, "Nudeln"], [194, 256, 27, "(A,Weizen)"], [171, 245, 72, "mit Bolognese vom"], [173, 233, 69, "niederbayerischen"],
  [184, 221, 39, "Weiderind"], [226, 221, 5, "(I)"], [185, 209, 45, "Veggie-Bolognese"],
  [391, 231, 40, "Rahmsoße"], [393, 243, 73, "Kartoffelknödel mit"], [433, 231, 34, "(Karotten,G,I)"],
  [515, 231, 48, "Heilig Abend"],
  [131, 154, 495, "Wir wünschen Euch allen frohe Weihnachten und einen guten Rutsch ins Jahr 2027 !!!!"], [521, 76, 37, "Süßspeise"]]);

test("Tabelle: Wochen, Umbrüche, Allergene, vegetarisch, Feiertag", () => {
  assert.deepEqual(parseKitaPage(TABLE, TODAY), [
    { day: "2026-12-14", dishes: ["Feine Kartoffel-Gemüsesuppe", "Semmel vom Bio Bäcker Wagner", "Gemischtes Obst"], veggie: [], note: "" },
    { day: "2026-12-15", dishes: ["Gabelspaghetti mit Schinken-Sahne Soße", "Gemischtes Obst"], veggie: ["Sahne-Soße"], note: "" },
    { day: "2026-12-21", dishes: ["Nudeln mit Bolognese vom niederbayerischen Weiderind"], veggie: ["Veggie-Bolognese"], note: "" },
    { day: "2026-12-23", dishes: ["Kartoffelknödel mit Rahmsoße (Karotten)"], veggie: [], note: "" },
    { day: "2026-12-24", dishes: [], veggie: [], note: "Heilig Abend" },
  ]);
});

test("Tabelle: Jahreswechsel, auch wenn der Plan mitten in der Woche beginnt", () => {
  const plan = (kw, range) => parts([...HEAD, [88, 400, 28, kw], [75, 388, 54, range], [510, 395, 58, "Reis"]]);
  assert.equal(parseKitaPage(plan("KW 53", "28.12 - 01.01"), TODAY)[0].day, "2026-12-31");
  assert.equal(parseKitaPage(plan("KW 1", "07.01 - 08.01"), TODAY)[0].day, "2027-01-07");
  assert.equal(parseKitaPage(plan("KW 52", "21.12 - 25.12"), new Date("2027-01-03T12:00:00Z"))[0].day, "2026-12-24");
});

const SHEET = (info) => parts([
  [362, 716, 30, "Allergene"], [31, 704, 110, "Montag, 21. Dezember 2026"],
  [31, 693, 170, 'Hühnchenbrust "Züricher Art" mit Erbsen'], [362, 693, 42, "GL-b), M, SEL"], [31, 682, 100, "Frisches Obst"], [362, 682, 7, "---"],
  [31, 661, 120, "Vegi: Hokkaido-Möhren Pfanne"],
  [31, 639, 110, "Dienstag, 22. Dezember 2026"], [31, 628, 150, "Weihnachtlicher Kirschstrudel"],
  [31, 574, 110, "Mittwoch, 23. Dezember 2026"], [31, 563, 60, "Wiener Würstel"],
  [31, 509, 110, "Donnerstag, 24. Dezember 2026"], [31, 444, 110, "Freitag, 25. Dezember 2026"],
  [126, 363, 11, "EU"], [126, 350, 54, "Zertifizierung"], [39, 324, 103, "Informationen und Aktuelles:"], [31, 294, 325, info]]);

test("Wochenblatt: Gerichte je Tag, Allergen-Spalte zählt nicht", () => {
  const days = parseKitaPage(SHEET("Guten Appetit"), TODAY);
  assert.deepEqual(days, [
    { day: "2026-12-21", dishes: ['Hühnchenbrust "Züricher Art" mit Erbsen', "Frisches Obst"], veggie: ["Hokkaido-Möhren Pfanne"], note: "" },
    { day: "2026-12-22", dishes: ["Weihnachtlicher Kirschstrudel"], veggie: [], note: "" },
    { day: "2026-12-23", dishes: ["Wiener Würstel"], veggie: [], note: "" },
  ]);
});

test("Wochenblatt: Betriebsferien gelten auch für die folgenden Wochen, nur werktags", () => {
  const days = parseKitaPage(SHEET("Wir machen Betriebsferien vom 24.12.2026 bis zum 10. Januar 2027. Bis zum 23. Dezember"), TODAY);
  const closed = days.filter((d) => d.note === "Betriebsferien").map((d) => d.day);
  assert.equal(closed.length, 12);
  assert.deepEqual([closed[0], closed[2], closed.at(-1)], ["2026-12-24", "2026-12-28", "2027-01-08"]);
});

test("Andere PDF: nichts erfinden", () => {
  assert.deepEqual(parseKitaPage(parts([[10, 700, 50, "Rechnung"], [10, 680, 50, "Montag"]]), TODAY), []);
});
