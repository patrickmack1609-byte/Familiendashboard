// STL-Betrachter für die 3D-Druck-Seite: zeigt die Datei im Browser (kein Hochladen auf den Server),
// schätzt das Materialgewicht, nennt einen Richtpreis und lässt Flächen einfärben.
// Bauen: siehe README in diesem Ordner.
import { Scene, PerspectiveCamera, WebGLRenderer, Color, HemisphereLight, DirectionalLight, Mesh, MeshStandardMaterial,
  GridHelper, Box3, Vector3, Vector2, Raycaster, BufferAttribute, SRGBColorSpace, ACESFilmicToneMapping } from 'three';
import { STLLoader } from 'three/examples/jsm/loaders/STLLoader.js';
import { OrbitControls } from 'three/examples/jsm/controls/OrbitControls.js';

// Preise je kg (Patrick, 16.12.2026) nach Material und Anzahl Farben
const PREIS = { PLA: [50, 100, 150, 250], PETG: [70, 150, 200, 350] };
const DICHTE = { PLA: 1.24, PETG: 1.27 };      // g/cm³
const VERSAND = 6.19;                           // € Verpackung und Versand je Sendung
const WAND = 1.2;                               // mm Außenhaut (Wände, Boden, Deckel)
const SCHICHT = 0.2;                            // mm Schichthöhe für die Farbwechsel-Prüfung
const MEHR = 0.5;                               // Aufschlag bei Farbwechsel innerhalb einer Schicht (Patrick)
const FARBEN = [
  ['Grau', '#8a8f99'], ['Schwarz', '#26272b'], ['Weiß', '#f1f1ee'], ['Rot', '#d4322c'], ['Orange', '#f07d1a'],
  ['Gelb', '#f4c20d'], ['Grün', '#2f9e50'], ['Blau', '#2f62d8'], ['Hellblau', '#5cb8f0'], ['Lila', '#7d52cc'],
  ['Pink', '#ea6aa8'], ['Braun', '#7b4a2a'],
];
const START = [0, 3, 7, 5];                     // Vorbelegung: Grau, Rot, Blau, Gelb
const SLOTNAME = i => i === 0 ? 'Grundkörper' : `Farbe ${i + 1}`;

const $ = id => document.getElementById(id);
const eur = v => v.toLocaleString('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';
const zahl = (v, d = 0) => v.toLocaleString('de-DE', { minimumFractionDigits: d, maximumFractionDigits: d });

const wrap = $('stl-view');
const scene = new Scene(); scene.background = new Color('#0b0f1d');
const camera = new PerspectiveCamera(40, 1, 0.1, 10000);
const renderer = new WebGLRenderer({ antialias: true, preserveDrawingBuffer: false });
renderer.setPixelRatio(Math.min(devicePixelRatio, 2)); renderer.outputColorSpace = SRGBColorSpace; renderer.toneMapping = ACESFilmicToneMapping;
wrap.prepend(renderer.domElement);
scene.add(new HemisphereLight('#ffffff', '#30364a', 1.6));
const sun = new DirectionalLight('#ffffff', 2.2); sun.position.set(1, 2, 1.5); scene.add(sun);
const back = new DirectionalLight('#9cc8ff', 0.8); back.position.set(-1.5, 0.5, -1); scene.add(back);
const controls = new OrbitControls(camera, renderer.domElement); controls.enableDamping = true;
let grid = null, mesh = null, daten = null;

// Farbaufteilung: je Dreieck die Nummer der Farbe (0 = Grundkörper)
const slots = START.slice();                    // Index in FARBEN je Farbe
let pinsel = 0, tri = null, nachbarn = null, normalen = null, mitten = null, punktId = null, punkte = 0;
const verlauf = [];
let pruefung = { konflikt: 0, von: 0, bis: 0 };

function groesse() { const w = wrap.clientWidth, h = wrap.clientHeight; renderer.setSize(w, h, false); camera.aspect = w / h; camera.updateProjectionMatrix(); }
new ResizeObserver(groesse).observe(wrap); groesse();
(function loop() { controls.update(); renderer.render(scene, camera); requestAnimationFrame(loop); })();

// Volumen (mm³) und Oberfläche (mm²) aus den Dreiecken
function messen(geo) {
  const p = geo.attributes.position.array; let vol = 0, flaeche = 0;
  const a = new Vector3(), b = new Vector3(), c = new Vector3(), ab = new Vector3(), ac = new Vector3();
  for (let i = 0; i < p.length; i += 9) {
    a.set(p[i], p[i + 1], p[i + 2]); b.set(p[i + 3], p[i + 4], p[i + 5]); c.set(p[i + 6], p[i + 7], p[i + 8]);
    vol += a.dot(ab.copy(b).cross(c)) / 6;
    flaeche += ab.subVectors(b, a).cross(ac.subVectors(c, a)).length() / 2;
  }
  return { vol: Math.abs(vol), flaeche };
}

// Gleiche Eckpunkte zusammenführen, Normalen und Nachbarn je Dreieck bestimmen
function aufbauen(geo) {
  const p = geo.attributes.position.array, n = p.length / 9;
  const ids = new Map(); punktId = new Uint32Array(n * 3); punkte = 0;
  for (let v = 0; v < n * 3; v++) {
    const k = `${Math.round(p[v * 3] * 1000)},${Math.round(p[v * 3 + 1] * 1000)},${Math.round(p[v * 3 + 2] * 1000)}`;
    let id = ids.get(k); if (id === undefined) { id = punkte++; ids.set(k, id); }
    punktId[v] = id;
  }
  normalen = new Float32Array(n * 3); mitten = new Float32Array(n * 3);
  const a = new Vector3(), b = new Vector3(), c = new Vector3();
  for (let t = 0; t < n; t++) {
    const o = t * 9;
    a.set(p[o], p[o + 1], p[o + 2]); b.set(p[o + 3], p[o + 4], p[o + 5]); c.set(p[o + 6], p[o + 7], p[o + 8]);
    mitten[t * 3] = (a.x + b.x + c.x) / 3; mitten[t * 3 + 1] = (a.y + b.y + c.y) / 3; mitten[t * 3 + 2] = (a.z + b.z + c.z) / 3;
    b.sub(a); c.sub(a); b.cross(c).normalize();
    normalen[t * 3] = b.x; normalen[t * 3 + 1] = b.y; normalen[t * 3 + 2] = b.z;
  }
  const kanten = new Map(); nachbarn = new Int32Array(n * 3).fill(-1);
  for (let t = 0; t < n; t++) for (let e = 0; e < 3; e++) {
    const i = punktId[t * 3 + e], j = punktId[t * 3 + (e + 1) % 3];
    const k = i < j ? i * 67108864 + j : j * 67108864 + i;
    const g = kanten.get(k);
    if (g === undefined) kanten.set(k, t * 3 + e);
    else { nachbarn[t * 3 + e] = Math.floor(g / 3); nachbarn[g] = t; }
  }
  tri = new Uint8Array(n);
}

function farbeSetzen(t) {
  const col = mesh.geometry.attributes.color, c = new Color(FARBEN[slots[tri[t]]][1]).convertSRGBToLinear();
  for (let k = 0; k < 3; k++) col.setXYZ(t * 3 + k, c.r, c.g, c.b);
}
function alleFarben() {
  if (!mesh) return;
  for (let t = 0; t < tri.length; t++) farbeSetzen(t);
  mesh.geometry.attributes.color.needsUpdate = true;
}

// Welche Dreiecke gehören zur angetippten Stelle?
function auswahl(start, punkt) {
  const modus = $('stl-modus').value, n = tri.length;
  if (modus === 'pinsel') {
    const r = Math.max(daten.x, daten.y, daten.z) * 0.04, r2 = r * r, out = [], seen = new Uint8Array(n), stapel = [start];
    seen[start] = 1;
    while (stapel.length) {
      const t = stapel.pop(); out.push(t);
      for (let e = 0; e < 3; e++) {
        const u = nachbarn[t * 3 + e]; if (u < 0 || seen[u]) continue; seen[u] = 1;
        const dx = mitten[u * 3] - punkt.x, dy = mitten[u * 3 + 1] - punkt.y, dz = mitten[u * 3 + 2] - punkt.z;
        if (dx * dx + dy * dy + dz * dz <= r2) stapel.push(u);
      }
    }
    return out;
  }
  const grenze = modus === 'eben' ? Math.cos(2 * Math.PI / 180) : Math.cos(20 * Math.PI / 180);
  const out = [], seen = new Uint8Array(n), stapel = [start]; seen[start] = 1;
  const sx = normalen[start * 3], sy = normalen[start * 3 + 1], sz = normalen[start * 3 + 2];
  while (stapel.length) {
    const t = stapel.pop(); out.push(t);
    const bx = modus === 'eben' ? sx : normalen[t * 3], by = modus === 'eben' ? sy : normalen[t * 3 + 1], bz = modus === 'eben' ? sz : normalen[t * 3 + 2];
    for (let e = 0; e < 3; e++) {
      const u = nachbarn[t * 3 + e]; if (u < 0 || seen[u]) continue;
      if (bx * normalen[u * 3] + by * normalen[u * 3 + 1] + bz * normalen[u * 3 + 2] >= grenze) { seen[u] = 1; stapel.push(u); }
    }
  }
  return out;
}

function malen(ev) {
  if (!mesh || +$('stl-farben').value < 2) return;
  const r = renderer.domElement.getBoundingClientRect();
  const ray = new Raycaster(); ray.setFromCamera(new Vector2((ev.clientX - r.left) / r.width * 2 - 1, -(ev.clientY - r.top) / r.height * 2 + 1), camera);
  const hit = ray.intersectObject(mesh)[0]; if (!hit) return;
  const liste = auswahl(hit.faceIndex, hit.point);
  const vorher = liste.map(t => tri[t]);
  if (vorher.every(v => v === pinsel)) return;
  verlauf.push({ liste, vorher });
  for (const t of liste) { tri[t] = pinsel; farbeSetzen(t); }
  mesh.geometry.attributes.color.needsUpdate = true;
  rechnen();
}
let druck = null;
renderer.domElement.addEventListener('pointerdown', e => { druck = { x: e.clientX, y: e.clientY, t: performance.now() }; });
renderer.domElement.addEventListener('pointerup', e => {
  if (druck && Math.hypot(e.clientX - druck.x, e.clientY - druck.y) < 6 && performance.now() - druck.t < 600) malen(e);
  druck = null;
});

// Gibt es Schichten, in denen mehr als eine Farbe liegt?
function schichtenPruefen() {
  const n = tri.length, p = mesh.geometry.attributes.position.array, hoch = daten.z;
  const L = Math.max(1, Math.ceil(hoch / SCHICHT)), wand = new Uint8Array(L), haut = new Uint8Array(L);
  for (let t = 0; t < n; t++) {
    const bit = 1 << tri[t], o = t * 9;
    const y0 = Math.min(p[o + 1], p[o + 4], p[o + 7]), y1 = Math.max(p[o + 1], p[o + 4], p[o + 7]);
    if (y1 - y0 < 1e-3) {                       // waagrechte Fläche: Schicht darunter (Deckfläche) oder darüber (Unterseite)
      const ny = normalen[t * 3 + 1];
      if (Math.abs(ny) < 0.5) continue;
      const k = ny > 0 ? Math.round(y0 / SCHICHT) - 1 : Math.round(y0 / SCHICHT);
      if (k >= 0 && k < L) haut[k] |= bit;
      continue;
    }
    const k0 = Math.max(0, Math.ceil(y0 / SCHICHT - 0.5)), k1 = Math.min(L - 1, Math.floor(y1 / SCHICHT - 0.5));
    for (let k = k0; k <= k1; k++) wand[k] |= bit;
  }
  const anzahl = m => { let c = 0; for (; m; m &= m - 1) c++; return c; };
  let konflikt = 0, von = -1, bis = -1;
  for (let k = 0; k < L; k++) {
    // Ganz oben und ganz unten färbt eine einfarbige Deck- oder Bodenfläche die ganze Schicht, das geht ohne Wechsel.
    const rand = (k === L - 1 || k === 0) && anzahl(haut[k]) === 1;
    const m = rand ? haut[k] : (wand[k] | haut[k]);
    if (anzahl(m) > 1) { konflikt++; if (von < 0) von = k; bis = k; }
  }
  return { konflikt, von: von * SCHICHT, bis: (bis + 1) * SCHICHT };
}

function slotsZeigen() {
  const anz = +$('stl-farben').value, box = $('stl-slots');
  box.innerHTML = '';
  for (let i = 0; i < anz; i++) {
    const row = document.createElement('label'); row.className = 'stl-slot' + (i === pinsel && anz > 1 ? ' aktiv' : '');
    row.innerHTML = `${anz > 1 ? `<input type="radio" name="stl-pinsel" value="${i}"${i === pinsel ? ' checked' : ''}>` : ''}<i style="background:${FARBEN[slots[i]][1]}"></i><span>${SLOTNAME(i)}</span><select aria-label="Farbe für ${SLOTNAME(i)}">${FARBEN.map(([name], j) => `<option value="${j}"${j === slots[i] ? ' selected' : ''}>${name}</option>`).join('')}</select>`;
    row.querySelector('select').addEventListener('change', e => { slots[i] = +e.target.value; slotsZeigen(); alleFarben(); rechnen(); });
    row.querySelector('input')?.addEventListener('change', () => { pinsel = i; slotsZeigen(); });
    box.append(row);
  }
  $('stl-mal').hidden = anz < 2;
  $('stl-tip').textContent = anz > 1 ? 'Ziehen zum Drehen, Zoomen mit Scrollen oder zwei Fingern. Antippen färbt die Fläche.' : 'Ziehen zum Drehen, Scrollen oder zwei Finger zum Zoomen';
}

function zeigen(geo, name) {
  if (mesh) { scene.remove(mesh); mesh.geometry.dispose(); }
  geo.rotateX(-Math.PI / 2);                    // STL: Z nach oben, three.js: Y nach oben
  geo.computeBoundingBox(); const bb = geo.boundingBox, mitte = new Vector3(); bb.getCenter(mitte);
  geo.translate(-mitte.x, -bb.min.y, -mitte.z); geo.computeVertexNormals();
  const m = messen(geo); const box = new Box3().setFromBufferAttribute(geo.attributes.position); const s = new Vector3(); box.getSize(s);
  daten = { name, ...m, x: s.x, y: s.z, z: s.y };
  aufbauen(geo); verlauf.length = 0; pinsel = 0;
  geo.setAttribute('color', new BufferAttribute(new Float32Array(geo.attributes.position.count * 3), 3));
  mesh = new Mesh(geo, new MeshStandardMaterial({ vertexColors: true, roughness: 0.55, metalness: 0.05 }));
  scene.add(mesh); alleFarben();
  const r = Math.max(s.x, s.y, s.z);
  if (grid) scene.remove(grid);
  const g = Math.ceil(r * 1.6 / 10) * 10; grid = new GridHelper(g, g / 10, '#4a5578', '#232a40'); scene.add(grid);
  camera.near = r / 100; camera.far = r * 100; camera.position.set(r * 1.3, r * 1.0, r * 1.5); camera.updateProjectionMatrix();
  controls.target.set(0, s.y / 2, 0); controls.update();
  wrap.classList.add('loaded'); $('stl-farbplan').hidden = false; slotsZeigen(); rechnen();
}

function farbText() {
  const anz = +$('stl-farben').value;
  if (anz < 2) return `Farbe: ${FARBEN[slots[0]][0]}`;
  const zahlen = new Array(anz).fill(0);
  for (const v of tri) zahlen[v]++;
  const zeilen = [];
  for (let i = 0; i < anz; i++) zeilen.push(`- ${SLOTNAME(i)}: ${FARBEN[slots[i]][0]}${i ? (zahlen[i] ? '' : ' (noch keine Fläche eingefärbt)') : ''}`);
  return `Farbaufteilung:\n${zeilen.join('\n')}`;
}

function rechnen() {
  if (!daten) return;
  const mat = $('stl-mat').value, farben = +$('stl-farben').value, fuell = +$('stl-fuell').value / 100;
  for (let t = 0; t < tri.length; t++) if (tri[t] >= farben) { tri[t] = 0; farbeSetzen(t); }
  if (pinsel >= farben) pinsel = 0;
  mesh.geometry.attributes.color.needsUpdate = true;
  pruefung = farben > 1 ? schichtenPruefen() : { konflikt: 0 };
  const huelle = Math.min(daten.vol, daten.flaeche * WAND);
  const gramm = (huelle + (daten.vol - huelle) * fuell) / 1000 * DICHTE[mat];
  const preis = gramm / 1000 * PREIS[mat][farben - 1];
  const mehr = pruefung.konflikt ? preis * MEHR : 0;
  $('stl-name').textContent = daten.name;
  $('stl-mass').textContent = `${zahl(daten.x, 1)} × ${zahl(daten.y, 1)} × ${zahl(daten.z, 1)} mm`;
  $('stl-vol').textContent = `${zahl(daten.vol / 1000, 1)} cm³`;
  $('stl-gew').textContent = `ca. ${zahl(gramm)} g`;
  $('stl-druck').textContent = `ca. ${eur(preis)}`;
  $('stl-mehr-li').hidden = !mehr; $('stl-mehr').textContent = `ca. ${eur(mehr)}`;
  $('stl-preis').textContent = `ca. ${eur(preis + mehr + VERSAND)}`;
  $('stl-satz').textContent = `${eur(PREIS[mat][farben - 1])} je kg (${mat}, ${farben === 1 ? 'einfarbig' : farben + '-farbig'})`;
  $('stl-warn').hidden = !pruefung.konflikt;
  if (pruefung.konflikt) $('stl-warn-text').textContent = `In ${zahl(pruefung.konflikt)} von ${zahl(Math.ceil(daten.z / SCHICHT))} Schichten (Höhe ${zahl(pruefung.von, 1)} bis ${zahl(pruefung.bis, 1)} mm) liegen mehrere Farben nebeneinander. Dort muss der Drucker innerhalb jeder Schicht die Farbe wechseln. Dafür berechnen wir 50 % Mehraufwand auf den Druck.`;
  const leer = farben > 1 && !tri.some(v => v > 0);
  const warn = Math.max(daten.x, daten.y, daten.z);
  $('stl-hinweis').textContent = warn < 3 ? 'Das Modell ist sehr klein. Ist es vielleicht in Zentimetern oder Metern gespeichert? Wir rechnen in Millimetern.'
    : warn > 350 ? 'Das Modell ist größer als 35 cm. Wir drucken es dann in Teilen, bitte fragen Sie an.'
    : leer ? 'Tippen Sie im Modell auf die Flächen, die eine andere Farbe bekommen sollen.' : '';
  const t = $('d-text');
  if (t && !t.dataset.selbst) t.value = `Datei: ${daten.name}\nGröße: ${$('stl-mass').textContent}\nMaterial: ${mat}, ${farben === 1 ? 'einfarbig' : farben + '-farbig'}, Füllung ${Math.round(fuell * 100)} %\n${farbText()}\n`
    + (farben > 1 ? `Farbwechsel innerhalb einer Schicht: ${pruefung.konflikt ? `ja, in ${pruefung.konflikt} Schichten (+50 % Mehraufwand)` : 'nein'}\nFarbplan: Datei ${dateiName()} (schicke ich mit der STL-Datei)\n` : '')
    + `Geschätztes Gewicht: ${$('stl-gew').textContent}\nDruck: ${$('stl-druck').textContent}\n`
    + (mehr ? `Mehraufwand Farbwechsel in der Schicht: ${$('stl-mehr').textContent}\n` : '')
    + `Verpackung und Versand: ${eur(VERSAND)}\nRichtpreis gesamt: ${$('stl-preis').textContent}\n\nWünsche (Stückzahl, Termin):\n`;
}

// Farbplan als 3MF: Bambu Studio und PrusaSlicer lesen die bemalten Dreiecke (paint_color / mmu_segmentation)
const dateiName = () => (daten?.name || 'modell').replace(/\.stl$/i, '') + '-farbplan.3mf';
const CODE = ['', '8', '0C', '1C'];             // Farbe 2 bis 4 = Extruder 2 bis 4, Grundkörper = Extruder 1 (ohne Angabe)
function crc32(bytes) {
  let c, crc = 0xFFFFFFFF;
  for (let i = 0; i < bytes.length; i++) { c = (crc ^ bytes[i]) & 0xFF; for (let k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; crc = (crc >>> 8) ^ c; }
  return (crc ^ 0xFFFFFFFF) >>> 0;
}
function zip(dateien) {                         // ZIP ohne Kompression
  const enc = new TextEncoder(), teile = [], zentral = []; let off = 0;
  for (const [name, inhalt] of dateien) {
    const nb = enc.encode(name), data = typeof inhalt === 'string' ? enc.encode(inhalt) : inhalt, crc = crc32(data);
    const kopf = new DataView(new ArrayBuffer(30));
    kopf.setUint32(0, 0x04034b50, true); kopf.setUint16(4, 20, true); kopf.setUint16(6, 0x0800, true);
    kopf.setUint32(14, crc, true); kopf.setUint32(18, data.length, true); kopf.setUint32(22, data.length, true); kopf.setUint16(26, nb.length, true);
    const z = new DataView(new ArrayBuffer(46));
    z.setUint32(0, 0x02014b50, true); z.setUint16(4, 20, true); z.setUint16(6, 20, true); z.setUint16(8, 0x0800, true);
    z.setUint32(16, crc, true); z.setUint32(20, data.length, true); z.setUint32(24, data.length, true); z.setUint16(28, nb.length, true); z.setUint32(42, off, true);
    teile.push(kopf, nb, data); zentral.push(z, nb); off += 30 + nb.length + data.length;
  }
  const groesse = zentral.reduce((s, x) => s + x.byteLength, 0), ende = new DataView(new ArrayBuffer(22));
  ende.setUint32(0, 0x06054b50, true); ende.setUint16(8, dateien.length, true); ende.setUint16(10, dateien.length, true);
  ende.setUint32(12, groesse, true); ende.setUint32(16, off, true);
  return new Blob([...teile, ...zentral, ende], { type: 'model/3mf' });
}
function farbplan3mf() {
  const p = mesh.geometry.attributes.position.array, erste = new Int32Array(punkte).fill(-1);
  for (let v = 0; v < punktId.length; v++) if (erste[punktId[v]] < 0) erste[punktId[v]] = v;
  const f = x => +x.toFixed(4);
  const vs = []; for (let i = 0; i < punkte; i++) { const v = erste[i] * 3; vs.push(`<vertex x="${f(p[v])}" y="${f(-p[v + 2])}" z="${f(p[v + 1])}"/>`); }
  const ts = [];
  for (let t = 0; t < tri.length; t++) {
    const a = punktId[t * 3], b = punktId[t * 3 + 1], c = punktId[t * 3 + 2];
    if (a === b || b === c || a === c) continue;
    const code = CODE[tri[t]];
    ts.push(`<triangle v1="${a}" v2="${b}" v3="${c}"${code ? ` paint_color="${code}" slic3rpe:mmu_segmentation="${code}"` : ''}/>`);
  }
  const anz = +$('stl-farben').value, beschr = Array.from({ length: anz }, (_, i) => `Extruder ${i + 1} = ${SLOTNAME(i)}: ${FARBEN[slots[i]][0]}`).join('; ');
  const model = `<?xml version="1.0" encoding="UTF-8"?>\n<model unit="millimeter" xml:lang="de-DE" xmlns="http://schemas.microsoft.com/3dmanufacturing/core/2015/02" xmlns:slic3rpe="http://schemas.slic3r.org/3mf/2017/06">\n<metadata name="Title">${daten.name.replace(/[<&"]/g, '')}</metadata>\n<metadata name="Description">${beschr}</metadata>\n<resources><object id="1" type="model"><mesh><vertices>\n${vs.join('\n')}\n</vertices><triangles>\n${ts.join('\n')}\n</triangles></mesh></object></resources>\n<build><item objectid="1"/></build>\n</model>\n`;
  return zip([
    ['[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>\n<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="model" ContentType="application/vnd.ms-package.3dmanufacturing-3dmodel+xml"/></Types>\n'],
    ['_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>\n<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Target="/3D/3dmodel.model" Id="rel0" Type="http://schemas.microsoft.com/3dmanufacturing/2013/01/3dmodel"/></Relationships>\n'],
    ['3D/3dmodel.model', model],
  ]);
}

function laden(file) {
  if (!file) return;
  if (!/\.stl$/i.test(file.name)) { $('stl-fehler').textContent = 'Bitte eine STL-Datei wählen.'; return; }
  if (file.size > 100 * 1024 * 1024) { $('stl-fehler').textContent = 'Die Datei ist größer als 100 MB.'; return; }
  $('stl-fehler').textContent = 'Wird geladen …';
  file.arrayBuffer().then(buf => {
    try { zeigen(new STLLoader().parse(buf), file.name); $('stl-fehler').textContent = ''; }
    catch (e) { $('stl-fehler').textContent = 'Die Datei konnte nicht gelesen werden.'; }
  });
}

$('stl-datei').addEventListener('change', e => laden(e.target.files[0]));
$('stl-farben').addEventListener('change', () => { slotsZeigen(); rechnen(); });
for (const id of ['stl-mat', 'stl-fuell']) $(id).addEventListener('change', rechnen);
$('stl-undo').addEventListener('click', () => {
  const s = verlauf.pop(); if (!s) return;
  s.liste.forEach((t, i) => { tri[t] = s.vorher[i]; farbeSetzen(t); }); mesh.geometry.attributes.color.needsUpdate = true; rechnen();
});
$('stl-reset').addEventListener('click', () => { if (!tri) return; tri.fill(0); verlauf.length = 0; alleFarben(); rechnen(); });
$('stl-3mf').addEventListener('click', () => {
  if (!mesh) return;
  const a = document.createElement('a'); a.href = URL.createObjectURL(farbplan3mf()); a.download = dateiName();
  document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 10000);
});
for (const ev of ['dragenter', 'dragover']) wrap.addEventListener(ev, e => { e.preventDefault(); wrap.classList.add('drag'); });
for (const ev of ['dragleave', 'drop']) wrap.addEventListener(ev, () => wrap.classList.remove('drag'));
wrap.addEventListener('drop', e => { e.preventDefault(); laden(e.dataTransfer.files[0]); });
$('d-text')?.addEventListener('input', e => { e.target.dataset.selbst = '1'; });
