<?php
declare(strict_types=1);
/**
 * Admin shell: icons, layout, and the small components every screen reuses.
 * Plain HTML + CSS + a little JS. No build step, no framework, no external assets.
 */
require_once __DIR__ . '/i18n.php';

function icon(string $name, int $size = 20, string $class = ''): string {
    static $p = [
        'dashboard' => 'M3 3h7v7H3zM14 3h7v4h-7zM14 11h7v10h-7zM3 14h7v7H3z',
        'inbox' => 'M21 15a2 2 0 0 1-2 2H8l-4 4V5a2 2 0 0 1 2-2h13a2 2 0 0 1 2 2z',
        'pipeline' => 'M4 4h4v16H4zM10 4h4v10h-4zM16 4h4v13h-4z',
        'users' => 'M17 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75',
        'catalog' => 'M3 21h18M5 21V8l7-5 7 5v13M9 21v-6h6v6',
        'book' => 'M4 19.5A2.5 2.5 0 0 1 6.5 17H20M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z',
        'template' => 'M21 11.5a8.4 8.4 0 0 1-9 8.4 8.5 8.5 0 0 1-3.9-.9L3 21l1.9-5.1A8.4 8.4 0 0 1 12 3a8.4 8.4 0 0 1 9 8.5zM8 10h8M8 14h5',
        'settings' => 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-2.9 1.2V21a2 2 0 1 1-4 0v-.1A1.7 1.7 0 0 0 7 19.4a1.7 1.7 0 0 0-1.9.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0-1.2-2.9H1a2 2 0 1 1 0-4h.1A1.7 1.7 0 0 0 2.6 7a1.7 1.7 0 0 0-.3-1.9l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.9.3H7a1.7 1.7 0 0 0 1-1.5V1a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 2.9 1.2l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.9V7a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z',
        'activity' => 'M22 12h-4l-3 9L9 3l-3 9H2',
        'search' => 'M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16zM21 21l-4.3-4.3',
        'send' => 'M22 2L11 13M22 2l-7 20-4-9-9-4 20-7z',
        'mic' => 'M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3zM19 10v2a7 7 0 0 1-14 0v-2M12 19v4M8 23h8',
        'image' => 'M3 3h18v18H3zM8.5 10a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zM21 15l-5-5L5 21',
        'file' => 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M9 15h6M9 11h3',
        'phone' => 'M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.6a2 2 0 0 1-.5 2.1L8.1 9.6a16 16 0 0 0 6 6l1.2-1.2a2 2 0 0 1 2.1-.5c.8.3 1.7.6 2.6.7a2 2 0 0 1 1.7 2z',
        'check' => 'M20 6L9 17l-5-5',
        'check-double' => 'M1 12l4 4L14 7M12 15l2 2L23 8',
        'clock' => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20zM12 6v6l4 2',
        'alert' => 'M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0zM12 9v4M12 17h.01',
        'plus' => 'M12 5v14M5 12h14',
        'more' => 'M12 13a1 1 0 1 0 0-2 1 1 0 0 0 0 2zM19 13a1 1 0 1 0 0-2 1 1 0 0 0 0 2zM5 13a1 1 0 1 0 0-2 1 1 0 0 0 0 2z',
        'close' => 'M18 6L6 18M6 6l12 12',
        'menu' => 'M3 12h18M3 6h18M3 18h18',
        'sun' => 'M12 17a5 5 0 1 0 0-10 5 5 0 0 0 0 10zM12 1v2M12 21v2M4.2 4.2l1.4 1.4M18.4 18.4l1.4 1.4M1 12h2M21 12h2M4.2 19.8l1.4-1.4M18.4 5.6l1.4-1.4',
        'moon' => 'M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z',
        'globe' => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20zM2 12h20M12 2a15 15 0 0 1 0 20 15 15 0 0 1 0-20z',
        'user' => 'M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8z',
        'tag' => 'M20.6 13.4L12 22l-9-9V3h10l7.6 7.6a2 2 0 0 1 0 2.8zM7.5 7.5h.01',
        'eye' => 'M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12zM12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6z',
        'download' => 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3',
        'upload' => 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M17 8l-5-5-5 5M12 3v12',
        'trash' => 'M3 6h18M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6',
        'edit' => 'M12 20h9M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z',
        'star' => 'M12 2l3.1 6.3 7 1-5 4.9 1.2 6.8L12 17.8 5.7 21l1.2-6.8-5-4.9 7-1z',
        'whatsapp' => 'M20.5 3.5A11 11 0 0 0 3.2 17.3L2 22l4.8-1.2A11 11 0 1 0 20.5 3.5zM8.5 7.5c.2-.4.4-.5.7-.5h.5c.2 0 .4 0 .6.5l.8 1.8c.1.2 0 .4-.1.5l-.5.6c-.1.2-.2.3 0 .6.5.8 1.2 1.5 2.1 2 .3.2.4.1.6-.1l.6-.7c.2-.2.3-.2.5-.1l1.8.9c.3.1.4.3.4.5 0 .5-.2 1.4-.8 1.8-.5.4-1.3.6-2 .4-1.7-.5-3.6-1.7-4.9-3.3-1-1.2-1.6-2.5-1.6-3.4 0-.8.2-1.4.6-1.8z',
        'instagram' => 'M7 2h10a5 5 0 0 1 5 5v10a5 5 0 0 1-5 5H7a5 5 0 0 1-5-5V7a5 5 0 0 1 5-5zM12 16a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM17.5 6.5h.01',
        'messenger' => 'M12 2A9.6 9.6 0 0 0 2 11.5c0 3 1.4 5.7 3.6 7.5V22l3.3-1.8c.9.3 1.9.4 3.1.4A9.6 9.6 0 0 0 22 11.5 9.6 9.6 0 0 0 12 2zM6.5 14l4.2-4.5 2.2 2.2 4.3-2.2-4.2 4.5-2.2-2.2z',
        'external' => 'M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6M15 3h6v6M10 14L21 3',
        'chevron-down' => 'M6 9l6 6 6-6',
        'chevron-left' => 'M15 18l-6-6 6-6',
        'chevron-right' => 'M9 18l6-6-6-6',
        'refresh' => 'M23 4v6h-6M1 20v-6h6M3.5 9a9 9 0 0 1 14.9-3.4L23 10M1 14l4.6 4.4A9 9 0 0 0 20.5 15',
        'sparkles' => 'M12 3l1.9 4.6L18.5 9.5 13.9 11.4 12 16l-1.9-4.6L5.5 9.5l4.6-1.9zM19 15l.9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9z',
        'building' => 'M4 21V4a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v17M15 9h4a1 1 0 0 1 1 1v11M8 7h3M8 11h3M8 15h3M2 21h20',
        'calendar' => 'M8 2v4M16 2v4M3 6h18a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1zM2 11h20',
        'pin' => 'M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0zM12 13a3 3 0 1 0 0-6 3 3 0 0 0 0 6z',
        'zap' => 'M13 2L3 14h8l-1 8 10-12h-8z',
        'shield' => 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z',
        'filter' => 'M22 3H2l8 9.5V19l4 2v-8.5z',
        'flag' => 'M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1zM4 22v-7',
        'logout' => 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9',
    ];
    $d = $p[$name] ?? $p['alert'];
    $filled = in_array($name, ['whatsapp', 'messenger', 'star'], true);
    return '<svg class="icon ' . h($class) . '" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="' . ($filled ? 'currentColor' : 'none') . '" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $d . '"/></svg>';
}

function channel_icon(string $channel, int $size = 14): string {
    $map = ['whatsapp' => 'whatsapp', 'instagram' => 'instagram', 'messenger' => 'messenger'];
    return icon($map[$channel] ?? 'inbox', $size, 'ch-' . $channel);
}

function avatar(string $name, string $seed = '', int $size = 36): string {
    $initials = '';
    $parts = preg_split('/\s+/u', trim($name)) ?: [];
    foreach (array_slice($parts, 0, 2) as $w) $initials .= mb_substr($w, 0, 1);
    if ($initials === '') $initials = '#';
    $h = crc32($seed !== '' ? $seed : $name) % 360;
    return '<span class="avatar" style="--h:' . $h . ';width:' . $size . 'px;height:' . $size . 'px;font-size:' . round($size * 0.38) . 'px">' . h(mb_strtoupper($initials)) . '</span>';
}

function badge(string $text, string $tone = 'neutral'): string {
    return '<span class="badge badge-' . h($tone) . '">' . h($text) . '</span>';
}
function mode_badge(string $mode): string {
    if ($mode === 'ai') return '<span class="badge badge-ai">' . icon('sparkles', 12) . ' ' . h(t('filter_ai')) . '</span>';
    if ($mode === 'human') return '<span class="badge badge-human">' . icon('user', 12) . ' ' . h(t('filter_human')) . '</span>';
    return '<span class="badge badge-paused">' . icon('clock', 12) . ' ' . h(t('mode_paused')) . '</span>';
}
function status_icon(string $status): string {
    return match ($status) {
        'queued' => '<span class="tick tick-queued" title="' . h(t('queued')) . '">' . icon('clock', 12) . '</span>',
        'sent' => '<span class="tick" title="' . h(t('sent')) . '">' . icon('check', 13) . '</span>',
        'delivered' => '<span class="tick tick-ok" title="' . h(t('delivered')) . '">' . icon('check-double', 14) . '</span>',
        'read' => '<span class="tick tick-read" title="' . h(t('read')) . '">' . icon('check-double', 14) . '</span>',
        'failed' => '<span class="tick tick-fail" title="' . h(t('failed')) . '">' . icon('alert', 13) . '</span>',
        default => '',
    };
}
function empty_state(string $titleKey, string $hintKey, string $iconName = 'inbox', string $actionHtml = ''): string {
    return '<div class="empty"><div class="empty-icon">' . icon($iconName, 30) . '</div><h3>' . h(t($titleKey)) . '</h3><p>' . h(t($hintKey)) . '</p>' . $actionHtml . '</div>';
}
function flash_html(): string {
    if (empty($_SESSION['flash'])) return '';
    [$m, $type] = $_SESSION['flash']; unset($_SESSION['flash']);
    return '<div class="toast toast-' . h($type) . '" role="status">' . icon($type === 'err' ? 'alert' : 'check', 18) . '<div>' . nl2br(h($m)) . '</div></div>';
}
function kpi(string $label, string $value, string $sub = '', string $iconName = 'activity', string $tone = ''): string {
    return '<div class="kpi ' . h($tone) . '"><div class="kpi-top"><span class="kpi-label">' . h($label) . '</span><span class="kpi-icon">' . icon($iconName, 16) . '</span></div>'
         . '<div class="kpi-value">' . h($value) . '</div>' . ($sub !== '' ? '<div class="kpi-sub">' . h($sub) . '</div>' : '') . '</div>';
}


/** One message bubble. Used by the inbox page and by the polling endpoint. */
function msg_bubble_html(array $m, array $conv, ?array $me = null): string {
    $dir = $m['direction'] === 'out' ? 'out' : 'in';
    $cls = 'bubble ' . $dir;
    if ($m['sender'] === 'human') $cls .= ' human';
    if ($m['kind'] === 'system') $cls .= ' system';
    $who = '';
    if ($m['sender'] === 'human') $who = '<div class="who">' . h($me && (int)$me['id'] === (int)($m['sender_admin_id'] ?? 0) ? t('you') : (string)($m['sender_name'] ?? t('filter_human'))) . '</div>';
    elseif ($m['sender'] === 'agent') $who = '<div class="who">' . h(t('filter_ai')) . '</div>';
    $body = '';
    $kind = (string)$m['kind'];
    if (in_array($kind, ['image', 'sticker'], true) && !empty($m['media_path'])) {
        $body .= '<a href="media.php?m=' . (int)$m['id'] . '" target="_blank" rel="noopener"><img class="thumb" loading="lazy" src="media.php?m=' . (int)$m['id'] . '" alt=""></a>';
    }
    if (in_array($kind, ['voice', 'audio'], true)) {
        $body .= '<div class="voice-row">' . icon('mic', 15) . ($m['media_path']
            ? '<audio controls preload="none" src="media.php?m=' . (int)$m['id'] . '"></audio>'
            : '<span class="muted">' . h(t('voice_note')) . '</span>') . '</div>';
        if (!empty($m['transcript'])) $body .= '<div class="transcript">' . h(mb_substr((string)$m['transcript'], 0, 600)) . '</div>';
    }
    if ($kind === 'document' && !empty($m['media_path'])) {
        $body .= '<div class="voice-row">' . icon('file', 15) . '<a class="link" href="media.php?m=' . (int)$m['id'] . '" target="_blank" rel="noopener">' . h($m['body'] ?: t('document')) . '</a></div>';
    }
    if ($kind === 'template') $body .= '<span class="badge badge-info">' . icon('template', 11) . ' ' . h((string)($m['template_name'] ?? 'template')) . '</span> ';
    $text = (string)$m['body'];
    if ($kind !== 'voice' || trim($text) !== '[voice note]') {
        if (in_array($kind, ['image', 'sticker'], true)) $text = (string)($m['caption'] ?? '');
        if ($kind !== 'document' && trim($text) !== '') $body .= '<div dir="auto">' . nl2br(h($text)) . '</div>';
    }
    $meta = '<div class="meta">' . h(date('H:i', strtotime((string)$m['created_at']))) . ($dir === 'out' ? status_icon((string)$m['status']) : '');
    if ($dir === 'out' && $m['status'] === 'failed' && !empty($m['error'])) $meta .= '<span class="tick tick-fail" title="' . h((string)$m['error']) . '">' . icon('alert', 12) . '</span>';
    $meta .= '</div>';
    return '<div class="' . $cls . '" data-id="' . (int)$m['id'] . '">' . $who . $body . $meta . '</div>';
}

/** Page shell. $opts: title, subtitle, actions (html), body_class, hide_nav */
function ui_head(string $title, array $opts = []): void {
    $b = cur_brokerage();
    $lang = ui_lang(); $dir = ui_dir();
    $theme = (string)($_SESSION['theme'] ?? 'light');
    $user = admin_user();
    $unread = $b ? unread_total((int)$b['id']) : 0;
    $brand = $b['brand_color'] ?? '#0f766e';
    $page = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $nav = [
        ['index.php', 'dashboard', 'dashboard'],
        ['inbox.php', 'inbox', 'inbox', $unread],
        ['pipeline.php', 'pipeline', 'pipeline'],
        ['leads.php', 'leads', 'users'],
        ['tasks.php', 'tasks', 'clock'],
        ['catalog.php', 'catalog', 'catalog'],
        ['kb.php', 'knowledge', 'book'],
        ['templates.php', 'templates', 'template'],
        ['ai.php', 'ai_control', 'activity'],
        ['brokerages.php', 'brokerages', 'building'],
        ['settings.php', 'settings', 'settings'],
        ['team.php', 'team', 'user'],
        ['diagnostics.php', 'diagnostics', 'shield'],
    ];
    $roleNow = (string)($user['role'] ?? 'owner');
    if ($roleNow !== 'owner') $nav = array_values(array_filter($nav, fn($n) => $n[0] !== 'team.php'));
    if ($roleNow === 'agent') $nav = array_values(array_filter($nav, fn($n) => in_array($n[0], ROLE_PAGES_AGENT, true)));
    echo '<!doctype html><html lang="' . h($lang) . '" dir="' . h($dir) . '" data-theme="' . h($theme) . '"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="robots" content="noindex,nofollow">'
       . '<meta name="color-scheme" content="light dark"><title>' . h($title) . ' · ASK CRM</title>'
       . '<link rel="stylesheet" href="../assets/app.css?v=' . h(ASK_VERSION) . '">'
       . '<link rel="icon" href="data:image/svg+xml,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><rect width="24" height="24" rx="6" fill="' . $brand . '"/><path d="M6 16V8h3.5a2.5 2.5 0 0 1 0 5H8" stroke="white" stroke-width="1.8" fill="none"/><circle cx="16.5" cy="14.5" r="1.6" fill="white"/></svg>') . '">'
       . '<style>:root{--brand:' . h($brand) . '}</style></head><body class="' . h($opts['body_class'] ?? '') . '">';
    echo '<div class="app">';
    // sidebar
    echo '<aside class="sidebar" id="sidebar"><div class="sidebar-head">'
       . '<a class="brand" href="index.php"><span class="brand-mark">' . icon('building', 18) . '</span><span class="brand-text"><b>ASK</b><small>' . h(t('app_tagline')) . '</small></span></a>'
       . '<button class="icon-btn only-mobile" data-nav-close aria-label="' . h(t('close')) . '">' . icon('close', 18) . '</button></div>';
    echo '<nav class="nav">';
    foreach ($nav as $n) {
        [$file, $key, $ic] = $n;
        $count = $n[3] ?? 0;
        $active = $page === $file ? ' active' : '';
        echo '<a class="nav-item' . $active . '" href="' . h($file) . '">' . icon($ic, 18) . '<span>' . h(t($key)) . '</span>'
           . ($count > 0 ? '<em class="nav-badge">' . (int)$count . '</em>' : '') . '</a>';
    }
    echo '</nav>';
    if ($b) {
        echo '<div class="sidebar-brand-note"><span class="dot"></span>' . h($b['name']) . '</div>';
    }
    echo '<div class="sidebar-foot"><a class="nav-item" href="logout.php">' . icon('logout', 18) . '<span>' . h(t('logout')) . '</span></a></div>';
    echo '</aside><div class="nav-scrim" data-nav-close></div>';
    // topbar
    echo '<div class="shell"><header class="topbar"><button class="icon-btn only-mobile" data-nav-open aria-label="menu">' . icon('menu', 20) . '</button>';
    echo '<div class="topbar-title"><h1>' . h($opts['title'] ?? $title) . '</h1>' . (!empty($opts['subtitle']) ? '<p>' . h($opts['subtitle']) . '</p>' : '') . '</div>';
    echo '<div class="topbar-actions">';
    if (count(brokerages_for_admin()) > 1) {
        echo '<form class="brokerage-switch" method="post" action="index.php">' . csrf_field()
           . '<select name="bid" data-autosubmit aria-label="' . h(t('switch_brokerage')) . '">';
        foreach (brokerages_for_admin() as $br) {
            echo '<option value="' . (int)$br['id'] . '"' . ((int)($b['id'] ?? 0) === (int)$br['id'] ? ' selected' : '') . '>' . h($br['name']) . '</option>';
        }
        echo '</select><input type="hidden" name="action" value="select">' . icon('chevron-down', 14) . '</form>';
    }
    echo '<a class="icon-btn" href="?lang=' . ($lang === 'ar' ? 'en' : 'ar') . '" title="' . h(t('language')) . '" aria-label="' . h(t('language')) . '">' . icon('globe', 18) . '<span class="lang-chip">' . strtoupper($lang) . '</span></a>';
    echo '<button class="icon-btn" data-theme-toggle title="' . h(t('dark_mode')) . '" aria-label="' . h(t('dark_mode')) . '">' . icon('moon', 18) . '</button>';
    echo '<span class="user-chip" title="' . h((string)($user['display_name'] ?: $user['username'] ?? '')) . '">' . avatar((string)($user['display_name'] ?: ($user['username'] ?? '?')), 'u' . (int)($user['id'] ?? 0), 28) . '</span>';
    echo '</div></header><main class="content">' . flash_html();
    if (!empty($opts['actions'])) echo '<div class="page-actions">' . $opts['actions'] . '</div>';
}

function ui_foot(array $boot = []): void {
    echo '</main></div></div>';
    echo '<script type="application/json" id="ask-boot">' . json_encode($boot + ['lang' => ui_lang(), 'dir' => ui_dir(), 'version' => ASK_VERSION], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>';
    echo '<script src="../assets/app.js?v=' . h(ASK_VERSION) . '" defer></script></body></html>';
}
