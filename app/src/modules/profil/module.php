<?php
// Můj profil: the stats every module reports through its 'profile' hook,
// one section per module. New modules show up here on their own.

function profil_page($user, $subpath) {
    if ($subpath !== '') {
        not_found_page($user);
        return;
    }
    $sections = profile_stats($user['id']);

    page_start('Můj profil', $user);
    ?>
        <div class="hero center">
            <?= avatar($user, 'big') ?>
            <h1><?= htmlspecialchars($user['name']) ?></h1>
            <?php if ($user['username']): ?><div class="muted">@<?= htmlspecialchars($user['username']) ?></div><?php endif; ?>
        </div>

        <?php if (!$sections): ?>
        <div class="card center muted" style="margin-top: 25px;">
            Zatím tu nic není. Svolej partu nebo odpověz na akci a statistiky se začnou plnit. 🍺
        </div>
        <?php endif; ?>

        <?php foreach ($sections as [$module, $stats]): ?>
        <div class="section-title"><?= $module['icon'] ?? '' ?> <?= htmlspecialchars($module['title']) ?></div>
        <?php stat_cards($stats); ?>
        <?php endforeach; ?>

        <div class="section-title">🏅 Odznaky</div>
        <div class="card center muted">Už brzy…</div>
    <?php
    page_end($user);
}

return [
    'title'       => 'Můj profil',
    'icon'        => '👤',
    'description' => 'Statistiky a odznaky',
    'order'       => 90,
    'page'        => 'profil_page',
];
