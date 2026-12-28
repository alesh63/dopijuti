<?php
// Every request under /vip ends up here (FallbackResource in apache.conf):
//   /vip/               menu          /vip/login, /vip/logout
//   /vip/<module>/...   module page   /vip/telegram   webhook for the bot
//   /vip/backup         database copy for the backup server
//   /vip/version        change counter for refreshing open pages
require __DIR__ . '/../../src/core/bootstrap.php';

$path = trim(substr((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), strlen(VIP_BASE)), '/');
[$page, $subpath] = array_pad(explode('/', $path, 2), 2, '');

// --- TELEGRAM WEBHOOK (registered by bin/set-webhook.php) ---
if ($page === 'telegram') {
    // Only Telegram knows the secret, so nobody else can fake button clicks
    if (!hash_equals(webhook_secret(), $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '')) {
        http_response_code(403);
        exit;
    }
    $update = json_decode(file_get_contents('php://input'), true);
    if (is_array($update)) {
        try {
            handle_update($update);
        } catch (Throwable $e) {
            // Still answer 200, otherwise Telegram keeps resending the broken update
            error_log("Update failed: $e");
        }
    }
    exit;
}

// --- CHANGE COUNTER: open pages ask every few seconds whether to refresh ---
// Only a number, nothing private, so it skips the login check to stay cheap
if ($page === 'version') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['version' => data_version()]);
    exit;
}

// --- BACKUP: a copy of the database for whoever knows BACKUP_KEY from .env ---
if ($page === 'backup') {
    header('Cache-Control: no-store');
    $key = config('backup_key');
    // Without a long enough key the backup is turned off
    if (strlen($key) < 32 || !hash_equals($key, $_SERVER['HTTP_X_BACKUP_KEY'] ?? '')) {
        http_response_code(404);
        exit;
    }
    send_database_copy();
    exit;
}

// --- FORMS: only from our own pages, never from another site or subdomain ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !is_same_origin()) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Požadavek nepřišel z téhle stránky, obnov ji.']);
    exit;
}

// --- LOGIN: the Telegram Login Widget comes back here with signed data in the URL ---
if ($page === 'login') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && dev_login_allowed()) {
        // Test login form, only offered when testing locally
        $name = text_cut(trim(is_string($_POST['dev_name'] ?? null) ? $_POST['dev_name'] : ''), 50) ?: 'Tester';
        $user = ['id' => dev_user_id($name), 'first_name' => $name];
    } else {
        $user = verify_login_widget($_GET);
        $error = !$user ? 'login' : (!is_group_member($user['id']) ? 'member' : null);
        if (!$error && !use_login_once($_GET['hash'])) {
            // Going back in the browser repeats the link: fine for whoever is logged in already
            $error = (current_user()['id'] ?? null) === (int)$user['id'] ? null : 'login';
            if (!$error) {
                header('Location: ' . VIP_BASE . '/');
                exit;
            }
        }
        if ($error) {
            header('Location: ' . VIP_BASE . "/?error=$error");
            exit;
        }
    }
    remember_user($user);
    set_login_cookie($user['id']);
    header('Location: ' . VIP_BASE . '/');
    exit;
}

if ($page === 'logout') {
    // A link on another site must not log people out
    if (in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'none', ['same-origin', 'none'], true)) {
        clear_login_cookie();
    }
    header('Location: ' . VIP_BASE . '/');
    exit;
}

// --- EVERYTHING ELSE NEEDS A LOGGED IN MEMBER ---
$user = current_user();
$blocked = $user && $_SERVER['REQUEST_METHOD'] !== 'POST' && !may_view_vip($user);
if (!$user || $blocked) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Nejsi přihlášený, obnov stránku.']);
        exit;
    }
    $error = $blocked ? 'member' : ($_GET['error'] ?? null);
    login_page(match ($error) {
        'login'  => 'Přihlášení se nepovedlo, zkus to znovu.',
        'member' => 'Tenhle Telegram účet není ve skupině, sem nemůžeš 🙅',
        default  => null,
    });
    exit;
}

// Changes are checked against the group every time, so people who left can't make any
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !may_use_vip($user['id'])) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Už nejsi ve skupině 🙅']);
    exit;
}

if ($page === '') {
    menu_page($user);
} elseif (isset(modules()[$page]['page'])) {
    modules()[$page]['page']($user, $subpath);
} else {
    not_found_page($user);
}
