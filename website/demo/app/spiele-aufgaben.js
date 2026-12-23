// Aufgaben der Lernspiele (reine Logik ohne Oberfläche, getestet in tests/js/spiele.test.mjs).
import { ANLAUT } from "./buchstaben.js";

export const ZAHLWORT = ["null", "eins", "zwei", "drei", "vier", "fünf", "sechs", "sieben", "acht", "neun", "zehn", "elf", "zwölf",
  "dreizehn", "vierzehn", "fünfzehn", "sechzehn", "siebzehn", "achtzehn", "neunzehn", "zwanzig"];
export const MAX_LEVEL = 2;

// [Bild, Einzahl, Mehrzahl, Geschlecht]
const DINGE = [
  ["🍎", "Apfel", "Äpfel", "m"], ["🍓", "Erdbeere", "Erdbeeren", "f"], ["🍪", "Keks", "Kekse", "m"], ["🍌", "Banane", "Bananen", "f"],
  ["🥕", "Karotte", "Karotten", "f"], ["🥨", "Brezel", "Brezeln", "f"], ["🍬", "Bonbon", "Bonbons", "n"], ["🧁", "Muffin", "Muffins", "m"],
];
const EIN = { m: "ein", f: "eine", n: "ein" };
const EINER = { m: "Einer", f: "Eine", n: "Eins" };

export const gross = (s) => s[0].toUpperCase() + s.slice(1);
/** „ein Apfel“, „drei Äpfel“ */
export const menge = (n, [, eins, viele, g]) => (n === 1 ? `${EIN[g]} ${eins}` : `${ZAHLWORT[n]} ${viele}`);

export const zufall = (rnd, lo, hi) => lo + Math.floor(rnd() * (hi - lo + 1));
export const waehle = (rnd, list) => list[zufall(rnd, 0, list.length - 1)];
export function mische(list, rnd = Math.random) {
  const a = [...list];
  for (let i = a.length - 1; i > 0; i--) { const j = zufall(rnd, 0, i); [a[i], a[j]] = [a[j], a[i]]; }
  return a;
}

/** Drei verschiedene Antworten in der Nähe der richtigen, der Größe nach. */
export function antworten(richtig, rnd = Math.random, max = 12) {
  const nah = [-2, -1, 1, 2].map((d) => richtig + d).filter((n) => n >= 0 && n <= max);
  return [richtig, ...mische(nah, rnd).slice(0, 2)].sort((a, b) => a - b);
}

/** Gruppen × Anzahl: anfangs höchstens 8 Dinge, später höchstens 12. */
function paar(level, rnd) {
  const alle = [];
  for (let a = 2; a <= (level > 1 ? 4 : 3); a++) for (let b = 2; b <= 6; b++) if (a * b <= (level > 1 ? 12 : 8)) alle.push([a, b]);
  return waehle(rnd, alle);
}

/**
 * Eine Rechenaufgabe. art: zaehlen, plus, minus, mal, teilen; level 1: bis 5, level 2: bis 10.
 * Ergebnis: { art, a, b, ding, richtig, auswahl, frage (zum Vorlesen), term }
 */
export function rechenaufgabe(art, level = 1, rnd = Math.random) {
  const ding = waehle(rnd, DINGE);
  const max = level > 1 ? 10 : 5;
  let a, b = 0, richtig, frage, term = "";
  if (art === "zaehlen") {
    a = richtig = zufall(rnd, 1, max);
    frage = `Wie viele ${ding[2]} siehst du?`;
  } else if (art === "plus") {
    richtig = zufall(rnd, 2, max);
    a = zufall(rnd, 1, richtig - 1); b = richtig - a;
    frage = `${gross(menge(a, ding))}. Dazu ${b === 1 ? "kommt" : "kommen"} ${menge(b, ding)}. Wie viele sind es zusammen?`;
    term = `${a} + ${b}`;
  } else if (art === "minus") {
    a = zufall(rnd, 2, max); b = zufall(rnd, 1, a - 1); richtig = a - b;
    frage = `${gross(menge(a, ding))}. ${b === 1 ? `${EINER[ding[3]]} davon wird` : `${gross(ZAHLWORT[b])} davon werden`} aufgegessen. Wie viele bleiben übrig?`;
    term = `${a} − ${b}`;
  } else if (art === "mal") {
    [a, b] = paar(level, rnd); richtig = a * b;
    frage = `${gross(ZAHLWORT[a])} Teller. Auf jedem Teller liegen ${menge(b, ding)}. Wie viele sind es zusammen?`;
    term = `${a} · ${b}`;
  } else if (art === "teilen") {
    [b, richtig] = paar(level, rnd); a = b * richtig;
    frage = `${gross(menge(a, ding))} für ${ZAHLWORT[b]} Tiere. Tippe auf die ${ding[2]} und verteile sie.`;
    term = `${a} : ${b}`;
  } else throw new Error(`Unbekannte Aufgabe: ${art}`);
  return { art, a, b, ding, richtig, auswahl: antworten(richtig, rnd), frage, term };
}

// Gleich oder ähnlich klingende Anlaute nie zusammen anbieten; seltene Buchstaben gar nicht abfragen
const KLINGT_WIE = ["FVW", "BP", "DT", "GKQ", "CKZS", "IJ"];
const ABFRAGE = [..."ABDEFGHIKLMNOPRSTUWZ"];

/** „Finde das M“ (hören) oder „Womit fängt Maus an?“ (Bild). */
export function buchstabenaufgabe(level = 1, rnd = Math.random) {
  const richtig = waehle(rnd, ABFRAGE);
  const [bild, wort] = ANLAUT[richtig];
  const aehnlich = new Set(KLINGT_WIE.filter((g) => g.includes(richtig)).join(""));
  const andere = mische(ABFRAGE.filter((b) => b !== richtig && !aehnlich.has(b)), rnd).slice(0, level > 1 ? 4 : 2);
  const art = rnd() < 0.5 ? "hoeren" : "bild";
  return { art, richtig, bild, wort, auswahl: mische([richtig, ...andere], rnd),
    frage: art === "hoeren" ? `Finde das ${richtig}. ${richtig} wie ${wort}.` : `${wort}. Mit welchem Buchstaben fängt ${wort} an?` };
}

/** Wird von selbst schwerer (ziel-mal hintereinander gleich richtig) und wieder leichter (3-mal daneben). */
export function naechsterStand({ level = 1, serie = 0 } = {}, gleichRichtig, ziel = 5, max = MAX_LEVEL) {
  const s = gleichRichtig ? Math.max(serie, 0) + 1 : Math.min(serie, 0) - 1;
  if (s >= ziel) return { level: Math.min(level + 1, max), serie: 0 };
  if (s <= -3) return { level: Math.max(level - 1, 1), serie: 0 };
  return { level, serie: s };
}

/** Abgetipptes Wort: nur Buchstaben, die man nachspuren kann, höchstens 12. */
export const wortSauber = (s) => s.toUpperCase().replace(/[^A-ZÄÖÜ]/g, "").slice(0, 12);
/** Zum Vorlesen „Oma“ statt „OMA“ (sonst buchstabiert die Stimme). */
export const wortSprechen = (s) => s.slice(0, 1).toUpperCase() + s.slice(1).toLowerCase();
