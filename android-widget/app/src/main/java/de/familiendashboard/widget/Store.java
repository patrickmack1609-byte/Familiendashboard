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

    static String error(Context c) {
        return prefs(c).getString("error", null);
    }

    /** Woche vom Server holen und merken. Nicht im Haupt-Thread aufrufen. */
    static JSONObject fetch(Context c) throws IOException {
        SharedPreferences p = prefs(c);
        String token = p.getString("token", "");
        if (token.isEmpty()) {
            throw new IOException("Noch nicht gekoppelt");
        }
        HttpURLConnection con = null;
        try {
            con = (HttpURLConnection) new URL(server(c) + "/api/widget/week?days=7").openConnection();
            con.setConnectTimeout(8000);
            con.setReadTimeout(8000);
            con.setRequestProperty("X-Widget-Token", token);
            con.setRequestProperty("Accept", "application/json");
            int code = con.getResponseCode();
            if (code == 401) {
                p.edit().putBoolean("unpaired", true).putString("error", "Nicht mehr gekoppelt").apply();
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
            p.edit().putString("week", body).putLong("fetched_at", System.currentTimeMillis())
                    .remove("error").putBoolean("unpaired", false).apply();
            return week;
        } catch (IOException e) {
            if (offline(e)) {
                p.edit().putString("error", "Offline").apply();
                throw new OfflineException(e);
            }
            p.edit().putString("error", e.getMessage() == null ? "Keine Verbindung" : e.getMessage()).apply();
            throw e;
        } catch (Exception e) {
            p.edit().putString("error", "Unerwartete Antwort").apply();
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
