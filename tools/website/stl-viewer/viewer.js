// STL-Betrachter für die 3D-Druck-Seite: zeigt die Datei im Browser (kein Hochladen auf den Server),
// schätzt das Materialgewicht und nennt einen Richtpreis. Bauen: siehe README in diesem Ordner.
import { Scene, PerspectiveCamera, WebGLRenderer, Color, HemisphereLight, DirectionalLight, Mesh, MeshStandardMaterial,
  GridHelper, Box3, Vector3, SRGBColorSpace, ACESFilmicToneMapping } from 'three';
import { STLLoader } from 'three/examples/jsm/loaders/STLLoader.js';
import { OrbitControls } from 'three/examples/jsm/controls/OrbitControls.js';

// Preise je kg (Patrick, 16.12.2026) nach Material und Anzahl Farben
const PREIS = { PLA: [50, 100, 150, 250], PETG: [70, 150, 200, 350] };
const DICHTE = { PLA: 1.24, PETG: 1.27 };      // g/cm³
const VERSAND = 6.19;                           // € Verpackung und Versand je Sendung
const WAND = 1.2;                               // mm Außenhaut (Wände, Boden, Deckel)
const FARBE = { PLA: '#7b7cf7', PETG: '#3aa0ff' };

const $ = id => document.getElementById(id);
const eur = v => v.toLocaleString('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';
const zahl = (v, d = 0) => v.toLocaleString('de-DE', { minimumFractionDigits: d, maximumFractionDigits: d });

const wrap = $('stl-view');
const scene = new Scene(); scene.background = new Color('#0b0f1d');
const camera = new PerspectiveCamera(40, 1, 0.1, 10000);
const renderer = new WebGLRenderer({ antialias: true });
renderer.setPixelRatio(Math.min(devicePixelRatio, 2)); renderer.outputColorSpace = SRGBColorSpace; renderer.toneMapping = ACESFilmicToneMapping;
wrap.prepend(renderer.domElement);
scene.add(new HemisphereLight('#ffffff', '#30364a', 1.6));
const sun = new DirectionalLight('#ffffff', 2.2); sun.position.set(1, 2, 1.5); scene.add(sun);
const back = new DirectionalLight('#9cc8ff', 0.8); back.position.set(-1.5, 0.5, -1); scene.add(back);
const controls = new OrbitControls(camera, renderer.domElement); controls.enableDamping = true;
let grid = null, mesh = null, daten = null;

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

function zeigen(geo, name) {
  if (mesh) { scene.remove(mesh); mesh.geometry.dispose(); }
  geo.rotateX(-Math.PI / 2);                    // STL: Z nach oben, three.js: Y nach oben
  geo.computeBoundingBox(); const bb = geo.boundingBox, mitte = new Vector3(); bb.getCenter(mitte);
  geo.translate(-mitte.x, -bb.min.y, -mitte.z); geo.computeVertexNormals();
  const m = messen(geo); const box = new Box3().setFromBufferAttribute(geo.attributes.position); const s = new Vector3(); box.getSize(s);
  daten = { name, ...m, x: s.x, y: s.z, z: s.y };
  mesh = new Mesh(geo, new MeshStandardMaterial({ color: FARBE[$('stl-mat').value], roughness: 0.55, metalness: 0.05 }));
  scene.add(mesh);
  const r = Math.max(s.x, s.y, s.z);
  if (grid) scene.remove(grid);
  const g = Math.ceil(r * 1.6 / 10) * 10; grid = new GridHelper(g, g / 10, '#4a5578', '#232a40'); scene.add(grid);
  camera.near = r / 100; camera.far = r * 100; camera.position.set(r * 1.3, r * 1.0, r * 1.5); camera.updateProjectionMatrix();
  controls.target.set(0, s.y / 2, 0); controls.update();
  wrap.classList.add('loaded'); rechnen();
}

function rechnen() {
  if (!daten) return;
  const mat = $('stl-mat').value, farben = +$('stl-farben').value, fuell = +$('stl-fuell').value / 100;
  if (mesh) mesh.material.color.set(FARBE[mat]);
  const huelle = Math.min(daten.vol, daten.flaeche * WAND);
  const gramm = (huelle + (daten.vol - huelle) * fuell) / 1000 * DICHTE[mat];
  const preis = gramm / 1000 * PREIS[mat][farben - 1];
  $('stl-name').textContent = daten.name;
  $('stl-mass').textContent = `${zahl(daten.x, 1)} × ${zahl(daten.y, 1)} × ${zahl(daten.z, 1)} mm`;
  $('stl-vol').textContent = `${zahl(daten.vol / 1000, 1)} cm³`;
  $('stl-gew').textContent = `ca. ${zahl(gramm)} g`;
  $('stl-druck').textContent = `ca. ${eur(preis)}`;
  $('stl-preis').textContent = `ca. ${eur(preis + VERSAND)}`;
  $('stl-satz').textContent = `${eur(PREIS[mat][farben - 1])} je kg (${mat}, ${farben === 1 ? 'einfarbig' : farben + '-farbig'})`;
  const warn = Math.max(daten.x, daten.y, daten.z);
  $('stl-hinweis').textContent = warn < 3 ? 'Das Modell ist sehr klein. Ist es vielleicht in Zentimetern oder Metern gespeichert? Wir rechnen in Millimetern.'
    : warn > 350 ? 'Das Modell ist größer als 35 cm. Wir drucken es dann in Teilen, bitte fragen Sie an.' : '';
  const t = $('d-text');
  if (t && !t.dataset.selbst) t.value = `Datei: ${daten.name}\nGröße: ${$('stl-mass').textContent}\nMaterial: ${mat}, ${farben === 1 ? 'einfarbig' : farben + '-farbig'}, Füllung ${Math.round(fuell * 100)} %\nGeschätztes Gewicht: ${$('stl-gew').textContent}\nDruck: ${$('stl-druck').textContent}\nVerpackung und Versand: ${eur(VERSAND)}\nRichtpreis gesamt: ${$('stl-preis').textContent}\n\nWünsche (Farben, Stückzahl, Termin):\n`;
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
for (const id of ['stl-mat', 'stl-farben', 'stl-fuell']) $(id).addEventListener('change', rechnen);
for (const ev of ['dragenter', 'dragover']) wrap.addEventListener(ev, e => { e.preventDefault(); wrap.classList.add('drag'); });
for (const ev of ['dragleave', 'drop']) wrap.addEventListener(ev, () => wrap.classList.remove('drag'));
wrap.addEventListener('drop', e => { e.preventDefault(); laden(e.dataTransfer.files[0]); });
$('d-text')?.addEventListener('input', e => { e.target.dataset.selbst = '1'; });
