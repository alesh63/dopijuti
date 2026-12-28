<?php
// Shared look of all VIP pages. A module page is:
//   page_start('Title', $user); ...its HTML...; page_end($user);
// Building blocks for modules: avatar(), stat_cards(), format_duration(), format_percent()
// and the CSS classes .card, .section-title, .muted, .chip.

function page_start($title, $user = null) {
    send_csp();
    header('Cache-Control: no-store'); // Private pages don't belong in any cache
    $back = $user && $title !== null; // Subpages get a way back to the menu
    ?>
<!DOCTYPE html>
<html lang="cs">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= htmlspecialchars($title ? "$title · Dopiju Ti? VIP" : 'Dopiju Ti? VIP') ?></title>

    <!-- "Add to home screen": opens full screen like an app -->
    <link rel="manifest" href="<?= VIP_BASE ?>/manifest.webmanifest">
    <meta name="theme-color" content="#121212">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Dopiju VIP">
    <link rel="icon" type="image/png" href="<?= VIP_BASE ?>/favicon.png">
    <link rel="apple-touch-icon" href="<?= VIP_BASE ?>/apple-touch-icon.png">
    <style>
        :root {
            --bg: #121212;
            --card: #1e1e1e;
            --card-2: #2a2a2a;
            --line: #3a3a3a;
            --text: #ececec;
            --muted: #9a9a9a;
            --gold: #f5b731;
            --gold-dim: rgba(245, 183, 49, 0.15);
            --link: #4da3ff;
            --green: #5cc76a;
            --red: #ff6b6b;
        }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            margin: 0;
            min-height: 100vh;
            background: radial-gradient(ellipse at top, rgba(245, 183, 49, 0.12), transparent 60%) no-repeat, var(--bg);
            color: var(--text);
            /* Room for the phone's notch and home bar when opened as an app */
            padding: env(safe-area-inset-top) env(safe-area-inset-right) env(safe-area-inset-bottom) env(safe-area-inset-left);
        }
        .container {
            max-width: 480px;
            margin: 0 auto;
            padding: 16px 16px 40px;
            box-sizing: border-box;
        }
        .topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            min-height: 44px;
            margin-bottom: 8px;
        }
        .brand { display: flex; align-items: center; gap: 8px; color: var(--gold); font-weight: bold; }
        .brand img { width: 32px; height: 32px; }
        .back { font-weight: bold; }
        h1 { font-size: 24px; margin: 0; }
        h2 { font-size: 22px; margin: 10px 0 15px; text-align: center; }
        .muted { color: var(--muted); }
        .section-title {
            margin: 28px 0 10px;
            font-size: 13px;
            font-weight: bold;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: var(--muted);
        }
        .card {
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: 14px;
            padding: 14px 16px;
            margin-bottom: 10px;
        }
        .chip {
            display: inline-block;
            padding: 3px 10px;
            border-radius: 20px;
            background: var(--card-2);
            font-size: 13px;
        }
        .chip.gold { background: var(--gold-dim); color: var(--gold); }
        a.card { display: block; color: inherit; }
        a.card:hover { border-color: var(--gold); text-decoration: none; }
        .row { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
        .small { font-size: 13px; }
        a.btn {
            display: block;
            text-align: center;
            padding: 12px;
            margin: 10px 0;
            border-radius: 10px;
            border: 1px dashed var(--line);
            color: var(--gold);
            font-weight: bold;
        }
        a.btn:hover { border-color: var(--gold); text-decoration: none; }

        /* Avatar: Telegram photo, or the first letter of the name */
        .avatar {
            width: 56px;
            height: 56px;
            border-radius: 50%;
            object-fit: cover;
            flex-shrink: 0;
            border: 2px solid var(--gold);
            background: var(--card-2);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 24px;
            font-weight: bold;
            color: var(--gold);
            box-sizing: border-box;
        }
        .avatar.big { width: 96px; height: 96px; font-size: 40px; border-width: 3px; }
        .hero { display: flex; align-items: center; gap: 14px; margin: 10px 0 5px; }
        .hero.center { flex-direction: column; text-align: center; gap: 8px; }

        /* Numbers: highlight strip on home, grid on the profile */
        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 10px; }
        .stats.strip { grid-template-columns: none; grid-auto-flow: column; grid-auto-columns: 1fr; }
        .stat {
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: 14px;
            padding: 12px;
            text-align: center;
        }
        .stat .icon { font-size: 22px; }
        .stat .value { font-size: 20px; font-weight: bold; color: var(--gold); margin: 4px 0 2px; overflow-wrap: anywhere; }
        .stat .label { font-size: 13px; }
        .stat .hint { font-size: 12px; color: var(--muted); margin-top: 3px; }
        a.stats-link { display: block; color: inherit; }
        a.stats-link:hover { text-decoration: none; }

        .tiles { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .tile {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 6px;
            padding: 20px 10px;
            border-radius: 14px;
            background: linear-gradient(160deg, var(--card-2), var(--card));
            border: 1px solid var(--line);
            color: var(--text);
            text-align: center;
            transition: transform 0.1s, border-color 0.2s;
        }
        .tile:hover { border-color: var(--gold); text-decoration: none; }
        .tile:active { transform: scale(0.97); }
        .tile .icon {
            font-size: 30px;
            width: 56px;
            height: 56px;
            border-radius: 50%;
            background: var(--gold-dim);
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .tile b { font-size: 16px; }
        .tile small { color: var(--muted); }

        /* Forms */
        input, textarea {
            width: 100%;
            padding: 12px;
            margin: 10px 0;
            border-radius: 10px;
            box-sizing: border-box;
            font-size: 16px;
            font-family: inherit;
            background-color: var(--card-2);
            border: 1px solid var(--line);
            color: #ffffff;
        }
        input::placeholder, textarea::placeholder { color: #888; }
        input[type="datetime-local"] { color-scheme: dark; }
        textarea { resize: vertical; min-height: 70px; }
        label.field { display: block; font-size: 14px; color: var(--muted); margin-top: 6px; }
        label.check { display: flex; align-items: center; gap: 10px; margin: 10px 0; cursor: pointer; }
        label.check input { width: auto; margin: 0; }
        button {
            width: 100%;
            background-color: var(--gold);
            color: #1a1a1a;
            padding: 15px;
            border: none;
            border-radius: 10px;
            font-size: 18px;
            font-weight: bold;
            cursor: pointer;
            margin-top: 10px;
            transition: filter 0.2s;
        }
        button:hover { filter: brightness(1.1); }
        button:disabled { background-color: #555; color: #aaa; cursor: not-allowed; }
        button.secondary {
            background: transparent;
            color: var(--gold);
            border: 1px dashed var(--line);
            font-size: 15px;
            padding: 10px;
            margin-top: 0;
        }
        button.danger { background: transparent; color: var(--red); border: 1px solid var(--red); font-size: 15px; padding: 10px; }
        button.small-btn { width: auto; font-size: 13px; padding: 4px 10px; margin: 0; }
        [hidden] { display: none !important; }

        #status { margin-top: 20px; font-weight: bold; color: #bbb; text-align: center; }
        .error { color: var(--red); font-weight: bold; }
        .center { text-align: center; }
        .footer { text-align: center; font-size: 14px; color: var(--muted); margin-top: 35px; }
        form.dev { margin-top: 25px; padding-top: 15px; border-top: 1px dashed var(--line); color: var(--muted); }

        /* Shown on form pages when someone else changed something */
        #live-bar {
            position: fixed;
            left: 50%;
            bottom: calc(16px + env(safe-area-inset-bottom));
            transform: translateX(-50%);
            padding: 10px 18px;
            border-radius: 24px;
            background: var(--gold);
            color: #1a1a1a;
            font-weight: bold;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.5);
            cursor: pointer;
            white-space: nowrap;
        }

        a { color: var(--link); text-decoration: none; }
        a:hover { text-decoration: underline; }
    </style>
</head>
<body>
    <div class="container">
        <div class="topbar">
<?php if ($back): ?>
            <a class="back" href="<?= VIP_BASE ?>/">← Menu</a>
<?php else: ?>
            <a class="brand" href="/"><img src="<?= VIP_BASE ?>/favicon.png" alt="">Dopiju Ti? VIP</a>
<?php endif; ?>
        </div>
<?php
}

// $live: what happens when someone else changes data while the page is open.
//   'auto'   - pages you look at reload themselves (not while you're typing or tapping)
//   'notice' - pages with a form only show a "something changed" bar, so nothing typed is lost
// A page calls vipLive.sync() after its own save, so your own change doesn't refresh you.
function page_end($user = null, $live = 'auto') {
    if ($user): ?>
        <p class="footer"><?= htmlspecialchars($user['name']) ?> · <a href="<?= VIP_BASE ?>/logout">Odhlásit</a></p>
<?php endif; ?>
    </div>
<?php if ($user): ?>
    <div id="live-bar" hidden>🔄 Něco se změnilo · Obnovit</div>
    <script nonce="<?= csp_nonce() ?>">
        window.vipLive = (() => {
            const INTERVAL = 15000;
            const mode = <?= json_encode($live) ?>;
            const bar = document.getElementById('live-bar');
            let version = <?= data_version() ?>;
            let lastTouch = 0;
            let pending = false;

            // Back where you were after a reload
            try {
                const y = sessionStorage.getItem('vipScroll');
                if (y !== null) {
                    sessionStorage.removeItem('vipScroll');
                    window.scrollTo(0, +y);
                }
            } catch (e) {}

            const reload = () => {
                try { sessionStorage.setItem('vipScroll', window.scrollY); } catch (e) {}
                location.reload();
            };
            // Typing, or tapped something in the last few seconds
            const busy = () => document.activeElement?.matches('input, textarea, select') || Date.now() - lastTouch < 5000;
            ['pointerdown', 'keydown'].forEach(e => document.addEventListener(e, () => lastTouch = Date.now(), true));
            bar.addEventListener('click', reload);

            function changed() {
                if (mode === 'auto' && !busy()) {
                    reload();
                } else if (mode === 'auto') {
                    pending = true; // Try again on the next check
                } else {
                    bar.hidden = false;
                }
            }

            async function fetchVersion() {
                const response = await fetch('<?= VIP_BASE ?>/version', { cache: 'no-store' });
                return (await response.json()).version;
            }

            async function check() {
                if (document.hidden) return; // Background tab or locked phone: wait until it's back
                try {
                    const latest = await fetchVersion();
                    if (latest !== version || pending) {
                        version = latest;
                        pending = false;
                        changed();
                    }
                } catch (e) {} // Offline for a moment; the next check will catch up
            }

            setInterval(check, INTERVAL);
            document.addEventListener('visibilitychange', check);

            return {
                // After your own save: remember the new version without refreshing yourself
                sync: async () => {
                    try { version = await fetchVersion(); } catch (e) {}
                },
            };
        })();
    </script>
<?php endif; ?>
</body>
</html>
<?php
}

function avatar($user, $class = '') {
    if (!empty($user['photo_url'])) {
        // no-referrer: Telegram doesn't need to know where its pictures are shown
        return '<img class="avatar ' . $class . '" src="' . htmlspecialchars($user['photo_url']) . '" alt="" referrerpolicy="no-referrer">';
    }
    return '<span class="avatar ' . $class . '">' . htmlspecialchars(text_upper(text_cut($user['name'], 1))) . '</span>';
}

// Prints stat items from 'profile' hooks; $class "strip" for the home screen
function stat_cards($stats, $class = '') {
    echo '<div class="stats ' . $class . '">';
    foreach ($stats as $stat) {
        echo '<div class="stat">'
            . '<div class="icon">' . $stat['icon'] . '</div>'
            . '<div class="value">' . htmlspecialchars($stat['value']) . '</div>'
            . '<div class="label">' . htmlspecialchars($stat['label']) . '</div>'
            . (isset($stat['hint']) ? '<div class="hint">' . htmlspecialchars($stat['hint']) . '</div>' : '')
            . '</div>';
    }
    echo '</div>';
}

// 45 s, 3 min 20 s, 2 h 5 min, 1 d 4 h
function format_duration($seconds) {
    $s = (int)round($seconds);
    if ($s < 60) {
        return "$s s";
    }
    if ($s < 3600) {
        return intdiv($s, 60) . ' min' . ($s % 60 ? ' ' . $s % 60 . ' s' : '');
    }
    if ($s < 86400) {
        return intdiv($s, 3600) . ' h ' . intdiv($s % 3600, 60) . ' min';
    }
    return intdiv($s, 86400) . ' d ' . intdiv($s % 86400, 3600) . ' h';
}

function format_percent($part, $total) {
    return $total ? round(100 * $part / $total) . ' %' : '–';
}

function login_page($error) {
    // The widget needs the bot's @username and a full URL to come back to
    $bot = telegram('getMe', []);
    $scheme = ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? 'https' : 'http';
    $login_url = "$scheme://$_SERVER[HTTP_HOST]" . VIP_BASE . '/login';

    page_start(null);
    ?>
        <div class="center">
            <img src="<?= VIP_BASE ?>/logo.png" alt="Dopiju Ti? VIP" style="width: 180px; max-width: 60%; margin-top: 10px;">
            <h2>⭐ Jen pro partu</h2>
            <p class="muted">Přihlas se svým Telegramem. Pustíme tě dál, jestli jsi ve skupině.</p>
            <?php if ($error): ?><p class="error"><?= htmlspecialchars($error) ?></p><?php endif; ?>
            <?php if ($bot): ?>
            <script async nonce="<?= csp_nonce() ?>" src="https://telegram.org/js/telegram-widget.js?22"
                    data-telegram-login="<?= htmlspecialchars($bot['username']) ?>"
                    data-size="large"
                    data-auth-url="<?= htmlspecialchars($login_url) ?>"
                    data-request-access="write"></script>
            <?php else: ?>
            <p class="error">Telegram teď neodpovídá, zkus to za chvíli.</p>
            <?php endif; ?>

            <?php if (dev_login_allowed()): ?>
            <form class="dev" method="post" action="<?= VIP_BASE ?>/login">
                <p>🧪 Testovací režim</p>
                <input type="text" name="dev_name" maxlength="50" value="Tester" placeholder="Jméno testera">
                <button type="submit">Přihlásit jako tester</button>
            </form>
            <?php endif; ?>
        </div>
    <?php
    page_end();
}

function menu_page($user) {
    $greetings = [
        'Kam to dnes bude?',
        'Žízeň je mocná čarodějka.',
        'Pivo neuteče. Ale proč riskovat?',
        'Parta čeká na tvůj signál.',
        'Dnes je ideální den na jedno. Nebo dvě.',
    ];

    // Up to three numbers the modules marked as highlights
    $highlights = [];
    foreach (profile_stats($user['id']) as [, $stats]) {
        foreach ($stats as $stat) {
            if (!empty($stat['highlight'])) {
                $highlights[] = $stat;
            }
        }
    }

    page_start(null, $user);
    ?>
        <div class="hero">
            <?= avatar($user) ?>
            <div>
                <h1>Ahoj, <?= htmlspecialchars(explode(' ', $user['name'])[0]) ?>! 🍻</h1>
                <div class="muted"><?= $greetings[array_rand($greetings)] ?></div>
            </div>
        </div>

        <?php if ($highlights): ?>
        <div class="section-title">Ty v číslech</div>
        <a class="stats-link" href="<?= VIP_BASE ?>/profil"><?php stat_cards(array_slice($highlights, 0, 3), 'strip'); ?></a>
        <?php endif; ?>

        <?php foreach (modules() as $module) {
            if (isset($module['home'])) {
                $module['home']($user);
            }
        } ?>

        <div class="section-title">Menu</div>
        <div class="tiles">
        <?php foreach (modules() as $id => $module): ?>
            <?php if (isset($module['page'])): ?>
            <a class="tile" href="<?= VIP_BASE . '/' . $id ?>">
                <span class="icon"><?= $module['icon'] ?? '⭐' ?></span>
                <b><?= htmlspecialchars($module['title']) ?></b>
                <?php if (isset($module['description'])): ?><small><?= htmlspecialchars($module['description']) ?></small><?php endif; ?>
            </a>
            <?php endif; ?>
        <?php endforeach; ?>
        </div>
    <?php
    page_end($user);
}

function not_found_page($user) {
    http_response_code(404);
    page_start('Nenalezeno', $user);
    echo "        <h2>Tady nic není 🤷</h2>\n";
    page_end($user);
}
