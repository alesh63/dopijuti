<?php
// Every folder in src/modules with a module.php is one VIP feature. module.php
// defines its functions and returns a description of the module:
//
//   return [
//       'title'       => 'Svolat partu',     // Tile in the VIP menu
//       'icon'        => '🍺',
//       'description' => 'Kam a kdy?',
//       'order'       => 10,                 // Position in the menu, lower comes first
//       'page'        => 'hospoda_page',     // fn($user, $subpath): renders /vip/<folder>[/<subpath>]
//                                            //   POSTs there must answer JSON {success, message}
//       'commands'    => ['hospoda' => 'hospoda_command'], // Telegram /commands: fn($message, $args)
//       'button'      => 'hospoda_button',   // Telegram button clicks: fn($query, $data),
//                                            //   returns the popup text; callback_data is "<folder>:<data>"
//       'poll_answer' => 'hospoda_poll_answer', // Votes in polls: fn($answer); every module gets every
//                                            //   vote, so check the poll id is yours
//       'migrations'  => [1 => 'CREATE TABLE hospoda_...'], // Its own tables, prefixed with the folder name
//       'home'        => 'hospoda_home',     // fn($user): prints a card on the VIP home screen
//       'profile'     => 'hospoda_profile',  // fn($user_id): stats for the profile page, a list of
//                                            //   ['icon', 'label', 'value', 'hint' => optional,
//                                            //    'highlight' => true to also show it on the home screen]
//   ];
//
// Everything except 'title' is optional: a module may be web only or Telegram only.
// After saving anything other people see, call data_changed() so their open pages refresh.
function modules() {
    static $modules = null;
    if ($modules === null) {
        $modules = [];
        foreach (glob(__DIR__ . '/../modules/*/module.php') as $file) {
            $modules[basename(dirname($file))] = require $file;
        }
        uasort($modules, fn($a, $b) => ($a['order'] ?? 100) <=> ($b['order'] ?? 100));
    }
    return $modules;
}

// Collects everyone's 'profile' stats for one user: [module id => [module, stats]]
function profile_stats($user_id) {
    $sections = [];
    foreach (modules() as $id => $module) {
        if (isset($module['profile'])) {
            $stats = $module['profile']($user_id);
            if ($stats) {
                $sections[$id] = [$module, $stats];
            }
        }
    }
    return $sections;
}

// Entry point for one Telegram update, from the webhook or from bin/poll.php
function handle_update($update) {
    // Votes carry no chat, but Telegram only reports them for polls the bot sent itself
    if (isset($update['poll_answer'])) {
        foreach (modules() as $module) {
            if (isset($module['poll_answer'])) {
                $module['poll_answer']($update['poll_answer']);
            }
        }
        return;
    }

    $message = $update['message'] ?? null;
    $query   = $update['callback_query'] ?? null;
    $from_chat = $message['chat']['id'] ?? $query['message']['chat']['id'] ?? null;

    // Only the group may use the bot
    if ((string)$from_chat !== (string)config('chat_id')) {
        return;
    }

    // In groups commands may come as /hospoda@NameOfBot
    if ($message && isset($message['from']) && is_string($message['text'] ?? null)
        && preg_match('~^/(\w+)(?:@\w+)?(?:\s+(.*))?$~su', $message['text'], $m)) {
        $command = strtolower($m[1]);
        foreach (modules() as $module) {
            if (isset($module['commands'][$command])) {
                $module['commands'][$command]($message, trim($m[2] ?? ''));
                return;
            }
        }
    } elseif ($query) {
        [$id, $data] = array_pad(explode(':', $query['data'] ?? '', 2), 2, '');
        $handler = modules()[$id]['button'] ?? null;
        $toast = $handler ? $handler($query, $data) : 'Tohle tlačítko už nefunguje.';
        telegram('answerCallbackQuery', ['callback_query_id' => $query['id'], 'text' => (string)$toast]);
    }
}
