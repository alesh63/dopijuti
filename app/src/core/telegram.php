<?php
// Calls a Telegram Bot API method and returns its result, or null on failure
function telegram($method, $fields) {
    $ch = curl_init('https://api.telegram.org/bot' . config('bot_token') . "/$method");
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $fields,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60, // getUpdates long polling waits up to 30 s
    ]);
    $result = curl_exec($ch);
    $curl_error = curl_error($ch); // No curl_close(): deprecated in PHP 8.5, the handle closes itself

    $response = json_decode($result ?: '', true);
    if (!$response || !$response['ok']) {
        error_log("Telegram error ($method): " . ($response['description'] ?? $curl_error ?: $result));
        return null;
    }
    return $response['result'];
}

// Telegram's webhook secret only allows [A-Za-z0-9_-], so derive it from the token
// instead of keeping one more value in the .env file
function webhook_secret() {
    return substr(hash('sha256', 'dopijuti-webhook:' . config('bot_token')), 0, 64);
}
