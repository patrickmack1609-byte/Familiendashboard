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
    static final String ACTION_PREV = "de.familiendashboard.widget.PREV";
    static final String ACTION_NEXT = "de.familiendashboard.widget.NEXT";
    static final String ACTION_HOME = "de.familiendashboard.widget.HOME";
    private static final String EXTRA_ALARM = "alarm";
    /** Spätestens so lange wartet ein Abruf, dann gilt er als fehlgeschlagen (statt still hängen zu bleiben). */
    private static final long FETCH_LIMIT = 25_000L;
    /** Nach dem Blättern springt das Widget von selbst zurück auf „ab heute“. */
    private static final long BACK_HOME_AFTER = 10 * 60_000L;

    @Override
    public void onUpdate(Context context, AppWidgetManager manager, int[] ids) {
        Store.mark(context, "ran_update");
        render(context);
        WidgetJob.schedulePeriodic(context);
        refresh(context, goAsync());
    }

    @Override
    public void onReceive(Context context, Intent intent) {
        String action = intent.getAction();
        if (ACTION_REFRESH.equals(action)) {
            Store.mark(context, intent.getBooleanExtra(EXTRA_ALARM, false) ? "ran_alarm" : "ran_tap");
            refresh(context, goAsync());
            return;
        }
        if (ACTION_HOME.equals(action)) {
            Store.resetPages(context);
            render(context);
            return;
        }
        if (ACTION_PREV.equals(action) || ACTION_NEXT.equals(action)) {
            int id = intent.getIntExtra(AppWidgetManager.EXTRA_APPWIDGET_ID, AppWidgetManager.INVALID_APPWIDGET_ID);
            if (id != AppWidgetManager.INVALID_APPWIDGET_ID) {
                Store.setPage(context, id, Store.page(context, id) + (ACTION_NEXT.equals(action) ? 1 : -1));
                render(context);   // sofort umschalten, Daten kommen gleich nach
                scheduleBackHome(context);
                refresh(context, goAsync());
            }
            return;
        }
        super.onReceive(context, intent);
    }

    @Override
    public void onEnabled(Context context) {
        scheduleNext(context);
        WidgetJob.schedulePeriodic(context);
    }

    @Override
    public void onDisabled(Context context) {
        if (allIds(context).length > 0) {
            return;   // das andere Widget (Startbildschirm oder Außendisplay) braucht die Aufträge noch
        }
        alarms(context).cancel(alarmIntent(context));
        WidgetJob.cancelAll(context);
    }

    /** Alle Widgets der App: Startbildschirm (WeekWidget) und Außendisplay des Galaxy Z Flip (CoverWidget). */
    static int[] allIds(Context context) {
        AppWidgetManager manager = AppWidgetManager.getInstance(context);
        int[] home = manager.getAppWidgetIds(new ComponentName(context, WeekWidget.class));
        int[] cover = manager.getAppWidgetIds(new ComponentName(context, CoverWidget.class));
        int[] all = java.util.Arrays.copyOf(home, home.length + cover.length);
        System.arraycopy(cover, 0, all, home.length, cover.length);
        return all;
    }

    /** Im Hintergrund neu laden, danach neu zeichnen (auch bei Fehlern: dann bleibt der letzte Stand). */
    static void refresh(Context context, PendingResult result) {
        Context app = context.getApplicationContext();
        new Thread(() -> {
            try {
                load(app);
            } finally {
                if (result != null) {
                    result.finish();
                }
            }
        }).start();
    }

    /**
     * Woche holen und neu zeichnen; nicht im Haupt-Thread. Ohne Internet bleibt der letzte Stand,
     * und Android lädt von selbst nach, sobald das Handy wieder online ist.
     */
    static void load(Context app) {
        // Abruf in eigenem Faden mit Zeitlimit: friert Android die App mitten im Abruf ein oder hängt die
        // Namensauflösung, steht danach „Keine Antwort“ im Widget statt eines stillen alten Stands.
        Thread worker = new Thread(() -> fetchAll(app));
        worker.start();
        try {
            worker.join(FETCH_LIMIT);
        } catch (InterruptedException ignored) {
            Thread.currentThread().interrupt();
        }
        if (worker.isAlive()) {
            Store.setError(app, "Keine Antwort vom Server");
            WidgetJob.scheduleWhenOnline(app);
        }
        try {
            render(app);
        } catch (RuntimeException e) {
            android.util.Log.e("FamilienWidget", "Zeichnen fehlgeschlagen", e);
        }
        scheduleNext(app);
    }

    private static void fetchAll(Context app) {
        try {
            if (Store.paired(app)) {
                Store.fetch(app);
                // und die Wochen, zu denen gerade ein Widget geblättert ist
                java.util.Set<String> weeks = new java.util.HashSet<>();
                for (int id : allIds(app)) {
                    String from = Store.fromForPage(Store.page(app, id));
                    if (from != null && weeks.add(from)) {
                        Store.fetch(app, from);
                    }
                }
            }
        } catch (Store.OfflineException e) {
            WidgetJob.scheduleWhenOnline(app);
        } catch (Exception ignored) {
            // Meldung steht in Store.error, das Widget zeigt sie klein im Kopf
        }
    }

    static void render(Context context) {
        AppWidgetManager manager = AppWidgetManager.getInstance(context);
        int[] ids = allIds(context);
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
        int page = Store.page(context, id);
        String from = Store.fromForPage(page);
        v.setTextViewText(R.id.week, weekLabel(page));
        v.setViewVisibility(R.id.prev, paired && page > 0 ? View.VISIBLE : View.INVISIBLE);
        v.setViewVisibility(R.id.next, paired && page < Store.MAX_PAGE ? View.VISIBLE : View.INVISIBLE);
        v.setOnClickPendingIntent(R.id.prev, pageIntent(context, id, ACTION_PREV));
        v.setOnClickPendingIntent(R.id.next, pageIntent(context, id, ACTION_NEXT));
        v.setTextViewText(R.id.status, status(context, paired));
        v.setViewVisibility(R.id.status, status(context, paired).isEmpty() ? View.GONE : View.VISIBLE);

        Intent service = new Intent(context, WeekService.class)
                .putExtra(AppWidgetManager.EXTRA_APPWIDGET_ID, id);
        service.setData(Uri.parse(service.toUri(Intent.URI_INTENT_SCHEME)));
        v.setRemoteAdapter(R.id.list, service);
        v.setEmptyView(R.id.list, R.id.empty);

        PendingIntent open = paired ? openCalendar(context) : openSetup(context);
        v.setTextViewText(R.id.empty, paired
                ? (Store.error(context) != null ? "Keine aktuellen Daten.\nLädt neu, sobald Internet da ist."
                        : Store.week(context, from) == null ? "Wird geladen …" : "Keine Termine")
                : "Noch nicht gekoppelt.\nAntippen zum Einrichten.");
        v.setOnClickPendingIntent(R.id.empty, open);
        v.setOnClickPendingIntent(R.id.title, open);
        v.setOnClickPendingIntent(R.id.status, openSetup(context));
        v.setPendingIntentTemplate(R.id.list, PendingIntent.getActivity(context, 2,
                new Intent(context, OpenCalendarActivity.class),
                PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_MUTABLE));
        v.setOnClickPendingIntent(R.id.refresh, PendingIntent.getBroadcast(context, 3,
                new Intent(context, WeekWidget.class).setAction(ACTION_REFRESH),
                PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE));
        return v;
    }

    /** Kopfzeile: „KW 52“ (ab heute) bzw. „KW 1 · 28.12.–03.01.“ beim Blättern. */
    private static String weekLabel(int page) {
        Calendar c = Calendar.getInstance(Locale.GERMANY);
        if (page == 0) {
            return "KW " + c.get(Calendar.WEEK_OF_YEAR);
        }
        c.setFirstDayOfWeek(Calendar.MONDAY);
        c.set(Calendar.DAY_OF_WEEK, Calendar.MONDAY);
        c.add(Calendar.DAY_OF_YEAR, 7 * page);
        SimpleDateFormat dm = new SimpleDateFormat("dd.MM.", Locale.GERMANY);
        String start = dm.format(c.getTime());
        int kw = c.get(Calendar.WEEK_OF_YEAR);
        c.add(Calendar.DAY_OF_YEAR, 6);
        return "KW " + kw + " · " + start + "–" + dm.format(c.getTime());
    }

    private static PendingIntent pageIntent(Context context, int id, String action) {
        Intent i = new Intent(context, WeekWidget.class).setAction(action)
                .putExtra(AppWidgetManager.EXTRA_APPWIDGET_ID, id);
        return PendingIntent.getBroadcast(context, id * 4 + (ACTION_NEXT.equals(action) ? 1 : 2), i,
                PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
    }

    private static void scheduleBackHome(Context context) {
        alarms(context).set(AlarmManager.RTC, System.currentTimeMillis() + BACK_HOME_AFTER,
                PendingIntent.getBroadcast(context, 6, new Intent(context, WeekWidget.class).setAction(ACTION_HOME),
                        PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE));
    }

    /** Leer, solange alles frisch ist; sonst „Offline“ oder der Fehler und wie alt der Stand ist. */
    private static String status(Context context, boolean paired) {
        if (!paired) {
            return "";
        }
        long at = Store.fetchedAt(context);
        String error = Store.error(context);
        boolean old = at > 0 && (System.currentTimeMillis() - at > 90 * 60_000L || !sameDay(at, System.currentTimeMillis()));
        if (error == null && !old) {
            return "";
        }
        String since = at == 0 ? "" : "Stand " + when(at);
        if (error == null) {
            android.os.PowerManager power = context.getSystemService(android.os.PowerManager.class);
            boolean braked = power != null && !power.isIgnoringBatteryOptimizations(context.getPackageName());
            return braked ? since + " · im Hintergrund gebremst, hier tippen" : since;
        }
        return since.isEmpty() ? error : error + " · " + since;
    }

    /** „heute 21:40“, „gestern 21:40“ oder „20.12. 21:40“ */
    static String when(long at) {
        long now = System.currentTimeMillis();
        String time = new SimpleDateFormat("HH:mm", Locale.GERMANY).format(new Date(at));
        if (sameDay(at, now)) {
            return "heute " + time;
        }
        if (sameDay(at, now - 86_400_000L)) {
            return "gestern " + time;
        }
        return new SimpleDateFormat("dd.MM.", Locale.GERMANY).format(new Date(at)) + " " + time;
    }

    private static boolean sameDay(long a, long b) {
        SimpleDateFormat day = new SimpleDateFormat("yyyyMMdd", Locale.GERMANY);
        return day.format(new Date(a)).equals(day.format(new Date(b)));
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

    private static PendingIntent alarmIntent(Context context) {
        return PendingIntent.getBroadcast(context, 7,
                new Intent(context, WeekWidget.class).setAction(ACTION_REFRESH).putExtra(EXTRA_ALARM, true),
                PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
    }

    /**
     * Wecker fürs nächste Neu-Laden: in 30 Minuten, kurz nach Mitternacht schon früher (damit „Heute“ stimmt).
     * setAndAllowWhileIdle weckt das Handy auch im Ruhezustand (Doze), ohne Sonderrecht für exakte Wecker.
     * Läuft zusätzlich zum JobScheduler, den Samsung bei wenig genutzten Apps oft gar nicht startet.
     */
    static void scheduleNext(Context context) {
        Calendar midnight = Calendar.getInstance();
        midnight.add(Calendar.DAY_OF_YEAR, 1);
        midnight.set(Calendar.HOUR_OF_DAY, 0);
        midnight.set(Calendar.MINUTE, 2);
        midnight.set(Calendar.SECOND, 0);
        long next = Math.min(System.currentTimeMillis() + 30 * 60_000L, midnight.getTimeInMillis());
        try {
            alarms(context).cancel(refreshIntent(context));   // Mitternachts-Wecker älterer Versionen
            alarms(context).setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, next, alarmIntent(context));
            context.getSharedPreferences("widget", Context.MODE_PRIVATE).edit().putLong("next_alarm", next).commit();
        } catch (RuntimeException e) {
            Store.mark(context, "alarm_refused");
        }
    }
}
