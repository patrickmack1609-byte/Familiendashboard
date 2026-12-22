// Rätsel der Lernspiele (reine Logik ohne Oberfläche, getestet in tests/js/spiele.test.mjs).
import { ZAHLWORT, antworten, mische, waehle, zufall, gross } from "./spiele-aufgaben.js";

// ---------- Zahlenreihen und Muster ----------

/** Zahlenreihe mit einer Lücke. Stufe 1: bis 10 vorwärts; Stufe 2: auch rückwärts und in Zweierschritten, bis 20. */
function reihe(level, rnd) {
  const schritt = level > 1 ? waehle(rnd, [1, 2, -1]) : 1;
  const max = level > 1 ? 20 : 10, spanne = Math.abs(schritt) * 4;
  const klein = schritt === 2 ? 2 * zufall(rnd, 1, (max - spanne) / 2) : zufall(rnd, 1, max - spanne);
  const zahlen = Array.from({ length: 5 }, (_, i) => (schritt < 0 ? klein + spanne - i : klein + i * schritt));
  const luecke = zufall(rnd, 1, 4);
  const richtig = zahlen[luecke];
  const vorlesen = zahlen.map((z, i) => (i === luecke ? "hm" : ZAHLWORT[z])).join(", ");
  return { zahlen, luecke, richtig, auswahl: antworten(richtig, rnd, max), frage: `${gross(vorlesen)}. Welche Zahl fehlt?`,
    satz: `${zahlen.map((z) => ZAHLWORT[z]).join(", ")}.`, falsch: () => `Zähl nochmal mit. ${gross(vorlesen)}.` };
}

const MUSTER = { 1: ["AB", "AAB", "ABB"], 2: ["ABC", "AABB", "ABCB", "AABC"] };
const MUSTER_BILDER = [["🔴", "🔵", "🟡", "🟢", "🟣"], ["🍎", "🍌", "🍓", "🥕"], ["🐶", "🐱", "🐰", "🐸"], ["⭐", "❤️", "🌙", "☀️"], ["🚗", "🚲", "🚂", "🚀"]];

function muster(level, rnd) {
  const form = waehle(rnd, MUSTER[level]);
  const bilder = mische(waehle(rnd, MUSTER_BILDER), rnd);
  const bei = (i) => bilder["ABC".indexOf(form[i % form.length])];
  // mindestens zweimal ganz zu sehen, dann irgendwo im dritten Durchgang aufhören
  const laenge = form.length * 2 + zufall(rnd, 0, form.length > 3 ? 1 : form.length - 1);
  const richtig = bei(laenge);
  return { form, folge: Array.from({ length: laenge }, (_, i) => bei(i)), richtig, auswahl: mische(bilder.slice(0, 3), rnd),
    frage: "Schau dir das Muster an. Was kommt als Nächstes?", satz: "So geht das Muster weiter.", falsch: () => "Schau nochmal von vorne. Was wiederholt sich?" };
}

// ---------- Was gehört zusammen? ----------

// [Bild, Name, passendes Bild, dessen Name, warum, nicht daneben anbieten (würde auch passen)]
export const PAARE = [
  ["🐶", "Hund", "🦴", "Knochen", "Der Hund knabbert am Knochen."],
  ["🐝", "Biene", "🌸", "Blume", "Die Biene holt Nektar aus der Blume."],
  ["🐰", "Hase", "🥕", "Karotte", "Der Hase mag Karotten.", "🌸"],
  ["🐵", "Affe", "🍌", "Banane", "Der Affe mag Bananen."],
  ["🔑", "Schlüssel", "🔒", "Schloss", "Der Schlüssel öffnet das Schloss.", "📮"],
  ["🌧️", "Regen", "☂️", "Regenschirm", "Bei Regen hilft der Regenschirm.", "🌊❄️🌸"],
  ["⛄", "Schneemann", "❄️", "Schnee", "Der Schneemann ist aus Schnee.", "🥕"],
  ["🚒", "Feuerwehrauto", "🔥", "Feuer", "Die Feuerwehr löscht das Feuer.", "🌊"],
  ["🐟", "Fisch", "🌊", "Wasser", "Der Fisch lebt im Wasser."],
  ["🖌️", "Pinsel", "🎨", "Farben", "Mit dem Pinsel malst du mit Farben."],
  ["🧦", "Socke", "👟", "Schuh", "Erst die Socke, dann der Schuh."],
  ["🕷️", "Spinne", "🕸️", "Netz", "Die Spinne wohnt im Netz."],
  ["✉️", "Brief", "📮", "Briefkasten", "Der Brief kommt in den Briefkasten."],
  ["🚂", "Zug", "🛤️", "Schienen", "Der Zug fährt auf Schienen."],
  ["👶", "Baby", "🍼", "Fläschchen", "Das Baby trinkt aus dem Fläschchen.", "🥛🍌"],
  ["🐮", "Kuh", "🥛", "Milch", "Die Kuh gibt Milch.", "🌸🍼"],
  ["🐔", "Huhn", "🥚", "Ei", "Das Huhn legt Eier."],
];

function zusammen(level, rnd) {
  const [bild, name, richtig, , satz, auch = ""] = waehle(rnd, PAARE);
  const andere = mische(PAARE.filter((p) => p[2] !== richtig && !auch.includes(p[2])), rnd).slice(0, level > 1 ? 3 : 2);
  const namen = Object.fromEntries(PAARE.map((p) => [p[2], p[3]]));
  return { bild, name, richtig, auswahl: mische([richtig, ...andere.map((p) => p[2])], rnd), namen,
    frage: `${name}. Was gehört dazu?`, satz, falsch: (w) => `${namen[w]} passt hier nicht. Was gehört zu ${name}?` };
}

// ---------- Was passiert dann? ----------

// [Bilder, Geschichte mit Frage, [richtiges Bild, Auflösung], falsche Bilder]
export const GESCHICHTEN = [
  [["🥚", "🐣"], "Aus dem Ei schlüpft ein Küken. Das Küken wird groß. Was wird daraus?", ["🐔", "Aus dem Küken wird ein Huhn."], ["🐟", "🐱", "🐘"]],
  [["🌱", "🌿"], "Eine kleine Pflanze bekommt Wasser und Sonne. Sie wächst und wächst. Was wird daraus?", ["🌻", "Daraus wird eine Sonnenblume."], ["⚽", "🚗", "🐶"]],
  [["🐛", "🍃"], "Die Raupe frisst viele Blätter. Dann schläft sie in ihrem Kokon. Was kommt heraus?", ["🦋", "Aus der Raupe wird ein Schmetterling."], ["🐸", "🐦", "🐭"]],
  [["🍦", "☀️"], "Das Eis steht in der heißen Sonne. Was passiert mit dem Eis?", ["💧", "Das Eis schmilzt und tropft."], ["🔥", "🎈", "❄️"]],
  [["🎈", "📌"], "Eine spitze Nadel piekst in den Luftballon. Was passiert?", ["💥", "Peng! Der Luftballon platzt."], ["🎂", "💤", "🌈"]],
  [["🌧️", "☀️"], "Es regnet, und gleichzeitig scheint die Sonne. Was siehst du am Himmel?", ["🌈", "Am Himmel steht ein Regenbogen."], ["⛄", "🔥", "🎁"]],
  [["🌧️", "🚪"], "Draußen regnet es, und du gehst hinaus. Was brauchst du?", ["☂️", "Mit dem Regenschirm bleibst du trocken."], ["🕶️", "🎈", "🛏️"]],
  [["🌙", "🥱"], "Es ist dunkel, und du bist sehr müde. Wohin gehst du?", ["🛏️", "Du gehst ins Bett. Gute Nacht!"], ["🏊", "🎠", "🎪"]],
  [["❄️", "🧤"], "Es hat viel geschneit. Du ziehst Handschuhe an. Was baust du draußen?", ["⛄", "Du baust einen Schneemann."], ["🏖️", "🌻", "🚀"]],
  [["🥚", "🥛", "🍳"], "Eier, Milch und Mehl kommen in die heiße Pfanne. Was wird daraus?", ["🥞", "Daraus werden Pfannkuchen."], ["🍎", "🧦", "🍇"]],
  [["🐶", "💦"], "Der Hund ist in eine Pfütze gesprungen und ganz schmutzig. Was braucht er?", ["🛁", "Der Hund braucht ein Bad."], ["📚", "🎂", "🚲"]],
  [["🎁", "🎉"], "Heute ist dein Geburtstag. Alle singen für dich. Was gibt es zu essen?", ["🎂", "Es gibt Geburtstagskuchen."], ["🧦", "🔑", "🧱"]],
  [["🏃", "🤕"], "Ein Kind ist gerannt und hingefallen. Das Knie tut weh. Was hilft?", ["🩹", "Ein Pflaster hilft."], ["🍕", "⚽", "🎸"]],
  [["🚗", "⛽"], "Der Tank vom Auto ist leer. Jetzt wird getankt. Was macht das Auto dann?", ["🛣️", "Das Auto fährt weiter."], ["🛏️", "🍽️", "🌊"]],
];

function vorhersage(level, rnd) {
  const [bilder, frage, [richtig, satz], falsch] = waehle(rnd, GESCHICHTEN);
  return { bilder, richtig, auswahl: mische([richtig, ...mische(falsch, rnd).slice(0, level > 1 ? 3 : 2)], rnd),
    frage, satz, falsch: () => `Überleg nochmal. ${frage}` };
}

// ---------- Sortieren und Merken ----------

export const GRUPPEN = {
  Tiere: [["🦁", "Löwe"], ["🐘", "Elefant"], ["🐱", "Katze"], ["🐸", "Frosch"], ["🐷", "Schwein"], ["🐧", "Pinguin"], ["🐴", "Pferd"]],
  Essen: [["🍎", "Apfel"], ["🍞", "Brot"], ["🧀", "Käse"], ["🍝", "Nudeln"], ["🍓", "Erdbeere"], ["🥕", "Karotte"], ["🍕", "Pizza"]],
  Fahrzeuge: [["🚗", "Auto"], ["🚌", "Bus"], ["🚲", "Fahrrad"], ["🚂", "Zug"], ["🚜", "Traktor"], ["✈️", "Flugzeug"], ["⛵", "Boot"]],
  Kleidung: [["👕", "T-Shirt"], ["👖", "Hose"], ["🧦", "Socken"], ["👗", "Kleid"], ["🧣", "Schal"], ["🧤", "Handschuhe"], ["🧥", "Jacke"]],
  Musik: [["🥁", "Trommel"], ["🎸", "Gitarre"], ["🎹", "Klavier"], ["🎺", "Trompete"], ["🎻", "Geige"]],
};

const KORB_SAGEN = { Tiere: ["Das sind Tiere", "zu den Tieren"], Essen: ["Das sind Sachen zum Essen", "zum Essen"], Fahrzeuge: ["Das sind Fahrzeuge", "zu den Fahrzeugen"],
  Kleidung: ["Das sind Sachen zum Anziehen", "zur Kleidung"], Musik: ["Das sind Musikinstrumente", "zu den Musikinstrumenten"] };

function sortieren(level, rnd) {
  const gruppen = mische(Object.keys(GRUPPEN), rnd).slice(0, level > 1 ? 4 : 2);
  const richtig = waehle(rnd, gruppen);
  const dinge = Object.fromEntries(gruppen.map((g) => [g, mische(GRUPPEN[g], rnd)]));
  const [bild, name] = dinge[richtig][0];
  // Körbe zeigen drei andere Dinge der Gruppe, damit man sie ohne Lesen erkennt
  return { bild, name, richtig, auswahl: gruppen, koerbe: Object.fromEntries(gruppen.map((g) => [g, dinge[g].slice(1, 4).map(([b]) => b)])),
    frage: `${name}. Wohin gehört das? ${gruppen.slice(0, -1).join(", ")} oder ${gruppen.at(-1)}?`,
    satz: `${name}: Das gehört ${KORB_SAGEN[richtig][1]}.`, falsch: (w) => `${KORB_SAGEN[w][0]}. ${name}: Wohin gehört das?` };
}

const alleDinge = Object.values(GRUPPEN).flat();

/** Bilder merken, dann fehlt eines. */
function fehlt(level, rnd) {
  const dinge = mische(alleDinge, rnd);
  const gezeigt = dinge.slice(0, level > 1 ? 6 : 4);
  const [richtig, name] = waehle(rnd, gezeigt);
  return { gezeigt: gezeigt.map(([b]) => b), rest: mische(gezeigt.map(([b]) => b).filter((b) => b !== richtig), rnd), richtig,
    auswahl: mische([richtig, ...dinge.slice(-2).map(([b]) => b)], rnd),
    frage: "Merk dir alle Bilder gut. Wenn du fertig bist, tippe auf den Affen.", danach: "Ein Bild ist weg. Welches fehlt?",
    satz: `${name}! Das hat gefehlt.`, falsch: () => "Das war nicht dabei. Welches Bild fehlt?" };
}

/** Karten für „Paare finden“ (jedes Bild zweimal). */
function memory(level, rnd) {
  const bilder = mische(alleDinge, rnd).slice(0, level > 1 ? 6 : 3).map(([b]) => b);
  return { karten: mische([...bilder, ...bilder], rnd), paare: bilder.length, richtig: bilder.join(""), frage: "Finde immer zwei gleiche Karten." };
}

// ---------- Fehler im Bild ----------

// Dinge je Bild: [Bild, x %, y %, Größe, Ersatz, Farbe lässt sich ändern]
export const SZENEN = {
  wiese: [["☀️", 13, 15, 1.2, "🌙"], ["☁️", 45, 14, 1.1, "🎈"], ["🐦", 78, 18, .8, "🦋", 1], ["🌳", 16, 46, 1.6, "🌲", 1], ["🏠", 78, 48, 1.6, "⛺", 1],
    ["🐄", 48, 50, 1.1, "🐖"], ["🌷", 13, 82, .9, "🍄", 1], ["🐰", 38, 82, .9, "🐱"], ["⚽", 62, 82, .7, "🍎"], ["🚜", 86, 82, 1, "🚲", 1]],
  meer: [["☀️", 86, 13, 1.1, "☁️"], ["⛵", 30, 15, 1.2, "🚢", 1], ["🐟", 18, 44, .9, "🦐", 1], ["🐙", 50, 46, 1.2, "🐢", 1], ["🐠", 82, 42, .9, "🦀", 1],
    ["🐳", 80, 68, 1.2, "🦈", 1], ["🦀", 14, 84, .9, "🐌", 1], ["🐚", 38, 86, .8, "⭐", 1], ["🐡", 28, 64, .8, "🐸", 1], ["⚓", 60, 84, .9, "🔑"]],
  zimmer: [["🖼️", 18, 16, 1.1, "🕰️"], ["🎈", 48, 16, 1, "⭐", 1], ["🚪", 82, 18, 1.3, "📺"], ["🛏️", 20, 48, 1.5, "🛋️", 1], ["🧸", 48, 50, 1.1, "🐰", 1],
    ["🪑", 80, 50, 1.2, "🗑️", 1], ["🚗", 14, 84, .9, "🚌", 1], ["📚", 38, 84, .9, "🎁", 1], ["🥁", 62, 84, .9, "🎸", 1], ["🧦", 86, 84, .8, "👟", 1]],
  weltall: [["🌙", 14, 16, 1.1, "☀️"], ["⭐", 40, 13, .7, "❤️", 1], ["🪐", 78, 18, 1.4, "🌍", 1], ["🚀", 48, 44, 1.6, "✈️", 1], ["👽", 16, 50, 1.1, "🤖", 1],
    ["🌍", 82, 52, 1.2, "🎈", 1], ["🛰️", 16, 82, 1, "🔭"], ["☄️", 42, 82, 1, "🌈", 1], ["👾", 64, 80, .9, "🐙", 1], ["🌟", 88, 82, .7, "🍪", 1]],
};

/** Zwei fast gleiche Bilder: Stufe 1 drei Fehler (fehlt oder anderes Bild), Stufe 2 fünf Fehler (auch andere Farbe). */
function fehler(level, rnd) {
  const szene = waehle(rnd, Object.keys(SZENEN));
  const stellen = mische(SZENEN[szene].map((_, i) => i), rnd).slice(0, level > 1 ? 5 : 3);
  const dinge = SZENEN[szene].map(([bild, x, y, gr, ersatz, bunt], i) => {
    const art = !stellen.includes(i) ? "" : waehle(rnd, ["weg", "anders", ...(level > 1 && bunt ? ["farbe"] : [])]);
    return { bild, x, y, gr, art, rechts: art === "weg" ? "" : art === "anders" ? ersatz : bild };
  });
  return { szene, dinge, anzahl: stellen.length, richtig: szene + stellen.join(),
    frage: `Die zwei Bilder sind fast gleich. Finde ${ZAHLWORT[stellen.length]} Unterschiede und tippe darauf.` };
}

export const RAETSEL = { fehler, reihe, muster, zusammen, vorhersage, sortieren, fehlt, memory };
export const raetselaufgabe = (art, level = 1, rnd = Math.random) => ({ art, ...RAETSEL[art](level, rnd) });
