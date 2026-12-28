<?php
// Svolat partu: a call to the pub, posted to the group with answer buttons.
// Created from the web form (/vip/hospoda) or with /hospoda U Fleků 19:00 in the group.
// Instead of one place the form can start a Telegram poll; the place stays empty
// until the creator ends the poll and the winner becomes the place.
// Places can be linked to the Podniky module's pubs (pub_id), which adds their
// location, web and rating. The creator can cancel an event from the home screen.

const HOSPODA_MAX_PLACE   = 100; // Max characters for the venue (also Telegram's limit for a poll option)
const HOSPODA_MAX_NOTE    = 300; // Max characters for the note
const HOSPODA_MAX_OPTIONS = 10;  // Max pubs in a poll (Telegram's limit)
const HOSPODA_WAIT        = 60;  // Seconds between two events from one person (also stops double clicks)
const HOSPODA_SHOW_AFTER  = 3 * 3600; // Events stay "upcoming" (and cancellable) this long after the start

// Answer buttons: code => [emoji, label on the button, heading in the message]
const HOSPODA_ANSWERS = [
    'yes'   => ['✅', 'Jdu',      'Jdou'],
    'later' => ['⏰', 'Později',  'Dorazí později'],
    'no'    => ['❌', 'Nejdu',    'Nejdou'],
];

// "dnes 19:00", "zítra 19:00", otherwise "pá 31. 10. 19:00"
function hospoda_format_time($timestamp) {
    $days = ['ne', 'po', 'út', 'st', 'čt', 'pá', 'so'];
    $date = date('Y-m-d', $timestamp);
    if ($date === date('Y-m-d')) {
        $day = 'dnes';
    } elseif ($date === date('Y-m-d', strtotime('+1 day'))) {
        $day = 'zítra';
    } else {
        $day = $days[date('w', $timestamp)] . ' ' . date('j. n.', $timestamp);
    }
    return "$day " . date('G:i', $timestamp);
}

// 1 hlas, 2 hlasy, 5 hlasů
function hospoda_votes_word($count) {
    return $count . ' ' . ($count == 1 ? 'hlas' : ($count >= 2 && $count <= 4 ? 'hlasy' : 'hlasů'));
}

function hospoda_voting_open($event) {
    return $event['poll_id'] !== null && $event['poll_closed_at'] === null;
}

function hospoda_get($event_id) {
    $stmt = db()->prepare('SELECT * FROM hospoda_events WHERE id = ?');
    $stmt->execute([$event_id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// --- LINK TO THE PODNIKY MODULE (everything works without it, just without pubs) ---

function hospoda_has_pubs() {
    return isset(modules()['podniky']);
}

// Pubs for the form, by name
function hospoda_pubs() {
    if (!hospoda_has_pubs()) {
        return [];
    }
    $pubs = podniky_all();
    usort($pubs, fn($a, $b) => strcasecmp($a['name'], $b['name']));
    return $pubs;
}

// A typed name: the matching pub if there is one. Otherwise, with $save, it is marked
// to become a new pub; it's only created once the whole form is valid.
function hospoda_resolve_place($name, $save) {
    $pub = hospoda_has_pubs() ? podniky_find($name) : null;
    if ($pub) {
        return ['place' => $pub['name'], 'pub_id' => (int)$pub['id'], 'create' => false];
    }
    return ['place' => $name, 'pub_id' => null, 'create' => $save && hospoda_has_pubs()];
}

// For the Podniky list: [pub id => number of events there]
function hospoda_pub_visits() {
    return db()->query('
        SELECT pub_id, COUNT(*) FROM hospoda_events
        WHERE pub_id IS NOT NULL AND cancelled_at IS NULL GROUP BY pub_id
    ')->fetchAll(PDO::FETCH_KEY_PAIR);
}

// --- TELEGRAM ---

function hospoda_message($event_id) {
    $stmt = db()->prepare('SELECT e.*, u.name FROM hospoda_events e JOIN users u ON u.id = e.creator_id WHERE e.id = ?');
    $stmt->execute([$event_id]);
    $event = $stmt->fetch(PDO::FETCH_ASSOC);

    $stmt = db()->prepare('
        SELECT r.answer, u.name FROM hospoda_responses r JOIN users u ON u.id = r.user_id
        WHERE r.event_id = ? ORDER BY r.updated_at
    ');
    $stmt->execute([$event_id]);
    $names = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $names[$row['answer']][] = htmlspecialchars($row['name']);
    }

    // Telegram HTML mode, so htmlspecialchars is the right escaping
    $text = $event['cancelled_at'] !== null ? "❌ <b>AKCE ZRUŠENA</b>\n\n" : '';
    $text .= "🍺 <b>" . htmlspecialchars($event['name']) . " svolává!</b>\n";
    if (hospoda_voting_open($event)) {
        $text .= "🗳 <b>Kam?</b> Hlasujte v anketě ↓\n";
    } else {
        // A linked pub adds its web (as a link on the name) and the group's rating
        $pub = $event['pub_id'] !== null && hospoda_has_pubs() ? podniky_get($event['pub_id']) : null;
        $place = htmlspecialchars($event['place']);
        if ($pub && $pub['url']) {
            $place = '<a href="' . htmlspecialchars($pub['url']) . '">' . $place . '</a>';
        }
        $rating = $pub ? (podniky_scores($pub['id'])[$pub['id']]['overall'] ?? null) : null;
        $text .= "📍 $place"
            . ($rating !== null ? ' · ⭐ ' . podniky_number($rating) : '')
            . ($event['poll_id'] !== null ? ' <i>(vyhrálo hlasování)</i>' : '') . "\n";
    }
    if ($event['starts_at'] !== null) {
        $text .= "🕖 " . hospoda_format_time($event['starts_at']) . "\n";
    }
    if ($event['note'] !== null) {
        $text .= "💬 " . htmlspecialchars($event['note']) . "\n";
    }
    if ($event['lat'] !== null) {
        $coords = "$event[lat],$event[lng]";
        $text .= '🗺 <a href="https://www.google.com/maps/search/?api=1&amp;query=' . urlencode($coords) . '">Ukaž na mapě</a>' . "\n";
    }
    foreach (HOSPODA_ANSWERS as $code => [$emoji, , $heading]) {
        if (!empty($names[$code])) {
            $text .= "\n$emoji <b>$heading (" . count($names[$code]) . "):</b> " . implode(', ', $names[$code]);
        }
    }

    $message = [
        'text'                 => $text,
        'parse_mode'           => 'HTML',
        'link_preview_options' => json_encode(['is_disabled' => true]),
    ];
    // A cancelled event loses its buttons: editing without reply_markup removes them
    if ($event['cancelled_at'] === null) {
        $buttons = [];
        foreach (HOSPODA_ANSWERS as $code => [$emoji, $label]) {
            $buttons[] = ['text' => "$emoji $label", 'callback_data' => "hospoda:$event_id:$code"];
        }
        $message['reply_markup'] = json_encode(['inline_keyboard' => [$buttons]]);
    }
    return $message;
}

function hospoda_delete($event_id) {
    db()->prepare('DELETE FROM hospoda_poll_options WHERE event_id = ?')->execute([$event_id]);
    db()->prepare('DELETE FROM hospoda_events WHERE id = ?')->execute([$event_id]);
}

// Saves the event and posts it to the group; $details may hold pub_id, starts_at, note,
// lat, lng, and options (pubs to vote on as ['place', 'pub_id'], then $place is '').
// Returns false if Telegram did not take it.
function hospoda_create($creator_id, $place, $details) {
    $pdo = db();
    $pdo->prepare('
        INSERT INTO hospoda_events (creator_id, place, pub_id, starts_at, note, lat, lng, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ')->execute([
        $creator_id, $place, $details['pub_id'] ?? null,
        $details['starts_at'] ?? null, $details['note'] ?? null,
        $details['lat'] ?? null, $details['lng'] ?? null,
        time(),
    ]);
    $event_id = (int)$pdo->lastInsertId();

    $options = $details['options'] ?? [];
    foreach ($options as $i => $option) {
        $pdo->prepare('INSERT INTO hospoda_poll_options (event_id, idx, place, pub_id) VALUES (?, ?, ?, ?)')
            ->execute([$event_id, $i, $option['place'], $option['pub_id']]);
    }
    if ($options) {
        // Marks the event as "voting" before the message is built; the real id comes below
        $pdo->prepare("UPDATE hospoda_events SET poll_id = '' WHERE id = ?")->execute([$event_id]);
    }

    $sent = telegram('sendMessage', ['chat_id' => config('chat_id')] + hospoda_message($event_id));
    if (!$sent) {
        hospoda_delete($event_id);
        return false;
    }
    $pdo->prepare('UPDATE hospoda_events SET message_id = ? WHERE id = ?')->execute([$sent['message_id'], $event_id]);

    if ($options) {
        $poll = telegram('sendPoll', [
            'chat_id'                 => config('chat_id'),
            'question'                => 'Kam půjdeme? 🍻',
            'options'                 => json_encode(array_map(fn($o) => ['text' => $o['place']], $options)),
            'is_anonymous'            => 'false', // So we know who voted
            'allows_multiple_answers' => 'true',
            'reply_parameters'        => json_encode(['message_id' => $sent['message_id']]),
            'reply_markup'            => json_encode(['inline_keyboard' => [[
                ['text' => '🏁 Ukončit hlasování', 'callback_data' => "hospoda:$event_id:close"],
            ]]]),
        ]);
        if (!$poll) {
            // An event without its poll can never get a place, so take it back completely
            telegram('deleteMessage', ['chat_id' => config('chat_id'), 'message_id' => $sent['message_id']]);
            hospoda_delete($event_id);
            return false;
        }
        $pdo->prepare('UPDATE hospoda_events SET poll_id = ?, poll_message_id = ? WHERE id = ?')
            ->execute([$poll['poll']['id'], $poll['message_id'], $event_id]);
    }
    data_changed();
    return true;
}

// 🏁 under the poll: only the creator may end it. The most votes win, a tie goes to
// the pub listed first. Telegram's own count decides, ours may miss a vote if the
// server was down.
function hospoda_close_poll($event_id, $from) {
    $pdo = db();
    $event = hospoda_get($event_id);
    if (!$event || !$event['poll_message_id']) {
        return 'Tohle tlačítko už nefunguje.';
    }
    if ($event['cancelled_at'] !== null) {
        return 'Akce byla zrušena.';
    }
    if ($event['poll_closed_at'] !== null) {
        return 'Hlasování už skončilo.';
    }
    if ($event['creator_id'] != $from['id']) {
        return 'Hlasování může ukončit jen ten, kdo akci svolal.';
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM hospoda_votes WHERE event_id = ?');
    $stmt->execute([$event_id]);
    if (!$stmt->fetchColumn()) {
        return 'Zatím nikdo nehlasoval.';
    }

    $poll = telegram('stopPoll', ['chat_id' => config('chat_id'), 'message_id' => $event['poll_message_id']]);
    if (!$poll) {
        return 'Telegram teď nespolupracuje, zkus to znovu.';
    }
    $counts = array_column($poll['options'], 'voter_count');
    $best = max($counts);
    $winner = array_search($best, $counts);
    $tie = count(array_keys($counts, $best)) > 1;
    $place = $poll['options'][$winner]['text'];

    // The winning pub brings its location along, unless the event already has one
    $stmt = $pdo->prepare('SELECT pub_id FROM hospoda_poll_options WHERE event_id = ? AND idx = ?');
    $stmt->execute([$event_id, $winner]);
    $pub_id = $stmt->fetchColumn() ?: null;
    $pub = $pub_id && hospoda_has_pubs() ? podniky_get($pub_id) : null;
    $lat = $event['lat'] ?? $pub['lat'] ?? null;
    $lng = $event['lat'] !== null ? $event['lng'] : ($pub['lng'] ?? null);

    $pdo->prepare('UPDATE hospoda_events SET place = ?, pub_id = ?, lat = ?, lng = ?, poll_closed_at = ? WHERE id = ?')
        ->execute([$place, $pub_id, $lat, $lng, time(), $event_id]);
    data_changed();
    telegram('editMessageText', ['chat_id' => config('chat_id'), 'message_id' => $event['message_id']] + hospoda_message($event_id));
    telegram('sendMessage', [
        'chat_id'          => config('chat_id'),
        'parse_mode'       => 'HTML',
        'text'             => '🏆 Jde se do <b>' . htmlspecialchars($place) . '</b>! (' . hospoda_votes_word($best) . ($tie ? ', remíza – rozhodlo pořadí' : '') . ')',
        'reply_parameters' => json_encode(['message_id' => $event['message_id']]),
    ]);
    return '🏁 Hlasování ukončeno';
}

// Only the creator, and only until the event is over. Returns an error, or null when done.
function hospoda_cancel($event_id, $user) {
    $event = hospoda_get($event_id);
    if (!$event || $event['creator_id'] != $user['id']) {
        return 'Zrušit může jen ten, kdo akci svolal.';
    }
    if ($event['cancelled_at'] !== null) {
        return 'Akce už je zrušená.';
    }
    $start = $event['starts_at'] ?? $event['created_at'];
    if ($start < time() - HOSPODA_SHOW_AFTER) {
        return 'Akce už proběhla.';
    }

    db()->prepare('UPDATE hospoda_events SET cancelled_at = ? WHERE id = ?')->execute([time(), $event_id]);
    data_changed();
    if (hospoda_voting_open($event) && $event['poll_message_id']) {
        // Also removes the 🏁 button, since no reply_markup is passed
        telegram('stopPoll', ['chat_id' => config('chat_id'), 'message_id' => $event['poll_message_id']]);
    }
    telegram('editMessageText', ['chat_id' => config('chat_id'), 'message_id' => $event['message_id']] + hospoda_message($event_id));

    // An edit doesn't notify anyone, a new message does
    $what = $event['place'] !== '' ? htmlspecialchars($event['place']) : 'hlasování o hospodě';
    telegram('sendMessage', [
        'chat_id'          => config('chat_id'),
        'parse_mode'       => 'HTML',
        'text'             => '❌ <b>' . htmlspecialchars($user['name']) . "</b> ruší akci: $what"
            . ($event['starts_at'] !== null ? ' · ' . hospoda_format_time($event['starts_at']) : ''),
        'reply_parameters' => json_encode(['message_id' => $event['message_id'], 'allow_sending_without_reply' => true]),
    ]);
    return null;
}

// Telegram reports every vote (and taking a vote back) as a poll_answer update
function hospoda_poll_answer($answer) {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT id FROM hospoda_events WHERE poll_id = ?');
    $stmt->execute([$answer['poll_id']]);
    $event_id = $stmt->fetchColumn();
    if (!$event_id || !isset($answer['user'])) {
        return; // Not our poll, or an anonymous group admin
    }

    remember_user($answer['user']);
    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM hospoda_votes WHERE event_id = ? AND user_id = ?')->execute([$event_id, $answer['user']['id']]);
    foreach ($answer['option_ids'] as $idx) {
        $pdo->prepare('INSERT INTO hospoda_votes (event_id, user_id, idx, voted_at) VALUES (?, ?, ?, ?)')
            ->execute([$event_id, $answer['user']['id'], $idx, time()]);
    }
    $pdo->commit();
    data_changed();
}

// /hospoda U Fleků 19:00 - the quick way, without the web form
function hospoda_command($message, $args) {
    if ($args === '') {
        telegram('sendMessage', [
            'chat_id'             => $message['chat']['id'],
            'reply_to_message_id' => $message['message_id'],
            'text'                => "Kam a kdy? Napiš třeba:\n/hospoda U Fleků 19:00\nnebo použij formulář na dopijuti.cz/vip",
        ]);
        return;
    }
    remember_user($message['from']);
    // Linked only when the text is exactly a pub's name; never creates a pub
    $place = hospoda_resolve_place(text_cut($args, HOSPODA_MAX_PLACE), false);
    hospoda_create($message['from']['id'], $place['place'], ['pub_id' => $place['pub_id']]);
}

// Someone clicked a button; $data is "<event id>:<answer>" or "<event id>:close"
function hospoda_button($query, $data) {
    if (preg_match('/^(\d+):close$/', $data, $m)) {
        return hospoda_close_poll($m[1], $query['from']);
    }
    if (!preg_match('/^(\d+):(\w+)$/', $data, $m) || !isset(HOSPODA_ANSWERS[$m[2]])) {
        return 'Tohle tlačítko už nefunguje.';
    }
    [, $event_id, $answer] = $m;

    $pdo = db();
    $event = hospoda_get($event_id);
    if (!$event || !$event['message_id']) {
        return 'Tahle akce už neexistuje.';
    }
    if ($event['cancelled_at'] !== null) {
        return 'Akce byla zrušena.';
    }

    remember_user($query['from']);
    $stmt = $pdo->prepare('SELECT answer FROM hospoda_responses WHERE event_id = ? AND user_id = ?');
    $stmt->execute([$event_id, $query['from']['id']]);
    if ($stmt->fetchColumn() === $answer) {
        return 'Tohle už máš zaškrtnuté 👍';
    }

    $now = time();
    $pdo->prepare('
        INSERT INTO hospoda_responses (event_id, user_id, answer, first_at, updated_at) VALUES (?, ?, ?, ?, ?)
        ON CONFLICT(event_id, user_id) DO UPDATE SET answer = excluded.answer, updated_at = excluded.updated_at
    ')->execute([$event_id, $query['from']['id'], $answer, $now, $now]);
    data_changed();

    telegram('editMessageText', [
        'chat_id'    => config('chat_id'),
        'message_id' => $event['message_id'],
    ] + hospoda_message($event_id));

    return [
        'yes'   => 'Super, počítáme s tebou 🍻',
        'later' => 'Ok, nech nám tam místo ⏰',
        'no'    => 'Škoda, příště! 😢',
    ][$answer];
}

// --- WEB ---

function hospoda_json($data) {
    header('Content-Type: application/json');
    echo json_encode($data);
}

// POST from the form: answers JSON like the public alert page
function hospoda_submit($user) {
    $fail = function ($message) {
        hospoda_json(['success' => false, 'message' => $message]);
        exit;
    };
    $field = fn($name) => is_string($_POST[$name] ?? null) ? trim($_POST[$name]) : '';
    $list = fn($name) => array_filter(is_array($_POST[$name] ?? null) ? $_POST[$name] : [], 'is_string');

    $save = !empty($_POST['save_pub']); // "➕ Přidat do seznamu podniků"
    $pub_of = function ($id) {
        $pub = hospoda_has_pubs() && ctype_digit((string)$id) ? podniky_get((int)$id) : null;
        return $pub && $pub['deleted_at'] === null ? $pub : null;
    };

    $pub_id = null;
    $pub = null;
    $options = [];
    if (!empty($_POST['vote'])) {
        // Voting: pubs picked from the list plus typed ones, 2 to 10 different
        foreach ($list('pub_ids') as $id) {
            if ($picked = $pub_of($id)) {
                $options[text_lower($picked['name'])] ??= ['place' => $picked['name'], 'pub_id' => (int)$picked['id'], 'create' => false];
            }
        }
        foreach ($list('options') as $option) {
            $option = text_cut(trim($option), HOSPODA_MAX_PLACE);
            if ($option !== '') {
                $resolved = hospoda_resolve_place($option, $save);
                $options[text_lower($resolved['place'])] ??= $resolved; // The same pub twice counts once
            }
        }
        $options = array_values($options);
        if (count($options) < 2 || count($options) > HOSPODA_MAX_OPTIONS) {
            $fail('Na hlasování vyber 2 až ' . HOSPODA_MAX_OPTIONS . ' různých podniků.');
        }
        $place = '';
    } elseif ($field('pub_id') !== '') {
        $pub = $pub_of($field('pub_id'));
        if (!$pub) {
            $fail('Tenhle podnik už v seznamu není, obnov stránku.');
        }
        $place = $pub['name'];
        $pub_id = (int)$pub['id'];
    } else {
        $typed = text_cut($field('place'), HOSPODA_MAX_PLACE);
        if ($typed === '') {
            $fail('Napiš, kam se jde.');
        }
        $resolved = hospoda_resolve_place($typed, $save);
        $place = $resolved['place'];
        $pub_id = $resolved['pub_id'];
        $new_pub = $resolved['create'];
        $pub = $pub_id ? podniky_get($pub_id) : null;
    }

    // <input type="datetime-local"> sends local Prague time as "2026-10-31T19:30"
    $starts = DateTime::createFromFormat('!Y-m-d\TH:i', $field('when'));
    if (!$starts || $starts->getTimestamp() < time() - 3600 || $starts->getTimestamp() > strtotime('+60 days')) {
        $fail('Zkontroluj, kdy to bude.');
    }

    // The pub's own location wins; otherwise the creator's GPS, which must be "lat,lng"
    $lat = $lng = null;
    if ($pub && $pub['lat'] !== null) {
        [$lat, $lng] = [$pub['lat'], $pub['lng']];
    } elseif (preg_match('/^(-?\d{1,2}(?:\.\d+)?),(-?\d{1,3}(?:\.\d+)?)$/', $field('location'), $m)
        && abs((float)$m[1]) <= 90 && abs((float)$m[2]) <= 180) {
        [$lat, $lng] = [(float)$m[1], (float)$m[2]];
    }

    $stmt = db()->prepare('SELECT MAX(created_at) FROM hospoda_events WHERE creator_id = ?');
    $stmt->execute([$user['id']]);
    $wait = (int)$stmt->fetchColumn() + HOSPODA_WAIT - time();
    if ($wait > 0) {
        $fail("Zpomal! Další akci můžeš svolat za $wait s.");
    }

    // Everything checked, now new pubs may be added to the list
    if (!empty($new_pub)) {
        $pub_id = podniky_create($place, $user['id']);
    }
    foreach ($options as &$option) {
        if ($option['create']) {
            $option['pub_id'] = podniky_create($option['place'], $user['id']);
        }
    }
    unset($option);

    $sent = hospoda_create($user['id'], $place, [
        'pub_id'    => $pub_id,
        'starts_at' => $starts->getTimestamp(),
        'note'      => $field('note') === '' ? null : text_cut($field('note'), HOSPODA_MAX_NOTE),
        'lat'       => $lat,
        'lng'       => $lng,
        'options'   => $options,
    ]);
    hospoda_json($sent ? ['success' => true] : ['success' => false, 'message' => 'Telegram Error']);
}

function hospoda_page($user, $subpath) {
    if ($subpath === 'cancel' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $error = hospoda_cancel((int)($_POST['event_id'] ?? 0), $user);
        hospoda_json($error ? ['success' => false, 'message' => $error] : ['success' => true]);
        return;
    }
    if ($subpath !== '') {
        not_found_page($user);
        return;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        hospoda_submit($user);
        return;
    }

    $pubs = hospoda_pubs();
    page_start('Svolat partu', $user);
    ?>
        <style>
            .picks { display: flex; flex-wrap: wrap; gap: 8px; margin: 8px 0 12px; }
            .picks button {
                width: auto; margin: 0; padding: 8px 12px; font-size: 15px; font-weight: normal;
                background: var(--card-2); color: var(--text); border: 1px solid var(--line); border-radius: 20px;
            }
            .picks button.on { background: var(--gold-dim); color: var(--gold); border-color: var(--gold); font-weight: bold; }
            select {
                width: 100%; padding: 12px; margin: 10px 0; border-radius: 10px; font-size: 16px;
                background: var(--card-2); border: 1px solid var(--line); color: #fff; color-scheme: dark;
            }
        </style>

        <h2>Svolej partu! 🍻</h2>

        <div id="single">
            <?php if ($pubs): ?>
            <select id="pub">
                <option value="">Kde? Vyber podnik…</option>
                <?php foreach ($pubs as $pub): ?>
                <option value="<?= $pub['id'] ?>" data-location="<?= $pub['lat'] !== null ? 1 : 0 ?>">
                    <?= htmlspecialchars($pub['name']) ?><?= $pub['overall'] !== null ? ' ★ ' . podniky_number($pub['overall']) : '' ?>
                </option>
                <?php endforeach; ?>
                <option value="other">✏️ Jiný podnik…</option>
            </select>
            <?php endif; ?>
            <input type="text" id="place" maxlength="<?= HOSPODA_MAX_PLACE ?>" placeholder="Kde? (jméno podniku)" <?= $pubs ? 'hidden' : '' ?>>
        </div>

        <label class="check"><input type="checkbox" id="vote"> 🗳 Nechat partu hlasovat o podniku</label>
        <div id="options" hidden>
            <?php if ($pubs): ?>
            <div class="muted small">Vyber podniky do hlasování:</div>
            <div class="picks">
                <?php foreach ($pubs as $pub): ?>
                <button type="button" data-id="<?= $pub['id'] ?>"><?= htmlspecialchars($pub['name']) ?></button>
                <?php endforeach; ?>
            </div>
            <div class="muted small">Další mimo seznam:</div>
            <?php endif; ?>
            <input type="text" class="option" maxlength="<?= HOSPODA_MAX_PLACE ?>" placeholder="Podnik">
            <?php if (!$pubs): ?>
            <input type="text" class="option" maxlength="<?= HOSPODA_MAX_PLACE ?>" placeholder="Další podnik">
            <?php endif; ?>
            <button type="button" class="secondary" id="add-option">+ Další podnik</button>
        </div>

        <?php if (hospoda_has_pubs()): ?>
        <label class="check" id="save-wrap"<?= $pubs ? ' hidden' : '' ?>><input type="checkbox" id="save"> ➕ Přidat nové podniky do seznamu</label>
        <?php endif; ?>

        <label class="field" for="when">Kdy?</label>
        <input type="datetime-local" id="when">
        <textarea id="note" maxlength="<?= HOSPODA_MAX_NOTE ?>" placeholder="Poznámka (nepovinné)"></textarea>
        <label class="check" id="gps-wrap"><input type="checkbox" id="gps"> 📍 Přidat moji GPS polohu</label>
        <div class="muted small" id="pub-location" hidden>📍 Přiloží se poloha podniku.</div>

        <button id="btn">🍺 SVOLAT PARTU</button>
        <div id="status"></div>

    <script nonce="<?= csp_nonce() ?>">
        const $ = (id) => document.getElementById(id);
        const btn = $('btn');
        const status = $('status');
        const when = $('when');

        // Default to the next full half hour, in the phone's local time
        const next = new Date(Math.ceil(Date.now() / 1800000) * 1800000);
        const pad = (n) => String(n).padStart(2, '0');
        when.value = `${next.getFullYear()}-${pad(next.getMonth() + 1)}-${pad(next.getDate())}T${pad(next.getHours())}:${pad(next.getMinutes())}`;

        const pub = $('pub'); // Missing when there are no pubs yet
        const place = $('place');
        const vote = $('vote');
        const options = $('options');
        const addOption = $('add-option');
        const typed = () => [...options.querySelectorAll('.option')].map(i => i.value.trim()).filter(Boolean);
        const picked = () => [...options.querySelectorAll('.picks .on')].map(b => b.dataset.id);
        const manual = () => !pub || pub.value === 'other';

        // Shows only what fits the current choice
        function refresh() {
            $('single').hidden = vote.checked;
            options.hidden = !vote.checked;
            place.hidden = !manual();
            if ($('save-wrap')) $('save-wrap').hidden = vote.checked ? false : !manual();
            // A pub with a known location sends that instead of the creator's GPS
            const pubLocation = !vote.checked && pub && pub.selectedOptions[0].dataset.location === '1';
            $('gps-wrap').hidden = pubLocation;
            $('pub-location').hidden = !pubLocation;
        }
        if (pub) pub.addEventListener('change', refresh);
        vote.addEventListener('change', () => {
            // What was chosen as the place becomes the first voting option
            if (vote.checked && pub && pub.value && pub.value !== 'other') {
                const chip = options.querySelector(`.picks [data-id="${pub.value}"]`);
                if (chip) chip.classList.add('on');
            } else if (vote.checked && manual() && place.value.trim()) {
                const first = options.querySelector('.option');
                if (!first.value) first.value = place.value.trim();
            }
            refresh();
        });
        options.querySelectorAll('.picks button').forEach(b => b.addEventListener('click', () => b.classList.toggle('on')));
        addOption.addEventListener('click', () => {
            const count = options.querySelectorAll('.option').length;
            const input = options.querySelector('.option').cloneNode();
            input.value = '';
            options.insertBefore(input, addOption);
            input.focus();
            addOption.hidden = count + 1 >= <?= HOSPODA_MAX_OPTIONS ?>;
        });
        refresh();

        btn.addEventListener('click', () => {
            const count = picked().length + typed().length;
            const error = vote.checked
                ? (count < 2 ? "Na hlasování vyber aspoň 2 podniky." : null)
                : (manual() ? (!place.value.trim() ? "Napiš, kam se jde." : null) : (!pub.value ? "Vyber podnik." : null));
            if (error) {
                status.textContent = error;
                return;
            }
            btn.disabled = true;

            if (!$('gps-wrap').hidden && $('gps').checked && navigator.geolocation) {
                status.textContent = "Zjišťuji GPS...";
                navigator.geolocation.getCurrentPosition(
                    (position) => sendData(position.coords.latitude + "," + position.coords.longitude),
                    () => {
                        status.textContent = "GPS nedostupná, posílám bez ní...";
                        sendData("");
                    },
                    // Some phones never answer without a timeout, leaving the button stuck
                    { timeout: 15000, maximumAge: 60000 }
                );
            } else {
                sendData("");
            }
        });

        function sendData(coords) {
            status.textContent = "Odesílám...";
            status.style.color = "";

            const form = new FormData();
            if (vote.checked) {
                form.append('vote', '1');
                picked().forEach(id => form.append('pub_ids[]', id));
                typed().forEach(o => form.append('options[]', o));
            } else if (manual()) {
                form.append('place', place.value);
            } else {
                form.append('pub_id', pub.value);
            }
            if ($('save') && $('save').checked) form.append('save_pub', '1');
            form.append('when', when.value);
            form.append('note', $('note').value);
            form.append('location', coords);

            fetch('', { method: 'POST', body: form })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    status.textContent = "✅ Odesláno! Parta je svolaná.";
                    status.style.color = "green";
                    vipLive.sync();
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
    </script>
    <?php
    page_end($user, 'notice');
}

// Home screen card: what's coming up (or going on right now) and how you answered
function hospoda_home($user) {
    $stmt = db()->prepare("
        SELECT e.id, e.place, e.starts_at, e.creator_id, e.poll_id, e.poll_closed_at, u.name AS creator,
               SUM(r.answer = 'yes') AS yes, SUM(r.answer = 'later') AS later, SUM(r.answer = 'no') AS no,
               MAX(CASE WHEN r.user_id = ? THEN r.answer END) AS mine
        FROM hospoda_events e
        JOIN users u ON u.id = e.creator_id
        LEFT JOIN hospoda_responses r ON r.event_id = e.id
        WHERE e.cancelled_at IS NULL AND (e.starts_at >= ? OR (e.starts_at IS NULL AND e.created_at >= ?))
        GROUP BY e.id
        ORDER BY COALESCE(e.starts_at, e.created_at)
        LIMIT 3
    ");
    // Still shown 3 hours after the start; /hospoda events have no time, so 12 hours after posting
    $stmt->execute([$user['id'], time() - HOSPODA_SHOW_AFTER, time() - 12 * 3600]);
    $events = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $own = false;
    ?>
        <div class="section-title">Nejbližší akce</div>
        <?php if (!$events): ?>
        <div class="card center muted">
            Nic v plánu. 😴 <a href="<?= VIP_BASE ?>/hospoda">Svolej partu!</a>
        </div>
        <?php endif; ?>
        <?php foreach ($events as $event): ?>
        <div class="card">
            <?php if (hospoda_voting_open($event)): ?>
            <b>🗳 Hlasuje se, kam:</b>
            <div style="margin-top: 4px;"><?php
                $stmt = db()->prepare('
                    SELECT o.place, COUNT(v.user_id) AS votes FROM hospoda_poll_options o
                    LEFT JOIN hospoda_votes v ON v.event_id = o.event_id AND v.idx = o.idx
                    WHERE o.event_id = ? GROUP BY o.idx ORDER BY votes DESC, o.idx
                ');
                $stmt->execute([$event['id']]);
                echo implode(' · ', array_map(fn($o) => htmlspecialchars($o['place']) . " ($o[votes])", $stmt->fetchAll(PDO::FETCH_ASSOC)));
            ?></div>
            <?php else: ?>
            <b>📍 <?= htmlspecialchars($event['place']) ?></b>
            <?php endif; ?>
            <div class="muted" style="margin: 4px 0 8px;">
                <?= $event['starts_at'] ? '🕖 ' . hospoda_format_time($event['starts_at']) . ' · ' : '' ?>
                <?= $event['creator_id'] == $user['id'] ? 'tvoje akce' : 'svolává ' . htmlspecialchars($event['creator']) ?>
            </div>
            <div class="row">
                <div>
                    <span class="chip">✅ <?= (int)$event['yes'] ?></span>
                    <span class="chip">⏰ <?= (int)$event['later'] ?></span>
                    <span class="chip">❌ <?= (int)$event['no'] ?></span>
                    <?php if ($event['mine']): ?>
                    <span class="chip gold">Ty: <?= HOSPODA_ANSWERS[$event['mine']][0] . ' ' . HOSPODA_ANSWERS[$event['mine']][1] ?></span>
                    <?php elseif ($event['creator_id'] != $user['id']): ?>
                    <span class="chip gold">Odpověz v Telegramu</span>
                    <?php endif; ?>
                </div>
                <?php if ($event['creator_id'] == $user['id']): $own = true; ?>
                <button type="button" class="danger small-btn" data-cancel="<?= $event['id'] ?>">Zrušit</button>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>

        <?php if ($own): ?>
        <script nonce="<?= csp_nonce() ?>">
            document.querySelectorAll('[data-cancel]').forEach(b => b.addEventListener('click', () => {
                if (!confirm("Opravdu zrušit tuhle akci? Parta dostane v Telegramu zprávu.")) return;
                b.disabled = true;
                const form = new FormData();
                form.append('event_id', b.dataset.cancel);
                fetch('<?= VIP_BASE ?>/hospoda/cancel', { method: 'POST', body: form })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        location.reload();
                    } else {
                        alert(data.message);
                        b.disabled = false;
                    }
                })
                .catch(() => {
                    alert("Chyba sítě.");
                    b.disabled = false;
                });
            }));
        </script>
        <?php endif; ?>
    <?php
}

// Profile stats. Cancelled events don't count; reactions only count answers to other people's events.
function hospoda_profile($user_id) {
    $pdo = db();
    $query = function ($sql, $params) use ($pdo) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    };

    $called = (int)$query('SELECT COUNT(*) FROM hospoda_events WHERE creator_id = ? AND cancelled_at IS NULL', [$user_id])->fetchColumn();

    // How many come to my events (yes or later, not counting me)
    $crowd = $query("
        SELECT AVG((SELECT COUNT(*) FROM hospoda_responses r
                    WHERE r.event_id = e.id AND r.answer IN ('yes', 'later') AND r.user_id != e.creator_id))
        FROM hospoda_events e WHERE e.creator_id = ? AND e.cancelled_at IS NULL
    ", [$user_id])->fetchColumn();

    $answers = $query('
        SELECT r.answer, r.first_at - e.created_at AS delay
        FROM hospoda_responses r JOIN hospoda_events e ON e.id = r.event_id
        WHERE r.user_id = ? AND e.creator_id != r.user_id AND e.cancelled_at IS NULL
    ', [$user_id])->fetchAll(PDO::FETCH_ASSOC);
    $counts = array_count_values(array_column($answers, 'answer')) + ['yes' => 0, 'later' => 0, 'no' => 0];
    $delays = array_column($answers, 'delay');

    // Other people's events since I first showed up, to see how many I left unanswered
    $since = $query('
        SELECT MIN(t) FROM (
            SELECT MIN(created_at) AS t FROM hospoda_events WHERE creator_id = ? AND cancelled_at IS NULL
            UNION ALL
            SELECT MIN(e.created_at) FROM hospoda_responses r JOIN hospoda_events e ON e.id = r.event_id
            WHERE r.user_id = ? AND e.cancelled_at IS NULL
        )
    ', [$user_id, $user_id])->fetchColumn();
    $possible = $since === null ? 0 : (int)$query(
        'SELECT COUNT(*) FROM hospoda_events WHERE creator_id != ? AND created_at >= ? AND cancelled_at IS NULL', [$user_id, $since]
    )->fetchColumn();

    // Rank by average reaction among people with at least 3 answers
    $ranking = $query('
        SELECT r.user_id FROM hospoda_responses r JOIN hospoda_events e ON e.id = r.event_id
        WHERE e.creator_id != r.user_id AND e.cancelled_at IS NULL
        GROUP BY r.user_id HAVING COUNT(*) >= 3
        ORDER BY AVG(r.first_at - e.created_at)
    ', [])->fetchAll(PDO::FETCH_COLUMN);
    $rank = array_search($user_id, $ranking);

    // Favourite pub: places I called or said yes to. Typed by hand, so compare ignoring case.
    // Polls still running have no place yet.
    $places = [];
    $rows = $query("
        SELECT place FROM hospoda_events WHERE creator_id = ? AND place != '' AND cancelled_at IS NULL
        UNION ALL
        SELECT e.place FROM hospoda_responses r JOIN hospoda_events e ON e.id = r.event_id
        WHERE r.user_id = ? AND r.answer IN ('yes', 'later') AND e.creator_id != r.user_id
              AND e.place != '' AND e.cancelled_at IS NULL
    ", [$user_id, $user_id])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($rows as $place) {
        $key = text_lower(trim($place));
        $places[$key] = ['name' => $places[$key]['name'] ?? $place, 'count' => ($places[$key]['count'] ?? 0) + 1];
    }
    usort($places, fn($a, $b) => $b['count'] <=> $a['count']);

    if (!$called && !$answers) {
        return [];
    }
    return [
        ['icon' => '📣', 'label' => 'Svolané akce', 'value' => $called, 'highlight' => true,
         'hint' => $crowd !== null ? 'průměrně přijde ' . str_replace('.', ',', round($crowd, 1)) : null],
        ['icon' => '⚡', 'label' => 'Průměrná reakce', 'value' => $delays ? format_duration(array_sum($delays) / count($delays)) : '–',
         'highlight' => true, 'hint' => $rank !== false ? '#' . ($rank + 1) . ' z ' . count($ranking) . ' v partě' : null],
        ['icon' => '🏎️', 'label' => 'Nejrychlejší reakce', 'value' => $delays ? format_duration(min($delays)) : '–'],
        ['icon' => '📬', 'label' => 'Odpovídá', 'value' => format_percent(count($answers), $possible),
         'hint' => $possible ? count($answers) . " z $possible akcí" : null],
        ['icon' => '✅', 'label' => 'Říká ano', 'value' => format_percent($counts['yes'] + $counts['later'], count($answers)),
         'highlight' => true, 'hint' => "✅ $counts[yes] · ⏰ $counts[later] · ❌ $counts[no]"],
        ['icon' => '🏠', 'label' => 'Oblíbená hospoda', 'value' => $places ? $places[0]['name'] : '–',
         'hint' => $places ? $places[0]['count'] . '×' : null],
    ];
}

return [
    'title'       => 'Svolat partu',
    'icon'        => '🍺',
    'description' => 'Hospoda, kdy a kde',
    'order'       => 10,
    'page'        => 'hospoda_page',
    'commands'    => ['hospoda' => 'hospoda_command'],
    'button'      => 'hospoda_button',
    'poll_answer' => 'hospoda_poll_answer',
    'home'        => 'hospoda_home',
    'profile'     => 'hospoda_profile',
    'migrations'  => [
        1 => '
            CREATE TABLE hospoda_events (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                creator_id INTEGER NOT NULL REFERENCES users(id),
                place      TEXT NOT NULL,
                starts_at  INTEGER,             -- Only from the web form
                note       TEXT,
                lat        REAL,
                lng        REAL,
                message_id INTEGER,             -- The bot\'s message with the buttons
                created_at INTEGER NOT NULL
            );
            CREATE TABLE hospoda_responses (
                event_id   INTEGER NOT NULL REFERENCES hospoda_events(id),
                user_id    INTEGER NOT NULL REFERENCES users(id),
                answer     TEXT NOT NULL,
                first_at   INTEGER NOT NULL,    -- First click, for "who reacts fastest"
                updated_at INTEGER NOT NULL,    -- Last change, for "who bails last minute"
                PRIMARY KEY (event_id, user_id)
            );
        ',
        // Voting about the pub with a Telegram poll
        2 => '
            ALTER TABLE hospoda_events ADD COLUMN poll_id TEXT;            -- Telegram poll id, NULL without voting
            ALTER TABLE hospoda_events ADD COLUMN poll_message_id INTEGER;
            ALTER TABLE hospoda_events ADD COLUMN poll_closed_at INTEGER;  -- NULL while voting runs
            CREATE TABLE hospoda_poll_options (
                event_id INTEGER NOT NULL REFERENCES hospoda_events(id),
                idx      INTEGER NOT NULL,     -- Position in the poll, as Telegram counts it
                place    TEXT NOT NULL,
                PRIMARY KEY (event_id, idx)
            );
            CREATE TABLE hospoda_votes (
                event_id INTEGER NOT NULL REFERENCES hospoda_events(id),
                user_id  INTEGER NOT NULL REFERENCES users(id),
                idx      INTEGER NOT NULL,     -- Several rows per person: more than one pub may be picked
                voted_at INTEGER NOT NULL,
                PRIMARY KEY (event_id, user_id, idx)
            );
        ',
        // Links to the Podniky module's pubs, and cancelling
        3 => '
            ALTER TABLE hospoda_events ADD COLUMN pub_id INTEGER;        -- podniky_pubs.id, NULL for typed places
            ALTER TABLE hospoda_events ADD COLUMN cancelled_at INTEGER;  -- NULL unless the creator cancelled it
            ALTER TABLE hospoda_poll_options ADD COLUMN pub_id INTEGER;
        ',
    ],
];
