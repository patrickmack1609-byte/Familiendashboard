package de.familiendashboard.widget;

import android.content.Context;
import android.content.Intent;
import android.view.View;
import android.widget.RemoteViews;
import android.widget.RemoteViewsService;

import org.json.JSONArray;
import org.json.JSONObject;

import java.text.SimpleDateFormat;
import java.util.ArrayList;
import java.util.Calendar;
import java.util.List;
import java.util.Locale;

/** Zeilen der Wochenliste: je Tag eine Überschrift, darunter die Termine (oder „Keine Termine“). */
public class WeekService extends RemoteViewsService {
    @Override
    public RemoteViewsFactory onGetViewFactory(Intent intent) {
        return new Factory(getApplicationContext(),
                intent.getIntExtra(android.appwidget.AppWidgetManager.EXTRA_APPWIDGET_ID, 0));
    }

    private static final class Row {
        final int type;   // 0 = Tag, 1 = Termin, 2 = frei
        final JSONObject data;

        Row(int type, JSONObject data) {
            this.type = type;
            this.data = data;
        }
    }

    private static final class Factory implements RemoteViewsFactory {
        private final Context context;
        private final List<Row> rows = new ArrayList<>();

        private final int widgetId;

        Factory(Context context, int widgetId) {
            this.context = context;
            this.widgetId = widgetId;
        }

        @Override
        public void onCreate() {
        }

        @Override
        public void onDataSetChanged() {
            rows.clear();
            String json = Store.paired(context) ? Store.week(context, Store.fromForPage(Store.page(context, widgetId))) : null;
            if (json == null) {
                return;
            }
            // „Heute“/„Morgen“ nach der Uhr des Handys, nicht nach dem Ladezeitpunkt:
            // ohne Internet über Nacht rutscht die Woche so trotzdem richtig weiter.
            SimpleDateFormat ymd = new SimpleDateFormat("yyyy-MM-dd", Locale.GERMANY);
            Calendar c = Calendar.getInstance();
            String today = ymd.format(c.getTime());
            c.add(Calendar.DAY_OF_YEAR, 1);
            String tomorrow = ymd.format(c.getTime());
            try {
                JSONArray days = new JSONObject(json).getJSONArray("days");
                for (int i = 0; i < days.length(); i++) {
                    JSONObject day = days.getJSONObject(i);
                    String date = day.optString("date");
                    if (date.compareTo(today) < 0) {
                        continue;   // schon vorbei
                    }
                    day.put("label", date.equals(today) ? "Heute" : date.equals(tomorrow) ? "Morgen" : weekday(ymd, date, day.optString("label")));
                    day.put("is_today", date.equals(today));
                    rows.add(new Row(0, day));
                    JSONArray events = day.optJSONArray("events");
                    if (events == null || events.length() == 0) {
                        rows.add(new Row(2, day));
                        continue;
                    }
                    for (int j = 0; j < events.length(); j++) {
                        rows.add(new Row(1, events.getJSONObject(j)));
                    }
                }
            } catch (Exception e) {
                rows.clear();
            }
        }

        private static final String[] WEEKDAYS = {"Sonntag", "Montag", "Dienstag", "Mittwoch", "Donnerstag", "Freitag", "Samstag"};

        private static String weekday(SimpleDateFormat ymd, String date, String fallback) {
            try {
                Calendar c = Calendar.getInstance();
                c.setTime(ymd.parse(date));
                return WEEKDAYS[c.get(Calendar.DAY_OF_WEEK) - 1];
            } catch (Exception e) {
                return fallback;
            }
        }

        @Override
        public void onDestroy() {
            rows.clear();
        }

        @Override
        public int getCount() {
            return rows.size();
        }

        @Override
        public RemoteViews getViewAt(int position) {
            if (position >= rows.size()) {
                return null;
            }
            Row row = rows.get(position);
            RemoteViews v;
            if (row.type == 0) {
                v = new RemoteViews(context.getPackageName(), R.layout.widget_row_day);
                boolean today = row.data.optBoolean("is_today");
                v.setTextViewText(R.id.day, row.data.optString("label") + " · " + row.data.optString("date_label"));
                v.setTextColor(R.id.day, context.getColor(today ? R.color.accent : row.data.optBoolean("weekend") ? R.color.weekend : R.color.ink));
                String ho = join(row.data.optJSONArray("homeoffice"));
                v.setTextViewText(R.id.homeoffice, ho.isEmpty() ? "" : "🏠 " + ho);
                v.setViewVisibility(R.id.homeoffice, ho.isEmpty() ? View.GONE : View.VISIBLE);
            } else if (row.type == 1) {
                v = new RemoteViews(context.getPackageName(), R.layout.widget_row_event);
                String image = row.data.optString("image");
                v.setTextViewText(R.id.image, image.isEmpty() ? "•" : image);
                v.setTextViewText(R.id.title, row.data.optString("title"));
                StringBuilder meta = new StringBuilder(row.data.optString("time"));
                String location = row.data.optString("location");
                if (!location.isEmpty()) {
                    meta.append(" · ").append(location);
                }
                String who = join(row.data.optJSONArray("who"));
                if (!who.isEmpty()) {
                    meta.append(" · ").append(who);
                }
                v.setTextViewText(R.id.meta, meta.toString());
            } else {
                v = new RemoteViews(context.getPackageName(), R.layout.widget_row_free);
            }
            v.setOnClickFillInIntent(R.id.row, new Intent());
            return v;
        }

        private static String join(JSONArray a) {
            if (a == null) {
                return "";
            }
            StringBuilder s = new StringBuilder();
            for (int i = 0; i < a.length(); i++) {
                String x = a.optString(i);
                if (x.isEmpty()) {
                    continue;
                }
                if (s.length() > 0) {
                    s.append(", ");
                }
                s.append(x);
            }
            return s.toString();
        }

        @Override
        public RemoteViews getLoadingView() {
            return null;
        }

        @Override
        public int getViewTypeCount() {
            return 3;
        }

        @Override
        public long getItemId(int position) {
            return position;
        }

        @Override
        public boolean hasStableIds() {
            return false;
        }
    }
}
