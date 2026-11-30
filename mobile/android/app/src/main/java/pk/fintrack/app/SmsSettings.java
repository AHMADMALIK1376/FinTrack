package pk.fintrack.app;

import android.content.Context;
import android.content.SharedPreferences;

/**
 * Where to send SMS (the user's private FinTrack address), kept in the app's own private storage,
 * plus what happened to the last bank SMS, so the app can show it ("sent", "kept", or why not).
 */
final class SmsSettings {
    private static final String FILE = "fintrack_sms";

    private SmsSettings() {}

    private static SharedPreferences prefs(Context context) {
        return context.getApplicationContext().getSharedPreferences(FILE, Context.MODE_PRIVATE);
    }

    static String url(Context context) {
        return prefs(context).getString("url", null);
    }

    static void enable(Context context, String url) {
        prefs(context).edit().putString("url", url).remove("last_error").apply();
    }

    static void disable(Context context) {
        prefs(context).edit().clear().apply();
    }

    static void sent(Context context) {
        prefs(context).edit().putLong("last_sent_at", System.currentTimeMillis()).remove("last_error").apply();
    }

    static void error(Context context, String message) {
        prefs(context).edit().putString("last_error", message).apply();
    }

    /** The last SMS the phone looked at: who sent it and what happened. The text itself is not kept. */
    static void seen(Context context, String sender, String result) {
        prefs(context).edit()
            .putLong("last_seen_at", System.currentTimeMillis())
            .putString("last_seen_from", sender == null ? "" : sender)
            .putString("last_seen_result", result)
            .apply();
    }

    static void result(Context context, String result) {
        prefs(context).edit().putString("last_seen_result", result).apply();
    }

    static long lastSentAt(Context context) {
        return prefs(context).getLong("last_sent_at", 0);
    }

    static String lastError(Context context) {
        return prefs(context).getString("last_error", null);
    }

    static long lastSeenAt(Context context) {
        return prefs(context).getLong("last_seen_at", 0);
    }

    static String lastSeenFrom(Context context) {
        return prefs(context).getString("last_seen_from", null);
    }

    static String lastSeenResult(Context context) {
        return prefs(context).getString("last_seen_result", null);
    }
}
