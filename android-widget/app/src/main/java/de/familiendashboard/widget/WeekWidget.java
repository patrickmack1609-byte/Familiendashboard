package de.familiendashboard.widget;

import android.app.AlarmManager;
import android.app.PendingIntent;
import android.appwidget.AppWidgetManager;
import android.appwidget.AppWidgetProvider;
import android.content.ComponentName;
import android.content.Context;
import android.content.Intent;
import android.net.Uri;
import android.view.View;
import android.widget.RemoteViews;

import java.text.SimpleDateFormat;
import java.util.Calendar;
import java.util.Date;
import java.util.Locale;

/** Widget „Familienkalender“: die nächsten 7 Tage als scrollbare Liste. */
public class WeekWidget extends AppWidgetProvider {
    static final String ACTION_REFRESH = "de.familiendashboard.widget.REFRESH";

    @Override
    public void onUpdate(Context context, AppWidgetManager manager, int[] ids) {
        render(context);
        refresh(context, goAsync());
    }

    @Override
    public void onReceive(Context context, Intent intent) {
        if (ACTION_REFRESH.equals(intent.getAction())) {
            refresh(context, goAsync());
            return;
        }
        super.onReceive(context, intent);
    }

    @Override
    public void onEnabled(Context context) {
        scheduleMidnight(context);
    }

    @Override
    public void onDisabled(Context context) {
        alarms(context).cancel(refreshIntent(context));
    }

    /** Im Hintergrund neu laden, danach neu zeichnen (auch bei Fehlern: dann bleibt der letzte Stand). */
    static void refresh(Context context, PendingResult result) {
        Context app = context.getApplicationContext();
        new Thread(() -> {
            try {
                if (Store.paired(app)) {
                    Store.fetch(app);
                }
            } catch (Exception ignored) {
                // Meldung steht in Store.error, das Widget zeigt sie klein im Kopf
            } finally {
                try {
                    render(app);
                    scheduleMidnight(app);
                } catch (RuntimeException e) {
                    android.util.Log.e("FamilienWidget", "Zeichnen fehlgeschlagen", e);
                } finally {
                    if (result != null) {
                        result.finish();
                    }
                }
            }
        }).start();
    }

    static void render(Context context) {
        AppWidgetManager manager = AppWidgetManager.getInstance(context);
        int[] ids = manager.getAppWidgetIds(new ComponentName(context, WeekWidget.class));
        try {
            for (int id : ids) {
                manager.updateAppWidget(id, views(context, id));
            }
            manager.notifyAppWidgetViewDataChanged(ids, R.id.list);
        } catch (RuntimeException e) {
            // Nie die ganze App abstürzen lassen: dann bliebe das Widget für immer auf „Wird geladen …“
            android.util.Log.e("FamilienWidget", "Widget zeichnen fehlgeschlagen", e);
        }
    }

    private static RemoteViews views(Context context, int id) {
        RemoteViews v = new RemoteViews(context.getPackageName(), R.layout.widget_week);
        boolean paired = Store.paired(context);
        v.setTextViewText(R.id.week, "KW " + Calendar.getInstance(Locale.GERMANY).get(Calendar.WEEK_OF_YEAR));
        v.setTextViewText(R.id.status, status(context, paired));
        v.setViewVisibility(R.id.status, status(context, paired).isEmpty() ? View.GONE : View.VISIBLE);

        Intent service = new Intent(context, WeekService.class)
                .putExtra(AppWidgetManager.EXTRA_APPWIDGET_ID, id);
        service.setData(Uri.parse(service.toUri(Intent.URI_INTENT_SCHEME)));
        v.setRemoteAdapter(R.id.list, service);
        v.setEmptyView(R.id.list, R.id.empty);

        PendingIntent open = paired ? openCalendar(context) : openSetup(context);
        v.setTextViewText(R.id.empty, paired
                ? (Store.week(context) == null ? "Wird geladen …" : "Keine Termine")
                : "Noch nicht gekoppelt.\nAntippen zum Einrichten.");
        v.setOnClickPendingIntent(R.id.empty, open);
        v.setOnClickPendingIntent(R.id.title, open);
        v.setPendingIntentTemplate(R.id.list, PendingIntent.getActivity(context, 2,
                new Intent(context, OpenCalendarActivity.class),
                PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_MUTABLE));
        v.setOnClickPendingIntent(R.id.refresh, PendingIntent.getBroadcast(context, 3,
                new Intent(context, WeekWidget.class).setAction(ACTION_REFRESH),
                PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE));
        return v;
    }

    /** Leer, solange alles frisch ist; sonst der Grund oder das Alter des Stands. */
    private static String status(Context context, boolean paired) {
        if (!paired) {
            return "";
        }
        long at = Store.fetchedAt(context);
        String error = Store.error(context);
        boolean old = at > 0 && System.currentTimeMillis() - at > 90 * 60_000L;
        if (error == null && !old) {
            return "";
        }
        String time = at == 0 ? "" : "Stand " + new SimpleDateFormat("dd.MM. HH:mm", Locale.GERMANY).format(new Date(at));
        if (error != null) {
            return time.isEmpty() ? error : error + " · " + time;
        }
        return time;
    }

    static Uri calendarUri(Context context) {
        String server = Store.server(context);
        return Uri.parse((server.isEmpty() ? "https://example.invalid" : server) + "/#kalender");
    }

    private static PendingIntent openCalendar(Context context) {
        return PendingIntent.getActivity(context, 1, new Intent(Intent.ACTION_VIEW, calendarUri(context)),
                PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
    }

    private static PendingIntent openSetup(Context context) {
        return PendingIntent.getActivity(context, 4, new Intent(context, MainActivity.class),
                PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
    }

    private static AlarmManager alarms(Context context) {
        return (AlarmManager) context.getSystemService(Context.ALARM_SERVICE);
    }

    private static PendingIntent refreshIntent(Context context) {
        return PendingIntent.getBroadcast(context, 5,
                new Intent(context, WeekWidget.class).setAction(ACTION_REFRESH),
                PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
    }

    /** Kurz nach Mitternacht neu laden, damit „Heute“ stimmt (ungefähr, spart Akku). */
    private static void scheduleMidnight(Context context) {
        Calendar next = Calendar.getInstance();
        next.add(Calendar.DAY_OF_YEAR, 1);
        next.set(Calendar.HOUR_OF_DAY, 0);
        next.set(Calendar.MINUTE, 2);
        next.set(Calendar.SECOND, 0);
        alarms(context).set(AlarmManager.RTC, next.getTimeInMillis(), refreshIntent(context));
    }
}
