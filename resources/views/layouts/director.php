<?php
/**
 * ДОБАВЛЕНО (09.12.2026, раунд 230): отдельный layout панели директора.
 * Не переиспользует layouts/main.php — у директора нет рабочего меню
 * ЦОК/служб, только просмотр. Визуальный стиль (фиолетовая шапка, табло,
 * схема перрона) — из прототипа "HUMO-Stoyanki" сотрудников УИТ.
 */
$user    = $auth_user ?? null;
$isAdmin = ($user['role_code'] ?? '') === 'admin';
// раунд 231: "В систему" — всем, у кого есть рабочий интерфейс (не директору)
$showBack = ($user['role_code'] ?? '') !== 'director';
$subtitle = $subtitle ?? 'Панель директора · Форма А';
$v = static fn(string $f) => @filemtime(BASE_PATH . '/public/assets/director/' . $f) ?: time();
$initials = '';
foreach (preg_split('/\s+/u', trim((string)($user['full_name'] ?? $user['username'] ?? ''))) as $p) {
    if ($p !== '' && mb_strlen($initials) < 2) { $initials .= mb_strtoupper(mb_substr($p, 0, 1)); }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars(\App\Core\Csrf::token()) ?>">
    <meta name="theme-color" content="#6d28d9">
    <title><?= e($title ?? 'Панель директора') ?> — HUMO AIRPORT</title>
    <link rel="stylesheet" href="/assets/director/director.css?v=<?= $v('director.css') ?>">
</head>
<body class="<?= !empty($board) ? 'board' : '' ?>" data-state-url="<?= e($stateUrl ?? '/director/state') ?>" data-tablo="<?= !empty($tabloOnly) ? '1' : '0' ?>">
<header><div class="sky"><svg class="trail" viewBox="0 0 600 120" preserveAspectRatio="none" aria-hidden="true"><path d="M0 100 C150 90 300 40 560 20" stroke="rgba(255,255,255,.45)" stroke-width="2" stroke-dasharray="6 8" fill="none"/></svg><div class="hdr">
  <div class="brand">
    <div class="brand-txt"><span class="kick">Toshkent · Humo</span><b>HUMO AIRPORT</b><span><?= e($subtitle) ?></span></div>
    <div class="fly"><svg class="icon" viewBox="0 0 24 24"><path d="M17.8 19.2 16 11l3.5-3.5C21 6 21.5 4 21 3c-1-.5-3 0-4.5 1.5L13 8 4.8 6.2c-.5-.1-.9.1-1.1.5l-.3.5c-.2.5-.1 1 .3 1.3L9 12l-2 3H4l-1 1 3 2 2 3 1-1v-3l3-2 3.5 5.3c.3.4.8.5 1.3.3l.5-.2c.4-.3.6-.7.5-1.2z"/></svg></div>
  </div>
  <div class="right">
    <div class="clock"><b id="clock">--:--</b><small id="date">--</small></div>
    <div class="hdr-actions">
      <span class="upd" id="upd" title="Данные обновляются автоматически каждые 30 секунд"><i></i><span>обновлено —</span></span>
      <button class="btn" id="btn-board" type="button"><svg class="icon" viewBox="0 0 24 24"><rect x="2" y="4" width="20" height="13" rx="2"/><path d="M8 21h8M12 17v4"/></svg><span id="board-lbl">Табло</span></button>
      <?php if ($showBack): ?>
      <a class="btn" href="/dashboard"><svg class="icon" viewBox="0 0 24 24"><path d="M15 18l-6-6 6-6"/></svg><span>В систему</span></a>
      <?php endif; ?>
      <span class="me-chip" title="<?= e($user['full_name'] ?? '') ?>"><span class="av"><?= e($initials ?: 'Д') ?></span><span class="me-name"><?= e($user['full_name'] ?? $user['username'] ?? '') ?></span></span>
      <a class="btn" href="/logout" title="Выйти"><svg class="icon" viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/></svg></a>
    </div>
  </div>
</div></div></header>

<main>
<?= $content ?>
</main>
<div class="tip" id="tip" role="tooltip"></div>
<script src="/assets/director/director.js?v=<?= $v('director.js') ?>"></script>
</body>
</html>
