#!/usr/bin/env python3
"""Küchen-Display nachts dunkel: schaltet abends aus und morgens an; nachts weckt Antippen für kurze Zeit."""
import glob, os, select, struct, subprocess, time

AUS, AN = os.environ.get("DISPLAY_AUS", "22:00"), os.environ.get("DISPLAY_AN", "06:00")
WACH = 120   # Sekunden nach der letzten Berührung
EREIGNIS = struct.Struct("llHHi")   # Linux input_event


def ist_beruehrung(daten):
    """Tasten, Maus, Touch (Typ 1–3); nicht z. B. die Meldung „HDMI-Stecker weg“ beim Ausschalten selbst."""
    ganze = len(daten) // EREIGNIS.size * EREIGNIS.size
    return any(typ in (1, 2, 3) for _, _, typ, _, _ in EREIGNIS.iter_unpack(daten[:ganze]))


def nacht(jetzt):
    return AUS <= jetzt or jetzt < AN if AUS > AN else AUS <= jetzt < AN


def schalten(an):
    return subprocess.run(["wlopm", "--on" if an else "--off", "*"], check=False).returncode == 0


def main():
    offen, ist_an, beruehrt = {}, None, -WACH
    while True:
        for pfad in set(glob.glob("/dev/input/event*")) - set(offen):
            try:
                offen[pfad] = os.open(pfad, os.O_RDONLY | os.O_NONBLOCK)
            except OSError:
                pass
        bereit = select.select(list(offen.values()), [], [], 5)[0]
        for pfad, fd in list(offen.items()):
            if fd not in bereit:
                continue
            try:
                while daten := os.read(fd, 240 * EREIGNIS.size):
                    if ist_beruehrung(daten):
                        beruehrt = time.monotonic()
            except BlockingIOError:
                pass
            except OSError:   # Gerät abgezogen
                os.close(fd)
                del offen[pfad]
        soll = not nacht(time.strftime("%H:%M")) or time.monotonic() - beruehrt < WACH
        if soll != ist_an and schalten(soll):
            ist_an = soll


if __name__ == "__main__":
    main()
