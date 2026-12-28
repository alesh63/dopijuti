<?php
require __DIR__ . '/../src/core/text.php';
require __DIR__ . '/../src/core/security.php';

// ==========================================
// CONFIGURATION
// ==========================================
$bot_token = getenv('TELEGRAM_BOT_TOKEN'); // Bot Token from BotFather (set in .env)
$chat_id   = getenv('TELEGRAM_CHAT_ID');   // Chat ID from @MyChatInfoBot (set in .env)

$max_text_length   = 100;  // Max characters for drink / venue
$max_name_length   = 50;   // Max characters for the sender's name
$max_photo_bytes   = 10 * 1024 * 1024; // Telegram's own limit for sendPhoto
$per_client_wait   = 60;   // Seconds one client must wait between alerts
$per_client_max    = 4;    // Max alerts from one client within $global_window, so nobody can use up the global limit alone
$global_max_alerts = 15;   // Max alerts from everyone together...
$global_window     = 600;  // ...within this many seconds
// ==========================================

// --- RATE LIMIT ---
// Behind the tunnel/proxy every request comes from the same REMOTE_ADDR, so use the
// forwarded client IP. Those headers can be faked, which is why there is also a
// global limit that nobody can get around.
function client_ip() {
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        return $_SERVER['HTTP_CF_CONNECTING_IP'];
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        // The last one was added by our own proxy, the ones before may be made up
        $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        return trim(end($ips));
    }
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

// One person with IPv6 has a whole /64 network of addresses, so count it as one client.
// Hashed, because the limit file has no need for real addresses.
function client_key() {
    $ip = client_ip();
    $packed = @inet_pton($ip);
    return hash('sha256', $packed !== false && strlen($packed) === 16 ? substr($packed, 0, 8) : $ip);
}

// Returns null if the alert may be sent (and records it), otherwise an error message.
function check_rate_limit($client, $per_client_wait, $per_client_max, $global_max_alerts, $global_window) {
    $file = sys_get_temp_dir() . '/dopijuti_ratelimit.json';
    $fp = fopen($file, 'c+');
    if (!$fp) {
        return null; // Never block alerts just because the limit file is broken
    }
    flock($fp, LOCK_EX);

    $state = json_decode(stream_get_contents($fp), true) ?: [];
    $now = time();
    // Every alert of the last while: [time, client]
    $alerts = array_values(array_filter($state['alerts'] ?? [], fn($a) => $a[0] > $now - $global_window));
    $mine = array_column(array_filter($alerts, fn($a) => $a[1] === $client), 0);

    $error = null;
    $wait = $mine ? max($mine) + $per_client_wait - $now : 0;
    if (count($mine) >= $per_client_max) {
        $wait = max($wait, min($mine) + $global_window - $now);
    }
    if ($wait > 0) {
        $error = "Zpomal! Další poplach můžeš poslat za $wait s.";
    } elseif (count($alerts) >= $global_max_alerts) {
        $error = "Moc poplachů najednou, zkus to za pár minut.";
    } else {
        $alerts[] = [$now, $client];
    }

    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode(['alerts' => $alerts]));
    flock($fp, LOCK_UN);
    fclose($fp);
    return $error;
}

// Calls a Telegram Bot API method; $fields may contain a CURLFile for uploads.
function telegram_request($bot_token, $method, $fields) {
    $ch = curl_init("https://api.telegram.org/bot$bot_token/$method");
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $fields,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $result = curl_exec($ch);
    $curl_error = curl_error($ch); // No curl_close(): deprecated in PHP 8.5, the handle closes itself

    $response = json_decode($result ?: '', true);
    if (!$response || !$response['ok']) {
        error_log("Telegram error ($method): " . ($response['description'] ?? $curl_error ?: $result));
        return false;
    }
    return true;
}

// --- PHP BACKEND: HANDLE THE FORM SUBMISSION ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    // Only our own page may send alerts
    if (!is_same_origin()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Požadavek nepřišel z téhle stránky, obnov ji.']);
        exit;
    }

    // Form fields arrive as multipart/form-data so a photo can be attached.
    // PHP drops the whole body if it exceeds post_max_size, so an empty
    // $_POST with a body means the upload was too big.
    if (empty($_POST) && empty($_FILES)) {
        $too_big = (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
        echo json_encode(['success' => false, 'message' => $too_big ? 'Fotka je moc velká.' : 'No data received']);
        exit;
    }
    $input = $_POST;

    // People never see this field, bots fill in everything. Tell them it worked.
    if (($input['website'] ?? '') !== '') {
        echo json_encode(['success' => true]);
        exit;
    }

    $location = is_string($input['location'] ?? null) ? trim($input['location']) : '';
    $name     = is_string($input['name'] ?? null)     ? trim($input['name'])     : '';
    $drink    = is_string($input['drink'] ?? null)    ? trim($input['drink'])    : '';
    $manual   = is_string($input['manual'] ?? null)   ? trim($input['manual'])   : '';

    $name   = text_cut($name, $max_name_length);
    $drink  = text_cut($drink, $max_text_length);
    $manual = text_cut($manual, $max_text_length);

    // Photo is optional, but if one was sent it must be a real JPEG/PNG/WebP image
    $photo = null;
    $upload = $_FILES['photo'] ?? null;
    // is_int() rejects photo[] arrays, where every field would be an array
    if ($upload && is_int($upload['error']) && $upload['error'] !== UPLOAD_ERR_NO_FILE) {
        $info = $upload['error'] === UPLOAD_ERR_OK ? @getimagesize($upload['tmp_name']) : false;
        $allowed = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];
        if ($upload['error'] === UPLOAD_ERR_INI_SIZE || $upload['size'] > $max_photo_bytes) {
            echo json_encode(['success' => false, 'message' => 'Fotka je moc velká.']);
            exit;
        }
        if (!$info || !isset($allowed[$info[2]])) {
            echo json_encode(['success' => false, 'message' => 'Tohle není fotka (povoleno JPG, PNG, WebP).']);
            exit;
        }
        $photo = new CURLFile($upload['tmp_name'], $allowed[$info[2]], 'drink' . image_type_to_extension($info[2]));
    }

    // GPS must be "lat,lng" with real coordinates, anything else is ignored
    $lat = $lng = null;
    if (preg_match('/^(-?\d{1,2}(?:\.\d+)?),(-?\d{1,3}(?:\.\d+)?)$/', $location, $m)
        && abs((float)$m[1]) <= 90 && abs((float)$m[2]) <= 180) {
        $lat = (float)$m[1];
        $lng = (float)$m[2];
    }

	// 2. ANTI-BOT CHECK
    // If all fields are empty, stop immediately. Do not send to Telegram.
    if ($lat === null && $drink === '' && $manual === '' && $photo === null) {
        echo json_encode(['success' => false, 'message' => 'Empty request']);
        exit;
    }

    $limit_error = check_rate_limit(client_key(), $per_client_wait, $per_client_max, $global_max_alerts, $global_window);
    if ($limit_error) {
        http_response_code(429);
        echo json_encode(['success' => false, 'message' => $limit_error]);
        exit;
    }

    // Build the message (Telegram HTML mode, so htmlspecialchars is the right escaping)
    $message = "🚨 <b>BACHA! Drink v nesnázích!</b> 🚨\n\n";

    if ($name !== '') {
        $message .= "🙋 <b>Hlásí:</b> " . htmlspecialchars($name) . "\n";
    }

    if ($drink !== '') {
        $message .= "🥤 <b>Drink:</b> " . htmlspecialchars($drink) . "\n";
    }

    if ($manual !== '') {
        $message .= "📍 <b>Podnik:</b> " . htmlspecialchars($manual) . "\n";
    }

    if ($lat !== null) {
        $coords = "$lat,$lng";
        $message .= "🗺 <b>GPS souřadnice:</b> " . $coords . "\n";
        $message .= '🔗 <a href="https://www.google.com/maps/search/?api=1&amp;query=' . urlencode($coords) . '">Ukaž na mapě</a>';
    }

    // Send to Telegram: with a photo the message becomes its caption (max 1024 chars,
    // which the length limits above keep us well under)
    if ($photo) {
        $sent = telegram_request($bot_token, 'sendPhoto', [
            'chat_id'    => $chat_id,
            'photo'      => $photo,
            'caption'    => $message,
            'parse_mode' => 'HTML',
        ]);
    } else {
        $sent = telegram_request($bot_token, 'sendMessage', [
            'chat_id'    => $chat_id,
            'text'       => $message,
            'parse_mode' => 'HTML',
        ]);
    }

    if ($sent) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Telegram Error']);
    }
    exit; // Stop running the script here
}

send_csp();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0"> 
    <title>Dopiju Ti?</title>
    
    <link rel="icon" type="image/png" href="stepo_favicon.png">
    <link rel="apple-touch-icon" href="stepo_favicon.png">
<style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            margin: 0;
            /* DARK MODE BACKGROUND */
            background-color: #121212; 
            color: #e0e0e0;
            text-align: center;
        }
        .container {
            /* DARK MODE CONTAINER */
            background: #1e1e1e;
            padding: 2rem;
            border-radius: 15px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.5);
            max-width: 400px;
            width: 90%;
        }
        img.logo {
            max-width: 225px;
            margin-bottom: 20px;
			border-radius: 15px;
        }
        input {
            width: 100%;
            padding: 12px;
            margin: 10px 0;
            border-radius: 8px;
            box-sizing: border-box;
            font-size: 16px;
            /* DARK MODE INPUTS */
            background-color: #2d2d2d;
            border: 1px solid #444;
            color: #ffffff;
        }
        input::placeholder {
            color: #888;
        }
        button {
            width: 100%;
            background-color: #007bff;
            color: white;
            padding: 15px;
            border: none;
            border-radius: 8px;
            font-size: 18px;
            font-weight: bold;
            cursor: pointer;
            margin-top: 10px;
            transition: background 0.2s;
        }
        button:hover { background-color: #0056b3; }
        button:disabled { background-color: #555; cursor: not-allowed; }
        
        .photo-buttons { display: flex; gap: 10px; margin-top: 10px; }
        .photo-buttons label {
            flex: 1;
            padding: 12px;
            border-radius: 8px;
            border: 1px dashed #555;
            background-color: #2d2d2d;
            color: #ccc;
            cursor: pointer;
            font-size: 16px;
        }
        .photo-buttons label:hover { border-color: #4da3ff; }
        .photo-buttons input { display: none; }
        #preview { display: none; position: relative; margin-top: 10px; }
        #preview img { max-width: 100%; max-height: 220px; border-radius: 8px; }
        #preview button {
            position: absolute;
            top: 6px;
            right: 6px;
            width: auto;
            margin: 0;
            padding: 4px 10px;
            font-size: 14px;
            background-color: rgba(0,0,0,0.7);
        }

        #status { margin-top: 20px; font-weight: bold; color: #bbb; }
        
        a { color: #4da3ff; text-decoration: none; }
        a:hover { text-decoration: underline; }

        a.vip {
            position: absolute;
            top: 12px;
            right: 12px;
            padding: 6px 12px;
            border: 1px solid #444;
            border-radius: 20px;
            background: #1e1e1e;
            color: #ffd54f;
            font-size: 14px;
            font-weight: bold;
        }
        a.vip:hover { border-color: #ffd54f; text-decoration: none; }
    </style>
</head>
<body>

    <a href="/vip/" class="vip" title="Jen pro partu">⭐ VIP</a>

    <div class="container">
        <img src="stepo1_small.png" class="logo" alt="Beer">
        
		<p>Už to nezvládáš a je tady riziko, že by drink zůstal nedopitý? Ne, dokud jsem tady já!</p>
        <h2>Dopiju Ti?</h2>
		
        <input type="text" id="name" maxlength="50" autocomplete="nickname" placeholder="Kdo? (tvoje jméno)">
        <input type="text" id="drink" maxlength="100" placeholder="Co? (typ drinku)">
        <input type="text" id="manual" maxlength="100" placeholder="Kde? (jméno podniku)">

        <!-- Trap for bots, see the PHP part -->
        <div style="position: absolute; left: -9999px;" aria-hidden="true">
            <input type="text" id="website" tabindex="-1" autocomplete="off">
        </div>

        <!-- capture opens the camera directly; without it the phone offers its gallery -->
        <div class="photo-buttons">
            <label>📷 Vyfotit<input type="file" id="photo-camera" accept="image/*" capture="environment"></label>
            <label>🖼️ Z galerie<input type="file" id="photo-gallery" accept="image/*"></label>
        </div>
        <div id="preview">
            <img id="preview-img" alt="Náhled fotky">
            <button type="button" id="preview-remove">✕ Odebrat</button>
        </div>

        <button id="btn">📍 NAHLAŠ GPS LOKACI</button>
        
        <div id="status"></div>
		<p>Sdílej zkušenosti a zážitky s touto službou na <a href="https://instagram.com/explore/tags/dopijuti" target="_blank">#DopijuTi</a></p>
		
    </div>

    <script nonce="<?= csp_nonce() ?>">
        const btn = document.getElementById('btn');
        const status = document.getElementById('status');
        const nameInput = document.getElementById('name');
        const preview = document.getElementById('preview');
        const previewImg = document.getElementById('preview-img');
        let photo = null; // Shrunk photo (Blob) ready to upload

        // Remember the name on this phone so it only has to be typed once
        try { nameInput.value = localStorage.getItem('dopijuti_name') || ''; } catch (e) {}

        // Phone photos are several MB; shrink to max 1600px JPEG before uploading.
        // If the browser can't decode the file, send the original and let the server decide.
        function shrinkPhoto(file) {
            return new Promise((resolve) => {
                const url = URL.createObjectURL(file);
                const img = new Image();
                img.onload = () => {
                    const scale = Math.min(1, 1600 / Math.max(img.width, img.height));
                    const canvas = document.createElement('canvas');
                    canvas.width = Math.round(img.width * scale);
                    canvas.height = Math.round(img.height * scale);
                    canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
                    URL.revokeObjectURL(url);
                    canvas.toBlob((blob) => resolve(blob || file), 'image/jpeg', 0.85);
                };
                img.onerror = () => { URL.revokeObjectURL(url); resolve(file); };
                img.src = url;
            });
        }

        async function onPhotoChosen(event) {
            const file = event.target.files[0];
            event.target.value = ''; // Allow choosing the same file again later
            if (!file) return;
            status.textContent = "Zpracovávám fotku...";
            photo = await shrinkPhoto(file);
            if (previewImg.src) URL.revokeObjectURL(previewImg.src);
            previewImg.src = URL.createObjectURL(photo);
            preview.style.display = 'block';
            status.textContent = "";
        }

        document.getElementById('photo-camera').addEventListener('change', onPhotoChosen);
        document.getElementById('photo-gallery').addEventListener('change', onPhotoChosen);
        document.getElementById('preview-remove').addEventListener('click', () => {
            photo = null;
            preview.style.display = 'none';
        });

        btn.addEventListener('click', () => {
            const drink = document.getElementById('drink').value;
            const manual = document.getElementById('manual').value;
            try { localStorage.setItem('dopijuti_name', nameInput.value.trim()); } catch (e) {}

            // Simple validation
            if (!drink && !manual) {
                // If you want to force them to type something, uncomment this:
                // status.textContent = "Napiš aspoň drink nebo lokaci!";
                // return;
            }

            btn.disabled = true;
            status.textContent = "Zjišťuji GPS...";

            // 1. Try GPS first
            if (navigator.geolocation) {
                navigator.geolocation.getCurrentPosition(
                    (position) => {
                        const coords = position.coords.latitude + "," + position.coords.longitude;
                        sendData(coords, drink, manual);
                    },
                    (error) => {
                        // GPS failed or denied, send without coords
                        status.textContent = "GPS nedostupná, posílám manuálně zadané info...";
                        sendData("", drink, manual);
                    },
                    // Some phones never answer without a timeout, leaving the button stuck
                    { timeout: 15000, maximumAge: 60000 }
                );
            } else {
                // No GPS support
                sendData("", drink, manual);
            }
        });

        function sendData(coords, drink, manual) {
            status.textContent = photo ? "Odesílám i s fotkou..." : "Odesílám...";

            const form = new FormData();
            form.append('location', coords);
            form.append('name', nameInput.value);
            form.append('drink', drink);
            form.append('manual', manual);
            form.append('website', document.getElementById('website').value);
            if (photo) form.append('photo', photo, 'drink.jpg');

            // Post to self (index.php) - relative path solves Proxy issues!
            fetch('', {
                method: 'POST',
                body: form
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    status.textContent = "✅ Odesláno! Pomoc je na cestě.";
                    status.style.color = "green";
                } else {
                    status.textContent = "❌ Chyba: " + data.message;
                    status.style.color = "red";
                    btn.disabled = false;
                }
            })
            .catch(err => {
                status.textContent = "❌ Chyba sítě.";
                btn.disabled = false;
            });
        }
    </script>
</body>
</html>