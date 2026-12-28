package id.my.expensetracker;

import android.app.Notification;
import android.content.ComponentName;
import android.content.Context;
import android.os.Bundle;
import android.provider.Settings;
import android.service.notification.NotificationListenerService;
import android.service.notification.StatusBarNotification;

import org.json.JSONException;
import org.json.JSONObject;

import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.security.NoSuchAlgorithmException;
import java.text.SimpleDateFormat;
import java.util.Date;
import java.util.Locale;

/** Membaca notifikasi m-banking / e-wallet dan memasukkannya ke antrean kirim. */
public class MoneyNotificationListener extends NotificationListenerService {

    static boolean isEnabled(Context context) {
        String enabled = Settings.Secure.getString(context.getContentResolver(), "enabled_notification_listeners");
        if (enabled == null) return false;
        ComponentName self = new ComponentName(context, MoneyNotificationListener.class);
        for (String name : enabled.split(":")) {
            if (self.equals(ComponentName.unflattenFromString(name))) return true;
        }
        return false;
    }

    /** Setelah HP menyala lagi: ambil yang terlewat dan kirim sisa antrean. */
    @Override
    public void onListenerConnected() {
        try {
            StatusBarNotification[] active = getActiveNotifications();
            if (active != null) {
                for (StatusBarNotification sbn : active) onNotificationPosted(sbn);
            }
        } catch (RuntimeException ignored) {
            // Sebagian HP melempar SecurityException tepat setelah izin diberikan.
        }
        if (new NotificationStore(this).queue().length() > 0) SendNotificationsJob.schedule(this);
    }

    @Override
    public void onNotificationPosted(StatusBarNotification sbn) {
        if (sbn == null || !MoneyApps.isMoneyApp(sbn.getPackageName())) return;

        NotificationStore store = new NotificationStore(this);
        if (store.token() == null || sbn.getPostTime() < store.connectedAt()) return;

        Notification n = sbn.getNotification();
        if ((n.flags & Notification.FLAG_GROUP_SUMMARY) != 0 || sbn.isOngoing()) return;

        String title = text(n.extras, Notification.EXTRA_TITLE);
        String body = text(n.extras, Notification.EXTRA_BIG_TEXT);
        if (body.isEmpty()) body = text(n.extras, Notification.EXTRA_TEXT);
        if (!MoneyApps.mentionsMoney(title + " " + body)) return;

        // Notifikasi yang sama bisa diposting ulang oleh aplikasinya; "when" tetap sama.
        long when = n.when > 0 ? n.when : sbn.getPostTime();
        try {
            store.add(new JSONObject()
                    .put("id", sha256(sbn.getPackageName() + "|" + when + "|" + title + "|" + body))
                    .put("package", sbn.getPackageName())
                    .put("title", limit(title, 255))
                    .put("text", limit(body, 2000))
                    .put("posted_at", new SimpleDateFormat("yyyy-MM-dd HH:mm:ss", Locale.US)
                            .format(new Date(sbn.getPostTime()))));
        } catch (JSONException e) {
            return;
        }
        SendNotificationsJob.schedule(this);
    }

    private static String text(Bundle extras, String key) {
        CharSequence value = extras == null ? null : extras.getCharSequence(key);
        return value == null ? "" : value.toString().trim();
    }

    private static String limit(String text, int max) {
        return text.length() <= max ? text : text.substring(0, max);
    }

    private static String sha256(String text) {
        try {
            StringBuilder hex = new StringBuilder();
            for (byte b : MessageDigest.getInstance("SHA-256").digest(text.getBytes(StandardCharsets.UTF_8))) {
                hex.append(String.format(Locale.US, "%02x", b));
            }
            return hex.toString();
        } catch (NoSuchAlgorithmException e) {
            throw new IllegalStateException(e); // SHA-256 wajib ada di semua Android
        }
    }
}
