package de.familiendashboard.widget;

import android.app.Activity;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.os.Bundle;

/**
 * Zwischenschritt für Tipps auf Termine im Widget: öffnet den Kalender der Familien-App im Browser.
 * Nötig, weil Android 14 für Listen-Einträge nur noch eine Absicht an die eigene App erlaubt
 * (veränderbare PendingIntents mit „irgendeiner App“ als Ziel führen zum Absturz).
 */
public class OpenCalendarActivity extends Activity {
    @Override
    protected void onCreate(Bundle state) {
        super.onCreate(state);
        try {
            startActivity(new Intent(Intent.ACTION_VIEW, WeekWidget.calendarUri(this)).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK));
        } catch (ActivityNotFoundException ignored) {
            // kein Browser: nichts zu tun
        }
        finish();
    }
}
