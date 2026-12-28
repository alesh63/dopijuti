<?php
// Schema changes of the core, applied in order. Modules keep their own list in
// module.php. Never edit an existing step, only add new ones.
const CORE_MIGRATIONS = [
    1 => '
        CREATE TABLE users (
            id         INTEGER PRIMARY KEY, -- Telegram user id (test users are negative)
            name       TEXT NOT NULL,
            username   TEXT,
            updated_at INTEGER NOT NULL
        );
    ',
    // Profile photo from the login widget, for avatars
    2 => 'ALTER TABLE users ADD COLUMN photo_url TEXT;',
    // One counter for "something changed", which open pages check to refresh themselves
    3 => '
        CREATE TABLE changes (id INTEGER PRIMARY KEY CHECK (id = 1), version INTEGER NOT NULL);
        INSERT INTO changes (id, version) VALUES (1, 0);
    ',
    // When the group membership was last confirmed and when to ask Telegram again (auth.php),
    // and login links that were already used. Everyone known so far starts as confirmed now.
    4 => "
        ALTER TABLE users ADD COLUMN member_ok_at INTEGER NOT NULL DEFAULT 0;
        ALTER TABLE users ADD COLUMN member_check_at INTEGER NOT NULL DEFAULT 0;
        UPDATE users SET member_ok_at = CAST(strftime('%s', 'now') AS INTEGER);
        CREATE TABLE used_logins (hash TEXT PRIMARY KEY, expires_at INTEGER NOT NULL);
    ",
];

function db() {
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $pdo = new PDO('sqlite:' . config('db_file'), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    // Two people clicking at once must wait, not fail. (No WAL mode: its shared memory
    // is unreliable on bind-mounted folders such as Docker Desktop's Windows mounts.)
    $pdo->exec('PRAGMA busy_timeout = 5000');

    // Remembers how far each part (core or module) got with its migrations
    $pdo->exec('CREATE TABLE IF NOT EXISTS migrations (name TEXT PRIMARY KEY, version INTEGER NOT NULL)');
    run_migrations($pdo, 'core', CORE_MIGRATIONS);
    foreach (modules() as $id => $module) {
        run_migrations($pdo, $id, $module['migrations'] ?? []);
    }
    return $pdo;
}

function run_migrations($pdo, $name, $steps) {
    $stmt = $pdo->prepare('SELECT version FROM migrations WHERE name = ?');
    $stmt->execute([$name]);
    $version = (int)$stmt->fetchColumn();

    foreach ($steps as $step => $sql) {
        if ($step > $version) {
            $pdo->beginTransaction();
            $pdo->exec($sql);
            $pdo->prepare('INSERT INTO migrations (name, version) VALUES (?, ?) ON CONFLICT(name) DO UPDATE SET version = excluded.version')
                ->execute([$name, $step]);
            $pdo->commit();
        }
    }
}

// Call after saving anything other people's open pages show, so they refresh
// (see the live script in layout.php)
function data_changed() {
    db()->exec('UPDATE changes SET version = version + 1');
}

function data_version() {
    return (int)db()->query('SELECT version FROM changes')->fetchColumn();
}

// Sends the whole database as a file. VACUUM INTO makes a consistent copy even
// while someone is saving.
function send_database_copy() {
    $copy = sys_get_temp_dir() . '/backup-' . bin2hex(random_bytes(8)) . '.sqlite';
    try {
        db()->exec('VACUUM INTO ' . db()->quote($copy));
        header('Content-Type: application/vnd.sqlite3');
        header('Content-Length: ' . filesize($copy));
        readfile($copy);
    } finally {
        if (is_file($copy)) {
            unlink($copy);
        }
    }
}

// Keeps names fresh, since people rename themselves in Telegram.
// $from is a Telegram user: from a message, a button click or the login widget.
// Only the login widget sends a photo, so the others keep the one we have.
function remember_user($from) {
    $name = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? ''));
    $photo = $from['photo_url'] ?? null;
    if (!is_string($photo) || !str_starts_with($photo, 'https://')) {
        $photo = null;
    }
    db()->prepare('
        INSERT INTO users (id, name, username, photo_url, updated_at) VALUES (?, ?, ?, ?, ?)
        ON CONFLICT(id) DO UPDATE SET name = excluded.name, username = excluded.username,
            photo_url = COALESCE(excluded.photo_url, users.photo_url), updated_at = excluded.updated_at
    ')->execute([$from['id'], $name ?: '???', $from['username'] ?? null, $photo, time()]);
}
