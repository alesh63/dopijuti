<?php
// Login for VIP: the Telegram Login Widget proves who someone is, and only
// members of the group get in. After that a signed cookie keeps them logged in.
const LOGIN_COOKIE   = 'vip_login';
const LOGIN_LIFETIME = 90 * 24 * 3600; // Stay logged in for 90 days
const LOGIN_MAX_AGE  = 10 * 60;        // Widget data older than this is not accepted
const MEMBER_CHECK   = 10 * 60;        // How often open pages verify the group membership
const MEMBER_GRACE   = 24 * 3600;      // Pages stay readable this long when Telegram is down

// Checks the data the login widget sends: the hash must be signed with our bot token.
// See https://core.telegram.org/widgets/login#checking-authorization
function verify_login_widget($data) {
    $hash = $data['hash'] ?? '';
    unset($data['hash']);
    if (!is_string($hash) || !isset($data['id'], $data['auth_date'])) {
        return null;
    }
    foreach ($data as $value) {
        if (!is_string($value)) {
            return null;
        }
    }
    ksort($data);
    $check_string = implode("\n", array_map(fn($k, $v) => "$k=$v", array_keys($data), $data));
    $expected = hash_hmac('sha256', $check_string, hash('sha256', config('bot_token'), true));

    $age = time() - (int)$data['auth_date'];
    if (!hash_equals($expected, $hash) || $age > LOGIN_MAX_AGE || $age < -60) {
        return null;
    }
    return $data;
}

// Every login link works only once, so one found in a log or history is useless.
// Returns false if it was used before.
function use_login_once($hash) {
    db()->prepare('DELETE FROM used_logins WHERE expires_at < ?')->execute([time()]);
    $stmt = db()->prepare('INSERT OR IGNORE INTO used_logins (hash, expires_at) VALUES (?, ?)');
    $stmt->execute([$hash, time() + LOGIN_MAX_AGE + 120]);
    return $stmt->rowCount() === 1;
}

// Asks Telegram whether the user is in the group right now, so people who
// leave or get kicked lose access too
function is_group_member($user_id) {
    return group_membership($user_id) === true;
}

// true / false, or null when Telegram gave no answer
function group_membership($user_id) {
    $member = telegram('getChatMember', ['chat_id' => config('chat_id'), 'user_id' => $user_id], 8);
    if (!isset($member['status'])) {
        return null;
    }
    return in_array($member['status'], ['creator', 'administrator', 'member'], true)
        || ($member['status'] === 'restricted' && !empty($member['is_member']));
}

// Just looking at pages: ask Telegram only once per MEMBER_CHECK, to keep them fast.
// If Telegram is down, whoever was confirmed in the last day may still read.
function may_view_vip($user) {
    if ($user['id'] < 0) {
        return dev_login_allowed();
    }
    $now = time();
    if ($now < $user['member_check_at']) {
        return $now - $user['member_ok_at'] < MEMBER_GRACE;
    }
    $member = group_membership($user['id']);
    $ok_at = match ($member) {
        true  => $now,
        false => 0,
        null  => $user['member_ok_at'],
    };
    // People who are out are asked about every time, so coming back works at once
    $next = match ($member) {
        true  => $now + MEMBER_CHECK,
        false => 0,
        null  => $now + 60,
    };
    db()->prepare('UPDATE users SET member_ok_at = ?, member_check_at = ? WHERE id = ?')->execute([$ok_at, $next, $user['id']]);
    return $now - $ok_at < MEMBER_GRACE;
}

// Local testing without the widget (it only works on the domain set in BotFather).
// Needs VIP_DEV_LOGIN=1 and a direct request: everything through the Cloudflare
// tunnel carries these headers, so the public site never offers it.
function dev_login_allowed() {
    return config('dev_login')
        && empty($_SERVER['HTTP_CF_CONNECTING_IP'])
        && empty($_SERVER['HTTP_X_FORWARDED_FOR']);
}

// Test users get negative ids, which no real Telegram user has
function dev_user_id($name) {
    return -(crc32(text_lower($name)) % 1000000000 + 1);
}

// May this user still use VIP? Checked on every change (POST), not just at login.
// Test users skip the group check, there is no such account.
function may_use_vip($user_id) {
    return $user_id < 0 ? dev_login_allowed() : is_group_member($user_id);
}

function login_signature($payload) {
    return hash_hmac('sha256', $payload, 'dopijuti-login:' . config('bot_token'));
}

function set_login_cookie($user_id) {
    $expires = time() + LOGIN_LIFETIME;
    $payload = "$user_id.$expires";
    setcookie(LOGIN_COOKIE, $payload . '.' . login_signature($payload), [
        'expires'  => $expires,
        'path'     => VIP_BASE,
        // Behind the Cloudflare tunnel PHP itself only sees plain http
        'secure'   => ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https',
        'httponly' => true,
        'samesite' => 'Lax', // Other sites can't submit forms in your name
    ]);
}

function clear_login_cookie() {
    setcookie(LOGIN_COOKIE, '', ['expires' => 1, 'path' => VIP_BASE]);
}

// Returns the logged in user as ['id', 'name', 'username', 'photo_url'], or null
function current_user() {
    $parts = explode('.', is_string($_COOKIE[LOGIN_COOKIE] ?? null) ? $_COOKIE[LOGIN_COOKIE] : '');
    if (count($parts) !== 3) {
        return null;
    }
    [$user_id, $expires, $signature] = $parts;
    if (!hash_equals(login_signature("$user_id.$expires"), $signature) || (int)$expires < time()) {
        return null;
    }
    if ((int)$user_id < 0 && !dev_login_allowed()) {
        return null; // A test login must not work on the public site
    }
    $stmt = db()->prepare('SELECT id, name, username, photo_url, member_ok_at, member_check_at FROM users WHERE id = ?');
    $stmt->execute([(int)$user_id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}
