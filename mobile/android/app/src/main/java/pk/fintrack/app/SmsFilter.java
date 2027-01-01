package pk.fintrack.app;

import java.util.regex.Pattern;

/**
 * Decides on the phone which SMS may leave it at all (privacy first):
 *  - only from banks and wallets: names like "HBL" or "JazzCash", or short codes like 8558;
 *    never from a person's phone number (+92..., 03...)
 *  - only messages with an amount: "Rs 500", "Rs.500", "PKR.1,000", "PKR500/-", "500 PKR"
 *  - never codes: anything mentioning an OTP, PIN or verification code stays on the phone
 * The server checks again, but these never even get sent.
 */
final class SmsFilter {
    private static final Pattern PERSONAL_NUMBER = Pattern.compile("^\\+?\\d{10,}$");
    // (?U): \s also matches the non-breaking spaces some banks put between "Rs" and the number
    private static final Pattern AMOUNT = Pattern.compile(
        "(?iU)\\b(rs|pkr|rupees?)[\\s.:/=-]*\\d|\\d[\\d,]*(\\.\\d+)?\\s*(/-)?\\s*(rs|pkr|rupees?)\\b");
    private static final Pattern CODE = Pattern.compile("(?i)\\b(otp|one[- ]time|verification code|pass ?code|m?pin)\\b");
    // ignore safety warnings like "Never share your PIN or OTP" unless 4+ digits follow in the same sentence
    private static final Pattern SAFETY_WARNING = Pattern.compile(
        "(?iU)\\b(?:never|do\\s+not|don't)\\s+(?:share|disclose|tell|give)\\b(?![^.!?\\r\\n]*\\d{4,})[^.!?\\r\\n]*");

    private SmsFilter() {}

    /** Why this SMS stays on the phone, or null when it may be sent to FinTrack. */
    static String skipReason(String sender, String body) {
        if (sender == null || body == null || body.trim().isEmpty()) {
            return "Empty message.";
        }
        String compact = sender.replaceAll("[\\s()-]", "");
        if (PERSONAL_NUMBER.matcher(compact).matches()) {
            return "From a personal phone number, so it stays private.";
        }
        String check = SAFETY_WARNING.matcher(body).replaceAll("");
        if (CODE.matcher(check).find()) {
            return "It mentions a code, OTP or PIN, so it stays private.";
        }
        if (!AMOUNT.matcher(body).find()) {
            return "No amount (Rs or PKR) in it.";
        }
        return null;
    }

    static boolean shouldForward(String sender, String body) {
        return skipReason(sender, body) == null;
    }
}
