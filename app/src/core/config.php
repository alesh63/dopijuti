<?php
// ==========================================
// CONFIGURATION (secrets come from the .env file)
// ==========================================
const VIP_BASE = '/vip'; // URL where the VIP part lives

date_default_timezone_set('Europe/Prague');

function config($key) {
    static $config = null;
    $config ??= [
        'bot_token' => getenv('TELEGRAM_BOT_TOKEN'), // Bot Token from BotFather
        // The VIP group: only its members get in, events and polls go there.
        // (Public alerts go to TELEGRAM_CHAT_ID, see html/index.php.) Without VIP_CHAT_ID,
        // both use the same group, which is handy for a single test group.
        'chat_id'   => getenv('VIP_CHAT_ID') ?: getenv('TELEGRAM_CHAT_ID'),
        'dev_login' => getenv('VIP_DEV_LOGIN') === '1', // Test login for local testing, never in production .env
        'backup_key' => getenv('BACKUP_KEY') ?: '', // Lets the backup server download the database
        'db_file'   => __DIR__ . '/../../data/dopijuti.sqlite',
    ];
    return $config[$key];
}
