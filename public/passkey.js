// Entsperren mit Fingerabdruck oder Face ID (Passkeys) am eigenen Handy der Eltern.
// Die PIN bleibt immer als Ersatz; am Küchen-Display gibt es nur die PIN.

import { h, api, dateDe, confirmButton } from "./ui.js";

const b64uToBuf = (s) => Uint8Array.from(atob(s.replace(/-/g, "+").replace(/_/g, "/").padEnd(Math.ceil(s.length / 4) * 4, "=")), (c) => c.charCodeAt(0)).buffer;
const bufToB64u = (b) => btoa(String.fromCharCode(...new Uint8Array(b))).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
const KEY = (id) => `fd-passkey-${id}`;
const ASKED = (id) => `fd-passkey-gefragt-${id}`;

/** Kann dieses Gerät Fingerabdruck/Face ID für Webseiten? */
export async function passkeySupported() {
  try {
    return !!window.PublicKeyCredential && window.isSecureContext
      && await PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable();
  } catch {
    return false;
  }
}

// Chrome auf Android nimmt für Passkeys nur starke Biometrie (Klasse 3). Die Gesichtserkennung der
// Samsung-Handys zählt nicht dazu, dort geht nur der Fingerabdruck. „Face ID“ gibt es nur bei Apple.
const android = () => /Android/i.test(navigator.userAgent);
/** Name der Entsperrung, wie sie auf diesem Gerät wirklich geht. */
export const bioName = (or = " / ") => (android() ? "Fingerabdruck" : `Fingerabdruck${or}Face ID`);

/** Modell des Handys (z. B. SM-S921B), damit mehrere Android-Handys in der Liste unterscheidbar sind. */
async function deviceName() {
  try {
    const { model } = await navigator.userAgentData.getHighEntropyValues(["model"]);
    return model ? `Android-Handy ${model}` : "";
  } catch {
    return "";   // dann benennt der Server
  }
}

/** Wurde auf diesem Gerät für das Profil ein Passkey eingerichtet? Gemerkt ist "id:Nummer", sonst nur "1". */
export const hasLocalPasskey = (profileId) => !!localStorage.getItem(KEY(profileId));
const forgetLocal = (profileId) => localStorage.removeItem(KEY(profileId));

/** Neuen Passkey für das angemeldete Elternteil auf diesem Gerät einrichten. */
export async function registerPasskey(profileId) {
  const o = await api("/auth/passkey/register-options", { method: "POST" });
  let cred;
  try {
    cred = await navigator.credentials.create({ publicKey: {
      ...o,
      challenge: b64uToBuf(o.challenge),
      user: { ...o.user, id: b64uToBuf(o.user.id) },
      excludeCredentials: o.excludeCredentials.map((c) => ({ ...c, id: b64uToBuf(c.id) })),
    } });
  } catch (err) {
    // Der Schlüssel ist schon da, nur der Merker in diesem Browser fehlt: sonst käme für immer nur die PIN
    if (err?.name !== "InvalidStateError") throw err;
    localStorage.setItem(KEY(profileId), "1");
    return;
  }
  const saved = await api("/auth/passkey/register", { method: "POST", body: {
    id: cred.id, name: await deviceName(),
    clientDataJSON: bufToB64u(cred.response.clientDataJSON),
    attestationObject: bufToB64u(cred.response.attestationObject),
  } });
  localStorage.setItem(KEY(profileId), `id:${saved.id}`);
}

/** Mit Fingerabdruck/Face ID entsperren. Gibt die Antwort von /auth/passkey/login zurück. */
export async function unlockWithPasskey(profileId, remember = false) {
  let o;
  try {
    o = await api("/auth/passkey/options", { method: "POST", body: { profile_id: profileId } });
  } catch (err) {
    if (err.status === 404) forgetLocal(profileId);   // auf dem Server gelöscht
    throw err;
  }
  const cred = await navigator.credentials.get({ publicKey: {
    ...o,
    challenge: b64uToBuf(o.challenge),
    allowCredentials: o.allowCredentials.map((c) => ({ ...c, id: b64uToBuf(c.id) })),
  } });
  return api("/auth/passkey/login", { method: "POST", body: {
    profile_id: profileId, remember,
    id: cred.id,
    clientDataJSON: bufToB64u(cred.response.clientDataJSON),
    authenticatorData: bufToB64u(cred.response.authenticatorData),
    signature: bufToB64u(cred.response.signature),
  } });
}

/** Freundliche Meldung für Abbruch und typische Fehler. */
export function passkeyError(err) {
  if (err?.name === "NotAllowedError" || err?.name === "AbortError") return "Abgebrochen. Du kannst es noch einmal versuchen oder die PIN nehmen.";
  return err?.message || "Hat nicht geklappt.";
}

/** Hinweis nach der PIN-Eingabe: „Nächstes Mal mit Fingerabdruck/Face ID?“ (einmal je Gerät und Profil). */
export async function passkeyOffer(profile, onDone) {
  if (hasLocalPasskey(profile.id) || localStorage.getItem(ASKED(profile.id)) || !(await passkeySupported())) return null;
  const msg = h("p", { class: "error", hidden: true });
  const box = h("div", { class: "passkey-offer" },
    h("span", { class: "big-icon", "aria-hidden": "true" }, "👆"),
    h("div", { class: "main" },
      h("strong", {}, `Nächstes Mal mit ${bioName(" oder ")} entsperren?`),
      h("p", { class: "quiet" }, "Geht nur auf deinem eigenen Handy. Die PIN funktioniert weiter."),
      msg,
      h("div", { class: "actions left" },
        h("button", { class: "btn", onclick: async () => {
          try { await registerPasskey(profile.id); box.replaceChildren(h("p", {}, `✅ Eingerichtet. Ab jetzt reicht ${bioName(" oder ")}.`)); onDone?.(); }
          catch (err) { msg.textContent = passkeyError(err); msg.hidden = false; }
        } }, "Einrichten"),
        h("button", { class: "btn secondary", onclick: () => { localStorage.setItem(ASKED(profile.id), "1"); box.remove(); } }, "Nicht jetzt"))));
  return box;
}

/** Einstellungen: eingerichtete Geräte, hinzufügen, entfernen. */
export async function passkeySettings(profile) {
  const box = h("div", { class: "settings-box" });
  const supported = await passkeySupported();
  const paint = async () => {
    const keys = await api("/auth/passkeys");
    const mine = localStorage.getItem(KEY(profile.id));
    const msg = h("p", { class: "error", hidden: true });
    box.replaceChildren(
      h("h2", {}, `👆 ${bioName()}`),
      h("p", { class: "quiet" }, "Statt der PIN auf deinem eigenen Handy. Am Küchen-Display und auf fremden Geräten bleibt die PIN."),
      android() ? h("p", { class: "quiet" }, "Die Gesichtserkennung geht bei Samsung-Handys nicht in Apps wie dieser, nur der Fingerabdruck. "
        + "Beim Fold und Flip sitzt der Sensor in der Seitentaste. Vorher in den Handy-Einstellungen einen Finger hinzufügen, "
        + "sonst fragt das Handy nach seiner eigenen PIN oder dem Muster.") : "",
      keys.length
        ? h("div", { class: "list" }, keys.map((k) => h("div", { class: "row" },
            h("div", { class: "main" }, h("strong", {}, k.name, `id:${k.id}` === mine && keys.length > 1 ? " (dieses Handy)" : ""),
              h("div", { class: "meta" }, `eingerichtet am ${dateDe(new Date(k.created_at))}`,
                k.last_used_at ? ` · zuletzt ${dateDe(new Date(k.last_used_at))}` : "")),
            confirmButton("Entfernen", "Wirklich?", async () => {
              await api(`/auth/passkeys/${k.id}`, { method: "DELETE" });
              if (keys.length === 1 || `id:${k.id}` === mine) forgetLocal(profile.id);
              await paint();
            }))))
        : h("p", {}, "Noch nicht eingerichtet."),
      msg,
      supported
        ? (hasLocalPasskey(profile.id)
            ? h("p", { class: "quiet" }, "✅ Auf diesem Gerät eingerichtet.")
            : h("div", {},
              keys.length ? h("p", {}, "⚠️ Auf diesem Handy noch nicht eingerichtet, deshalb kommt hier nur die PIN. Der Eintrag oben stammt von einem anderen Gerät oder Browser.") : null,
              h("button", { class: "btn", onclick: async () => {
                try { await registerPasskey(profile.id); await paint(); }
                catch (err) { msg.textContent = passkeyError(err); msg.hidden = false; }
              } }, "Auf diesem Handy einrichten")))
        : h("p", { class: "quiet" }, `Dieses Gerät oder dieser Browser kann das nicht (nötig: HTTPS und eine Bildschirmsperre mit ${bioName()} am Handy).`));
  };
  await paint();
  return box;
}
