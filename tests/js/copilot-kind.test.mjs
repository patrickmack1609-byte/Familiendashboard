import test from "node:test";
import assert from "node:assert/strict";
import { splitAnswer } from "../../public/copilot-kind.js";

test("Antwort für Kinder: Bild und Satz getrennt", () => {
  assert.deepEqual(splitAnswer("🤸‍♀️ 🎒 Morgen ist **Turnen**. 🎉"), { pics: "🤸‍♀️ 🎒", say: "Morgen ist Turnen." });
  assert.deepEqual(splitAnswer("Noch 3 Mal schlafen."), { pics: "💬", say: "Noch 3 Mal schlafen." });
});
