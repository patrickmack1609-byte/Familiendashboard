package de.familiendashboard.widget;

import android.app.Activity;
import android.appwidget.AppWidgetManager;
import android.content.ClipboardManager;
import android.content.ComponentName;
import android.content.Intent;
import android.graphics.Typeface;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.util.TypedValue;
import android.view.Gravity;
import android.view.View;
import android.widget.Button;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.widget.TextView;

import org.json.JSONObject;

/**
 * Einrichtung: In der Familien-App unter Einstellungen ▸ Handy-Widget koppeln,
 * der Link öffnet diese Seite und merkt sich Server und Schlüssel.
 */
public class MainActivity extends Activity {
    private final Handler main = new Handler(Looper.getMainLooper());
    private TextView status;
    private boolean firstResume = true;
    private LinearLayout buttons;

    @Override
    protected void onCreate(Bundle state) {
        super.onCreate(state);
        int pad = dp(20);
        LinearLayout root = new LinearLayout(this);
        root.setOrientation(LinearLayout.VERTICAL);
        root.setPadding(pad, pad + dp(24), pad, pad);

        TextView title = new TextView(this);
        title.setText(R.string.app_name);
        title.setTextSize(TypedValue.COMPLEX_UNIT_SP, 26);
        title.setTypeface(Typeface.DEFAULT_BOLD);
        root.addView(title);

        status = new TextView(this);
        status.setTextSize(TypedValue.COMPLEX_UNIT_SP, 17);
        status.setPadding(0, dp(16), 0, dp(16));
        root.addView(status);

        buttons = new LinearLayout(this);
        buttons.setOrientation(LinearLayout.VERTICAL);
        root.addView(buttons);

        ScrollView scroll = new ScrollView(this);
        scroll.addView(root);
        setContentView(scroll);
        handle(getIntent());
    }

    @Override
    protected void onResume() {
        super.onResume();
        if (firstResume) {
            firstResume = false;   // onCreate hat schon geladen
            return;
        }
        // zurück aus den Akku-Einstellungen: Hinweis neu anzeigen
        if (getIntent() == null || getIntent().getData() == null) {
            if (Store.paired(this) && status != null && status.getText().length() > 0) {
                check();
            }
        }
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        setIntent(intent);
        handle(intent);
    }

    private void handle(Intent intent) {
        if (intent != null && intent.getData() != null) {
            if (Store.pairFrom(this, intent.getDataString())) {
                check();
                return;
            }
            show("Der Link ist ungültig. Bitte in der Familien-App neu koppeln.");
            return;
        }
        if (Store.paired(this)) {
            check();
        } else {
            showUnpaired(null);
        }
    }

    /** Woche einmal holen: bestätigt die Kopplung und füllt das Widget sofort. */
    private void check() {
        show("Verbinde mit " + Store.server(this) + " …");
        new Thread(() -> {
            String result;
            boolean ok;
            try {
                JSONObject week = Store.fetch(this);
                result = "✅ Gekoppelt mit " + Store.server(this).replace("https://", "")
                        + " als " + week.optString("profile") + ".";
                ok = true;
            } catch (Exception e) {
                result = "Verbindung fehlgeschlagen: " + e.getMessage();
                ok = Store.paired(this);
            }
            WeekWidget.render(getApplicationContext());
            String text = result;
            boolean paired = ok;
            main.post(() -> {
                if (paired) {
                    showPaired(text);
                } else {
                    showUnpaired(text);
                }
            });
        }).start();
    }

    private void showPaired(String text) {
        show(text + "\n\nDas Widget „Familienkalender“ zeigt die nächsten 7 Tage und lädt etwa alle 30 Minuten neu "
                + "(oder mit ↻ im Widget). Antippen öffnet die Familien-App.");
        buttons.removeAllViews();
        AppWidgetManager manager = getSystemService(AppWidgetManager.class);
        if (manager.isRequestPinAppWidgetSupported()
                && manager.getAppWidgetIds(new ComponentName(this, WeekWidget.class)).length == 0) {
            addButton("Widget auf den Startbildschirm legen",
                    v -> manager.requestPinAppWidget(new ComponentName(this, WeekWidget.class), null, null));
        }
        // Samsung (und Android allgemein) bremst Apps im Hintergrund, die man selten öffnet:
        // dann lädt das Widget nur noch beim Tippen auf ↻. Ausnahme vom Akku-Sparen erlaubt den Abruf.
        android.os.PowerManager power = getSystemService(android.os.PowerManager.class);
        if (!power.isIgnoringBatteryOptimizations(getPackageName())) {
            show(status.getText() + "\n\n⚠️ Android bremst die App im Hintergrund, deshalb lädt das Widget nicht von selbst neu. "
                    + "Bitte einmal erlauben:");
            addButton("Im Hintergrund aktualisieren erlauben", v -> {
                try {
                    startActivity(new Intent(android.provider.Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS,
                            android.net.Uri.parse("package:" + getPackageName())));
                } catch (Exception e) {
                    startActivity(new Intent(android.provider.Settings.ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS));
                }
            });
        } else {
            show(status.getText() + "\n\n✅ Darf im Hintergrund aktualisieren.");
        }
        addButton("Jetzt neu laden", v -> check());
        addButton("Entkoppeln", v -> {
            Store.unpair(this);
            WeekWidget.render(getApplicationContext());
            showUnpaired("Entkoppelt. Den Schlüssel in der Familien-App unter Einstellungen ▸ Handy-Widget auch entfernen.");
        });
    }

    private void showUnpaired(String note) {
        show((note == null ? "" : note + "\n\n")
                + "So geht's:\n1. Familien-App öffnen ▸ Menü ▸ Einstellungen ▸ „📱 Handy-Widget“.\n"
                + "2. „Widget mit diesem Handy koppeln“ und dann „In die Widget-App übernehmen“ antippen.\n\n"
                + "Oder dort „Code kopieren“ und hier einfügen:");
        buttons.removeAllViews();
        addButton("Code einfügen", v -> {
            ClipboardManager clip = getSystemService(ClipboardManager.class);
            CharSequence text = clip.hasPrimaryClip() && clip.getPrimaryClip().getItemCount() > 0
                    ? clip.getPrimaryClip().getItemAt(0).coerceToText(this) : null;
            if (text != null && Store.pairFrom(this, text.toString())) {
                check();
            } else {
                showUnpaired("In der Zwischenablage ist kein gültiger Code.");
            }
        });
    }

    private void show(String text) {
        status.setText(text);
    }

    private void addButton(String label, View.OnClickListener click) {
        Button b = new Button(this);
        b.setText(label);
        b.setAllCaps(false);
        b.setGravity(Gravity.CENTER);
        b.setOnClickListener(click);
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT);
        lp.topMargin = dp(8);
        buttons.addView(b, lp);
    }

    private int dp(int v) {
        return Math.round(v * getResources().getDisplayMetrics().density);
    }
}
