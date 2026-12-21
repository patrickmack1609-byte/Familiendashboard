package de.familiendashboard.widget;

import android.content.Context;
import android.content.Intent;
import android.view.View;
import android.widget.RemoteViews;
import android.widget.RemoteViewsService;

import org.json.JSONArray;
import org.json.JSONObject;

import java.util.ArrayList;
import java.util.List;

/** Zeilen der Wochenliste: je Tag eine Überschrift, darunter die Termine (oder „Keine Termine“). */
public class WeekService extends RemoteViewsService {
    @Override
    public RemoteViewsFactory onGetViewFactory(Intent intent) {
        return new Factory(getApplicationContext());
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

        Factory(Context context) {
            this.context = context;
        }

        @Override
        public void onCreate() {
        }

        @Override
        public void onDataSetChanged() {
            rows.clear();
            String json = Store.paired(context) ? Store.week(context) : null;
            if (json == null) {
                return;
            }
            try {
                JSONArray days = new JSONObject(json).getJSONArray("days");
                for (int i = 0; i < days.length(); i++) {
                    JSONObject day = days.getJSONObject(i);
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
                boolean today = position == 0;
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
