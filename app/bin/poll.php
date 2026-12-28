<?php
// Testing without a public URL: asks Telegram for updates instead of receiving the webhook.
//   docker exec -it -u www-data dopijuti php /var/www/bin/poll.php
// (as www-data, so the database file stays writable for the web too)
// Telegram refuses this while a webhook is set, so it removes the webhook first;
// run set-webhook.php again afterwards.
require __DIR__ . '/../src/core/bootstrap.php';

telegram('deleteWebhook', []);
echo "Listening for updates, Ctrl+C to stop...\n";

$offset = 0;
while (true) {
    $updates = telegram('getUpdates', [
        'offset'          => $offset,
        'timeout'         => 30,
        'allowed_updates' => json_encode(['message', 'callback_query', 'poll_answer']),
    ], 60);
    if ($updates === null) {
        sleep(5);
        continue;
    }
    foreach ($updates as $update) {
        $offset = $update['update_id'] + 1;
        echo json_encode($update, JSON_UNESCAPED_UNICODE) . "\n";
        try {
            handle_update($update);
        } catch (Throwable $e) {
            echo "Update failed: $e\n";
        }
    }
}
