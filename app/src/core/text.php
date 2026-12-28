<?php
// Text helpers that understand UTF-8 (Czech letters). They replace the mbstring
// extension, which the official PHP images no longer include since 8.6.

// First $max characters of a text; bytes that are not valid UTF-8 are dropped
function text_cut($text, $max) {
    if (!preg_match('//u', $text)) {
        $text = preg_replace('/[\x80-\xFF]/', '', $text);
    }
    preg_match('/^.{0,' . (int)$max . '}/us', $text, $m);
    return $m[0];
}

function text_lower($text) {
    return strtr(strtolower($text), text_case_map()); // strtolower only touches A-Z
}

function text_upper($text) {
    return strtr(strtoupper($text), array_flip(text_case_map()));
}

// [upper => lower] for European Latin, Greek and Cyrillic letters
function text_case_map() {
    static $map = null;
    if ($map !== null) {
        return $map;
    }
    $map = [];
    // [first upper, last upper, step to the next upper, distance to its lower]
    $ranges = [
        [0x00C0, 0x00D6, 1, 32], [0x00D8, 0x00DE, 1, 32],  // À-Þ without ×
        [0x0100, 0x012E, 2, 1], [0x0132, 0x0136, 2, 1],    // Ā-Į, Ĳ-Ķ
        [0x0139, 0x0147, 2, 1], [0x014A, 0x0176, 2, 1],    // Ĺ-Ň, Ŋ-Ŷ
        [0x0178, 0x0178, 1, -121], [0x0179, 0x017D, 2, 1], // Ÿ, Ź-Ž
        [0x0391, 0x03A1, 1, 32], [0x03A3, 0x03AB, 1, 32],  // Greek
        [0x0400, 0x040F, 1, 80], [0x0410, 0x042F, 1, 32],  // Cyrillic
    ];
    $char = fn($code) => chr(0xC0 | $code >> 6) . chr(0x80 | $code & 0x3F); // All of these take 2 bytes
    foreach ($ranges as [$first, $last, $step, $distance]) {
        for ($code = $first; $code <= $last; $code += $step) {
            $map[$char($code)] = $char($code + $distance);
        }
    }
    return $map;
}
