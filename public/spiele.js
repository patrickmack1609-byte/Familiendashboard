// Lernspiele der Kinder-Ansicht: Buchstaben, Zahlen und Wörter mit dem Finger nachspuren,
// Buchstaben finden und Rechnen mit Bildern. Alles wird vorgelesen, nichts muss gelesen werden.
// Der Lernstand liegt je Kind auf dem Gerät (localStorage), nicht auf dem Server.

import { h, svg, face, speak } from "./ui.js";
import { VIEWBOX, STROKES, LETTERS, DIGITS, ANLAUT, WORDS } from "./buchstaben.js";
import { ZAHLWORT, rechenaufgabe, buchstabenaufgabe, naechsterStand, wortSauber, wortSprechen } from "./spiele-aufgaben.js";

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
      kachel("🧮", "Rechnen", rechenWahl, "kind")));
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

  const runde = (art) => {
    const zurueck = art === "finden" ? menue : rechenWahl;
    let vorige = "";
    const naechste = (nr) => {
      if (nr >= AUFGABEN_JE_RUNDE) return feier("🏆", "Super gemacht! Du hast alle Sterne geholt!", () => runde(art), zurueck);
      const { level = 1 } = stand.stufen[art] ?? {};
      let a, versuch = 0;
      // nicht zweimal hintereinander dieselbe Aufgabe
      do a = art === "finden" ? buchstabenaufgabe(level) : rechenaufgabe(art, level);
      while (`${a.a}/${a.b}/${a.richtig}` === vorige && ++versuch < 20);
      vorige = `${a.a}/${a.b}/${a.richtig}`;

      let daneben = false, geloest = false;
      const sterne = h("div", { class: "spiel-sterne", role: "img", "aria-label": `${nr} von ${AUFGABEN_JE_RUNDE} Sternen` },
        Array.from({ length: AUFGABEN_JE_RUNDE }, (_, i) => h("span", { class: i < nr ? "an" : "" }, "⭐")));
      const szene = art === "finden" ? buchstabenSzene(a) : rechenSzene(a);
      const tipp = (wert, knopf) => {
        if (geloest) return;
        if (wert !== a.richtig) {
          daneben = true;
          knopf.disabled = true;
          if (art === "finden") speak(`Das ist das ${wert}. ${a.frage}`); else szene.vorzaehlen();
          return;
        }
        geloest = true;
        stand.stufen[art] = naechsterStand(stand.stufen[art], !daneben);
        stand.save();
        knopf.classList.add("richtig");
        sterne.children[nr].className = "an neu";
        szene.loesung?.();
        const satz = art === "finden" ? `${a.richtig} wie ${a.wort}.` : `${wortSprechen(ZAHLWORT[a.richtig])}.`;
        speak(`${lob()} ${satz}`);
        spaeter(() => naechste(nr + 1), 2600);
      };
      const antwort = h("div", { class: "antworten" }, a.auswahl.map((wert) => {
        const b = h("button", { class: "antwort", "aria-label": String(wert), onclick: () => tipp(wert, b) }, h("strong", {}, wert),
          // Anfangs Punkte unter der Zahl, damit das Kind auch abzählen kann
          art !== "finden" && level === 1 ? h("span", { class: "punkte", "aria-hidden": "true" }, Array.from({ length: wert }, () => h("i"))) : null);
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
