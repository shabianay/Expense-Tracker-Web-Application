package id.my.expensetracker;

import android.content.Context;
import android.content.SharedPreferences;

import org.json.JSONArray;
import org.json.JSONException;
import org.json.JSONObject;

import java.util.HashSet;
import java.util.Set;
import java.util.UUID;

/**
 * Token perangkat dan antrean notifikasi yang belum terkirim. Disimpan di penyimpanan
 * pribadi aplikasi dan tidak ikut backup (lihat res/xml/backup_rules.xml).
 */
final class NotificationStore {

    private static final Object LOCK = new Object();
    private static final int MAX_QUEUE = 500;

    private final SharedPreferences prefs;

    NotificationStore(Context context) {
        prefs = context.getApplicationContext().getSharedPreferences("notifications", Context.MODE_PRIVATE);
    }

    String installId() {
        synchronized (LOCK) {
            String id = prefs.getString("install_id", null);
            if (id == null) {
                id = UUID.randomUUID().toString();
                prefs.edit().putString("install_id", id).commit();
            }
            return id;
        }
    }

    /** null kalau belum dihubungkan. */
    String token() {
        return prefs.getString("token", null);
    }

    long userId() {
        return prefs.getLong("user_id", 0);
    }

    /** Notifikasi yang muncul sebelum fitur diaktifkan tidak dicatat. */
    long connectedAt() {
        return prefs.getLong("connected_at", Long.MAX_VALUE);
    }

    void connect(String token, long userId) {
        synchronized (LOCK) {
            SharedPreferences.Editor edit = prefs.edit().putString("token", token).putLong("user_id", userId);
            if (userId != userId() || !prefs.contains("connected_at")) {
                // Akun lain: antrean lama bukan miliknya.
                edit.remove("queue").putLong("connected_at", System.currentTimeMillis());
            }
            edit.commit();
        }
    }

    void disconnect() {
        synchronized (LOCK) {
            prefs.edit().remove("token").remove("user_id").remove("connected_at").remove("queue").commit();
        }
    }

    /** Server menolak token ini. Token baru yang dipasang sementara itu tidak ikut terhapus. */
    void tokenRejected(String rejected) {
        synchronized (LOCK) {
            if (rejected.equals(token())) prefs.edit().remove("token").commit();
        }
    }

    JSONArray queue() {
        synchronized (LOCK) {
            try {
                return new JSONArray(prefs.getString("queue", "[]"));
            } catch (JSONException e) {
                return new JSONArray();
            }
        }
    }

    void add(JSONObject item) {
        synchronized (LOCK) {
            if (token() == null) return;
            JSONArray queue = queue();
            for (int i = 0; i < queue.length(); i++) {
                if (idAt(queue, i).equals(item.optString("id"))) return;
            }
            queue.put(item);
            while (queue.length() > MAX_QUEUE) queue.remove(0);
            prefs.edit().putString("queue", queue.toString()).commit();
        }
    }

    /** Buang yang sudah terkirim; yang masuk selama pengiriman tetap di antrean. */
    void removeSent(JSONArray sent) {
        synchronized (LOCK) {
            Set<String> ids = new HashSet<>();
            for (int i = 0; i < sent.length(); i++) ids.add(idAt(sent, i));
            JSONArray queue = queue();
            for (int i = queue.length() - 1; i >= 0; i--) {
                if (ids.contains(idAt(queue, i))) queue.remove(i);
            }
            prefs.edit().putString("queue", queue.toString()).commit();
        }
    }

    private static String idAt(JSONArray items, int index) {
        JSONObject item = items.optJSONObject(index);
        return item == null ? "" : item.optString("id");
    }
}
