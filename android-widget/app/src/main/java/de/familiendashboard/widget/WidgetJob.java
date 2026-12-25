package de.familiendashboard.widget;

import android.app.job.JobInfo;
import android.app.job.JobParameters;
import android.app.job.JobScheduler;
import android.app.job.JobService;
import android.content.ComponentName;
import android.content.Context;

/**
 * Neu laden über den JobScheduler von Android:
 * - alle 30 Minuten, aber nur mit Internet (überlebt Neustart und Energiesparen besser als ein Wecker),
 * - einmalig, sobald nach einem Fehlschlag wieder Internet da ist.
 */
public class WidgetJob extends JobService {
    private static final int PERIODIC = 1;
    private static final int WHEN_ONLINE = 2;

    private static JobScheduler jobs(Context c) {
        return c.getSystemService(JobScheduler.class);
    }

    private static JobInfo.Builder job(Context c, int id) {
        return new JobInfo.Builder(id, new ComponentName(c, WidgetJob.class))
                .setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY);
    }

    static void schedulePeriodic(Context c) {
        try {
            if (jobs(c).getPendingJob(PERIODIC) != null) {
                return;
            }
            jobs(c).schedule(job(c, PERIODIC)
                    .setPeriodic(30 * 60_000L, 10 * 60_000L)
                    .setPersisted(true)
                    .build());
        } catch (RuntimeException e) {
            Store.mark(c, "job_refused");   // nie abstürzen, der Wecker lädt trotzdem
        }
    }

    /** Läuft, sobald das Handy wieder online ist (sofort, wenn es das schon ist). */
    static void scheduleWhenOnline(Context c) {
        try {
            jobs(c).schedule(job(c, WHEN_ONLINE).setPersisted(true).build());
        } catch (RuntimeException e) {
            Store.mark(c, "job_refused");
        }
    }

    static void cancelAll(Context c) {
        jobs(c).cancel(PERIODIC);
        jobs(c).cancel(WHEN_ONLINE);
    }

    @Override
    public boolean onStartJob(JobParameters params) {
        Store.mark(this, "ran_job");
        new Thread(() -> {
            WeekWidget.load(getApplicationContext());
            jobFinished(params, false);
        }).start();
        return true;
    }

    @Override
    public boolean onStopJob(JobParameters params) {
        return true;   // abgebrochen (z. B. Netz weg): später noch einmal
    }
}
