package de.familiendashboard.widget;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;

/**
 * Nach einem Neustart des Handys und nach jedem Update der Widget-App: Wecker und Auftrag neu planen
 * und gleich laden. Sonst plant erst der nächste Anstoß durch Android neu, und der kann Stunden dauern.
 */
public class StartReceiver extends BroadcastReceiver {
    @Override
    public void onReceive(Context context, Intent intent) {
        String action = intent.getAction();
        if (Intent.ACTION_BOOT_COMPLETED.equals(action) || Intent.ACTION_MY_PACKAGE_REPLACED.equals(action)) {
            Store.mark(context, "ran_start");
            WidgetJob.schedulePeriodic(context);
            WeekWidget.refresh(context, goAsync());
        }
    }
}
