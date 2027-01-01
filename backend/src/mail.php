<?php
/**
 * Sends email through Brevo's web API (https://developers.brevo.com). Render's free plan
 * blocks the normal email ports (SMTP), but a web request over HTTPS works.
 *
 *   online:       BREVO_API_KEY and MAIL_FROM (the sender address confirmed in Brevo)
 *   on a laptop:  MAIL_LOG_FILE=mail.log writes each email to backend/mail.log instead of sending it
 */
declare(strict_types=1);

/** Refuses early, with a plain message, when this server has no way to send email. */
function mail_require_settings(): void
{
    if (env('MAIL_LOG_FILE') || (env('BREVO_API_KEY') && env('MAIL_FROM'))) {
        return;
    }
    error_log('[FinTrack] Email is not set up: add BREVO_API_KEY and MAIL_FROM, or MAIL_LOG_FILE=mail.log on a laptop (see backend/.env.example).');
    throw new ApiError(503, 'FinTrack can’t send emails right now, so this isn’t available. Please try again later.');
}

/** Sends one plain-text email. Returns false (and logs why) when it could not be sent. */
function send_mail(string $to, string $subject, string $text): bool
{
    $logFile = env('MAIL_LOG_FILE');
    if ($logFile) {
        // one line of JSON per email; a plain file name means the backend folder
        $path = basename($logFile) === $logFile ? dirname(__DIR__) . '/' . $logFile : $logFile;
        $line = json_encode(['to' => $to, 'subject' => $subject, 'text' => $text], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX) !== false;
    }

    $request = curl_init(env('BREVO_API_URL', 'https://api.brevo.com/v3/smtp/email'));
    curl_setopt_array($request, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'api-key: ' . env('BREVO_API_KEY')],
        CURLOPT_POSTFIELDS => json_encode([
            'sender' => ['name' => 'FinTrack', 'email' => env('MAIL_FROM')],
            'to' => [['email' => $to]],
            'subject' => $subject,
            'textContent' => $text,
            'htmlContent' => '<p>' . nl2br(htmlspecialchars($text)) . '</p>',
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ]);
    $answer = curl_exec($request);
    $status = (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    if ($answer === false || $status < 200 || $status >= 300) {
        error_log("[FinTrack] Brevo did not send an email (HTTP $status): " . ($answer === false ? curl_error($request) : $answer));
        return false;
    }
    return true;
}
