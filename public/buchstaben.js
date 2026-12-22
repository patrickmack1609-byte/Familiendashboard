// Druckbuchstaben und Ziffern als Striche in Schreibreihenfolge (Lernspiele, public/spiele.js).
// Jeder Strich ist ein SVG-Pfad; Buchstaben stehen zwischen y = 10 und y = 110, Umlaut-Punkte darüber.

export const VIEWBOX = "0 -14 100 134";

const A = ["M50 10 L18 110", "M50 10 L82 110", "M30 74 H70"];
const O = ["M50 10 A35 50 0 0 0 50 110 A35 50 0 0 0 50 10"];
const U = ["M22 10 V76 A28 34 0 0 0 78 76 V10"];
const P = ["M26 10 V110", "M26 10 H50 A26 26 0 0 1 50 62 H26"];
// Ein Punkt ist ein winziger Strich: Antippen genügt
const DOTS = ["M34 -5 h.1", "M66 -5 h.1"];

export const STROKES = {
  A, O, U, P,
  "Ä": [...A, ...DOTS], "Ö": [...O, ...DOTS], "Ü": [...U, ...DOTS],
  B: ["M25 10 V110", "M25 10 H50 A24 24 0 0 1 50 58 H25", "M25 58 H52 A26 26 0 0 1 52 110 H25"],
  C: ["M74 21.7 A34 50 0 1 0 74 98.3"],
  D: ["M25 10 V110", "M25 10 H38 A42 50 0 0 1 38 110 H25"],
  E: ["M28 10 V110", "M28 10 H76", "M28 60 H68", "M28 110 H76"],
  F: ["M28 10 V110", "M28 10 H76", "M28 60 H68"],
  G: ["M74 21.7 A34 50 0 1 0 86 62 H58"],
  H: ["M24 10 V110", "M76 10 V110", "M24 60 H76"],
  I: ["M50 10 V110"],
  J: ["M64 10 V84 A20 26 0 0 1 24 84"],
  K: ["M26 10 V110", "M76 10 L26 62", "M42 45.4 L78 110"],
  L: ["M28 10 V110 H76"],
  M: ["M18 10 V110", "M18 10 L50 70 L82 10 V110"],
  N: ["M22 10 V110", "M22 10 L78 110 V10"],
  Q: [...O, "M58 80 L84 110"],
  R: [...P, "M46 62 L78 110"],
  S: ["M75 26 C66 4 26 4 26 34 C26 62 77 56 77 84 C77 116 30 116 22 92"],
  T: ["M50 10 V110", "M16 10 H84"],
  V: ["M18 10 L50 110 L82 10"],
  W: ["M8 10 L29 110 L50 30 L71 110 L92 10"],
  X: ["M20 10 L80 110", "M80 10 L20 110"],
  Y: ["M20 10 L50 60", "M80 10 L50 60 V110"],
  Z: ["M22 10 H78 L22 110 H78"],
  0: ["M50 10 A29 50 0 0 0 50 110 A29 50 0 0 0 50 10"],
  1: ["M28 40 L56 10 V110"],
  2: ["M24 36 C24 2 76 2 76 36 C76 62 40 84 22 110 H80"],
  3: ["M26 22 C40 2 76 6 74 34 C73 52 58 57 44 57 C66 57 80 66 78 86 C76 114 36 116 22 94"],
  4: ["M58 10 L18 78 H86", "M64 46 V110"],
  5: ["M32 10 L28 54 C46 42 80 48 79 80 C78 114 36 116 22 96", "M32 10 H76"],
  6: ["M70 12 C42 22 24 50 24 80 A26 30 0 0 0 76 80 A26 28 0 0 0 25 74"],
  7: ["M22 10 H78 L40 110", "M34 60 H74"],
  8: ["M72 30 C70 4 28 4 28 32 C28 58 77 58 77 85 C77 118 23 118 23 85 C23 58 72 58 72 30"],
  9: ["M74 36 C72 2 26 2 26 38 C26 72 74 72 74 36 C76 74 70 102 38 110"],
};

export const LETTERS = [..."ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÜ"];
export const DIGITS = [..."0123456789"];

/** Bild und Wort je Buchstabe („M wie Maus“). */
export const ANLAUT = {
  A: ["🍎", "Apfel"], B: ["🍌", "Banane"], C: ["🤡", "Clown"], D: ["🦖", "Dino"], E: ["🐘", "Elefant"], F: ["🐟", "Fisch"],
  G: ["🦒", "Giraffe"], H: ["🐶", "Hund"], I: ["🦔", "Igel"], J: ["🪀", "Jo-Jo"], K: ["🐱", "Katze"], L: ["🦁", "Löwe"],
  M: ["🐭", "Maus"], N: ["👃", "Nase"], O: ["👵", "Oma"], P: ["🐧", "Pinguin"], Q: ["🟦", "Quadrat"], R: ["🚀", "Rakete"],
  S: ["☀️", "Sonne"], T: ["🍅", "Tomate"], U: ["🦉", "Uhu"], V: ["🐦", "Vogel"], W: ["🐋", "Wal"], X: ["🎶", "Xylofon"],
  Y: ["🧘", "Yoga"], Z: ["🦓", "Zebra"], "Ä": ["🍏", "Äpfel"], "Ö": ["🛢️", "Öl"], "Ü": ["🎁", "Überraschung"],
};

/** Kurze Wörter zum Nachschreiben. */
export const WORDS = [
  ["👩", "Mama"], ["👨", "Papa"], ["👵", "Oma"], ["👴", "Opa"], ["🥚", "Ei"], ["🍦", "Eis"], ["🚗", "Auto"], ["⚽", "Ball"],
  ["🐶", "Hund"], ["🐱", "Katze"], ["🐭", "Maus"], ["🐰", "Hase"], ["🏠", "Haus"], ["🌳", "Baum"], ["☀️", "Sonne"], ["🌙", "Mond"],
  ["🐟", "Fisch"], ["🥛", "Milch"], ["🍞", "Brot"], ["🍎", "Apfel"], ["🍌", "Banane"], ["🚌", "Bus"], ["🛏️", "Bett"], ["🦁", "Zoo"],
];
