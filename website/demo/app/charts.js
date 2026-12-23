// Kleine SVG-Grafiken ohne Bibliothek: Säulen, Linien, Balken, Mini-Verlauf.
// Jede Grafik misst ihre Breite selbst (ResizeObserver), zeigt beim Antippen/Überfahren
// einen Hinweis mit den Werten und hat darunter die Zahlen als Tabelle.
// Farben: CSS-Variablen --s1 … --s3 (Reihen), --pos/--neg (Saldo), siehe styles.css.

import { h } from "./ui.js";

const NS = "http://www.w3.org/2000/svg";
const s = (tag, attrs = {}, ...kids) => {
  const el = document.createElementNS(NS, tag);
  for (const [k, v] of Object.entries(attrs)) if (v != null && v !== false) el.setAttribute(k, v);
  for (const k of kids.flat()) if (k != null) el.append(k);
  return el;
};

/** Hübsche Achsenschritte (1, 2, 2,5, 5 × 10^n). */
function ticks(min, max, count = 4) {
  if (max === min) max = min + 1;
  const raw = (max - min) / count;
  const mag = 10 ** Math.floor(Math.log10(raw));
  const step = [1, 2, 2.5, 5, 10].map((m) => m * mag).find((x) => x >= raw);
  const lo = Math.floor(min / step) * step;
  const hi = Math.ceil(max / step) * step;
  const out = [];
  for (let v = lo; v <= hi + step / 2; v += step) out.push(Math.round(v * 1e6) / 1e6);
  return out;
}

/** Kurze Eurobeträge für Achsen: 1.200 → „1,2 T“. Werte in Cent. */
export const shortEuro = (cents) => {
  const e = cents / 100;
  const a = Math.abs(e);
  if (a >= 1e6) return `${(e / 1e6).toLocaleString("de-DE", { maximumFractionDigits: 1 })} Mio`;
  if (a >= 1e3) return `${(e / 1e3).toLocaleString("de-DE", { maximumFractionDigits: 1 })} T`;
  return e.toLocaleString("de-DE", { maximumFractionDigits: 0 });
};
export const fullEuro = (cents) => (cents / 100).toLocaleString("de-DE", { style: "currency", currency: "EUR" });

/** Rahmen: Titel, Legende, Zeichenfläche, Hinweis, Tabelle. draw(width) baut das SVG. */
function frame({ title, note, legend, table, label }, draw) {
  const plot = h("div", { class: "chart-plot" });
  const tip = h("div", { class: "chart-tip", hidden: true, role: "status" });
  const box = h("figure", { class: "chart" },
    title ? h("figcaption", {}, h("strong", {}, title), note ? h("span", { class: "quiet" }, note) : null) : null,
    legend?.length > 1 ? h("div", { class: "chart-legend" }, legend.map((l) => h("span", {}, h("i", { class: `sw ${l.cls}${l.dashed ? " dashed" : ""}` }), l.name))) : null,
    h("div", { class: "chart-area", role: "img", "aria-label": label || title || "Grafik" }, plot, tip),
    table ? h("details", { class: "chart-table" }, h("summary", { class: "quiet" }, "Zahlen als Tabelle"), table) : null);
  let last = 0;
  const render = () => {
    const w = Math.round(plot.clientWidth || 320);
    if (w === last) return;
    last = w;
    tip.hidden = true;
    plot.replaceChildren(draw(w, tip, plot));
  };
  new ResizeObserver(render).observe(plot);
  return box;
}

function showTip(tip, plot, x, y, lines) {
  tip.replaceChildren(...lines.map((l, i) => (i === 0 ? h("strong", {}, l) : h("div", {}, l))));
  tip.hidden = false;
  const w = plot.clientWidth;
  tip.style.left = `${Math.max(4, Math.min(w - tip.offsetWidth - 4, x - tip.offsetWidth / 2))}px`;
  tip.style.top = `${Math.max(0, y - tip.offsetHeight - 10)}px`;
}

function tableOf(head, rows) {
  return h("table", { class: "num-table" },
    h("thead", {}, h("tr", {}, head.map((x) => h("th", {}, x)))),
    h("tbody", {}, rows.map((r) => h("tr", {}, r.map((x, i) => (i === 0 ? h("th", {}, x) : h("td", {}, x)))))));
}

/**
 * Säulen je Kategorie (z. B. Monat), mehrere Reihen nebeneinander.
 * series: [{ name, values (Cent), cls: "s1" | "s2" | … }]; signed: Werte unter 0 nach unten (Saldo, Farbe nach Vorzeichen).
 */
export function columns({ title, note, labels, series, signed = false, height = 200, tipLabels = labels }) {
  const legend = series.map((x) => ({ name: x.name, cls: x.cls }));
  const table = tableOf(["", ...series.map((x) => x.name)], tipLabels.map((l, i) => [l, ...series.map((x) => fullEuro(x.values[i] ?? 0))]));
  return frame({ title, note, legend: signed ? null : legend, table }, (w, tip, plot) => {
    const pad = { l: 44, r: 6, t: 10, b: 22 };
    const all = series.flatMap((x) => x.values);
    const t = ticks(Math.min(0, ...all), Math.max(0, ...all));
    const y = (v) => pad.t + (height - pad.t - pad.b) * (1 - (v - t[0]) / (t.at(-1) - t[0]));
    const band = (w - pad.l - pad.r) / labels.length;
    const gap = 2;
    const bw = Math.max(2, Math.min(28, (band * 0.72 - gap * (series.length - 1)) / series.length));
    const svg = s("svg", { width: w, height, viewBox: `0 0 ${w} ${height}` });
    for (const v of t) {
      svg.append(s("line", { x1: pad.l, x2: w - pad.r, y1: y(v), y2: y(v), class: v === 0 ? "axis" : "grid" }),
        s("text", { x: pad.l - 6, y: y(v) + 4, class: "tick", "text-anchor": "end" }, shortEuro(v)));
    }
    const every = Math.ceil(labels.length / Math.max(1, Math.floor((w - pad.l) / 34)));
    labels.forEach((l, i) => {
      const cx = pad.l + band * (i + 0.5);
      if (i % every === 0) svg.append(s("text", { x: cx, y: height - 6, class: "tick", "text-anchor": "middle" }, l));
      const groupW = bw * series.length + gap * (series.length - 1);
      series.forEach((ser, k) => {
        const v = ser.values[i] ?? 0;
        if (!v) return;
        const x = cx - groupW / 2 + k * (bw + gap);
        const y0 = y(0), y1 = y(v);
        const top = Math.min(y0, y1), hh = Math.max(1, Math.abs(y1 - y0));
        const r = Math.min(4, bw / 2, hh);
        // oben (bzw. bei negativen Werten unten) abgerundet, an der Nulllinie gerade
        const d = v >= 0
          ? `M${x},${top + hh} V${top + r} Q${x},${top} ${x + r},${top} H${x + bw - r} Q${x + bw},${top} ${x + bw},${top + r} V${top + hh} Z`
          : `M${x},${top} V${top + hh - r} Q${x},${top + hh} ${x + r},${top + hh} H${x + bw - r} Q${x + bw},${top + hh} ${x + bw},${top + hh - r} V${top} Z`;
        svg.append(s("path", { d, class: `fill ${signed ? (v >= 0 ? "pos" : "neg") : ser.cls}` }));
      });
    });
    const hit = s("rect", { x: pad.l, y: 0, width: w - pad.l - pad.r, height, fill: "transparent" });
    const hl = s("rect", { y: pad.t, height: height - pad.t - pad.b, width: band, class: "hover-band", visibility: "hidden" });
    svg.prepend(hl);
    const move = (ev) => {
      const rect = svg.getBoundingClientRect();
      const i = Math.max(0, Math.min(labels.length - 1, Math.floor((ev.clientX - rect.left - pad.l) / band)));
      hl.setAttribute("x", pad.l + band * i);
      hl.setAttribute("visibility", "visible");
      showTip(tip, plot, pad.l + band * (i + 0.5), pad.t + 10, [tipLabels[i], ...series.map((x) => `${series.length > 1 ? `${x.name}: ` : ""}${fullEuro(x.values[i] ?? 0)}`)]);
    };
    hit.addEventListener("pointermove", move);
    hit.addEventListener("pointerdown", move);
    hit.addEventListener("pointerleave", () => { tip.hidden = true; hl.setAttribute("visibility", "hidden"); });
    svg.append(hit);
    return svg;
  });
}

/**
 * Gestapelte Säulen: je Beschriftung (z. B. Person) ein Stapel oder mehrere nebeneinander.
 * stacks: [[{ name, values (Cent), cls }, …], …]; tops: Text über dem letzten Stapel (z. B. Summe oder Anteil).
 * rows: Zusatzzeilen für Tabelle und Hinweis [{ name, values (Text) }].
 */
export function stackedColumns({ title, note, labels, stacks, tops = [], rows = [], height = 240 }) {
  const all = stacks.flat();
  const table = h("div", { class: "table-wrap" }, tableOf(["", ...labels], [
    ...all.map((x) => [x.name, ...x.values.map(fullEuro)]), ...rows.map((r) => [r.name, ...r.values])]));
  return frame({ title, note, legend: all.map((x) => ({ name: x.name, cls: x.cls })), table }, (w, tip, plot) => {
    const pad = { l: 44, r: 6, t: 24, b: 22 };
    // Erstattungen können eine Kategorie ins Minus bringen: gezeichnet wird ab 0, die Zahl steht in Hinweis und Tabelle
    const val = (x, i) => Math.max(0, x.values[i] ?? 0);
    const sum = (st, i) => st.reduce((a, x) => a + val(x, i), 0);
    const t = ticks(0, Math.max(0, ...stacks.flatMap((st) => labels.map((_, i) => sum(st, i)))));
    const y = (v) => pad.t + (height - pad.t - pad.b) * (1 - v / t.at(-1));
    const band = (w - pad.l - pad.r) / labels.length;
    const gap = 2;
    const bw = Math.max(6, Math.min(36, (band * 0.72 - gap * (stacks.length - 1)) / stacks.length));
    const svg = s("svg", { width: w, height, viewBox: `0 0 ${w} ${height}` });
    const hl = s("rect", { y: pad.t, height: height - pad.t - pad.b, width: band, class: "hover-band", visibility: "hidden" });
    svg.append(hl);
    for (const v of t) {
      svg.append(s("line", { x1: pad.l, x2: w - pad.r, y1: y(v), y2: y(v), class: v === 0 ? "axis" : "grid" }),
        s("text", { x: pad.l - 6, y: y(v) + 4, class: "tick", "text-anchor": "end" }, shortEuro(v)));
    }
    labels.forEach((l, i) => {
      const cx = pad.l + band * (i + 0.5);
      const left = cx - (bw * stacks.length + gap * (stacks.length - 1)) / 2;
      svg.append(s("text", { x: cx, y: height - 6, class: "tick", "text-anchor": "middle" }, l));
      stacks.forEach((st, k) => {
        const x = left + k * (bw + gap);
        const parts = st.filter((p) => val(p, i));
        let run = 0;
        parts.forEach((p, n) => {
          const bottom = y(run) - (n ? gap : 0);   // 2 px Luft zwischen den Teilen
          run += val(p, i);
          const top = y(run);
          const hh = Math.max(1, bottom - top);
          const r = n === parts.length - 1 ? Math.min(4, bw / 2, hh) : 0;
          svg.append(s("path", { class: `fill ${p.cls}`,
            d: `M${x},${top + hh} V${top + r} Q${x},${top} ${x + r},${top} H${x + bw - r} Q${x + bw},${top} ${x + bw},${top + r} V${top + hh} Z` }));
        });
        if (k === stacks.length - 1 && tops[i]) {
          svg.append(s("text", { x: x + bw / 2, y: y(sum(st, i)) - 6, class: "tick top-label", "text-anchor": "middle" }, tops[i]));
        }
      });
    });
    const hit = s("rect", { x: pad.l, y: 0, width: w - pad.l - pad.r, height, fill: "transparent" });
    const move = (ev) => {
      const i = Math.max(0, Math.min(labels.length - 1, Math.floor((ev.clientX - svg.getBoundingClientRect().left - pad.l) / band)));
      hl.setAttribute("x", pad.l + band * i);
      hl.setAttribute("visibility", "visible");
      showTip(tip, plot, pad.l + band * (i + 0.5), pad.t + 10, [labels[i],
        ...all.filter((x) => x.values[i]).map((x) => `${x.name}: ${fullEuro(x.values[i])}`), ...rows.map((r) => `${r.name}: ${r.values[i]}`)]);
    };
    hit.addEventListener("pointermove", move);
    hit.addEventListener("pointerdown", move);
    hit.addEventListener("pointerleave", () => { tip.hidden = true; hl.setAttribute("visibility", "hidden"); });
    svg.append(hit);
    return svg;
  });
}

/**
 * Linien über die Zeit. x: Liste von Datumstexten JJJJ-MM-TT (gleich für alle Reihen) oder Zahlen.
 * series: [{ name, values, cls }]; marker: { at: Datum, label } senkrechte Linie (z. B. „heute“).
 * area: Fläche unter der ersten Reihe; step: Treppe (Wert gilt bis zum nächsten Punkt).
 */
export function lines({ title, note, x, series, marker = null, area = false, height = 200, fmtX = (d) => d, xTicks = null, events = [] }) {
  // Serien mit legend: false (z. B. gestrichelte Prognose derselben Linie) stehen nicht in der Legende; null = keine Angabe (Lücke)
  const legend = series.filter((ser) => ser.legend !== false).map((ser) => ({ name: ser.name, cls: ser.cls, dashed: ser.dashed }));
  const step = Math.max(1, Math.ceil(x.length / 24));
  const rows = x.map((d, i) => [fmtX(d), ...series.map((ser) => (ser.values[i] == null ? "" : fullEuro(ser.values[i])))]).filter((_, i) => i % step === 0 || i === x.length - 1);
  const table = tableOf(["", ...series.map((ser) => ser.name)], rows);
  const num = (d) => (typeof d === "number" ? d : Date.parse(`${d}T12:00:00Z`));
  return frame({ title, note, legend, table }, (w, tip, plot) => {
    const pad = { l: 46, r: 10, t: 12, b: 22 };
    const xs = x.map(num);
    const x0 = Math.min(...xs), x1 = Math.max(...xs, x0 + 1);
    const all = series.flatMap((ser) => ser.values).filter((v) => v != null);
    const t = ticks(Math.min(0, ...all), Math.max(0, ...all));
    const X = (v) => pad.l + (w - pad.l - pad.r) * ((v - x0) / (x1 - x0));
    const Y = (v) => pad.t + (height - pad.t - pad.b) * (1 - (v - t[0]) / (t.at(-1) - t[0]));
    const svg = s("svg", { width: w, height, viewBox: `0 0 ${w} ${height}` });
    for (const v of t) {
      svg.append(s("line", { x1: pad.l, x2: w - pad.r, y1: Y(v), y2: Y(v), class: v === 0 ? "axis" : "grid" }),
        s("text", { x: pad.l - 6, y: Y(v) + 4, class: "tick", "text-anchor": "end" }, shortEuro(v)));
    }
    // x-Beschriftung: Jahre bzw. vorgegebene Punkte
    const xt = xTicks ?? (() => {
      const years = [...new Set(x.map((d) => String(d).slice(0, 4)))];
      const every = Math.ceil(years.length / Math.max(1, Math.floor((w - pad.l) / 44)));
      return years.filter((_, i) => i % every === 0).map((y) => ({ at: `${y}-01-01`, label: y }));
    })();
    for (const tk of xt) {
      const px = X(num(tk.at));
      if (px >= pad.l - 1 && px <= w - pad.r + 1) svg.append(s("text", { x: px, y: height - 6, class: "tick", "text-anchor": "middle" }, tk.label));
    }
    series.forEach((ser, k) => {
      let d = "";
      let open = false;
      ser.values.forEach((v, i) => {
        if (v == null) { open = false; return; }
        const px = X(xs[i]), py = Y(v);
        d += `${d ? " " : ""}${open ? "L" : "M"}${px},${py}`;
        open = true;
      });
      if (!d) return;
      if (area && k === 0) svg.append(s("path", { d: `${d} L${X(xs.at(-1))},${Y(0)} L${X(xs[0])},${Y(0)} Z`, class: `area ${ser.cls}` }));
      svg.append(s("path", { d, class: `line ${ser.cls}`, ...(ser.dashed ? { "stroke-dasharray": "5 4" } : {}) }));
    });
    for (const ev of events) {
      const px = X(num(ev.at));
      svg.append(s("circle", { cx: px, cy: Y(ev.value), r: 4, class: `dot ${ev.cls || "s1"}` }));
    }
    if (marker) {
      const px = X(num(marker.at));
      svg.append(s("line", { x1: px, x2: px, y1: pad.t, y2: height - pad.b, class: "marker" }),
        s("text", { x: Math.min(px + 4, w - 40), y: pad.t + 8, class: "tick marker-label" }, marker.label));
    }
    const cross = s("line", { y1: pad.t, y2: height - pad.b, class: "cross", visibility: "hidden" });
    const dots = series.map((ser) => s("circle", { r: 4, class: `dot ${ser.cls}`, visibility: "hidden" }));
    svg.append(cross, ...dots);
    const hit = s("rect", { x: pad.l, y: 0, width: w - pad.l - pad.r, height, fill: "transparent" });
    const move = (e) => {
      const rect = svg.getBoundingClientRect();
      const v = x0 + ((e.clientX - rect.left - pad.l) / (w - pad.l - pad.r)) * (x1 - x0);
      let i = 0;
      for (let k = 0; k < xs.length; k++) if (Math.abs(xs[k] - v) < Math.abs(xs[i] - v)) i = k;
      const px = X(xs[i]);
      cross.setAttribute("x1", px); cross.setAttribute("x2", px); cross.setAttribute("visibility", "visible");
      dots.forEach((dot, k) => {
        const v = series[k].values[i];
        dot.setAttribute("cx", px); dot.setAttribute("cy", Y(v ?? 0)); dot.setAttribute("visibility", v == null ? "hidden" : "visible");
      });
      // gleiche Namen (Linie + Prognose) nur einmal
      const seen = new Set();
      const tipLines = series.filter((ser) => ser.values[i] != null).filter((ser) => { const n = ser.tipName ?? ser.name; if (seen.has(n)) return false; seen.add(n); return true; })
        .map((ser) => `${series.length > 1 ? `${ser.tipName ?? ser.name}: ` : ""}${fullEuro(ser.values[i])}`);
      showTip(tip, plot, px, pad.t + 10, [fmtX(x[i]), ...tipLines]);
    };
    hit.addEventListener("pointermove", move);
    hit.addEventListener("pointerdown", move);
    hit.addEventListener("pointerleave", () => { tip.hidden = true; cross.setAttribute("visibility", "hidden"); dots.forEach((d) => d.setAttribute("visibility", "hidden")); });
    svg.append(hit);
    return svg;
  });
}

/** Waagerechte Balken mit Beschriftung und Wert daneben (z. B. Kostenarten). rows: [{ label, value, extra }] */
export function bars({ title, note, rows, cls = "s1", fmt = fullEuro }) {
  const max = Math.max(1, ...rows.map((r) => Math.abs(r.value)));
  return h("figure", { class: "chart" },
    title ? h("figcaption", {}, h("strong", {}, title), note ? h("span", { class: "quiet" }, note) : null) : null,
    h("div", { class: "hbars" }, rows.map((r) => h("div", { class: "hbar" },
      h("span", { class: "hbar-label" }, r.label),
      h("span", { class: "hbar-track" }, h("span", { class: `hbar-fill ${r.cls || cls}`, style: `width:${Math.max(1, (Math.abs(r.value) / max) * 100)}%` })),
      h("span", { class: "hbar-value" }, fmt(r.value), r.extra ? h("small", { class: "quiet" }, ` ${r.extra}`) : null)))));
}

/** Mini-Verlauf (ohne Achsen) mit Punkt für heute. points: [{date, value}] */
export function spark(points, today, cls = "s1", width = 120, height = 34) {
  if (points.length < 2) return h("span");
  const xs = points.map((p) => Date.parse(`${p.date}T12:00:00Z`));
  const x0 = xs[0], x1 = Math.max(xs.at(-1), x0 + 1);
  const max = Math.max(1, ...points.map((p) => p.value));
  const X = (v) => 2 + (width - 4) * ((v - x0) / (x1 - x0));
  const Y = (v) => 2 + (height - 4) * (1 - v / max);
  const d = points.map((p, i) => `${i ? "L" : "M"}${X(xs[i])},${Y(p.value)}`).join(" ");
  const svg = s("svg", { width, height, viewBox: `0 0 ${width} ${height}`, class: "spark", "aria-hidden": "true" },
    s("path", { d: `${d} L${X(xs.at(-1))},${height - 2} L${X(xs[0])},${height - 2} Z`, class: `area ${cls}` }),
    s("path", { d, class: `line ${cls}` }));
  const t = Date.parse(`${today}T12:00:00Z`);
  if (t >= x0 && t <= x1) {
    let v = points[0].value;
    for (let i = 0; i < points.length && xs[i] <= t; i++) v = points[i].value;
    svg.append(s("line", { x1: X(t), x2: X(t), y1: 0, y2: height, class: "marker" }), s("circle", { cx: X(t), cy: Y(v), r: 3.5, class: `dot ${cls}` }));
  }
  return svg;
}

/** Zeitleiste: je Zeile ein Balken von start bis end, senkrechte Linie heute. rows: [{label, start, end, progress}] */
export function timeline({ title, note, rows, today }) {
  const num = (d) => Date.parse(`${d}T12:00:00Z`);
  const x0 = Math.min(...rows.map((r) => num(r.start)), num(today));
  const x1 = Math.max(...rows.map((r) => num(r.end || today)), num(today) + 1);
  const pos = (d) => `${((num(d) - x0) / (x1 - x0)) * 100}%`;
  const y0 = new Date(x0).getUTCFullYear(), y1 = new Date(x1).getUTCFullYear();
  const yearStep = Math.ceil((y1 - y0 + 1) / 4);
  const years = [];
  const t = num(today), span = x1 - x0;
  // Jahreszahlen nicht zu dicht und nicht über „heute“
  for (let y = y0 + 1; y <= y1; y += yearStep) if (Math.abs(num(`${y}-01-01`) - t) / span > 0.2) years.push(y);
  return h("figure", { class: "chart" },
    title ? h("figcaption", {}, h("strong", {}, title), note ? h("span", { class: "quiet" }, note) : null) : null,
    h("div", { class: "timeline" },
      rows.map((r) => h("div", { class: "tl-row" },
        h("span", { class: "tl-label" }, r.label),
        h("span", { class: "tl-track" },
          h("span", { class: "tl-bar", style: `left:${pos(r.start)};width:calc(${pos(r.end || today)} - ${pos(r.start)})`,
            title: `${r.label}: ${r.startLabel} bis ${r.endLabel}` },
            h("span", { class: "tl-done", style: `width:${Math.round((r.progress ?? 0) * 100)}%` })),
          h("span", { class: "tl-end" , style: `left:${pos(r.end || today)}` }, r.endLabel)))),
      h("div", { class: "tl-row tl-axis" }, h("span", { class: "tl-label" }),
        h("span", { class: "tl-track" }, years.map((y) => h("span", { class: "tl-year", style: `left:${pos(`${y}-01-01`)}` }, y)),
          h("span", { class: "tl-today", style: `left:${pos(today)}` }, "heute")))));
}
