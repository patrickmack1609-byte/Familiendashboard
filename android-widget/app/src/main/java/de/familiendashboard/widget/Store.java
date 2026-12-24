package de.familiendashboard.widget;

import android.content.Context;
import android.content.SharedPreferences;
import android.net.Uri;

import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.util.regex.Pattern;

/**
 * Gemerkte Kopplung (Server + Schlüssel) und die zuletzt geholte Woche.
 * Der Schlüssel erlaubt nur GET /api/widget/week; in der Familien-App lässt er sich entfernen.
 */
final class Store {
    private static final Pattern TOKEN = Pattern.compile("^[a-f0-9]{64}$");

    private Store() {
    }

    /** Kein Internet oder Server nicht erreichbar: später von selbst noch einmal. */
    static final class OfflineException extends IOException {
        OfflineException(Throwable cause) {
            super("Offline", cause);
        }
    }

    private static boolean offline(IOException e) {
        return e instanceof java.net.UnknownHostException || e instanceof java.net.ConnectException
                || e instanceof java.net.SocketTimeoutException || e instanceof java.net.NoRouteToHostException
                || e instanceof javax.net.ssl.SSLException;
    }

    private static SharedPreferences prefs(Context c) {
        return c.getSharedPreferences("widget", Context.MODE_PRIVATE);
    }

    static String server(Context c) {
        return prefs(c).getString("server", "");
    }

    static boolean paired(Context c) {
        return !prefs(c).getString("token", "").isEmpty() && !prefs(c).getBoolean("unpaired", false);
    }

    /** Kopplung aus dem Link familienwidget://pair?server=https://…&token=… (auch eingefügt). */
    static boolean pairFrom(Context c, String link) {
        if (link == null) {
            return false;
        }
        Uri u = Uri.parse(link.trim());
        if (!"familienwidget".equals(u.getScheme()) || !"pair".equals(u.getHost())) {
            return false;
        }
        String server = u.getQueryParameter("server");
        String token = u.getQueryParameter("token");
        if (server == null || token == null || !server.startsWith("https://") || !TOKEN.matcher(token).matches()) {
            return false;
        }
        Uri s = Uri.parse(server);
        if (s.getHost() == null || s.getHost().isEmpty()) {
            return false;
        }
        prefs(c).edit().clear()
                .putString("server", "https://" + s.getHost())
                .putString("token", token)
                .apply();
        return true;
    }

    static void unpair(Context c) {
        prefs(c).edit().clear().apply();
    }

    static String week(Context c) {
        return prefs(c).getString("week", null);
    }

    static long fetchedAt(Context c) {
        return prefs(c).getLong("fetched_at", 0);
    }

    /** Zeitpunkt merken, z. B. wann der Wecker oder Android das Widget zuletzt angestoßen hat (Diagnose). */
    static void mark(Context c, String key) {
        prefs(c).edit().putLong(key, System.currentTimeMillis()).commit();
    }

    static long markedAt(Context c, String key) {
        return prefs(c).getLong(key, 0);
    }

    static void setError(Context c, String error) {
        prefs(c).edit().putString("error", error).commit();
    }

    /** Wann zuletzt ein Abruf versucht wurde (auch ohne Erfolg), zur Fehlersuche. */
    static long triedAt(Context c) {
        return prefs(c).getLong("try_at", 0);
    }

    static String error(Context c) {
        return prefs(c).getString("error", null);
    }

    // --- Blättern: Seite 0 = ab heute, Seite n = Kalenderwoche n Wochen später (Montag bis Sonntag) ---

    static final int MAX_PAGE = 12;

    static int page(Context c, int widgetId) {
        return Math.max(0, Math.min(MAX_PAGE, prefs(c).getInt("page_" + widgetId, 0)));
    }

    static void setPage(Context c, int widgetId, int page) {
        prefs(c).edit().putInt("page_" + widgetId, Math.max(0, Math.min(MAX_PAGE, page))).apply();
    }

    static void resetPages(Context c) {
        SharedPreferences.Editor e = prefs(c).edit();
        for (String key : prefs(c).getAll().keySet()) {
            if (key.startsWith("page_")) {
                e.remove(key);
            }
        }
        e.apply();
    }

    /** Montag der Woche einer Seite (JJJJ-MM-TT), null für Seite 0 (ab heute). */
    static String fromForPage(int page) {
        if (page <= 0) {
            return null;
        }
        java.util.Calendar cal = java.util.Calendar.getInstance(java.util.Locale.GERMANY);
        cal.setFirstDayOfWeek(java.util.Calendar.MONDAY);
        cal.set(java.util.Calendar.DAY_OF_WEEK, java.util.Calendar.MONDAY);
        cal.add(java.util.Calendar.DAY_OF_YEAR, 7 * page);
        return new java.text.SimpleDateFormat("yyyy-MM-dd", java.util.Locale.GERMANY).format(cal.getTime());
    }

    /** Gemerkte Woche einer Seite (null = noch nicht geladen). */
    static String week(Context c, String from) {
        return from == null ? week(c) : prefs(c).getString("week@" + from, null);
    }

    /** Alte Wochen vergessen, damit sich nichts ansammelt. */
    private static void forgetOldWeeks(SharedPreferences p, String keep) {
        String today = new java.text.SimpleDateFormat("yyyy-MM-dd", java.util.Locale.GERMANY).format(new java.util.Date());
        SharedPreferences.Editor e = p.edit();
        for (String key : p.getAll().keySet()) {
            if (key.startsWith("week@") && !key.equals("week@" + keep) && key.substring(5).compareTo(today) < 0) {
                e.remove(key);
            }
        }
        e.apply();
    }

    /** Woche ab heute vom Server holen und merken. Nicht im Haupt-Thread aufrufen. */
    static JSONObject fetch(Context c) throws IOException {
        return fetch(c, null);
    }

    /** Woche ab heute (from = null) oder ab einem Montag holen und merken. Nicht im Haupt-Thread aufrufen. */
    static JSONObject fetch(Context c, String from) throws IOException {
        SharedPreferences p = prefs(c);
        String token = p.getString("token", "");
        if (token.isEmpty()) {
            throw new IOException("Noch nicht gekoppelt");
        }
        p.edit().putLong("try_at", System.currentTimeMillis()).commit();
        HttpURLConnection con = null;
        try {
            con = (HttpURLConnection) new URL(server(c) + "/api/widget/week?days=7" + (from == null ? "" : "&from=" + from)).openConnection();
            con.setConnectTimeout(8000);
            con.setReadTimeout(8000);
            con.setRequestProperty("X-Widget-Token", token);
            con.setRequestProperty("Accept", "application/json");
            int code = con.getResponseCode();
            if (code == 401) {
                p.edit().putBoolean("unpaired", true).putString("error", "Nicht mehr gekoppelt").commit();
                throw new IOException("Nicht mehr gekoppelt");
            }
            if (code != 200) {
                throw new IOException("Server antwortet mit " + code);
            }
            String body = read(con.getInputStream());
            JSONObject week = new JSONObject(body);
            if (week.optJSONArray("days") == null) {
                throw new IOException("Unerwartete Antwort");
            }
            if (from == null) {
                p.edit().putString("week", body).putLong("fetched_at", System.currentTimeMillis())
                        .remove("error").putBoolean("unpaired", false).commit();
            } else {
                p.edit().putString("week@" + from, body).remove("error").putBoolean("unpaired", false).commit();
                forgetOldWeeks(p, from);
            }
            return week;
        } catch (IOException e) {
            if (offline(e)) {
                p.edit().putString("error", "Offline").commit();
                throw new OfflineException(e);
            }
            p.edit().putString("error", e.getMessage() == null ? "Keine Verbindung" : e.getMessage()).commit();
            throw e;
        } catch (Exception e) {
            p.edit().putString("error", "Unerwartete Antwort").commit();
            throw new IOException("Unerwartete Antwort", e);
        } finally {
            if (con != null) {
                con.disconnect();
            }
        }
    }

    private static String read(InputStream in) throws IOException {
        try (InputStream s = in; ByteArrayOutputStream out = new ByteArrayOutputStream()) {
            byte[] buf = new byte[8192];
            int n;
            while ((n = s.read(buf)) > 0) {
                out.write(buf, 0, n);
                if (out.size() > 1_000_000) {
                    throw new IOException("Antwort zu groß");
                }
            }
            return out.toString(StandardCharsets.UTF_8.name());
        }
    }
}
