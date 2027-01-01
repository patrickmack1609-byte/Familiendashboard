// Einstellungen, die der Copilot für einen Elternteil ändert (Grundansicht, Hell/Dunkel). Sie liegen sonst nur auf dem Gerät;
// jede Änderung kommt je Gerät genau einmal an, danach gilt wieder, was man dort selbst einstellt.
import { setTheme } from "./ui.js";
import { setCalendarDefault } from "./calendar.js";

const APPLY = {
  kalender: (v) => setCalendarDefault(v, true),
  design: setTheme,
};
const key = (id) => `fd-geraet-${id}`;

/** changes: { kalender: { value, rev }, … } vom Server. Gibt zurück, ob sich etwas geändert hat. */
export function applyDeviceSettings(profileId, changes) {
  let seen = 0;
  try { seen = Number(localStorage.getItem(key(profileId))) || 0; } catch { return false; }   // ohne Speicher käme es jedes Mal wieder
  const fresh = Object.entries(changes ?? {}).filter(([name, c]) => APPLY[name] && c.rev > seen);
  if (!fresh.length) return false;
  for (const [name, c] of fresh) APPLY[name](c.value);
  try { localStorage.setItem(key(profileId), String(Math.max(...fresh.map(([, c]) => c.rev)))); } catch { /* siehe oben */ }
  return true;
}
