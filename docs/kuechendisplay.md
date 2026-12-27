# Küchen-Display einrichten (Raspberry Pi 3, 7-Zoll-Touchscreen)

1. **Speicherkarte** mit dem [Raspberry Pi Imager](https://www.raspberrypi.com/software/) beschreiben: Raspberry Pi OS (64-bit) mit Desktop,
   Hostname `kueche`, Benutzer `pi`, WLAN, SSH an.
2. **Verbinden:** `ssh pi@kueche.local`. Strom prüfen: `vcgencmd get_throttled` muss `throttled=0x0` zeigen, sonst anderes Kabel oder
   Netzteil (5,1 V / 2,5 A).
3. **Programme:** `sudo apt update && sudo apt full-upgrade -y && sudo apt install -y chromium fonts-noto-color-emoji`
   (Chromium fehlt im Abbild, ohne die Schrift erscheinen Emojis als Kästchen).
4. **Autostart:** `deploy/kueche/kiosk.sh` (DOMAIN eintragen) und `deploy/kueche/kueche-nacht.py` nach `/home/pi/` kopieren, ausführbar machen und
   in `~/.config/labwc/autostart` eintragen:

   ```sh
   ~/kiosk.sh &
   ~/kueche-nacht.py &
   ```

   Andere Nachtzeiten: `DISPLAY_AUS=23:00 DISPLAY_AN=06:30 ~/kueche-nacht.py &`. Der Pi läuft nachts weiter, damit Erinnerungen
   pünktlich ankommen; nachts weckt Antippen das Display für zwei Minuten.
5. **Scrollen:** In `~/.config/labwc/rc.xml` beim Eintrag `<touch …>` des Displays `mouseEmulation="no"` setzen. Der Gerätename enthält die
   USB-Buchse: Display immer in derselben Buchse lassen.
6. `sudo reboot`, in der App mit dem Familien-Passwort anmelden (USB-Tastatur) und **🍳 Als Küchen-Display einrichten** wählen.

Vor dem Abstecken immer `sudo shutdown -h now`.
