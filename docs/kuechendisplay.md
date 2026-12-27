# Küchen-Display einrichten (Raspberry Pi 3, 7-Zoll-Touchscreen)

1. **Speicherkarte** mit dem [Raspberry Pi Imager](https://www.raspberrypi.com/software/) beschreiben: Raspberry Pi OS (64-bit) mit Desktop,
   Hostname `kueche`, Benutzer `pi`, WLAN, SSH an.
2. **Verbinden:** `ssh pi@kueche.local`. Strom prüfen: `vcgencmd get_throttled` muss `throttled=0x0` zeigen, sonst anderes Kabel oder
   Netzteil (5,1 V / 2,5 A).
3. **Programme:** `sudo apt update && sudo apt full-upgrade -y && sudo apt install -y chromium fonts-noto-color-emoji`
   (Chromium fehlt im Abbild, ohne die Schrift erscheinen Emojis als Kästchen).
4. **Autostart:** `deploy/kueche/kiosk.sh` (DOMAIN eintragen) nach `/home/pi/` kopieren, ausführbar machen und
   `~/kiosk.sh &` in `~/.config/labwc/autostart` eintragen.
5. **Scrollen:** In `~/.config/labwc/rc.xml` beim Eintrag `<touch …>` des Displays `mouseEmulation="no"` setzen. Der Gerätename enthält die
   USB-Buchse: Display immer in derselben Buchse lassen.
6. `sudo reboot`, in der App mit dem Familien-Passwort anmelden (USB-Tastatur) und **🍳 Als Küchen-Display einrichten** wählen.

Vor dem Abstecken immer `sudo shutdown -h now`.

**Nachts** (22–6 Uhr) zeigt die App ein schwarzes Bild, Antippen weckt sie, 2 Minuten nach der letzten Berührung wird sie wieder
schwarz (`NIGHT` in `public/kitchen.js`). Die Bildausgabe des Pi abzuschalten (`wlopm --off`) geht mit unserem Display nicht: Ohne
Signal zeigt es ein buntes Testbild.
