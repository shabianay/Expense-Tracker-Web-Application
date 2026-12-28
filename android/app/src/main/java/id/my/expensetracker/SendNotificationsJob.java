package id.my.expensetracker;

import android.app.job.JobInfo;
import android.app.job.JobParameters;
import android.app.job.JobScheduler;
import android.app.job.JobService;
import android.content.ComponentName;
import android.content.Context;

import org.json.JSONArray;
import org.json.JSONException;
import org.json.JSONObject;

import java.io.IOException;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;

/** Mengirim antrean ke server begitu ada internet; kalau gagal, Android mencobanya lagi nanti. */
public class SendNotificationsJob extends JobService {

    private static final int JOB_ID = 1;
    private static final int BATCH = 50; // batas server

    static void schedule(Context context) {
        JobScheduler scheduler = (JobScheduler) context.getSystemService(Context.JOB_SCHEDULER_SERVICE);
        if (scheduler == null) return;
        scheduler.schedule(new JobInfo.Builder(JOB_ID, new ComponentName(context, SendNotificationsJob.class))
                .setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY)
                .setMinimumLatency(1000) // beberapa notifikasi beruntun dikirim sekaligus
                .setBackoffCriteria(30_000, JobInfo.BACKOFF_POLICY_EXPONENTIAL)
                .build());
    }

    @Override
    public boolean onStartJob(JobParameters params) {
        new Thread(() -> jobFinished(params, !sendAll()), "send-notifications").start();
        return true;
    }

    @Override
    public boolean onStopJob(JobParameters params) {
        // Aman diulang: server mengenali ID notifikasi yang sudah diterima.
        return true;
    }

    /** true kalau tidak ada lagi yang perlu dicoba ulang. */
    private boolean sendAll() {
        NotificationStore store = new NotificationStore(this);
        while (true) {
            String token = store.token();
            JSONArray queue = store.queue();
            if (token == null || queue.length() == 0) return true;

            JSONArray batch = new JSONArray();
            for (int i = 0; i < Math.min(BATCH, queue.length()); i++) batch.put(queue.opt(i));

            int status;
            try {
                status = post(token, batch);
            } catch (IOException | JSONException e) {
                return false;
            }

            if (status == 200 || status == 422) { // 422: data tidak valid, diulang pun tetap ditolak
                store.removeSent(batch);
            } else if (status == 401) {
                store.tokenRejected(token); // diputus dari website; halaman rekap menawarkan hubungkan lagi
                return true;
            } else {
                return false;
            }
        }
    }

    private static int post(String token, JSONArray batch) throws IOException, JSONException {
        byte[] body = new JSONObject().put("notifications", batch).toString().getBytes(StandardCharsets.UTF_8);
        HttpURLConnection connection = (HttpURLConnection) new URL(BuildConfig.APP_URL + "api/notifications").openConnection();
        try {
            connection.setConnectTimeout(20_000);
            connection.setReadTimeout(30_000);
            connection.setInstanceFollowRedirects(false); // token tidak boleh ikut ke alamat lain
            connection.setRequestMethod("POST");
            connection.setDoOutput(true);
            connection.setFixedLengthStreamingMode(body.length);
            connection.setRequestProperty("Authorization", "Bearer " + token);
            connection.setRequestProperty("Content-Type", "application/json; charset=utf-8");
            connection.setRequestProperty("Accept", "application/json");
            connection.setRequestProperty("User-Agent", "ExpenseTrackerApp/" + BuildConfig.VERSION_NAME);
            try (OutputStream out = connection.getOutputStream()) {
                out.write(body);
            }
            int status = connection.getResponseCode();
            String type = connection.getContentType();
            // Halaman HTML berstatus 200 (mis. login Wi-Fi atau perlindungan bot) bukan jawaban API kita.
            return status == 200 && (type == null || !type.contains("json")) ? 0 : status;
        } finally {
            connection.disconnect();
        }
    }
}
