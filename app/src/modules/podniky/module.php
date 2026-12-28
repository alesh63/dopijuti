<?php
// Podniky: the group's list of pubs, rated on the web by everyone (0-5 stars in a few
// categories). Svolat partu picks its places from this list and links events to them.
// Deleting only hides a pub (deleted_at), so old events keep pointing to it.

const PODNIKY_MAX_NAME        = 100; // Same as a poll option in Telegram
const PODNIKY_MAX_DESCRIPTION = 1000;
const PODNIKY_MAX_URL         = 300;

// Rating categories: code => [emoji, label]. New ones can be added any time,
// old ratings simply don't have them yet.
const PODNIKY_CATEGORIES = [
    'drinks'     => ['🍺', 'Pití'],
    'food'       => ['🍔', 'Jídlo'],
    'service'    => ['🙋', 'Obsluha'],
    'atmosphere' => ['🎶', 'Atmosféra'],
    'price'      => ['💰', 'Cena/výkon'],
];

// "4,3"
function podniky_number($value) {
    return number_format($value, 1, ',', '');
}

// "★★★★☆" for 4.3
function podniky_stars($value) {
    $full = (int)round($value);
    return str_repeat('★', $full) . str_repeat('☆', 5 - $full);
}

function podniky_get($id) {
    $stmt = db()->prepare('SELECT * FROM podniky_pubs WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Averages per pub: [pub id => ['overall', 'categories' => [code => avg], 'raters']].
// Overall is the average of the category averages, so a category everyone rated
// doesn't outweigh one only a few did.
function podniky_scores($pub_id = null) {
    $where = $pub_id ? 'WHERE pub_id = ?' : '';
    $params = $pub_id ? [$pub_id] : [];
    $scores = [];

    $stmt = db()->prepare("SELECT pub_id, category, AVG(stars) AS avg FROM podniky_ratings $where GROUP BY pub_id, category");
    $stmt->execute($params);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (isset(PODNIKY_CATEGORIES[$row['category']])) {
            $scores[$row['pub_id']]['categories'][$row['category']] = (float)$row['avg'];
        }
    }
    $stmt = db()->prepare("SELECT pub_id, COUNT(DISTINCT user_id) FROM podniky_ratings $where GROUP BY pub_id");
    $stmt->execute($params);
    foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $raters) {
        $categories = $scores[$id]['categories'] ?? [];
        $scores[$id] = [
            'overall'    => $categories ? array_sum($categories) / count($categories) : null,
            'categories' => $categories,
            'raters'     => (int)$raters,
        ];
    }
    return $scores;
}

// All pubs (not deleted) with their scores, best rated first
function podniky_all() {
    $pubs = db()->query('SELECT * FROM podniky_pubs WHERE deleted_at IS NULL ORDER BY name COLLATE NOCASE')->fetchAll(PDO::FETCH_ASSOC);
    $scores = podniky_scores();
    foreach ($pubs as &$pub) {
        $pub += $scores[$pub['id']] ?? ['overall' => null, 'categories' => [], 'raters' => 0];
    }
    unset($pub);
    usort($pubs, fn($a, $b) => [$b['overall'] !== null, $b['overall'], $b['raters']] <=> [$a['overall'] !== null, $a['overall'], $a['raters']]);
    return $pubs;
}

// Finds a pub by name, ignoring case and spaces around it
function podniky_find($name) {
    $wanted = text_lower(trim($name));
    foreach (db()->query('SELECT * FROM podniky_pubs WHERE deleted_at IS NULL')->fetchAll(PDO::FETCH_ASSOC) as $pub) {
        if (text_lower(trim($pub['name'])) === $wanted) {
            return $pub;
        }
    }
    return null;
}

// Returns the new pub's id; $fields may hold description, url, lat, lng
function podniky_create($name, $user_id, $fields = []) {
    db()->prepare('
        INSERT INTO podniky_pubs (name, description, url, lat, lng, created_by, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ')->execute([
        text_cut(trim($name), PODNIKY_MAX_NAME),
        $fields['description'] ?? null, $fields['url'] ?? null,
        $fields['lat'] ?? null, $fields['lng'] ?? null,
        $user_id, time(), time(),
    ]);
    $id = (int)db()->lastInsertId();
    data_changed();
    return $id;
}

// Location from "50.087, 14.421" or a pasted Google Maps link.
// Returns [lat, lng], [null, null] when empty, or false when it can't be read.
function podniky_parse_location($text) {
    $text = trim(urldecode($text));
    if ($text === '') {
        return [null, null];
    }
    // A pin in a Google Maps place link (!3d..!4d..) is more exact than the map's centre (@..,..)
    if (!preg_match('/!3d(-?\d+(?:\.\d+)?)!4d(-?\d+(?:\.\d+)?)/', $text, $m)
        && !preg_match('/(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)/', $text, $m)) {
        return false;
    }
    [$lat, $lng] = [(float)$m[1], (float)$m[2]];
    return abs($lat) <= 90 && abs($lng) <= 180 ? [$lat, $lng] : false;
}

function podniky_map_url($pub) {
    return 'https://www.google.com/maps/search/?api=1&query=' . urlencode("$pub[lat],$pub[lng]");
}

// How many events the group had at each pub, if Svolat partu is installed
function podniky_visits() {
    return function_exists('hospoda_pub_visits') ? hospoda_pub_visits() : [];
}

function podniky_json($data) {
    header('Content-Type: application/json');
    echo json_encode($data);
}

// --- PAGES ---

function podniky_page($user, $subpath) {
    $parts = explode('/', $subpath);
    if ($subpath === '') {
        podniky_list_page($user);
        return;
    }
    if ($subpath === 'new') {
        podniky_form_page($user, null);
        return;
    }
    $pub = ctype_digit($parts[0]) ? podniky_get((int)$parts[0]) : null;
    if ($pub && $pub['deleted_at'] === null && count($parts) === 1) {
        podniky_detail_page($user, $pub);
    } elseif ($pub && $pub['deleted_at'] === null && $parts[1] === 'edit' && count($parts) === 2) {
        podniky_form_page($user, $pub);
    } else {
        not_found_page($user);
    }
}

function podniky_list_page($user) {
    $pubs = podniky_all();
    $visits = podniky_visits();

    page_start('Podniky', $user);
    ?>
        <h2>🏆 Naše podniky</h2>
        <a class="btn" href="<?= VIP_BASE ?>/podniky/new">+ Přidat podnik</a>

        <?php if (!$pubs): ?>
        <div class="card center muted">Zatím tu nic není. Přidej první podnik! 🍺</div>
        <?php endif; ?>

        <?php foreach ($pubs as $i => $pub): ?>
        <a class="card" href="<?= VIP_BASE ?>/podniky/<?= $pub['id'] ?>">
            <div class="row">
                <b><?= $pub['overall'] !== null && $i < 3 ? ['🥇', '🥈', '🥉'][$i] . ' ' : '' ?><?= htmlspecialchars($pub['name']) ?></b>
                <?php if ($pub['overall'] !== null): ?>
                <span class="chip gold">★ <?= podniky_number($pub['overall']) ?></span>
                <?php endif; ?>
            </div>
            <div class="muted small" style="margin-top: 6px;">
                <?php if ($pub['overall'] !== null): ?>
                <?= podniky_stars($pub['overall']) ?> · <?= $pub['raters'] ?>× hodnoceno
                <?php else: ?>
                Zatím bez hodnocení
                <?php endif; ?>
                <?= !empty($visits[$pub['id']]) ? ' · 🍻 ' . $visits[$pub['id']] . '× akce' : '' ?>
            </div>
            <?php if ($pub['categories']): ?>
            <div class="small" style="margin-top: 6px;">
                <?php foreach (PODNIKY_CATEGORIES as $code => [$emoji]): ?>
                    <?php if (isset($pub['categories'][$code])): ?><span class="chip"><?= $emoji ?> <?= podniky_number($pub['categories'][$code]) ?></span><?php endif; ?>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </a>
        <?php endforeach; ?>
    <?php
    page_end($user);
}

function podniky_detail_page($user, $pub) {
    $pdo = db();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        podniky_rate($user, $pub);
        return;
    }

    $score = podniky_scores($pub['id'])[$pub['id']] ?? ['overall' => null, 'categories' => [], 'raters' => 0];
    $visits = podniky_visits()[$pub['id']] ?? 0;

    $stmt = $pdo->prepare('SELECT category, stars FROM podniky_ratings WHERE pub_id = ? AND user_id = ?');
    $stmt->execute([$pub['id'], $user['id']]);
    $mine = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    // Everyone's ratings, one row per person
    $stmt = $pdo->prepare('
        SELECT r.user_id, r.category, r.stars, u.name, u.photo_url FROM podniky_ratings r
        JOIN users u ON u.id = r.user_id WHERE r.pub_id = ? ORDER BY r.updated_at DESC
    ');
    $stmt->execute([$pub['id']]);
    $people = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $people[$row['user_id']] ??= ['name' => $row['name'], 'photo_url' => $row['photo_url'], 'stars' => []];
        $people[$row['user_id']]['stars'][$row['category']] = (int)$row['stars'];
    }

    page_start($pub['name'], $user);
    ?>
        <style>
            .overall { text-align: center; margin: 5px 0 15px; }
            .overall .big { font-size: 34px; font-weight: bold; color: var(--gold); }
            .overall .stars { font-size: 22px; color: var(--gold); letter-spacing: 2px; }
            .rate-row { display: flex; align-items: center; justify-content: space-between; gap: 6px; padding: 6px 0; }
            .rate-row + .rate-row { border-top: 1px solid var(--line); }
            .rate-buttons { display: flex; align-items: center; gap: 2px; }
            .rate-buttons button {
                width: auto; margin: 0; padding: 2px 3px; background: none;
                font-size: 28px; line-height: 1; color: #555; border-radius: 6px;
            }
            .rate-buttons button.on { color: var(--gold); }
            .rate-buttons button.zero { font-size: 13px; padding: 4px 8px; margin-right: 4px; border: 1px solid var(--line); }
            .rate-buttons button.zero.on { color: var(--red); border-color: var(--red); }
            .person { display: flex; gap: 12px; align-items: center; }
            .person .avatar { width: 40px; height: 40px; font-size: 18px; }
        </style>

        <h2><?= htmlspecialchars($pub['name']) ?></h2>
        <div class="overall">
            <div class="stars" id="overall-stars"><?= $score['overall'] !== null ? podniky_stars($score['overall']) : '☆☆☆☆☆' ?></div>
            <div class="big" id="overall-value"><?= $score['overall'] !== null ? podniky_number($score['overall']) : '–' ?></div>
            <div class="muted small">
                <span id="raters"><?= $score['raters'] ?></span>× hodnoceno<?= $visits ? " · 🍻 {$visits}× akce" : '' ?>
            </div>
        </div>

        <?php if ($pub['description'] || $pub['url'] || $pub['lat'] !== null): ?>
        <div class="card">
            <?php if ($pub['description']): ?><p style="margin-top: 0; white-space: pre-line;"><?= htmlspecialchars($pub['description']) ?></p><?php endif; ?>
            <?php if ($pub['url']): ?><a href="<?= htmlspecialchars($pub['url']) ?>" target="_blank" rel="noopener">🌐 Web podniku</a><?php endif; ?>
            <?php if ($pub['url'] && $pub['lat'] !== null): ?> · <?php endif; ?>
            <?php if ($pub['lat'] !== null): ?><a href="<?= htmlspecialchars(podniky_map_url($pub)) ?>" target="_blank" rel="noopener">🗺 Mapa</a><?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="section-title">Parta hodnotí</div>
        <div class="stats">
            <?php foreach (PODNIKY_CATEGORIES as $code => [$emoji, $label]): ?>
            <div class="stat">
                <div class="icon"><?= $emoji ?></div>
                <div class="value" data-avg="<?= $code ?>"><?= isset($score['categories'][$code]) ? podniky_number($score['categories'][$code]) : '–' ?></div>
                <div class="label"><?= $label ?></div>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="section-title">Tvoje hodnocení</div>
        <div class="card">
            <?php foreach (PODNIKY_CATEGORIES as $code => [$emoji, $label]): ?>
            <div class="rate-row" data-cat="<?= $code ?>" data-value="<?= $mine[$code] ?? '' ?>">
                <span><?= $emoji ?> <?= $label ?></span>
                <span class="rate-buttons">
                    <button type="button" class="zero" data-v="0" aria-label="0 hvězd">0</button>
                    <?php for ($i = 1; $i <= 5; $i++): ?><button type="button" data-v="<?= $i ?>" aria-label="<?= $i ?> z 5">★</button><?php endfor; ?>
                </span>
            </div>
            <?php endforeach; ?>
            <div class="muted small" style="margin-top: 8px;">Klepnutím uložíš. Klepnutí na stejnou hodnotu hodnocení smaže.</div>
            <div id="status"></div>
        </div>

        <?php if ($people): ?>
        <div class="section-title">Hodnocení jednotlivě</div>
        <?php foreach ($people as $person): ?>
        <div class="card person">
            <?= avatar($person) ?>
            <div style="flex: 1;">
                <div class="row">
                    <b><?= htmlspecialchars($person['name']) ?></b>
                    <span class="chip gold">★ <?= podniky_number(array_sum($person['stars']) / count($person['stars'])) ?></span>
                </div>
                <div class="small muted" style="margin-top: 4px;">
                    <?php foreach (PODNIKY_CATEGORIES as $code => [$emoji]): ?>
                        <?php if (isset($person['stars'][$code])): ?><?= $emoji ?> <?= $person['stars'][$code] ?> &nbsp;<?php endif; ?>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>

        <a class="btn" href="<?= VIP_BASE ?>/podniky/<?= $pub['id'] ?>/edit">✏️ Upravit podnik</a>
        <a class="btn" href="<?= VIP_BASE ?>/podniky">← Všechny podniky</a>

    <script nonce="<?= csp_nonce() ?>">
        const status = document.getElementById('status');

        function paint(row, value) {
            row.dataset.value = value === null ? '' : value;
            row.querySelectorAll('button').forEach(b => {
                const v = +b.dataset.v;
                b.classList.toggle('on', value !== null && (v === 0 ? value === 0 : v <= value));
            });
        }

        document.querySelectorAll('.rate-row').forEach(row => {
            paint(row, row.dataset.value === '' ? null : +row.dataset.value);
            row.addEventListener('click', (e) => {
                const b = e.target.closest('button');
                if (!b) return;
                const current = row.dataset.value === '' ? null : +row.dataset.value;
                const value = current === +b.dataset.v ? null : +b.dataset.v; // Same value again clears it
                paint(row, value);

                const form = new FormData();
                form.append('category', row.dataset.cat);
                form.append('stars', value === null ? '' : value);
                status.textContent = "Ukládám...";
                status.style.color = "";
                fetch('', { method: 'POST', body: form })
                .then(response => response.json())
                .then(data => {
                    if (!data.success) {
                        status.textContent = "❌ " + data.message;
                        status.style.color = "red";
                        paint(row, current);
                        return;
                    }
                    status.textContent = "✅ Uloženo";
                    status.style.color = "green";
                    vipLive.sync();
                    document.getElementById('overall-value').textContent = data.overall;
                    document.getElementById('overall-stars').textContent = data.stars;
                    document.getElementById('raters').textContent = data.raters;
                    document.querySelectorAll('[data-avg]').forEach(el => el.textContent = data.categories[el.dataset.avg] || '–');
                })
                .catch(() => {
                    status.textContent = "❌ Chyba sítě.";
                    paint(row, current);
                });
            });
        });
    </script>
    <?php
    page_end($user);
}

// POST from a star: saves or clears one category and answers the new averages
function podniky_rate($user, $pub) {
    $category = $_POST['category'] ?? '';
    $stars = $_POST['stars'] ?? '';
    if (!is_string($category) || !isset(PODNIKY_CATEGORIES[$category]) || !is_string($stars)
        || ($stars !== '' && !preg_match('/^[0-5]$/', $stars))) {
        podniky_json(['success' => false, 'message' => 'Neplatné hodnocení.']);
        return;
    }
    if ($stars === '') {
        db()->prepare('DELETE FROM podniky_ratings WHERE pub_id = ? AND user_id = ? AND category = ?')
            ->execute([$pub['id'], $user['id'], $category]);
    } else {
        db()->prepare('
            INSERT INTO podniky_ratings (pub_id, user_id, category, stars, updated_at) VALUES (?, ?, ?, ?, ?)
            ON CONFLICT(pub_id, user_id, category) DO UPDATE SET stars = excluded.stars, updated_at = excluded.updated_at
        ')->execute([$pub['id'], $user['id'], $category, (int)$stars, time()]);
    }
    data_changed();

    $score = podniky_scores($pub['id'])[$pub['id']] ?? ['overall' => null, 'categories' => [], 'raters' => 0];
    podniky_json([
        'success'    => true,
        'overall'    => $score['overall'] !== null ? podniky_number($score['overall']) : '–',
        'stars'      => $score['overall'] !== null ? podniky_stars($score['overall']) : '☆☆☆☆☆',
        'raters'     => $score['raters'],
        'categories' => array_map('podniky_number', $score['categories']),
    ]);
}

// Add (/vip/podniky/new) or edit (/vip/podniky/<id>/edit); any member may edit,
// only the one who added it may delete
function podniky_form_page($user, $pub) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        podniky_save($user, $pub);
        return;
    }
    $location = $pub && $pub['lat'] !== null ? "$pub[lat], $pub[lng]" : '';

    page_start($pub ? 'Upravit podnik' : 'Nový podnik', $user);
    ?>
        <h2><?= $pub ? '✏️ Upravit podnik' : '➕ Nový podnik' ?></h2>

        <input type="text" id="name" maxlength="<?= PODNIKY_MAX_NAME ?>" placeholder="Název podniku" value="<?= htmlspecialchars($pub['name'] ?? '') ?>">
        <textarea id="description" maxlength="<?= PODNIKY_MAX_DESCRIPTION ?>" placeholder="Popis (nepovinné): co tam mají dobrého, kdy je otevřeno…"><?= htmlspecialchars($pub['description'] ?? '') ?></textarea>
        <input type="url" id="url" maxlength="<?= PODNIKY_MAX_URL ?>" placeholder="Web podniku (nepovinné)" value="<?= htmlspecialchars($pub['url'] ?? '') ?>">

        <label class="field" for="location">Poloha (nepovinné): GPS nebo odkaz z Google Map</label>
        <input type="text" id="location" placeholder="50.0875, 14.4213" value="<?= htmlspecialchars($location) ?>">
        <button type="button" class="secondary" id="here">📍 Jsem tady, použij moji polohu</button>

        <button id="btn">💾 ULOŽIT</button>
        <?php if ($pub && $pub['created_by'] == $user['id']): ?>
        <button type="button" class="danger" id="delete">🗑 Smazat podnik</button>
        <?php endif; ?>
        <div id="status"></div>

    <script nonce="<?= csp_nonce() ?>">
        const btn = document.getElementById('btn');
        const status = document.getElementById('status');
        const location_ = document.getElementById('location');

        document.getElementById('here').addEventListener('click', () => {
            status.textContent = "Zjišťuji GPS...";
            navigator.geolocation.getCurrentPosition(
                (p) => { location_.value = p.coords.latitude.toFixed(6) + ", " + p.coords.longitude.toFixed(6); status.textContent = ""; },
                () => { status.textContent = "GPS nedostupná."; },
                { timeout: 15000, maximumAge: 60000 }
            );
        });

        function send(form) {
            btn.disabled = true;
            status.textContent = "Ukládám...";
            status.style.color = "";
            fetch('', { method: 'POST', body: form })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    location.href = data.redirect;
                } else {
                    status.textContent = "❌ " + data.message;
                    status.style.color = "red";
                    btn.disabled = false;
                }
            })
            .catch(() => {
                status.textContent = "❌ Chyba sítě.";
                btn.disabled = false;
            });
        }

        btn.addEventListener('click', () => {
            const form = new FormData();
            ['name', 'description', 'url'].forEach(f => form.append(f, document.getElementById(f).value));
            form.append('location', location_.value);
            send(form);
        });

        const del = document.getElementById('delete');
        if (del) del.addEventListener('click', () => {
            if (!confirm("Opravdu smazat tenhle podnik i s hodnocením?")) return;
            const form = new FormData();
            form.append('action', 'delete');
            send(form);
        });
    </script>
    <?php
    page_end($user, 'notice');
}

function podniky_save($user, $pub) {
    $fail = fn($message) => podniky_json(['success' => false, 'message' => $message]);

    if (($_POST['action'] ?? '') === 'delete') {
        if (!$pub || $pub['created_by'] != $user['id']) {
            $fail('Smazat ho může jen ten, kdo ho přidal.');
            return;
        }
        db()->prepare('UPDATE podniky_pubs SET deleted_at = ? WHERE id = ?')->execute([time(), $pub['id']]);
        data_changed();
        podniky_json(['success' => true, 'redirect' => VIP_BASE . '/podniky']);
        return;
    }

    $field = fn($name) => is_string($_POST[$name] ?? null) ? trim($_POST[$name]) : '';
    $name = text_cut($field('name'), PODNIKY_MAX_NAME);
    $description = text_cut($field('description'), PODNIKY_MAX_DESCRIPTION);
    $url = text_cut($field('url'), PODNIKY_MAX_URL);
    $location = podniky_parse_location($field('location'));

    if ($name === '') {
        $fail('Napiš název podniku.');
        return;
    }
    $existing = podniky_find($name);
    if ($existing && (!$pub || $existing['id'] != $pub['id'])) {
        $fail('Tenhle podnik už v seznamu je.');
        return;
    }
    if ($url !== '' && !preg_match('~^https?://~i', $url)) {
        $url = "https://$url"; // People type "www.ufleku.cz"
    }
    if ($url !== '' && !filter_var($url, FILTER_VALIDATE_URL)) {
        $fail('Tohle nevypadá jako webová adresa.');
        return;
    }
    if ($location === false) {
        $fail('Polohu nerozumím. Napiš např. 50.0875, 14.4213 nebo vlož odkaz z Google Map.');
        return;
    }

    $fields = [
        'description' => $description === '' ? null : $description,
        'url'         => $url === '' ? null : $url,
        'lat'         => $location[0],
        'lng'         => $location[1],
    ];
    if ($pub) {
        db()->prepare('UPDATE podniky_pubs SET name = ?, description = ?, url = ?, lat = ?, lng = ?, updated_at = ? WHERE id = ?')
            ->execute([$name, $fields['description'], $fields['url'], $fields['lat'], $fields['lng'], time(), $pub['id']]);
        data_changed();
        $id = $pub['id'];
    } else {
        $id = podniky_create($name, $user['id'], $fields);
    }
    podniky_json(['success' => true, 'redirect' => VIP_BASE . "/podniky/$id"]);
}

// Profile: what I rated and added
function podniky_profile($user_id) {
    $stmt = db()->prepare('
        SELECT p.name, AVG(r.stars) AS avg FROM podniky_ratings r JOIN podniky_pubs p ON p.id = r.pub_id
        WHERE r.user_id = ? AND p.deleted_at IS NULL GROUP BY r.pub_id ORDER BY avg DESC
    ');
    $stmt->execute([$user_id]);
    $rated = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt = db()->prepare('SELECT COUNT(*) FROM podniky_pubs WHERE created_by = ? AND deleted_at IS NULL');
    $stmt->execute([$user_id]);
    $added = (int)$stmt->fetchColumn();

    if (!$rated && !$added) {
        return [];
    }
    return [
        ['icon' => '⭐', 'label' => 'Ohodnocené podniky', 'value' => count($rated)],
        ['icon' => '➕', 'label' => 'Přidané podniky', 'value' => $added],
        ['icon' => '❤️', 'label' => 'Tvoje jednička', 'value' => $rated ? $rated[0]['name'] : '–',
         'hint' => $rated ? '★ ' . podniky_number($rated[0]['avg']) : null],
    ];
}

return [
    'title'       => 'Podniky',
    'icon'        => '🏆',
    'description' => 'Hodnocení hospod',
    'order'       => 20,
    'page'        => 'podniky_page',
    'profile'     => 'podniky_profile',
    'migrations'  => [
        1 => '
            CREATE TABLE podniky_pubs (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                name        TEXT NOT NULL,
                description TEXT,
                url         TEXT,
                lat         REAL,
                lng         REAL,
                created_by  INTEGER NOT NULL REFERENCES users(id),
                created_at  INTEGER NOT NULL,
                updated_at  INTEGER NOT NULL,
                deleted_at  INTEGER              -- Hidden, but old events still point here
            );
            CREATE TABLE podniky_ratings (
                pub_id     INTEGER NOT NULL REFERENCES podniky_pubs(id),
                user_id    INTEGER NOT NULL REFERENCES users(id),
                category   TEXT NOT NULL,        -- A key of PODNIKY_CATEGORIES
                stars      INTEGER NOT NULL CHECK (stars BETWEEN 0 AND 5),
                updated_at INTEGER NOT NULL,
                PRIMARY KEY (pub_id, user_id, category)
            );
        ',
    ],
];
