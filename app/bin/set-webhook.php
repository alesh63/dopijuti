<?php
// Tells Telegram where to send updates (button clicks, /commands):
//   docker exec dopijuti php /var/www/bin/set-webhook.php https://dopijuti.cz/vip/telegram
require __DIR__ . '/../src/core/bootstrap.php';

$url = $argv[1] ?? '';
if (!preg_match('~^https://~', $url)) {
    exit("Usage: php set-webhook.php https://dopijuti.cz/vip/telegram\n");
}

$ok = telegram('setWebhook', [
    'url'             => $url,
    'secret_token'    => webhook_secret(),
    'allowed_updates' => json_encode(['message', 'callback_query', 'poll_answer']),
]);
echo $ok ? "Webhook set to $url\n" : "Failed, see the error above\n";
