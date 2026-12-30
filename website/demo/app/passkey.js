// Entsperren mit Fingerabdruck oder Face ID (Passkeys) am eigenen Smartphone der Eltern.
// Die PIN bleibt immer als Ersatz; am Küchen-Display gibt es nur die PIN.

import { h, api, dateDe, confirmButton } from "./ui.js";

const b64uToBuf = (s) => Uint8Array.from(atob(s.replace(/-/g, "+").replace(/_/g, "/").padEnd(Math.ceil(s.length / 4) * 4, "=")), (c) => c.charCodeAt(0)).buffer;
const bufToB64u = (b) => btoa(String.fromCharCode(...new Uint8Array(b))).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
const KEY = (id) => `fd-passkey-${id}`;
const ASKED = (id) => `fd-passkey-gefragt-${id}`;

/** Kann dieses Gerät Fingerabdruck/Face ID für Webseiten? */
export async function passkeySupported() {
  return false;
  try {
    return !!window.PublicKeyCredential && window.isSecureContext
      && await PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable();
  } catch {
    return false;
  }
}

/** Wurde auf diesem Gerät für das Profil ein Passkey eingerichtet? */
export const hasLocalPasskey = (profileId) => localStorage.getItem(KEY(profileId)) === "1";
const forgetLocal = (profileId) => localStorage.removeItem(KEY(profileId));

/** Neuen Passkey für das angemeldete Elternteil auf diesem Gerät einrichten. */
export async function registerPasskey(profileId) {
  const o = await api("/auth/passkey/register-options", { method: "POST" });
  const cred = await navigator.credentials.create({ publicKey: {
    ...o,
    challenge: b64uToBuf(o.challenge),
    user: { ...o.user, id: b64uToBuf(o.user.id) },
    excludeCredentials: o.excludeCredentials.map((c) => ({ ...c, id: b64uToBuf(c.id) })),
  } });
  await api("/auth/passkey/register", { method: "POST", body: {
    id: cred.id,
    clientDataJSON: bufToB64u(cred.response.clientDataJSON),
    attestationObject: bufToB64u(cred.response.attestationObject),
  } });
  localStorage.setItem(KEY(profileId), "1");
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
  if (err?.name === "InvalidStateError") return "Auf diesem Smartphone ist schon ein Schlüssel eingerichtet.";
  return err?.message || "Hat nicht geklappt.";
}

/** Hinweis nach der PIN-Eingabe: „Nächstes Mal mit Fingerabdruck/Face ID?“ (einmal je Gerät und Profil). */
export async function passkeyOffer(profile, onDone) {
  if (hasLocalPasskey(profile.id) || localStorage.getItem(ASKED(profile.id)) || !(await passkeySupported())) return null;
  const msg = h("p", { class: "error", hidden: true });
  const box = h("div", { class: "passkey-offer" },
    h("span", { class: "big-icon", "aria-hidden": "true" }, "👆"),
    h("div", { class: "main" },
      h("strong", {}, "Nächstes Mal mit Fingerabdruck oder Face ID entsperren?"),
      h("p", { class: "quiet" }, "Geht nur auf deinem eigenen Smartphone. Die PIN funktioniert weiter."),
      msg,
      h("div", { class: "actions left" },
        h("button", { class: "btn", onclick: async () => {
          try { await registerPasskey(profile.id); box.replaceChildren(h("p", {}, "✅ Eingerichtet. Ab jetzt reicht Fingerabdruck oder Face ID.")); onDone?.(); }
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
    const msg = h("p", { class: "error", hidden: true });
    box.replaceChildren(
      h("h2", {}, "👆 Fingerabdruck / Face ID"),
      h("p", { class: "quiet" }, "Statt der PIN auf deinem eigenen Smartphone. Am Küchen-Display und auf fremden Geräten bleibt die PIN."),
      keys.length
        ? h("div", { class: "list" }, keys.map((k) => h("div", { class: "row" },
            h("div", { class: "main" }, h("strong", {}, k.name),
              h("div", { class: "meta" }, `eingerichtet am ${dateDe(new Date(k.created_at))}`,
                k.last_used_at ? ` · zuletzt ${dateDe(new Date(k.last_used_at))}` : "")),
            confirmButton("Entfernen", "Wirklich?", async () => {
              await api(`/auth/passkeys/${k.id}`, { method: "DELETE" });
              if (keys.length === 1) forgetLocal(profile.id);
              await paint();
            }))))
        : h("p", {}, "Noch nicht eingerichtet."),
      msg,
      supported
        ? (hasLocalPasskey(profile.id)
            ? h("p", { class: "quiet" }, "✅ Auf diesem Gerät eingerichtet.")
            : h("button", { class: "btn", onclick: async () => {
                try { await registerPasskey(profile.id); await paint(); }
                catch (err) { msg.textContent = passkeyError(err); msg.hidden = false; }
              } }, "Auf diesem Smartphone einrichten"))
        : h("p", { class: "quiet" }, "Dieses Gerät oder dieser Browser kann das nicht (nötig: HTTPS und Fingerabdruck/Face ID am Smartphone)."));
  };
  await paint();
  return box;
}
