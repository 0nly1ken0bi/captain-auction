<?php
declare(strict_types=1);

// Shared page frame. Pages are static shells: everything live comes from api.php,
// so pages still load (and explain the problem) even if the database is unreachable.

function e(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Asset URL with its modification time, so browsers fetch a new copy after each deploy. */
function asset(string $path): string
{
    $file = __DIR__ . '/../' . $path;
    return $path . '?v=' . (is_file($file) ? filemtime($file) : '1');
}

/** True where the server opens /room as room.php (.htaccess marks it with CA_CLEAN; the dev server too). */
function clean_urls(): bool
{
    return !empty($_SERVER['CA_CLEAN']) || !empty($_SERVER['REDIRECT_CA_CLEAN']);
}

/** A page's address, without ".php" where clean addresses work. */
function page_url(string $page): string
{
    return clean_urls() ? $page : $page . '.php';
}

/** The build.json the deploy workflow stamps into app/. Local copies have none. */
function build_file(): ?array
{
    static $data = false;
    if ($data === false) {
        $file = __DIR__ . '/build.json';
        $read = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $data = is_array($read) ? $read : null;
    }
    return $data;
}

/**
 * Public repository: source, build history and the place to ask for help or removal.
 * A deployed copy links to the repo it was deployed from (stamped as owner/name in build.json),
 * so someone running their own copy links to their own repo. Local copies link to the original.
 */
define('CA_REPO_URL', (function (): string {
    $repo = (string) (build_file()['repo'] ?? '');
    return preg_match('#^[A-Za-z0-9-]+/[A-Za-z0-9._-]+$#', $repo)
        ? 'https://github.com/' . $repo
        : 'https://github.com/0nly1ken0bi/captain-auction';
})());

/** The deployed build. Local copies have none. */
function build_info(): ?array
{
    $data = build_file();
    if ($data === null || !isset($data['run'])) {
        return null;
    }
    return [
        'run' => (int) $data['run'],
        'sha' => preg_replace('/[^0-9a-f]/', '', (string) ($data['sha'] ?? '')),
        'at'  => preg_replace('/[^0-9-]/', '', (string) ($data['at'] ?? '')),
    ];
}

/** $counts (home page only): ['live' => int, 'run' => int] from site_counts(), shown at the right of the top bar. */
function page_start(string $title, string $pageName, ?array $counts = null): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: SAMEORIGIN');
    $fullTitle = $title === '' ? 'Captain Auction' : $title . ' · Captain Auction';
    ?>
<!doctype html>
<html lang="en" data-theme="dark"<?= clean_urls() ? ' data-clean="1"' : '' ?>>
<head>
<meta charset="utf-8">
<?php if (clean_urls()): ?>
<script>
// An old link ending in .php: show the clean address instead (same page, no new request).
(function () {
  var p = location.pathname;
  if (/\.php$/.test(p) && history.replaceState) {
    history.replaceState(null, '', p.replace(/(^|\/)index\.php$/, '$1').replace(/\.php$/, '') + location.search + location.hash);
  }
})();
</script>
<?php endif; ?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="description" content="Run a player draft auction: captains bid tokens to build their teams.">
<meta name="robots" content="noindex">
<title><?= e($fullTitle) ?></title>
<link rel="icon" href="<?= e(asset('assets/favicon.svg')) ?>" type="image/svg+xml">
<script>
(function () {
  try {
    var theme = localStorage.getItem('ca.theme');
    if (theme !== 'light' && theme !== 'dark') {
      theme = window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark';
    }
    document.documentElement.setAttribute('data-theme', theme);
  } catch (e) {}
})();
</script>
<link rel="stylesheet" href="<?= e(asset('assets/css/app.css')) ?>">
</head>
<body class="page-<?= e($pageName) ?>">
<header class="topbar">
  <div class="topbar-left">
  <a class="brand" href="./">
    <span class="brand-mark" aria-hidden="true">
      <svg viewBox="0 0 24 24" width="22" height="22"><path d="M14.5 3.5l6 6-2.1 2.1-1.4-1.4-4.6 4.6 1.4 1.4-2.1 2.1-6-6 2.1-2.1 1.4 1.4 4.6-4.6-1.4-1.4z M3 19.5l5.2-5.2 1.5 1.5L4.5 21z M12 21h9v-2h-9z" fill="currentColor"/></svg>
    </span>
    <span class="brand-name">Captain<b>Auction</b></span>
  </a>
  <?php if ($counts !== null): ?>
  <span class="nav-stats">
    <?php if ($counts['live'] > 0): ?>
    <span class="nav-stat nav-stat-live" title="Auctions running right now"><span class="nav-stat-dot" aria-hidden="true"></span><b><?= e(format_count($counts['live'])) ?></b><span>live</span></span>
    <span class="nav-stats-sep" aria-hidden="true"></span>
    <?php endif; ?>
    <span class="nav-stat nav-stat-total" title="Auctions run on Captain Auction"><b><?= e(format_count($counts['run'])) ?></b><span>total</span></span>
  </span>
  <?php endif; ?>
  </div>
  <nav class="topnav">
    <?php $build = build_info(); if ($build): ?>
    <a class="nav-build" href="<?= e(CA_REPO_URL . '/commit/' . $build['sha']) ?>" target="_blank" rel="noopener" title="<?= e('Deployed ' . $build['at']) ?>"><?= e($build['sha']) ?></a>
    <?php else: ?>
    <span class="nav-build">local</span>
    <?php endif; ?>
    <span class="nav-sep" aria-hidden="true"></span>
    <a class="nav-link" href="<?= e(page_url('history')) ?>">Past auctions</a>
    <button type="button" class="icon-btn" id="theme-toggle" aria-label="Switch light or dark theme" title="Switch theme">
      <svg class="icon-sun" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><circle cx="12" cy="12" r="4.5" fill="currentColor"/><g stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 2v2.5M12 19.5V22M2 12h2.5M19.5 12H22M4.9 4.9l1.8 1.8M17.3 17.3l1.8 1.8M4.9 19.1l1.8-1.8M17.3 6.7l1.8-1.8"/></g></svg>
      <svg class="icon-moon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M20 14.5A8.5 8.5 0 0 1 9.5 4a8.5 8.5 0 1 0 10.5 10.5z" fill="currentColor"/></svg>
    </button>
  </nav>
</header>
<?php
}

function page_end(array $scripts = []): void
{
    ?>
<footer class="site-foot">
  <a href="<?= e(page_url('privacy')) ?>">Privacy</a>
  <a href="<?= e(page_url('terms')) ?>">Terms</a>
  <a href="<?= e(CA_REPO_URL) ?>/issues" target="_blank" rel="noopener">Help</a>
</footer>
<div class="toasts" id="toasts" aria-live="polite"></div>
<script src="<?= e(asset('assets/js/common.js')) ?>"></script>
<?php foreach ($scripts as $script): ?>
<script src="<?= e(asset('assets/js/' . $script)) ?>"></script>
<?php endforeach; ?>
</body>
</html>
<?php
}
