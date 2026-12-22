// Lernspiele der Kinder-Ansicht: Buchstaben, Zahlen und Wörter mit dem Finger nachspuren,
// Buchstaben finden, Rechnen mit Bildern, die Uhr lernen und Rätsel. Alles wird vorgelesen, nichts muss gelesen werden.
// Der Lernstand liegt je Kind auf dem Gerät (localStorage), nicht auf dem Server.

import { h, svg, face, speak } from "./ui.js";
import { VIEWBOX, STROKES, LETTERS, DIGITS, ANLAUT, WORDS } from "./buchstaben.js";
import { ZAHLWORT, rechenaufgabe, buchstabenaufgabe, naechsterStand, wortSauber, wortSprechen } from "./spiele-aufgaben.js";
import { UHR, UHR_STUFEN, uhraufgabe, zeitSagen, zeitZiffern, zeitAusWinkel } from "./uhr-aufgaben.js";
import { RAETSEL, raetselaufgabe } from "./raetsel-aufgaben.js";

const AUFGABEN_JE_RUNDE = 5;
const LOB = ["Super!", "Richtig!", "Toll gemacht!", "Prima!", "Klasse!"];
const lob = () => LOB[Math.floor(Math.random() * LOB.length)];
const TIERE = ["🐻", "🐰", "🐱", "🐼"];

// ---------- Lernstand ----------

function lernstand(profileId) {
  const key = `fd-spiele-${profileId}`;
  let data = {};
  try { data = JSON.parse(localStorage.getItem(key)) || {}; } catch { /* neu anfangen */ }
  const s = { fertig: data.fertig ?? {}, stufen: data.stufen ?? {}, woerter: data.woerter ?? [] };
  s.save = () => { try { localStorage.setItem(key, JSON.stringify({ fertig: s.fertig, stufen: s.stufen, woerter: s.woerter })); } catch { /* nur bis zum Neuladen */ } };
  return s;
}

// ---------- Nachspuren ----------

const SCHRITT = 2;       // Abstand der Prüfpunkte auf dem Strich
const NAH = 17;          // so weit darf der Finger daneben liegen
const VORAUS = 8;        // höchstens so viele Prüfpunkte auf einmal (keine Abkürzungen)

/** Tafel mit einem Zeichen: Strich für Strich vom grünen Punkt aus nachfahren. onDone, wenn alles nachgespurt ist. */
function spurTafel(zeichen, onDone) {
  const board = svg("svg", { viewBox: VIEWBOX, class: "spur", role: "img", "aria-label": `${zeichen} nachspuren` });
  const strokes = STROKES[zeichen].map((d) => {
    const weg = svg("path", { d, class: "spur-weg" });
    const farbe = svg("path", { d, class: "spur-farbe" });
    board.append(weg);
    return { d, weg, farbe };
  });
  strokes.forEach((s) => board.append(s.farbe));
  const mitte = svg("path", { class: "spur-mitte" });
  const pfeil = svg("path", { d: "M-4 -5 L5 0 L-4 5 Z", class: "spur-pfeil" });
  const start = svg("circle", { r: 8, class: "spur-start" });
  const vormacher = svg("circle", { r: 7, class: "spur-vormacher", visibility: "hidden" });
  board.append(mitte, start, pfeil, vormacher);

  let nr = 0, punkte = [], pos = 0, laenge = 0, letzter = null, anim = 0;

  const zeigeStand = () => {
    const s = strokes[nr];
    const weit = pos >= punkte.length - 1 ? laenge : pos * SCHRITT;
    s.farbe.setAttribute("stroke-dasharray", `${weit} ${laenge + 10}`);
    s.farbe.classList.toggle("an", pos > 0);
    const p = punkte[pos];
    start.setAttribute("cx", p.x); start.setAttribute("cy", p.y);
    const q = punkte[Math.min(pos + 4, punkte.length - 1)];
    pfeil.setAttribute("visibility", punkte.length > 3 && q !== p ? "visible" : "hidden");
    pfeil.setAttribute("transform", `translate(${p.x} ${p.y}) rotate(${Math.atan2(q.y - p.y, q.x - p.x) * 180 / Math.PI})`);
  };
  const beginne = () => {
    const s = strokes[nr];
    laenge = s.weg.getTotalLength();
    const n = Math.max(1, Math.round(laenge / SCHRITT));
    punkte = Array.from({ length: n + 1 }, (_, i) => s.weg.getPointAtLength(laenge * i / n));
    pos = 0;
    mitte.setAttribute("d", s.d);
    strokes.forEach((x, i) => x.weg.classList.toggle("jetzt", i === nr));
    zeigeStand();
  };
  const strichFertig = () => {
    strokes[nr].farbe.removeAttribute("stroke-dasharray");
    strokes[nr].farbe.classList.add("an");
    letzter = null;   // nächster Strich beginnt neu am grünen Punkt
    nr++;
    if (nr < strokes.length) return beginne();
    [mitte, start, pfeil].forEach((el) => el.remove());
    board.classList.add("fertig");
    onDone();
  };
  /** Finger ist an (x, y): so weit vorrücken, wie er dem Strich folgt. */
  const folge = (x, y) => {
    let neu = -1;
    for (let i = pos; i <= Math.min(pos + VORAUS, punkte.length - 1); i++) {
      const d = Math.hypot(punkte[i].x - x, punkte[i].y - y);
      if (d <= NAH && (neu < 0 || d <= Math.hypot(punkte[neu].x - x, punkte[neu].y - y))) neu = i;
    }
    if (neu < 0) return;
    pos = neu;
    if (pos >= punkte.length - 2) strichFertig(); else zeigeStand();
  };
  const ort = (ev) => new DOMPoint(ev.clientX, ev.clientY).matrixTransform(board.getScreenCTM().inverse());
  const stoppe = () => { cancelAnimationFrame(anim); vormacher.setAttribute("visibility", "hidden"); };
  let finger = null;
  board.addEventListener("pointerdown", (ev) => {
    if (finger !== null || nr >= strokes.length) return;   // Handballen und zweiter Finger zählen nicht
    ev.preventDefault();
    stoppe();
    finger = ev.pointerId;
    board.setPointerCapture(finger);
    letzter = ort(ev);
    folge(letzter.x, letzter.y);
  });
  board.addEventListener("pointermove", (ev) => {
    if (ev.pointerId !== finger || nr >= strokes.length) return;
    const p = ort(ev);
    // Schnelle Finger melden nur wenige Punkte: dazwischen auffüllen
    const von = letzter ?? p, strich = nr;
    const n = Math.max(1, Math.ceil(Math.hypot(p.x - von.x, p.y - von.y) / 3));
    letzter = p;
    for (let i = 1; i <= n && nr === strich; i++) folge(von.x + (p.x - von.x) * i / n, von.y + (p.y - von.y) * i / n);
  });
  const los = (ev) => { if (ev.pointerId === finger) { finger = null; letzter = null; } };
  board.addEventListener("pointerup", los);
  board.addEventListener("pointercancel", los);

  /** Vormachen: ein Punkt fährt den aktuellen Strich entlang. */
  const zeig = () => {
    if (nr >= strokes.length) return;
    stoppe();
    const s = strokes[nr], len = laenge, dauer = Math.max(700, len * 14), t0 = performance.now();
    vormacher.setAttribute("visibility", "visible");
    const tick = (t) => {
      const f = Math.min(1, Math.max(0, (t - t0) / dauer));
      const p = s.weg.getPointAtLength(len * f);
      vormacher.setAttribute("cx", p.x); vormacher.setAttribute("cy", p.y);
      if (f < 1 && board.isConnected) anim = requestAnimationFrame(tick); else stoppe();
    };
    anim = requestAnimationFrame(tick);
  };
  beginne();
  return { board, zeig };
}

// ---------- Uhr ----------

/**
 * Lernuhr: kleiner roter Stundenzeiger, langer blauer Minutenzeiger. Mit schritt (Minuten) lässt sie sich drehen;
 * der Finger führt den kleinen Zeiger, der große läuft wie bei einer echten Uhr mit.
 */
function lernuhr(t, { schritt = 0, onDreh, onLos } = {}) {
  const el = svg("svg", { viewBox: "0 0 200 200", class: `lernuhr ${schritt ? "drehbar" : ""}`, role: "img", "aria-label": schritt ? "Uhr zum Drehen" : "Uhr" });
  el.append(svg("circle", { cx: 100, cy: 100, r: 95, class: "uhr-blatt" }));
  for (let m = 0; m < 60; m++) el.append(svg("line", { x1: 100, y1: 8, x2: 100, y2: m % 5 ? 11 : 16, class: "uhr-strich", transform: `rotate(${m * 6} 100 100)` }));
  for (let n = 1; n <= 12; n++) {
    const w = n * Math.PI / 6;
    el.append(svg("text", { x: 100 + 73 * Math.sin(w), y: 100 - 73 * Math.cos(w), class: "uhr-zahl" }, String(n)));
  }
  const gross = svg("line", { x1: 100, y1: 100, x2: 100, y2: 42, class: "uhr-gross" });
  const klein = svg("line", { x1: 100, y1: 100, x2: 100, y2: 62, class: "uhr-klein" });
  el.append(gross, klein, svg("circle", { cx: 100, cy: 100, r: 6, class: "uhr-mitte" }));
  const stelle = (neu) => {
    t = neu;
    klein.setAttribute("transform", `rotate(${t / 2} 100 100)`);
    gross.setAttribute("transform", `rotate(${(t % 60) * 6} 100 100)`);
  };
  stelle(t);
  if (schritt) {
    let finger = null;
    const dreh = (ev) => {
      const p = new DOMPoint(ev.clientX, ev.clientY).matrixTransform(el.getScreenCTM().inverse());
      if (Math.hypot(p.x - 100, p.y - 100) < 12) return;   // in der Mitte ist die Richtung unklar
      const neu = zeitAusWinkel((Math.atan2(p.x - 100, 100 - p.y) * 180 / Math.PI + 360) % 360, schritt);
      if (neu !== t) { stelle(neu); onDreh?.(t); }
    };
    el.addEventListener("pointerdown", (ev) => {
      if (finger !== null) return;
      ev.preventDefault();
      finger = ev.pointerId;
      el.setPointerCapture(finger);
      dreh(ev);
    });
    el.addEventListener("pointermove", (ev) => { if (ev.pointerId === finger) dreh(ev); });
    const los = (ev) => { if (ev.pointerId === finger) { finger = null; onLos?.(t); } };
    el.addEventListener("pointerup", los);
    el.addEventListener("pointercancel", los);
  }
  return { el, zeit: () => t };
}

// ---------- Spiele ----------

/** Startet die Spiele-Auswahl in root. profiles: Namen der Familie als Wörter; onExit: zurück zur Kinder-Ansicht. */
export function spiele(root, { who, profiles = [], onExit }) {
  const stand = lernstand(who.id);
  let bildschirm = 0;   // zählt hoch, damit verspätete Schritte einen neuen Bildschirm nicht stören

  const zeige = (zurueck, ...inhalt) => {
    bildschirm++;
    root.replaceChildren(h("div", { class: "wish-flow spiele" },
      h("div", { class: "wish-top" },
        h("button", { class: "wish-back", "aria-label": "Zurück", onclick: () => { window.speechSynthesis?.cancel(); bildschirm++; zurueck(); } }, "⬅️"),
        face(who, 64)),
      ...inhalt));
    scrollTo(0, 0);
  };
  const spaeter = (fn, ms) => { const b = bildschirm; setTimeout(() => { if (b === bildschirm && root.querySelector(".spiele")) fn(); }, ms); };

  const kachel = (bild, label, onclick, cls = "") => h("button", { class: `wish-tile ${cls}`, "aria-label": label, onclick },
    h("span", { class: "wish-pic", "aria-hidden": "true" }, bild), h("span", { class: "wish-label" }, label));
  const rund = (bild, label, onclick) => h("button", { class: "spiel-rund", "aria-label": label, onclick }, bild);

  const feier = (bild, text, nochmal, zurueck) => {
    zeige(zurueck,
      h("div", { class: "wish-thanks", role: "img", "aria-label": text }, "🌟", h("span", {}, bild), "🌟"),
      h("div", { class: "spiel-knoepfe" }, rund("🔁", "Nochmal", nochmal), rund("🎮", "Andere Spiele", menue)));
    speak(text);
  };

  // --- Auswahl ---

  const menue = () => {
    zeige(onExit, h("div", { class: "wish-grid spiel-menue" },
      kachel("ABC", "Buchstaben schreiben", () => zeichenWahl(LETTERS, "Welchen Buchstaben möchtest du schreiben?"), "kind text"),
      kachel("📝", "Wörter schreiben", wortWahl, "kind"),
      kachel("🔍", "Buchstaben finden", () => runde("finden"), "kind"),
      kachel("123", "Zahlen schreiben", () => zeichenWahl(DIGITS, "Welche Zahl möchtest du schreiben?"), "kind text"),
      kachel("🧮", "Rechnen", rechenWahl, "kind"),
      kachel("🕒", "Die Uhr", uhrWahl, "kind"),
      kachel("🧩", "Rätsel", raetselWahl, "kind")));
    speak("Was möchtest du spielen?");
  };

  // --- Buchstaben und Zahlen schreiben ---

  const ansage = (z) => (ANLAUT[z] ? `${z} wie ${ANLAUT[z][1]}.` : `${wortSprechen(ZAHLWORT[z])}.`);

  const zeichenWahl = (liste, frage) => {
    zeige(menue, h("div", { class: "zeichen-wahl" }, liste.map((z) =>
      h("button", { class: `zeichen ${stand.fertig[z] ? "geschafft" : ""}`, "aria-label": z, onclick: () => zeichenSpuren(liste, z, frage) }, z))));
    if (frage) speak(frage);
  };

  /** Bild zum Zeichen: Anlautbild oder so viele Punkte wie die Zahl. */
  const zeichenBild = (z) => (ANLAUT[z] ? h("span", { class: "spur-bild", "aria-hidden": "true" }, ANLAUT[z][0])
    : h("span", { class: "spur-bild menge", "aria-hidden": "true" }, "🍎".repeat(Number(z))));

  const zeichenSpuren = (liste, z, frage) => {
    const tafel = spurTafel(z, () => {
      stand.fertig[z] = (stand.fertig[z] ?? 0) + 1;
      stand.save();
      speak(`${lob()} ${ansage(z)}`);
      seite.append(rund("🔁", "Nochmal", () => zeichenSpuren(liste, z, frage)),
        rund("➡️", "Weiter", () => zeichenSpuren(liste, liste[(liste.indexOf(z) + 1) % liste.length], frage)));
      hilfe.remove();
    });
    const hilfe = rund("👀", "Vormachen", tafel.zeig);
    const seite = h("div", { class: "spur-seite" }, zeichenBild(z), rund("🔊", "Vorlesen", () => speak(ansage(z))), hilfe);
    zeige(() => zeichenWahl(liste), h("div", { class: "spur-platz" }, tafel.board, seite));
    speak(`${ansage(z)} Fahr mit dem Finger vom grünen Punkt los.`);
    spaeter(tafel.zeig, 900);
  };

  // --- Wörter schreiben ---

  const wortWahl = () => {
    const familie = profiles.filter((p) => /^[A-Za-zÄÖÜäöü]{2,12}$/.test(p.name))
      .sort((a, b) => (b.id === who.id) - (a.id === who.id));
    const wort = (bild, text) => {
      return h("button", { class: "wish-tile wort", "aria-label": text, onclick: () => wortSpuren(text, bild) },
        h("span", { class: "wish-pic", "aria-hidden": "true" }, typeof bild === "string" ? bild : bild()), h("strong", {}, text.toUpperCase()));
    };
    zeige(menue, h("div", { class: "wish-grid woerter" },
      h("button", { class: "wish-tile wort neu", "aria-label": "Ein Wort, das ich entdeckt habe", onclick: () => wortTippen() },
        h("span", { class: "wish-pic", "aria-hidden": "true" }, "📰"), h("strong", {}, "＋")),
      stand.woerter.map((w) => wort("📰", wortSprechen(w))),
      familie.map((p) => wort(() => face(p, 72), p.name)),
      WORDS.map(([bild, text]) => wort(bild, text))));
    speak("Such dir ein Wort aus. Oder tippe auf die Zeitung, wenn du selbst ein Wort entdeckt hast.");
  };

  /** Entdecktes Wort (Prospekt, Zettel) Buchstabe für Buchstabe abtippen, anhören, nachspuren. */
  const wortTippen = () => {
    let wort = "";
    const feld = h("div", { class: "wort-feld", "aria-live": "off" });
    const hoeren = rund("🔊", "Vorlesen", () => wort && speak(wortSprechen(wort)));
    const weg = rund("⌫", "Letzten Buchstaben löschen", () => { wort = wort.slice(0, -1); male(); });
    const los = rund("✏️", "Wort schreiben", () => {
      stand.woerter = [wort, ...stand.woerter.filter((w) => w !== wort)].slice(0, 8);
      stand.save();
      wortSpuren(wortSprechen(wort), "📰");
    });
    const male = () => {
      feld.replaceChildren(...[...wort].map((b) => h("span", {}, b)), h("span", { class: "cursor", "aria-hidden": "true" }));
      hoeren.disabled = weg.disabled = !wort;
      los.disabled = wort.length < 2;
    };
    male();
    zeige(wortWahl, feld, h("div", { class: "spiel-knoepfe" }, weg, hoeren, los),
      h("div", { class: "zeichen-wahl abc" }, LETTERS.map((b) =>
        h("button", { class: "zeichen", "aria-label": b, onclick: () => { wort = wortSauber(wort + b); male(); speak(b); } }, b))));
    speak("Welches Wort hast du entdeckt? Tippe die Buchstaben nacheinander an. Dann lese ich es dir vor.");
  };

  const wortSpuren = (text, bild) => {
    const zeichen = [...text.toUpperCase()];
    const zeile = h("div", { class: "wort-feld klein" }, zeichen.map((b) => h("span", {}, b)));
    const platz = h("div", { class: "spur-platz" });
    const buchstabe = (i) => {
      [...zeile.children].forEach((s, n) => { s.className = n < i ? "fertig" : n === i ? "jetzt" : ""; });
      const tafel = spurTafel(zeichen[i], () => {
        if (i + 1 < zeichen.length) { speak(zeichen[i]); spaeter(() => buchstabe(i + 1), 800); return; }
        zeile.lastChild.className = "fertig";
        speak(text);
        spaeter(() => feier(typeof bild === "string" ? bild : bild(), `${lob()} Du hast ${text} geschrieben!`, () => wortSpuren(text, bild), wortWahl), 1300);
      });
      platz.replaceChildren(tafel.board, h("div", { class: "spur-seite" },
        h("span", { class: "spur-bild", "aria-hidden": "true" }, typeof bild === "string" ? bild : bild()),
        rund("🔊", "Vorlesen", () => speak(text)), rund("👀", "Vormachen", tafel.zeig)));
    };
    zeige(wortWahl, zeile, platz);
    buchstabe(0);
    speak(`${text}. Schreib einen Buchstaben nach dem anderen.`);
  };

  // --- Rechnen und Buchstaben finden: Runden mit fünf Aufgaben ---

  const rechenWahl = () => {
    zeige(menue, h("div", { class: "wish-grid spiel-menue" },
      kachel("👆", "Zählen", () => runde("zaehlen"), "kind"),
      kachel("🍎+🍎", "Plus: dazu", () => runde("plus"), "kind text klein"),
      kachel("🍎−🍎", "Minus: weg", () => runde("minus"), "kind text klein"),
      kachel("🍽️🍽️", "Mal: gleich viele", () => runde("mal"), "kind text klein"),
      kachel("🐻🍪🐰", "Teilen: verteilen", () => runde("teilen"), "kind text klein")));
    speak("Zählen, dazu, weg, gleich viele, oder verteilen?");
  };

  const uhrWahl = () => {
    zeige(menue, h("div", { class: "wish-grid spiel-menue" },
      kachel("👆🕒", "Uhr ausprobieren", uhrProbieren, "kind text klein"),
      kachel("🕒❓", "Wie spät ist es?", () => runde("uhrlesen"), "kind text klein"),
      kachel("🎯🕒", "Uhr stellen", () => runde("uhrstellen"), "kind text klein"),
      kachel("🌅🌙", "Was machen wir wann?", () => runde("uhrtag"), "kind text klein")));
    speak("Möchtest du die Uhr ausprobieren, ablesen oder selbst stellen?");
  };

  /** Freies Drehen ohne Aufgabe: beim Loslassen sagt die Uhr, wie spät es ist. */
  const uhrProbieren = () => {
    const erklaerung = "Der kleine rote Zeiger zeigt die Stunde. Der große blaue Zeiger zeigt die Minuten. Dreh am kleinen Zeiger, dann sage ich dir, wie spät es ist.";
    const ziffern = h("div", { class: "term", "aria-hidden": "true" }, zeitZiffern(180));
    const uhr = lernuhr(180, { schritt: 15, onDreh: (t) => { ziffern.textContent = zeitZiffern(t); }, onLos: (t) => speak(`Es ist ${zeitSagen(t)}.`) });
    zeige(uhrWahl, h("div", { class: "uhr-platz" }, uhr.el, h("div", { class: "uhr-seite" }, ziffern,
      rund("🔊", "Vorlesen", () => speak(`Es ist ${zeitSagen(uhr.zeit())}.`)), rund("❓", "Erklären", () => speak(erklaerung)))));
    speak(erklaerung);
  };

  const raetselWahl = () => {
    zeige(menue, h("div", { class: "wish-grid spiel-menue" },
      kachel("🖼️", "Fehler im Bild finden", () => runde("fehler"), "kind"),
      kachel("1 2 ?", "Welche Zahl fehlt?", () => runde("reihe"), "kind text klein"),
      kachel("🔴🔵🔴", "Muster weiterführen", () => runde("muster"), "kind text klein"),
      kachel("🐶🦴", "Was gehört zusammen?", () => runde("zusammen"), "kind text klein"),
      kachel("🥚🐣❓", "Was passiert dann?", () => runde("vorhersage"), "kind text klein"),
      kachel("🧺", "Richtig einsortieren", () => runde("sortieren"), "kind"),
      kachel("🃏", "Paare finden", () => runde("memory"), "kind"),
      kachel("🙈", "Merken: Was fehlt?", () => runde("fehlt"), "kind")));
    speak("Welches Rätsel möchtest du lösen?");
  };

  const runde = (art) => {
    const uhr = art in UHR, raetsel = uhr || art in RAETSEL, lang = art === "fehler" || art === "memory";   // lange Aufgaben: kürzere Runde
    const zurueck = art === "finden" ? menue : uhr ? uhrWahl : raetsel ? raetselWahl : rechenWahl;
    const anzahl = lang ? 3 : AUFGABEN_JE_RUNDE;
    let vorige = "";
    const naechste = (nr) => {
      if (nr >= anzahl) return feier("🏆", "Super gemacht! Du hast alle Sterne geholt!", () => runde(art), zurueck);
      const { level = 1 } = stand.stufen[art] ?? {};
      let a, versuch = 0;
      // nicht zweimal hintereinander dieselbe Aufgabe
      do a = uhr ? uhraufgabe(art, level) : raetsel ? raetselaufgabe(art, level) : art === "finden" ? buchstabenaufgabe(level) : rechenaufgabe(art, level);
      while (`${a.a}/${a.b}/${a.richtig}` === vorige && ++versuch < 20);
      vorige = `${a.a}/${a.b}/${a.richtig}`;

      let daneben = false, geloest = false;
      const sterne = h("div", { class: "spiel-sterne", role: "img", "aria-label": `${nr} von ${anzahl} Sternen` },
        Array.from({ length: anzahl }, (_, i) => h("span", { class: i < nr ? "an" : "" }, "⭐")));
      const geschafft = (satz) => {
        if (geloest) return;
        geloest = true;
        stand.stufen[art] = naechsterStand(stand.stufen[art], !daneben, lang ? 2 : 5, UHR_STUFEN[art]);
        stand.save();
        sterne.children[nr].className = "an neu";
        speak(`${lob()} ${satz}`);
        // Sätze ausreden lassen, bevor die nächste Aufgabe vorgelesen wird
        spaeter(() => naechste(nr + 1), Math.max(2600, 1400 + satz.length * 75));
      };
      const szene = art === "finden" ? buchstabenSzene(a) : !raetsel ? rechenSzene(a)
        : art === "uhrstellen" ? stellSzene(a, geschafft, () => { daneben = true; })
        : art === "fehler" ? fehlerSzene(a, geschafft, () => { daneben = true; })
        : art === "memory" ? memorySzene(a, geschafft, () => { daneben = true; }) : raetselSzene(a);
      const tipp = (wert, knopf) => {
        if (geloest) return;
        if (wert !== a.richtig) {
          daneben = true;
          knopf.disabled = true;
          if (raetsel) speak(a.falsch(wert));
          else if (art === "finden") speak(`Das ist das ${wert}. ${a.frage}`);
          else szene.vorzaehlen();
          return;
        }
        knopf.classList.add("richtig");
        szene.loesung?.();
        geschafft(raetsel ? a.satz : art === "finden" ? `${a.richtig} wie ${a.wort}.` : `${wortSprechen(ZAHLWORT[a.richtig])}.`);
      };
      const antwort = h("div", { class: "antworten" }, (a.auswahl ?? []).map((wert) => {
        const b = h("button", { class: `antwort ${a.koerbe ? "korb" : ""}`, "aria-label": a.namen?.[wert] ?? String(wert), onclick: () => tipp(wert, b) },
          a.koerbe ? [h("span", { class: "korb-bilder", "aria-hidden": "true" }, a.koerbe[wert].join("")), h("span", { class: "wish-label" }, wert)] : h("strong", { class: a.texte ? "zeit" : "" }, a.texte?.[wert] ?? wert),
          // Anfangs Punkte unter der Zahl, damit das Kind auch abzählen kann
          !raetsel && art !== "finden" && level === 1 ? h("span", { class: "punkte", "aria-hidden": "true" }, Array.from({ length: wert }, () => h("i"))) : null);
        return b;
      }));
      zeige(zurueck, sterne, szene.el, antwort);
      if (szene.erstDann) { antwort.classList.add("wartet"); szene.erstDann(() => antwort.classList.remove("wartet")); }
      root.querySelector(".wish-top .wish-back").after(rund("🔊", "Nochmal vorlesen", () => speak(szene.frage?.() ?? a.frage)));
      speak(a.frage);
    };
    naechste(0);
  };

  const buchstabenSzene = (a) => ({
    el: h("div", { class: "szene" }, h("button", { class: "szene-bild", "aria-label": a.wort, onclick: () => speak(a.frage) }, a.art === "bild" ? a.bild : "👂")),
  });

  // --- Rätsel ---

  /** Bild zu einem Rätsel mit Auswahl-Antworten. */
  const raetselSzene = (a) => {
    const karte = (inhalt, cls = "") => h("span", { class: `rk ${cls}` }, inhalt);
    const reihe = (...k) => h("button", { class: "szene raetsel-reihe", "aria-label": "Nochmal vorlesen", onclick: () => speak(a.frage) }, ...k);
    const frei = karte("?", "frei");
    const loesung = () => { frei.textContent = a.richtig; frei.className = "rk gefunden"; };
    if (a.art === "uhrlesen") return { el: h("div", { class: "szene" }, lernuhr(a.zeit).el) };
    if (a.art === "uhrtag") return { el: h("div", { class: "szene uhr-tag" }, lernuhr(a.zeit).el, h("span", { class: "spur-bild", "aria-hidden": "true" }, a.himmel)) };
    if (a.art === "reihe") return { el: reihe(a.zahlen.map((z, i) => (i === a.luecke ? frei : karte(z)))), loesung };
    if (a.art === "muster") return { el: reihe(a.folge.map((b) => karte(b)), frei), loesung };
    if (a.art === "zusammen") return { el: reihe(karte(a.bild, "gross"), h("span", { class: "zeichen-plus" }, "+"), (frei.classList.add("gross"), frei)), loesung: () => { loesung(); frei.classList.add("gross"); } };
    if (a.art === "vorhersage") return { el: reihe(a.bilder.map((b) => karte(b, "gross")), h("span", { class: "zeichen-plus" }, "➜"), (frei.classList.add("gross"), frei)), loesung: () => { loesung(); frei.classList.add("gross"); } };
    if (a.art === "sortieren") return { el: h("div", { class: "szene" }, h("button", { class: "szene-bild", "aria-label": a.name, onclick: () => speak(a.frage) }, a.bild)) };

    // Was fehlt? Erst alles zeigen; das Kind sagt selbst, wann es fertig geschaut hat.
    let bereit = () => {}, versteckt = false;
    const feld = h("div", { class: "raetsel-reihe" }, a.gezeigt.map((b) => karte(b, "gross")));
    const weiter = h("button", { class: "spiel-rund", "aria-label": "Fertig geschaut", onclick: () => {
      versteckt = true;
      weiter.remove();
      feld.replaceChildren(...a.gezeigt.map(() => karte("🙈", "gross")));
      spaeter(() => { feld.replaceChildren(...a.rest.map((b) => karte(b, "gross")), (frei.classList.add("gross"), frei)); bereit(); speak(a.danach); }, 1200);
    } }, "🙈");
    return { el: h("div", { class: "szene" }, feld, weiter), loesung: () => { loesung(); frei.classList.add("gross"); },
      erstDann: (fn) => { bereit = fn; }, frage: () => (versteckt ? a.danach : a.frage) };
  };

  /** Uhr selbst stellen und mit dem Haken bestätigen. */
  const stellSzene = (a, geschafft, daneben) => {
    const uhr = lernuhr(a.start, { schritt: a.schritt });
    const fertig = rund("✅", "Fertig", () => {
      if (uhr.zeit() === a.richtig) {
        fertig.disabled = true;
        uhr.el.classList.add("stimmt");
        geschafft(a.satz);
      } else { daneben(); speak(a.falsch(uhr.zeit())); }
    });
    return { el: h("div", { class: "uhr-platz" }, uhr.el, h("div", { class: "uhr-seite" }, h("div", { class: "term", "aria-hidden": "true" }, a.ziel), fertig)) };
  };

  /** Zwei Bilder nebeneinander; Unterschiede dürfen in beiden angetippt werden. */
  const fehlerSzene = (a, geschafft, daneben) => {
    let gefunden = 0, fehltipps = 0;
    const punkte = h("div", { class: "fehler-punkte", "aria-hidden": "true" }, Array.from({ length: a.anzahl }, () => h("i")));
    const knoepfe = a.dinge.map(() => []);
    const treffer = (i) => {
      if (gefunden === a.anzahl) return;   // fertig: das Lob nicht unterbrechen
      if (!a.dinge[i].art) {
        speak("Hier ist alles gleich.");
        if (++fehltipps === 3) daneben();
        return;
      }
      if (knoepfe[i][0].classList.contains("gefunden")) return;
      knoepfe[i].forEach((b) => { b.classList.remove("tipp"); b.classList.add("gefunden"); });
      punkte.children[gefunden++].className = "an";
      if (gefunden === a.anzahl) geschafft("Du hast alle Unterschiede gefunden!"); else speak(`${ZAHLWORT[gefunden]}!`);
    };
    const bild = (seite) => h("div", { class: `fehlerbild ${a.szene}` }, a.dinge.map((d, i) => {
      const b = h("button", { class: `ding-frei ${seite === "rechts" && d.art === "farbe" ? "andersfarbig" : ""}`, "aria-label": `Stelle ${i + 1}`,
        style: `left:${d.x}%;top:${d.y}%;--gr:${d.gr}`, onclick: () => treffer(i) }, d[seite]);
      knoepfe[i].push(b);
      return b;
    }));
    const hilfe = rund("💡", "Tipp", () => {
      const i = a.dinge.findIndex((d, n) => d.art && !knoepfe[n][0].classList.contains("gefunden"));
      if (i < 0) return;
      daneben();
      knoepfe[i].forEach((b) => b.classList.add("tipp"));
      speak("Schau mal hier.");
    });
    return { el: h("div", { class: "szene" }, h("div", { class: "fehlerbilder" }, bild("bild"), bild("rechts")), h("div", { class: "spiel-knoepfe" }, punkte, hilfe)) };
  };

  /** Paare finden: zwei Karten aufdecken, gleiche bleiben liegen. */
  const memorySzene = (a, geschafft, daneben) => {
    let offen = [], paare = 0, zuege = 0, warten = false;
    const karten = a.karten.map((bild) => {
      const k = h("button", { class: "memory-karte", "aria-label": "Karte", onclick: () => {
        if (warten || k.classList.contains("offen")) return;
        k.classList.add("offen");
        k.textContent = bild;
        offen.push([k, bild]);
        if (offen.length < 2) return;
        const zwei = offen;
        offen = [];
        if (++zuege > a.paare * 3) daneben();
        if (zwei[0][1] === zwei[1][1]) {
          zwei.forEach(([x]) => x.classList.add("gefunden"));
          if (++paare === a.paare) geschafft("Du hast alle Paare gefunden!"); else speak("Ein Paar!");
          return;
        }
        warten = true;
        spaeter(() => { zwei.forEach(([x]) => { x.classList.remove("offen"); x.textContent = ""; }); warten = false; }, 1300);
      } });
      return k;
    });
    return { el: h("div", { class: `memory ${a.paare > 3 ? "viele" : ""}` }, karten) };
  };

  // --- Bilder zu den Rechenaufgaben ---

  /** Bild zur Rechenaufgabe. Dinge lassen sich antippen und zählen dabei laut mit. */
  const rechenSzene = (a) => {
    let gezaehlt = 0;
    const alle = [];
    const ding = () => {
      const b = h("button", { class: "ding", "aria-label": a.ding[1], onclick: () => {
        if (b.classList.contains("gezaehlt")) return;
        b.classList.add("gezaehlt");
        speak(ZAHLWORT[++gezaehlt]);
      } }, a.ding[0]);
      alle.push(b);
      return b;
    };
    const dinge = (n) => Array.from({ length: n }, ding);
    const term = h("div", { class: "term" }, a.term ? `${a.term} = ?` : "");
    const vorzaehlen = (liste = alle) => {
      gezaehlt = 0;
      alle.forEach((b) => b.classList.remove("gezaehlt"));
      speak(`Wir zählen zusammen. ${liste.map((_, i) => ZAHLWORT[i + 1]).join(", ")}.`);
      liste.forEach((b, i) => spaeter(() => { b.classList.add("gezaehlt"); gezaehlt = Math.max(gezaehlt, i + 1); }, 1500 + i * 550));
    };
    const loesung = () => { if (a.term) term.textContent = `${a.term} = ${a.richtig}`; };
    const szene = (...teile) => h("div", { class: "szene" }, h("div", { class: `bilder ${a.art}` }, ...teile), a.term ? term : null);

    if (a.art === "zaehlen") return { el: szene(h("div", { class: "gruppe" }, dinge(a.a))), vorzaehlen, loesung };
    if (a.art === "plus") {
      return { el: szene(h("div", { class: "gruppe" }, dinge(a.a)), h("span", { class: "zeichen-plus" }, "+"), h("div", { class: "gruppe" }, dinge(a.b))), vorzaehlen, loesung };
    }
    if (a.art === "minus") {
      const weg = Array.from({ length: a.b }, () => h("span", { class: "ding weg", "aria-hidden": "true" }, a.ding[0]));
      return { el: szene(h("div", { class: "gruppe" }, dinge(a.richtig), weg)), vorzaehlen, loesung };
    }
    if (a.art === "mal") return { el: szene(Array.from({ length: a.a }, () => h("div", { class: "gruppe teller" }, dinge(a.b)))), vorzaehlen, loesung };

    // Teilen: jedes angetippte Ding wandert reihum zum nächsten Tier
    let dran = 0, bereit = () => {};
    const frageDanach = `Wie viele ${a.ding[2]} hat jedes Tier?`;
    const teller = Array.from({ length: a.b }, () => h("div", { class: "gruppe teller" }));
    const vorrat = h("div", { class: "gruppe vorrat" }, Array.from({ length: a.a }, () => {
      const b = h("button", { class: "ding", "aria-label": a.ding[1], onclick: () => {
        b.remove();
        teller[dran % a.b].append(ding());
        dran++;
        if (dran === a.a) { vorrat.remove(); bereit(); speak(`Alle haben gleich viele. ${frageDanach}`); }
      } }, a.ding[0]);
      return b;
    }));
    return {
      el: szene(vorrat, h("div", { class: "tiere" }, teller.map((t, i) => h("div", { class: "tier" }, h("span", { "aria-hidden": "true" }, TIERE[i]), t)))),
      vorzaehlen: () => vorzaehlen([...teller[0].children]), loesung,
      erstDann: (fn) => { bereit = fn; },
      frage: () => (dran === a.a ? frageDanach : a.frage),
    };
  };

  menue();
}
