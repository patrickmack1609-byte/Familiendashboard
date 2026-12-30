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
7. **Neustart jede Nacht um 2:30 Uhr:** `deploy/kueche/nachts-neustart` nach `/etc/cron.d/` kopieren (Besitzer root, ohne Dateiendung).
   Die App lädt eine neue Version erst beim nächsten Start; ohne Neustart zeigt das dauerhaft laufende Display den alten Stand.
8. **Übersetzungsleiste aus** („German / English“ oben rechts) **und Ton für den Küchen-Timer an** (ohne vorheriges Antippen): `sudo mkdir -p /etc/chromium/policies/managed`, dann
   `deploy/kueche/chromium-richtlinie.json` dorthin kopieren und neu starten.
9. **Mauszeiger aus:** Nach dem Start steht er sonst bis zum ersten Antippen im Bild. Er kommt vom Desktop (labwc), nicht von der App;
   der Befehl legt einen durchsichtigen Zeiger an. Danach neu starten.
   ```
   mkdir -p ~/.icons/leer/cursors && echo WGN1chAAAAAAAAEAAQAAAAIA/f8YAAAAHAAAACQAAAACAP3/GAAAAAEAAAABAAAAAQAAAAAAAAAAAAAAAAAAAAAAAAA= | base64 -d | tee ~/.icons/leer/cursors/{default,left_ptr,pointer,hand2,text,xterm} >/dev/null && printf '\nXCURSOR_THEME=leer\n' >> ~/.config/labwc/environment
   ```
10. **Ton über das Display:** Ab Werk schickt der Pi den Ton an die Kopfhörerbuchse, der Küchen-Timer bleibt dann stumm. HDMI als Ausgang
    wählen und 40 % Lautstärke einstellen (mehr kann beim Alarmton den USB-Strom des Displays überlasten; bleibt nach einem Neustart erhalten, `wpctl status` zeigt den Ausgang mit `*`):
    ```
    S=$(wpctl status | grep -m1 HDMI | grep -o '[0-9]\+' | head -1); wpctl set-default $S; wpctl set-volume $S 0.4
    ```

**Display wird schwarz und zeigt kurz die Eingänge:** `journalctl -k -b | grep over-current` prüfen. Steht dort etwas, war der Strom am
USB-Anschluss des Pi zu knapp, meist beim ersten Ton nach einem Neustart (alle Buchsen zusammen, auch wenn `get_throttled` 0x0 zeigt). Leiser stellen
(`wpctl set-volume @DEFAULT_AUDIO_SINK@ 0.4`) oder das Display über einen USB-Hub mit eigenem Netzteil versorgen.

Vor dem Abstecken immer `sudo shutdown -h now`.

Das Display bleibt rund um die Uhr an. Die Bildausgabe nachts abzuschalten (`wlopm --off`) geht mit unserem Display nicht: Ohne
Signal zeigt es ein buntes Testbild.
