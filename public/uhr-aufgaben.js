// Aufgaben zum Uhrlernen (reine Logik ohne Oberfläche, getestet in tests/js/spiele.test.mjs).
// Zeiten sind Minuten auf dem Zifferblatt: 0 = zwölf Uhr, 210 = halb vier, 719 = eine Minute vor zwölf.
import { ZAHLWORT, mische, waehle, zufall } from "./spiele-aufgaben.js";

const RUND = 720;
const rund = (t) => ((t % RUND) + RUND) % RUND;
const stunde = (t) => Math.floor(rund(t) / 60) || 12;
const naechste = (t) => (stunde(t) % 12) + 1;

/** Zum Vorlesen: „drei Uhr“, „viertel vier“ (3:15), „halb vier“, „dreiviertel vier“ (3:45), wie in Bayern üblich. */
export function zeitSagen(t) {
  const m = rund(t) % 60;
  if (m === 0) return `${stunde(t) === 1 ? "ein" : ZAHLWORT[stunde(t)]} Uhr`;
  if (m === 15) return `viertel ${ZAHLWORT[naechste(t)]}`;
  if (m === 30) return `halb ${ZAHLWORT[naechste(t)]}`;
  if (m === 45) return `dreiviertel ${ZAHLWORT[naechste(t)]}`;
  throw new Error(`Keine Viertelstunde: ${t}`);
}
/** Zum Zeigen: „3:30“ */
export const zeitZiffern = (t) => `${stunde(t)}:${String(rund(t) % 60).padStart(2, "0")}`;
/** Anfangs, nur mit vollen Stunden, „3 Uhr“ statt „3:00“ */
const zeitText = (t, level) => (level === 1 ? `${stunde(t)} Uhr` : zeitZiffern(t));

/** Der Zeiger springt beim Drehen auf die nächste Stufe (60, 30 oder 15 Minuten). winkel: Grad ab der Zwölf. */
export const zeitAusWinkel = (winkel, schritt) => rund(Math.round((winkel * 2) / schritt) * schritt);

const RASTER = { 1: 60, 2: 30, 3: 15 };
/** Stufe 1: volle Stunden, 2: auch halbe, 3: auch Viertelstunden; die neue Sorte kommt am häufigsten. */
function zeit(level, rnd) {
  const s = zufall(rnd, 0, 11) * 60;
  if (level === 1 || rnd() < 0.3) return s;
  return s + (level === 2 ? 30 : waehle(rnd, [15, 45]));
}

/** Wie spät ist es? */
function uhrlesen(level, rnd) {
  const t = zeit(level, rnd), schritt = RASTER[level];
  const nah = mische([t - 60, t + 60, t - schritt, t + schritt, t + 120].map(rund), rnd);
  const auswahl = [t, ...[...new Set(nah)].filter((x) => x !== t).slice(0, 2)].sort((a, b) => a - b);
  return { zeit: t, richtig: t, auswahl, texte: Object.fromEntries(auswahl.map((x) => [x, zeitText(x, level)])),
    namen: Object.fromEntries(auswahl.map((x) => [x, zeitSagen(x)])),
    frage: "Wie spät ist es?", satz: `Es ist ${zeitSagen(t)}.`, falsch: (w) => `Das wäre ${zeitSagen(w)}. Schau auf den kleinen roten Zeiger.` };
}

/** Uhr auf eine Zeit stellen. */
function uhrstellen(level, rnd) {
  const t = zeit(level, rnd);
  return { zeit: t, richtig: t, start: rund(t + 60 * zufall(rnd, 2, 10) - (t % 60)), schritt: RASTER[level], ziel: zeitText(t, level),
    frage: `Stell die Uhr auf ${zeitSagen(t)}. Dreh den kleinen roten Zeiger.`, satz: `Es ist ${zeitSagen(t)}.`,
    falsch: (w) => `Jetzt ist es ${zeitSagen(w)}. Stell die Uhr auf ${zeitSagen(t)}.` };
}

// [Stunde, Himmel, Tageszeit, Bild, Name, Auflösung, Bilder, die auch passen könnten]
export const TAG = [
  [7, "🌅", "morgens", "🥣", "Frühstücken", "Morgens gibt es Frühstück.", "🎒🍝🍞"],
  [8, "🌅", "morgens", "🎒", "In den Kindergarten gehen", "Morgens geht es in den Kindergarten.", "🥣"],
  [12, "☀️", "mittags", "🍝", "Mittagessen", "Mittags gibt es Mittagessen.", "🎒🥣🍞"],
  [3, "☀️", "nachmittags", "⚽", "Draußen spielen", "Nachmittags ist Zeit zum Spielen.", "🎒"],
  [6, "🌇", "abends", "🍞", "Abendessen", "Abends gibt es Abendbrot.", "🥣🍝🛁"],
  [7, "🌇", "abends", "🛁", "Baden", "Abends geht es in die Badewanne.", "🛏️🍞"],
  [8, "🌙", "abends", "🛏️", "Ins Bett gehen", "Abends geht es ins Bett. Gute Nacht!", "🛁🍞"],
];

/** Was machen wir um diese Zeit? */
function uhrtag(level, rnd) {
  const [std, himmel, wann, richtig, , satz, auch] = waehle(rnd, TAG);
  const andere = mische(TAG.filter((x) => x[3] !== richtig && !auch.includes(x[3])), rnd).slice(0, level > 1 ? 3 : 2);
  const um = `${zeitSagen(std * 60)} ${wann}`;
  return { zeit: rund(std * 60), himmel, richtig, auswahl: mische([richtig, ...andere.map((x) => x[3])], rnd),
    namen: Object.fromEntries(TAG.map((x) => [x[3], x[4]])),
    frage: `Es ist ${um}. Was machst du da?`, satz, falsch: (w) => `${TAG.find((x) => x[3] === w)[4]}? Nein, es ist ${um}.` };
}

export const UHR = { uhrlesen, uhrstellen, uhrtag };
export const UHR_STUFEN = { uhrlesen: 3, uhrstellen: 3, uhrtag: 2 };
export const uhraufgabe = (art, level = 1, rnd = Math.random) => ({ art, ...UHR[art](level, rnd) });
