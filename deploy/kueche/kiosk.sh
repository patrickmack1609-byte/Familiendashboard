#!/bin/bash
# Familien-App im Vollbild auf dem Küchen-Display; startet den Browser neu, falls er sich beendet.
until curl -fsS -m 5 -o /dev/null https://DOMAIN/; do sleep 3; done
while true; do
  chromium --kiosk --password-store=basic --noerrdialogs --no-first-run --no-memcheck --disable-infobars --hide-crash-restore-bubble --disable-pinch --overscroll-history-navigation=0 https://DOMAIN/
  sleep 5
done
