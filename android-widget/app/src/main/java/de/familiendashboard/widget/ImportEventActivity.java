package de.familiendashboard.widget;

import android.app.Activity;
import android.content.ActivityNotFoundException;
import android.content.ContentResolver;
import android.content.Intent;
import android.net.Uri;
import android.os.Bundle;
import android.util.Base64;
import android.widget.Toast;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;

/**
 * Termin-Datei (.ics) antippen oder teilen ▸ „In Familienkalender“: gibt die Datei an die Familien-App weiter,
 * die den Termin ausgefüllt zum Prüfen zeigt. Der Inhalt steht im Teil der Adresse hinter „#“, den der Browser
 * nicht an den Server schickt. Hier wird nichts gespeichert.
 */
public class ImportEventActivity extends Activity {
    /** Als Adresse muss die Datei durch eine Absicht passen (Android erlaubt rund 1 MB). */
    private static final int MAX_BYTES = 100_000;

    @Override
    protected void onCreate(Bundle state) {
        super.onCreate(state);
        if (state != null) {
            return;   // Bildschirm gedreht: der erste Durchlauf arbeitet noch
        }
        if (!Store.paired(this)) {
            toast("Bitte zuerst die Widget-App mit der Familien-App koppeln, dann die Termin-Datei noch einmal öffnen.");
            startActivity(new Intent(this, MainActivity.class));
            finish();
            return;
        }
        Uri file = fileFrom(getIntent());
        new Thread(() -> {
            byte[] ics = null;
            String problem = null;
            try {
                ics = read(file);
                if (!new String(ics, StandardCharsets.ISO_8859_1).contains("BEGIN:VCALENDAR")) {
                    problem = "Das ist keine Termin-Datei.";
                }
            } catch (IOException | RuntimeException e) {
                problem = e instanceof TooBigException ? e.getMessage() : "Die Datei lässt sich nicht lesen.";
            }
            byte[] data = ics;
            String error = problem;
            runOnUiThread(() -> {
                if (error != null) {
                    toast(error);
                } else {
                    open(data);
                }
                finish();
            });
        }).start();
    }

    private void open(byte[] ics) {
        String data = Base64.encodeToString(ics, Base64.URL_SAFE | Base64.NO_WRAP | Base64.NO_PADDING);
        try {
            startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(Store.server(this) + "/#termin-import=" + data))
                    .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK));
        } catch (ActivityNotFoundException e) {
            toast("Kein Browser gefunden.");
        }
    }

    @SuppressWarnings("deprecation")   // die neue Fassung mit Klasse gibt es erst ab Android 13
    private static Uri fileFrom(Intent intent) {
        return Intent.ACTION_SEND.equals(intent.getAction()) ? intent.getParcelableExtra(Intent.EXTRA_STREAM) : intent.getData();
    }

    private static final class TooBigException extends IOException {
        TooBigException() {
            super("Die Datei ist zu groß für eine Termin-Datei.");
        }
    }

    private byte[] read(Uri file) throws IOException {
        // Nur Inhalte, die eine andere App freigibt, keine Pfade (sonst ließen sich eigene Dateien dieser App unterschieben)
        if (file == null || !ContentResolver.SCHEME_CONTENT.equals(file.getScheme())) {
            throw new IOException("Keine Datei");
        }
        try (InputStream in = getContentResolver().openInputStream(file); ByteArrayOutputStream out = new ByteArrayOutputStream()) {
            if (in == null) {
                throw new IOException("Keine Datei");
            }
            byte[] buf = new byte[8192];
            int n;
            while ((n = in.read(buf)) > 0) {
                out.write(buf, 0, n);
                if (out.size() > MAX_BYTES) {
                    throw new TooBigException();
                }
            }
            return out.toByteArray();
        }
    }

    private void toast(String text) {
        Toast.makeText(getApplicationContext(), text, Toast.LENGTH_LONG).show();
    }
}
