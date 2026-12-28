<?php
// Protection shared by the public page and VIP

// One random value per request: only <script nonce="..."> tags of ours may run,
// so a script smuggled into a page by someone else does nothing
function csp_nonce() {
    static $nonce = null;
    return $nonce ??= base64_encode(random_bytes(16));
}

// Call before any HTML. The other headers, same for every file, are in apache.conf.
function send_csp() {
    header('Content-Security-Policy: ' . implode('; ', [
        "default-src 'none'",
        "script-src 'nonce-" . csp_nonce() . "'",
        "style-src 'self' 'unsafe-inline'",
        "img-src 'self' blob: data: https:",      // Telegram photos, photo preview
        "connect-src 'self'",
        "manifest-src 'self'",
        "frame-src https://oauth.telegram.org",   // The login button
        "form-action 'self'",
        "base-uri 'none'",
        "frame-ancestors 'none'",
    ]));
}

// Did this request come from our own page? Other sites, including our own subdomains
// (which the browser counts as the same site for cookies), must not send forms here.
function is_same_origin() {
    if (isset($_SERVER['HTTP_SEC_FETCH_SITE'])) {
        return $_SERVER['HTTP_SEC_FETCH_SITE'] === 'same-origin';
    }
    // Older browsers, and plain http, only send Origin
    $origin = parse_url($_SERVER['HTTP_ORIGIN'] ?? '');
    if (empty($origin['host'])) {
        return false;
    }
    $host = $origin['host'] . (isset($origin['port']) ? ":$origin[port]" : '');
    return strcasecmp($host, $_SERVER['HTTP_HOST'] ?? '') === 0;
}
