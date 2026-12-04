<?php
/**
 * Drop-in photo & video gallery for shared hosting.
 *
 * Put this file in a folder that contains your album folders:
 *
 *   public_html/photos/
 *     index.php          <- this file
 *     2026-11 Wedding/   <- album (photos + videos)
 *     Birthday Party/    <- album
 *       Cake/            <- nested folders become sub-albums
 *
 * Every folder is an album. Upload a new folder and it shows up on the next page load.
 * Requires PHP 7.4+. The GD extension is used for thumbnails if present (optional).
 */

// ------------------------------------------------------------------ settings
// Put your own values in config.php next to this file (see config.sample.php).
// Anything set there wins over the defaults below, and survives updates to index.php.
if (is_file(__DIR__ . '/config.php')) require __DIR__ . '/config.php';

defined('SITE_TITLE')     || define('SITE_TITLE', 'Jones Clan Albums');
defined('THUMB_SIZE')     || define('THUMB_SIZE', 480);       // longest edge of grid thumbnails, px
defined('THUMB_QUALITY')  || define('THUMB_QUALITY', 80);     // JPEG quality for thumbnails
defined('THUMB_DIR')      || define('THUMB_DIR', '.thumbs');  // cache folder, created next to this file
defined('SLIDE_SECONDS')  || define('SLIDE_SECONDS', 5);      // slideshow delay for photos (videos play to the end)
defined('NEW_BADGE_DAYS') || define('NEW_BADGE_DAYS', 7);     // albums changed within this many days get a "New" badge
defined('SORT_ALBUMS')    || define('SORT_ALBUMS', 'newest'); // 'newest' (recently uploaded first) or 'name'
defined('PASSWORD')       || define('PASSWORD', '');          // password everyone needs to view, '' = public
// Admin (delete and send). Set it with set-admin-password.sh; '' = no admin login.
defined('ADMIN_PASSWORD_HASH') || define('ADMIN_PASSWORD_HASH', '');

const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp'];
const VIDEO_EXT = ['mp4', 'm4v', 'webm', 'mov', 'ogv'];
const SKIP_DIRS = [THUMB_DIR, 'cgi-bin', '@eaDir', '__MACOSX'];

// ------------------------------------------------------------------ bootstrap
$BASE = realpath(__DIR__);
@ini_set('memory_limit', '512M');

// Sessions are only started for people who log in, so ordinary visitors get no cookie.
const SESSION_NAME = 'gallery_session';
function start_session() {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name(SESSION_NAME);
    session_set_cookie_params(['path' => '/', 'httponly' => true, 'secure' => $https, 'samesite' => 'Lax']);
    session_start();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
if (PASSWORD !== '' || isset($_COOKIE[SESSION_NAME]) || isset($_POST['action'])) start_session();

$IS_ADMIN  = ADMIN_PASSWORD_HASH !== '' && !empty($_SESSION['gallery_admin']);
$CAN_VIEW  = PASSWORD === '' || $IS_ADMIN || !empty($_SESSION['gallery_ok']);
$action    = $_POST['action'] ?? '';

function csrf_ok() {
    return isset($_POST['csrf'], $_SESSION['csrf']) && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']);
}
function back_url() {
    $b = (string)($_POST['back'] ?? '?');
    return ($b !== '' && $b[0] === '?') ? $b : '?';
}

// First-time admin setup without a command line: turn a chosen password into the line for
// config.php. This only displays text; it changes nothing, so it's safe to leave reachable.
if ($action === 'makehash' && ADMIN_PASSWORD_HASH === '') {
    $pw1 = (string)($_POST['password'] ?? '');
    $pw2 = (string)($_POST['password2'] ?? '');
    $setupError = $pw1 !== $pw2 ? "The passwords don't match."
                : (strlen($pw1) < 8 ? 'Use at least 8 characters.' : '');
    $setupLine = $setupError ? null
               : "define('ADMIN_PASSWORD_HASH', " . var_export(password_hash($pw1, PASSWORD_DEFAULT), true) . ");";
    render_login(false, true, ['error' => $setupError, 'line' => $setupLine]);
    exit;
}

if ($action === 'login') {
    $pw = (string)($_POST['password'] ?? '');
    if (ADMIN_PASSWORD_HASH !== '' && password_verify($pw, ADMIN_PASSWORD_HASH)) {
        session_regenerate_id(true);
        $_SESSION['gallery_admin'] = true;
        $_SESSION['gallery_ok'] = true;
        header('Location: ' . back_url());
        exit;
    }
    if (PASSWORD !== '' && hash_equals(PASSWORD, $pw)) {
        session_regenerate_id(true);
        $_SESSION['gallery_ok'] = true;
        header('Location: ' . back_url());
        exit;
    }
    sleep(1); // slow down password guessing
    render_login(true, isset($_GET['login']));
    exit;
}

if ($action === 'logout' && csrf_ok()) {
    $_SESSION = [];
    session_destroy();
    setcookie(SESSION_NAME, '', ['expires' => time() - 3600, 'path' => '/']);
    header('Location: ' . back_url());
    exit;
}

if (isset($_GET['login']) && !$IS_ADMIN) {
    render_login(false, true);
    exit;
}

if (!$CAN_VIEW) {
    render_login(false, false);
    exit;
}

// ------------------------------------------------------------------ helpers
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function ext_of($name) { return strtolower(pathinfo($name, PATHINFO_EXTENSION)); }
function is_image($name) { return in_array(ext_of($name), IMAGE_EXT, true); }
function is_video($name) { return in_array(ext_of($name), VIDEO_EXT, true); }

/** URL for a file relative to this script, each path segment encoded. */
function file_url($rel) {
    return implode('/', array_map('rawurlencode', explode('/', $rel)));
}

function album_url($rel) { return '?album=' . rawurlencode($rel); }

function thumb_url($rel, $mtime) {
    return '?thumb=' . rawurlencode($rel) . '&v=' . $mtime;
}

/**
 * Turn a user-supplied relative path into a safe absolute path inside $BASE.
 * Returns null if it escapes the base folder, is hidden, or does not exist.
 */
function safe_path($rel) {
    global $BASE;
    $rel = trim(str_replace('\\', '/', (string)$rel), '/');
    if ($rel === '') return $BASE;
    foreach (explode('/', $rel) as $seg) {
        if ($seg === '' || $seg === '.' || $seg === '..' || $seg[0] === '.') return null;
    }
    $abs = realpath($BASE . '/' . $rel);
    if ($abs === false) return null;
    if ($abs !== $BASE && strpos($abs, $BASE . DIRECTORY_SEPARATOR) !== 0) return null;
    return $abs;
}

function rel_of($abs) {
    global $BASE;
    return ltrim(str_replace('\\', '/', substr($abs, strlen($BASE))), '/');
}

/** Scan one folder: returns ['dirs' => [...], 'media' => [...]] */
function scan_folder($abs) {
    $dirs = [];
    $media = [];
    $items = @scandir($abs);
    if ($items === false) return ['dirs' => [], 'media' => []];
    foreach ($items as $name) {
        if ($name === '' || $name[0] === '.') continue;
        $path = $abs . '/' . $name;
        if (is_dir($path)) {
            if (in_array($name, SKIP_DIRS, true)) continue;
            $dirs[] = $name;
        } elseif (is_image($name) || is_video($name)) {
            $media[] = $name;
        }
    }
    natcasesort($media);
    return ['dirs' => $dirs, 'media' => array_values($media)];
}

/** Summary of an album folder for the album list (cover, counts, newest mtime). */
function album_info($abs) {
    $scan  = scan_folder($abs);
    $cover = null;
    $photos = 0; $videos = 0;
    $newest = filemtime($abs);
    foreach ($scan['media'] as $name) {
        if (is_video($name)) $videos++; else $photos++;
        $m = @filemtime($abs . '/' . $name);
        if ($m > $newest) $newest = $m;
        if ($cover === null && is_image($name)) $cover = $name;
    }
    if ($cover === null && $scan['media']) $cover = $scan['media'][0]; // video-only album
    $coverRel = null; $coverMtime = 0;
    if ($cover !== null) {
        $coverRel = rel_of($abs . '/' . $cover);
        $coverMtime = (int)@filemtime($abs . '/' . $cover);
    } else {
        // No media directly inside: borrow a cover from the first sub-album.
        foreach ($scan['dirs'] as $d) {
            $sub = album_info($abs . '/' . $d);
            if ($sub['cover']) { $coverRel = $sub['cover']; $coverMtime = $sub['coverMtime']; break; }
        }
    }
    return [
        'name'       => basename($abs),
        'rel'        => rel_of($abs),
        'cover'      => $coverRel,
        'coverMtime' => $coverMtime,
        'photos'     => $photos,
        'videos'     => $videos,
        'subs'       => count($scan['dirs']),
        'mtime'      => $newest,
    ];
}

function sort_albums(&$albums) {
    usort($albums, function ($a, $b) {
        if (SORT_ALBUMS === 'newest' && $a['mtime'] !== $b['mtime']) return $b['mtime'] <=> $a['mtime'];
        return strnatcasecmp($a['name'], $b['name']);
    });
}

// ------------------------------------------------------------------ thumbnails
if (isset($_GET['thumb'])) {
    serve_thumb((string)$_GET['thumb']);
    exit;
}

function thumb_cache_file($abs) {
    global $BASE;
    $key = md5(rel_of($abs) . '|' . filemtime($abs) . '|' . filesize($abs) . '|' . THUMB_SIZE);
    return $BASE . '/' . THUMB_DIR . '/' . substr($key, 0, 2) . '/' . $key . '.jpg';
}

// ------------------------------------------------------------------ admin: delete
if ($action === 'delete') {
    header('Content-Type: application/json');
    if (!$IS_ADMIN || !csrf_ok()) {
        http_response_code(403);
        echo json_encode(['error' => 'Your admin login has expired. Reload the page and log in again.']);
        exit;
    }
    $files = $_POST['files'] ?? [];
    if (!is_array($files)) $files = [$files];
    $deleted = 0; $failed = [];
    foreach ($files as $rel) {
        $abs = safe_path((string)$rel);
        if ($abs === null || !is_file($abs) || !(is_image($abs) || is_video($abs))) {
            $failed[] = basename((string)$rel);
            continue;
        }
        $thumb = thumb_cache_file($abs);
        if (@unlink($abs)) {
            $deleted++;
            if (is_file($thumb)) @unlink($thumb);
        } else {
            $failed[] = basename($abs);
        }
    }
    $out = ['deleted' => $deleted, 'failed' => $failed];
    if ($failed) {
        $out['error'] = 'Could not delete: ' . implode(', ', array_slice($failed, 0, 10))
            . (count($failed) > 10 ? ' and ' . (count($failed) - 10) . ' more' : '')
            . '. The web server needs write permission on the album folder.';
    }
    echo json_encode($out);
    exit;
}

function serve_thumb($rel) {
    global $BASE;
    $abs = safe_path($rel);
    if ($abs === null || !is_file($abs) || !is_image($abs)) { http_response_code(404); exit; }

    $ext = ext_of($abs);
    $canResize = extension_loaded('gd') && in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true);
    if (!$canResize) { redirect_original($rel); }

    $mtime = filemtime($abs);
    $cacheDir = $BASE . '/' . THUMB_DIR;
    $cacheFile = thumb_cache_file($abs);

    if (is_file($cacheFile)) { send_jpeg_file($cacheFile, $mtime); }

    $img = load_image($abs, $ext);
    if (!$img) { redirect_original($rel); }
    $img = fix_orientation($img, $abs, $ext);

    $w = imagesx($img); $hgt = imagesy($img);
    $scale = min(1, THUMB_SIZE / max($w, $hgt));
    $tw = max(1, (int)round($w * $scale)); $th = max(1, (int)round($hgt * $scale));
    $thumb = imagecreatetruecolor($tw, $th);
    imagefill($thumb, 0, 0, imagecolorallocate($thumb, 32, 32, 32)); // background for transparent PNGs
    imagecopyresampled($thumb, $img, 0, 0, 0, 0, $tw, $th, $w, $hgt);
    imagedestroy($img);

    if (!is_dir(dirname($cacheFile))) @mkdir(dirname($cacheFile), 0755, true);
    if (@imagejpeg($thumb, $cacheFile, THUMB_QUALITY)) {
        @file_put_contents($cacheDir . '/.htaccess', "Options -Indexes\n");
        imagedestroy($thumb);
        send_jpeg_file($cacheFile, $mtime);
    }
    // Cache folder not writable: send the thumbnail straight from memory.
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=31536000, immutable');
    imagejpeg($thumb, null, THUMB_QUALITY);
    imagedestroy($thumb);
    exit;
}

function load_image($abs, $ext) {
    switch ($ext) {
        case 'jpg': case 'jpeg': return @imagecreatefromjpeg($abs);
        case 'png':  return @imagecreatefrompng($abs);
        case 'gif':  return @imagecreatefromgif($abs);
        case 'webp': return function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($abs) : false;
        case 'bmp':  return function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($abs) : false;
    }
    return false;
}

/** Phone photos store rotation in EXIF; apply it so thumbnails are upright. */
function fix_orientation($img, $abs, $ext) {
    if (!in_array($ext, ['jpg', 'jpeg'], true) || !function_exists('exif_read_data')) return $img;
    $exif = @exif_read_data($abs);
    $o = $exif['Orientation'] ?? 1;
    $rotate = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
    if ($rotate) {
        $r = imagerotate($img, $rotate, 0);
        if ($r) { imagedestroy($img); $img = $r; }
    }
    return $img;
}

function send_jpeg_file($file, $mtime) {
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: public, max-age=31536000, immutable');
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    readfile($file);
    exit;
}

function redirect_original($rel) {
    header('Location: ' . file_url(trim(str_replace('\\', '/', $rel), '/')), true, 302);
    exit;
}

// ------------------------------------------------------------------ page data
$albumRel = isset($_GET['album']) ? trim(str_replace('\\', '/', (string)$_GET['album']), '/') : '';
$albumAbs = safe_path($albumRel);
if ($albumAbs === null || !is_dir($albumAbs)) {
    http_response_code(404);
    $albumRel = '';
    $albumAbs = $BASE;
    $notFound = true;
}
$isRoot = ($albumAbs === $BASE);
$scan = scan_folder($albumAbs);

$subAlbums = [];
foreach ($scan['dirs'] as $d) $subAlbums[] = album_info($albumAbs . '/' . $d);
sort_albums($subAlbums);

$items = [];
foreach ($scan['media'] as $name) {
    $abs = $albumAbs . '/' . $name;
    $rel = rel_of($abs);
    $mtime = (int)@filemtime($abs);
    $video = is_video($name);
    $items[] = [
        'type'  => $video ? 'video' : 'image',
        'src'   => file_url($rel),
        'rel'   => $rel,
        'thumb' => $video ? null : thumb_url($rel, $mtime),
        'name'  => $name,
        'mime'  => $video ? video_mime($name) : null,
    ];
}

function video_mime($name) {
    $map = ['mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm',
            'mov' => 'video/mp4', 'ogv' => 'video/ogg'];
    // .mov from phones is H.264/HEVC in a QuickTime box; "video/mp4" lets Chrome/Firefox try it.
    return $map[ext_of($name)] ?? 'video/mp4';
}

// Breadcrumbs
$crumbs = [['name' => SITE_TITLE, 'url' => '?']];
if (!$isRoot) {
    $acc = '';
    foreach (explode('/', $albumRel) as $seg) {
        $acc = $acc === '' ? $seg : $acc . '/' . $seg;
        $crumbs[] = ['name' => $seg, 'url' => album_url($acc)];
    }
}
$pageTitle = $isRoot ? SITE_TITLE : basename($albumAbs) . ' · ' . SITE_TITLE;
$countPhotos = count(array_filter($items, fn($i) => $i['type'] === 'image'));
$countVideos = count($items) - $countPhotos;

function count_label($photos, $videos, $subs = 0) {
    $p = [];
    if ($subs)   $p[] = $subs . ' album' . ($subs == 1 ? '' : 's');
    if ($photos) $p[] = $photos . ' photo' . ($photos == 1 ? '' : 's');
    if ($videos) $p[] = $videos . ' video' . ($videos == 1 ? '' : 's');
    return $p ? implode(' · ', $p) : 'Empty';
}

// ------------------------------------------------------------------ login page
function render_login($error, $adminMode, $setup = null) {
    $back = (string)($_POST['back'] ?? $_GET['back'] ?? '?');
    if ($back === '' || $back[0] !== '?') $back = '?';
    $notSetUp = $adminMode && ADMIN_PASSWORD_HASH === '';
    ?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title><?= h(($adminMode ? 'Admin login · ' : '') . SITE_TITLE) ?></title>
<style>
  body{margin:0;min-height:100vh;display:grid;place-items:center;background:#111;color:#eee;font:16px system-ui,sans-serif}
  form{background:#1c1c1c;padding:2rem;border-radius:12px;display:grid;gap:.75rem;width:min(340px,90vw)}
  input,button{font:inherit;padding:.7rem;border-radius:8px;border:1px solid #333;background:#111;color:#eee}
  button{background:#e8e8e8;color:#111;border:0;cursor:pointer;font-weight:600}
  .err{color:#ff8a80;font-size:.9rem} .muted{color:#999;font-size:.9rem;margin:0}
  a{color:#bbb;font-size:.9rem;text-align:center} code{color:#ffd166}
  textarea{font:12px ui-monospace,monospace;background:#111;color:#ffd166;border:1px solid #333;border-radius:8px;padding:.6rem;height:90px;resize:none}
  ol{margin:0;padding-left:1.2rem;color:#ccc;font-size:.9rem;display:grid;gap:.4rem}
  .wide{width:min(560px,92vw)}
</style></head><body>
<form method="post">
  <h1 style="margin:0 0 .25rem;font-size:1.3rem"><?= h(SITE_TITLE) ?></h1>
  <?php if ($notSetUp && !empty($setup['line'])):
      $hasConfig = is_file(__DIR__ . '/config.php');
      $paste = $hasConfig ? $setup['line'] : "<?php\n" . $setup['line'] . "\n"; ?>
    <p class="muted">Last step: save this in <code>config.php</code> using your host's File Manager.</p>
    <ol>
      <?php if ($hasConfig): ?>
        <li>Open <code>config.php</code> (next to <code>index.php</code>) for editing.</li>
        <li>Add this line at the end, on a line of its own:</li>
      <?php else: ?>
        <li>Create a new file named <code>config.php</code> in the same folder as <code>index.php</code>.</li>
        <li>Put exactly this in it:</li>
      <?php endif ?>
    </ol>
    <textarea readonly onfocus="this.select()"><?= h($paste) ?></textarea>
    <button type="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value).then(()=>this.textContent='Copied')">Copy</button>
    <ol start="3"><li>Save the file, then come back and log in with your new password.</li></ol>
    <a href="?login=1">Go to admin login</a>
    <script>document.querySelector('form').classList.add('wide')</script>
  <?php elseif ($notSetUp): ?>
    <p class="muted">Admin login isn't set up yet. Choose an admin password (at least 8 characters).</p>
    <input type="hidden" name="action" value="makehash">
    <input type="password" name="password" placeholder="New admin password" autocomplete="new-password" minlength="8" autofocus required>
    <input type="password" name="password2" placeholder="Type it again" autocomplete="new-password" minlength="8" required>
    <?php if (!empty($setup['error'])): ?><div class="err"><?= h($setup['error']) ?></div><?php endif ?>
    <button>Continue</button>
    <p class="muted">Nothing is saved yet: the next page shows a line to paste into <code>config.php</code>.
      (With command-line access you can run <code>./set-admin-password.sh</code> instead.)</p>
  <?php else: ?>
    <?php if ($adminMode): ?><p class="muted">Admin login</p><?php endif ?>
    <input type="hidden" name="action" value="login">
    <input type="hidden" name="back" value="<?= h($back) ?>">
    <input type="password" name="password" placeholder="Password" autocomplete="current-password" autofocus required>
    <?php if ($error): ?><div class="err">Wrong password.</div><?php endif ?>
    <button><?= $adminMode ? 'Log in' : 'Open' ?></button>
  <?php endif ?>
  <?php if ($adminMode && PASSWORD === ''): ?><a href="<?= h($back) ?>">Back to albums</a><?php endif ?>
</form></body></html>
<?php }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex">
<title><?= h($pageTitle) ?></title>
<script>try { document.documentElement.dataset.view = localStorage.getItem('albumView') === 'list' ? 'list' : 'grid'; } catch (e) {}</script>
<style>
  :root{--bg:#0f0f10;--panel:#1a1a1c;--line:#2a2a2d;--text:#ececec;--muted:#9a9aa0;--accent:#ffd166;--gap:6px}
  *{box-sizing:border-box}
  [hidden]{display:none!important}
  html,body{margin:0;background:var(--bg);color:var(--text);font:15px/1.45 system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
  a{color:inherit;text-decoration:none}
  header{position:sticky;top:0;z-index:5;background:rgba(15,15,16,.88);backdrop-filter:blur(10px);
         border-bottom:1px solid var(--line);padding:.8rem clamp(1rem,3vw,2rem);display:flex;align-items:center;gap:1rem;flex-wrap:wrap}
  .crumbs{display:flex;flex-wrap:wrap;gap:.35rem;align-items:center;font-size:1.05rem;flex:1;min-width:0}
  .crumbs a{color:var(--muted)} .crumbs a:hover{color:var(--text)}
  .crumbs .sep{color:#555}
  .crumbs .cur{font-weight:600}
  .meta{color:var(--muted);font-size:.9rem}
  .btn{background:var(--panel);border:1px solid var(--line);color:var(--text);border-radius:999px;padding:.45rem .9rem;
       font:inherit;font-size:.9rem;cursor:pointer;display:inline-flex;align-items:center;gap:.4rem}
  .btn:hover{background:#242427}
  main{padding:clamp(.75rem,2vw,1.5rem) clamp(.5rem,2vw,2rem) 3rem}
  h2.section{font-size:.8rem;text-transform:uppercase;letter-spacing:.08em;color:var(--muted);margin:.5rem .25rem 1rem;font-weight:600}

  /* Album cards */
  .albums{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:1.1rem;margin-bottom:2rem}
  .album{display:block;border-radius:12px;overflow:hidden;background:var(--panel);transition:transform .15s}
  .album:hover{transform:translateY(-2px)}
  .album .cover{aspect-ratio:4/3;background:#222;position:relative;overflow:hidden}
  .album .cover img,.album .cover video{width:100%;height:100%;object-fit:cover;display:block}
  .album .cover .empty{position:absolute;inset:0;display:grid;place-items:center;color:#555;font-size:2.5rem}
  .album .info{padding:.7rem .85rem .8rem}
  .album .title{font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .album .count{color:var(--muted);font-size:.85rem}
  .badge{position:absolute;top:.6rem;left:.6rem;background:var(--accent);color:#111;font-size:.72rem;font-weight:700;
         padding:.15rem .5rem;border-radius:999px;letter-spacing:.03em}

  /* Media grid */
  .grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:var(--gap)}
  @media (max-width:520px){.grid{grid-template-columns:repeat(3,1fr);gap:3px}}
  .tile{position:relative;aspect-ratio:1;background:#1d1d1f;overflow:hidden;cursor:zoom-in;border-radius:4px;border:0;padding:0}
  .tile img,.tile video{width:100%;height:100%;object-fit:cover;display:block;transition:transform .25s,opacity .3s}
  .tile img{opacity:0} .tile img.loaded{opacity:1}
  .tile:hover img,.tile:hover video{transform:scale(1.04)}
  .tile .vid{position:absolute;right:.4rem;bottom:.4rem;background:rgba(0,0,0,.6);border-radius:999px;width:26px;height:26px;
             display:grid;place-items:center;pointer-events:none}
  .tile .vid svg{width:12px;height:12px;fill:#fff;margin-left:2px}
  .notice{background:var(--panel);border:1px dashed var(--line);border-radius:12px;padding:2rem;text-align:center;color:var(--muted)}

  /* Lightbox */
  .lb{position:fixed;inset:0;background:#000;z-index:50;display:none;touch-action:none}
  .lb.open{display:block}
  .lb .stage{position:absolute;inset:0;display:flex;align-items:center;justify-content:center}
  .lb .stage img,.lb .stage video{max-width:100vw;max-height:100vh;max-height:100dvh;object-fit:contain;display:block;user-select:none;-webkit-user-drag:none}
  .lb .stage .spinner{position:absolute;width:38px;height:38px;border:3px solid #444;border-top-color:#ddd;border-radius:50%;animation:spin 1s linear infinite}
  @keyframes spin{to{transform:rotate(360deg)}}
  .lb .bar{position:absolute;left:0;right:0;top:0;display:flex;align-items:center;gap:.5rem;padding:.6rem .8rem;
           background:linear-gradient(rgba(0,0,0,.65),transparent);transition:opacity .3s;z-index:2}
  .lb .bar .name{flex:1;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;color:#ccc;font-size:.9rem}
  .lb .ib{background:rgba(255,255,255,.08);border:0;color:#fff;width:40px;height:40px;border-radius:50%;cursor:pointer;
          display:grid;place-items:center;flex:none}
  .lb .ib:hover{background:rgba(255,255,255,.18)}
  .lb .ib svg{width:20px;height:20px;fill:none;stroke:#fff;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
  .lb .ib.on{background:var(--accent)} .lb .ib.on svg{stroke:#111}
  .lb .nav{position:absolute;top:50%;transform:translateY(-50%);z-index:2;width:52px;height:52px;transition:opacity .3s}
  .lb .prev{left:.6rem} .lb .next{right:.6rem}
  .lb .progress{position:absolute;left:0;bottom:0;height:3px;background:var(--accent);width:0;z-index:2}
  .lb.idle .bar,.lb.idle .nav{opacity:0}
  .lb.idle{cursor:none}
  @media (hover:none){.lb .nav{display:none}}

  /* Grid / list switch */
  .seg{display:inline-flex;background:var(--panel);border:1px solid var(--line);border-radius:999px;padding:2px}
  .seg button{background:none;border:0;color:var(--muted);border-radius:999px;padding:.35rem .7rem;cursor:pointer;
              display:inline-flex;align-items:center;gap:.35rem;font:inherit;font-size:.85rem}
  .seg button svg{width:15px;height:15px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round}
  .seg button[aria-pressed=true]{background:#2e2e32;color:var(--text)}
  [data-view=list] .albums{grid-template-columns:1fr;gap:0;background:var(--panel);border-radius:12px;overflow:hidden;max-width:900px}
  [data-view=list] .album{border-radius:0;border-bottom:1px solid var(--line);transform:none}
  [data-view=list] .album:last-child{border-bottom:0}
  [data-view=list] .album:hover{background:#222226}
  [data-view=list] .album .cover{display:none}
  [data-view=list] .album .info{display:flex;align-items:baseline;gap:1rem;padding:.8rem 1rem}
  [data-view=list] .album .title{flex:1;min-width:0}
  [data-view=list] .album .count{flex:none;font-size:.8rem}
  .album .title .new{display:none;background:var(--accent);color:#111;font-size:.65rem;font-weight:700;padding:.1rem .4rem;border-radius:999px;margin-left:.5rem;vertical-align:middle}
  [data-view=list] .album .title .new{display:inline}
  @media (max-width:520px){[data-view=list] .album .count{display:none}}

  /* Admin */
  .lock{color:var(--muted);display:inline-grid;place-items:center;width:34px;height:34px;border-radius:50%}
  .lock:hover{color:var(--text);background:var(--panel)}
  .lock svg,.btn svg.i{width:16px;height:16px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
  .admin-tag{font-size:.72rem;font-weight:700;letter-spacing:.05em;color:#111;background:var(--accent);border-radius:999px;padding:.15rem .55rem}
  .btn.danger{color:#ff8a80} .btn.danger:hover{background:#3a1f1f}
  .btn[disabled]{opacity:.45;cursor:default}
  .selbar{position:sticky;top:var(--hdr,60px);z-index:4;display:none;align-items:center;gap:.6rem;flex-wrap:wrap;
          background:#232327;border-bottom:1px solid var(--line);padding:.6rem clamp(1rem,3vw,2rem)}
  body.selecting .selbar{display:flex}
  .selbar .n{flex:1;font-weight:600}
  body.selecting .tile{cursor:pointer}
  body.selecting .tile::after{content:"";position:absolute;top:.4rem;left:.4rem;width:22px;height:22px;border-radius:50%;
          border:2px solid #fff;background:rgba(0,0,0,.3);box-shadow:0 0 3px rgba(0,0,0,.6)}
  body.selecting .tile.sel::after{background:var(--accent) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath d='M5 12l5 5 9-10' fill='none' stroke='%23111' stroke-width='3'/%3E%3C/svg%3E") center/14px no-repeat;border-color:var(--accent)}
  body.selecting .tile.sel img,body.selecting .tile.sel video{opacity:.6;transform:scale(.92)}
  @media (max-width:640px){
    header{gap:.5rem}
    body:has(#selectBtn) .crumbs,body:has(#playAll) .crumbs{flex-basis:100%}
    header .meta{display:none}
    .btn{padding:.4rem .75rem}
    .selbar{gap:.4rem}
    .selbar .n{flex-basis:100%;white-space:nowrap}
  }
  dialog{background:var(--panel);color:var(--text);border:1px solid var(--line);border-radius:14px;padding:1.4rem;width:min(520px,92vw)}
  dialog::backdrop{background:rgba(0,0,0,.6)}
  dialog h3{margin:0 0 .4rem;font-size:1.1rem} dialog p{margin:0 0 .8rem;color:var(--muted);font-size:.9rem}
  dialog textarea{width:100%;height:120px;background:#111;color:var(--text);border:1px solid var(--line);border-radius:8px;padding:.6rem;font:12px ui-monospace,monospace;resize:vertical}
  dialog .row{display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.9rem;justify-content:flex-end}
</style>
</head>
<body>
<header>
  <nav class="crumbs">
    <?php foreach ($crumbs as $i => $c): ?>
      <?php if ($i) echo '<span class="sep">›</span>'; ?>
      <?php if ($i === count($crumbs) - 1): ?><span class="cur"><?= h($c['name']) ?></span>
      <?php else: ?><a href="<?= h($c['url']) ?>"><?= h($c['name']) ?></a><?php endif ?>
    <?php endforeach ?>
  </nav>
  <?php if ($items): ?>
    <span class="meta"><?= h(count_label($countPhotos, $countVideos)) ?></span>
    <button class="btn" id="playAll" type="button">
      <svg width="12" height="12" viewBox="0 0 12 12"><path d="M2 1l9 5-9 5z" fill="currentColor"/></svg> Slideshow
    </button>
  <?php endif ?>
  <?php if ($subAlbums): ?>
    <div class="seg" role="group" aria-label="Album view">
      <button type="button" data-view="grid" title="Gallery view"><svg viewBox="0 0 24 24"><rect x="4" y="4" width="7" height="7" rx="1"/><rect x="13" y="4" width="7" height="7" rx="1"/><rect x="4" y="13" width="7" height="7" rx="1"/><rect x="13" y="13" width="7" height="7" rx="1"/></svg>Gallery</button>
      <button type="button" data-view="list" title="List view"><svg viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/></svg>List</button>
    </div>
  <?php endif ?>
  <?php if ($IS_ADMIN): ?>
    <?php if ($items): ?>
      <button class="btn" id="selectBtn" type="button">
        <svg class="i" viewBox="0 0 24 24"><rect x="4" y="4" width="16" height="16" rx="3"/><path d="M8 12l3 3 5-6"/></svg> Select
      </button>
    <?php endif ?>
    <span class="admin-tag">ADMIN</span>
    <form method="post" style="margin:0">
      <input type="hidden" name="action" value="logout">
      <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
      <input type="hidden" name="back" value="<?= h('?' . ($_SERVER['QUERY_STRING'] ?? '')) ?>">
      <button class="btn" type="submit">Log out</button>
    </form>
  <?php else: ?>
    <a class="lock" href="<?= h('?login=1&back=' . rawurlencode('?' . ($_SERVER['QUERY_STRING'] ?? ''))) ?>" title="Admin login" aria-label="Admin login">
      <svg viewBox="0 0 24 24"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
    </a>
  <?php endif ?>
</header>
<?php if ($IS_ADMIN && $items): ?>
<div class="selbar" id="selbar">
  <span class="n" id="selCount">0 selected</span>
  <button class="btn" type="button" id="selAll">Select all</button>
  <button class="btn" type="button" id="selSend" disabled>
    <svg class="i" viewBox="0 0 24 24"><path d="M4 12l16-8-6 16-3-7z"/></svg> Send
  </button>
  <button class="btn danger" type="button" id="selDelete" disabled>
    <svg class="i" viewBox="0 0 24 24"><path d="M5 7h14M10 7V4h4v3M7 7l1 13h8l1-13"/></svg> Delete
  </button>
  <button class="btn" type="button" id="selCancel">Done</button>
</div>
<?php endif ?>

<main>
  <?php if (!empty($notFound)): ?>
    <div class="notice" style="margin-bottom:1.5rem">That album wasn't found. Here are all albums.</div>
  <?php endif ?>

  <?php if ($subAlbums): ?>
    <?php if (!$isRoot && $items): ?><h2 class="section">Albums</h2><?php endif ?>
    <section class="albums">
      <?php foreach ($subAlbums as $a):
        $isNew = (time() - $a['mtime']) < NEW_BADGE_DAYS * 86400; ?>
        <a class="album" href="<?= h(album_url($a['rel'])) ?>">
          <div class="cover">
            <?php if ($a['cover'] && is_video($a['cover'])): ?>
              <video src="<?= h(file_url($a['cover'])) ?>#t=0.5" muted playsinline preload="metadata"></video>
            <?php elseif ($a['cover']): ?>
              <img src="<?= h(thumb_url($a['cover'], $a['coverMtime'])) ?>" alt="" loading="lazy">
            <?php else: ?>
              <div class="empty">▢</div>
            <?php endif ?>
            <?php if ($isNew): ?><span class="badge">NEW</span><?php endif ?>
          </div>
          <div class="info">
            <div class="title"><?= h($a['name']) ?><?php if ($isNew): ?><span class="new">NEW</span><?php endif ?></div>
            <div class="count"><?= h(count_label($a['photos'], $a['videos'], $a['subs'])) ?> · <?= h(date('M j, Y', $a['mtime'])) ?></div>
          </div>
        </a>
      <?php endforeach ?>
    </section>
  <?php endif ?>

  <?php if ($items): ?>
    <?php if ($subAlbums): ?><h2 class="section">Photos &amp; videos</h2><?php endif ?>
    <section class="grid" id="grid">
      <?php foreach ($items as $i => $it): ?>
        <button class="tile" type="button" data-i="<?= $i ?>" aria-label="<?= h($it['name']) ?>">
          <?php if ($it['type'] === 'video'): ?>
            <video data-src="<?= h($it['src']) ?>" muted loop playsinline preload="none"></video>
            <span class="vid"><svg viewBox="0 0 12 12"><path d="M2 1l9 5-9 5z"/></svg></span>
          <?php else: ?>
            <img src="<?= h($it['thumb']) ?>" alt="" loading="lazy" decoding="async" onload="this.classList.add('loaded')">
          <?php endif ?>
        </button>
      <?php endforeach ?>
    </section>
  <?php elseif (!$subAlbums): ?>
    <div class="notice">
      <?php if ($isRoot): ?>
        No albums yet. Upload a folder of photos or videos next to <code>index.php</code> and refresh.
      <?php else: ?>
        This album is empty.
      <?php endif ?>
    </div>
  <?php endif ?>
</main>

<div class="lb" id="lb" aria-hidden="true">
  <div class="stage" id="stage"></div>
  <div class="bar">
    <span class="name" id="lbName"></span>
    <button class="ib" id="lbPlay" title="Slideshow (space)"><svg viewBox="0 0 24 24"><path d="M7 4l13 8-13 8z"/></svg></button>
    <?php if ($IS_ADMIN): ?>
    <button class="ib" id="lbSend" title="Send"><svg viewBox="0 0 24 24"><path d="M4 12l16-8-6 16-3-7z"/></svg></button>
    <button class="ib" id="lbDelete" title="Delete"><svg viewBox="0 0 24 24"><path d="M5 7h14M10 7V4h4v3M7 7l1 13h8l1-13"/></svg></button>
    <?php endif ?>
    <a class="ib" id="lbDl" title="Download" download><svg viewBox="0 0 24 24"><path d="M12 3v13M6 11l6 6 6-6M4 21h16"/></svg></a>
    <button class="ib" id="lbFs" title="Fullscreen (f)"><svg viewBox="0 0 24 24"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg></button>
    <button class="ib" id="lbClose" title="Close (esc)"><svg viewBox="0 0 24 24"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
  </div>
  <button class="ib nav prev" id="lbPrev" title="Previous"><svg viewBox="0 0 24 24"><path d="M15 5l-7 7 7 7"/></svg></button>
  <button class="ib nav next" id="lbNext" title="Next"><svg viewBox="0 0 24 24"><path d="M9 5l7 7-7 7"/></svg></button>
  <div class="progress" id="lbProg"></div>
</div>

<?php if ($IS_ADMIN): ?>
<dialog id="sendDlg">
  <h3 id="sendTitle">Send</h3>
  <p id="sendNote">Share the photos straight from this device, or copy the links into a message or email.</p>
  <textarea id="sendLinks" readonly></textarea>
  <div class="row">
    <button class="btn" type="button" id="sendClose">Close</button>
    <a class="btn" id="sendEmail" href="#">Email links</a>
    <button class="btn" type="button" id="sendCopy">Copy links</button>
    <button class="btn" type="button" id="sendShare" hidden>Share…</button>
  </div>
</dialog>
<?php endif ?>
<script>
(() => {
  const ITEMS = <?= json_encode($items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  const SLIDE_MS = <?= (int)SLIDE_SECONDS * 1000 ?>;
  const IS_ADMIN = <?= $IS_ADMIN ? 'true' : 'false' ?>;
  const CSRF = <?= json_encode($IS_ADMIN ? $_SESSION['csrf'] : '') ?>;
  const TITLE = <?= json_encode(SITE_TITLE, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  const $ = id => document.getElementById(id);

  // ---- Grid videos behave like photos: muted, looping, playing only while on screen
  const tileVideos = document.querySelectorAll('.tile video');
  if ('IntersectionObserver' in window) {
    const io = new IntersectionObserver(entries => {
      for (const e of entries) {
        const v = e.target;
        if (e.isIntersecting) {
          if (!v.src) { v.src = v.dataset.src; }
          v.play().catch(() => {});
        } else if (!v.paused) {
          v.pause();
        }
      }
    }, { rootMargin: '200px' });
    tileVideos.forEach(v => io.observe(v));
  } else {
    tileVideos.forEach(v => { v.src = v.dataset.src; v.play().catch(() => {}); });
  }

  // ---- Gallery / list switch for album folders (remembered on this device)
  const segBtns = document.querySelectorAll('.seg button');
  function setView(v) {
    document.documentElement.dataset.view = v;
    segBtns.forEach(b => b.setAttribute('aria-pressed', b.dataset.view === v));
    try { localStorage.setItem('albumView', v); } catch (e) {}
  }
  segBtns.forEach(b => b.addEventListener('click', () => setView(b.dataset.view)));
  if (segBtns.length) setView(document.documentElement.dataset.view || 'grid');

  if (!ITEMS.length) return;

  // ---- Lightbox
  const lb = $('lb'), stage = $('stage'), prog = $('lbProg');
  let idx = 0, slideshow = false, timer = null, idleTimer = null, soundOk = true;

  function open(i, play = false) {
    lb.classList.add('open');
    lb.setAttribute('aria-hidden', 'false');
    document.body.style.overflow = 'hidden';
    tileVideos.forEach(v => v.pause());
    setSlideshow(play);
    show(i);
    history.replaceState(null, '', '#' + (i + 1));
  }

  function close() {
    lb.classList.remove('open');
    lb.setAttribute('aria-hidden', 'true');
    document.body.style.overflow = '';
    stage.innerHTML = '';
    setSlideshow(false);
    if (document.fullscreenElement) document.exitFullscreen();
    history.replaceState(null, '', location.pathname + location.search);
    tileVideos.forEach(v => { if (v.src) v.play().catch(() => {}); });
  }

  function show(i) {
    idx = (i + ITEMS.length) % ITEMS.length;
    const it = ITEMS[idx];
    clearTimeout(timer);
    resetProgress();
    stage.innerHTML = '<div class="spinner"></div>';
    $('lbName').textContent = `${idx + 1} / ${ITEMS.length} · ${it.name}`;
    $('lbDl').href = it.src;
    $('lbDl').setAttribute('download', it.name);
    if (location.hash) history.replaceState(null, '', '#' + (idx + 1));

    if (it.type === 'video') {
      const v = document.createElement('video');
      v.src = it.src;
      v.controls = true;
      v.playsInline = true;
      v.autoplay = true;
      v.muted = !soundOk;
      v.addEventListener('loadeddata', () => stage.querySelector('.spinner')?.remove(), { once: true });
      v.addEventListener('ended', () => { if (slideshow) next(); else { v.currentTime = 0; v.play().catch(() => {}); } });
      v.addEventListener('volumechange', () => { if (!v.muted) soundOk = true; });
      v.addEventListener('error', () => { stage.querySelector('.spinner')?.remove(); if (slideshow) timer = setTimeout(next, 1500); });
      stage.appendChild(v);
      // Browsers may block autoplay with sound; fall back to muted autoplay.
      const p = v.play();
      if (p) p.catch(() => { v.muted = true; soundOk = false; v.play().catch(() => {}); });
    } else {
      const img = new Image();
      img.alt = it.name;
      img.decoding = 'async';
      img.onload = () => {
        if (ITEMS[idx] !== it) return;
        stage.innerHTML = '';
        stage.appendChild(img);
        if (slideshow) startTimer();
      };
      img.onerror = () => { stage.innerHTML = ''; if (slideshow) timer = setTimeout(next, 1500); };
      img.src = it.src;
    }
    preload(idx + 1); preload(idx - 1);
  }

  function preload(i) {
    const it = ITEMS[(i + ITEMS.length) % ITEMS.length];
    if (it.type === 'image') { const im = new Image(); im.src = it.src; }
  }

  function startTimer() {
    clearTimeout(timer);
    prog.style.transition = 'none'; prog.style.width = '0';
    void prog.offsetWidth;
    prog.style.transition = `width ${SLIDE_MS}ms linear`; prog.style.width = '100%';
    timer = setTimeout(next, SLIDE_MS);
  }
  function resetProgress() { prog.style.transition = 'none'; prog.style.width = '0'; }

  function setSlideshow(on) {
    slideshow = on;
    $('lbPlay').classList.toggle('on', on);
    clearTimeout(timer);
    resetProgress();
    if (on && lb.classList.contains('open') && ITEMS[idx].type === 'image' && stage.querySelector('img')) startTimer();
  }

  const next = () => show(idx + 1);
  const prev = () => show(idx - 1);

  // ---- Controls
  document.querySelectorAll('.tile').forEach(t => t.addEventListener('click', () => {
    if (selecting) toggleSel(t); else open(+t.dataset.i);
  }));

  // ---- Admin: select, send, delete
  let selecting = false;
  const selected = new Set();

  function updateSel() {
    $('selCount').textContent = selected.size + ' selected';
    $('selSend').disabled = $('selDelete').disabled = !selected.size;
    $('selAll').textContent = selected.size === ITEMS.length ? 'Select none' : 'Select all';
  }
  function toggleSel(t) {
    const i = +t.dataset.i;
    selected.has(i) ? selected.delete(i) : selected.add(i);
    t.classList.toggle('sel', selected.has(i));
    updateSel();
  }
  function setSelecting(on) {
    selecting = on;
    document.body.classList.toggle('selecting', on);
    if (!on) { selected.clear(); document.querySelectorAll('.tile.sel').forEach(t => t.classList.remove('sel')); }
    const hdr = document.querySelector('header');
    document.body.style.setProperty('--hdr', hdr.offsetHeight + 'px');
    updateSel();
  }

  async function deleteItems(list, afterIndex) {
    const what = list.length === 1 ? `"${list[0].name}"` : `${list.length} items`;
    if (!confirm(`Delete ${what} permanently? This can't be undone.`)) return;
    const fd = new FormData();
    fd.append('action', 'delete');
    fd.append('csrf', CSRF);
    list.forEach(it => fd.append('files[]', it.rel));
    let res;
    try {
      const r = await fetch(location.pathname + location.search, { method: 'POST', body: fd, credentials: 'same-origin' });
      res = await r.json();
    } catch (e) {
      alert('Delete failed: could not reach the server.');
      return;
    }
    if (res.error) alert(res.error);
    if (res.deleted) {
      const url = location.pathname + location.search + (afterIndex != null ? '#' + (afterIndex + 1) : '');
      history.replaceState(null, '', url);
      location.reload();
    }
  }

  const SHARE_LIMIT = 150 * 1024 * 1024; // don't load more than this into memory for the share sheet
  let shareFiles = null;

  async function sendItems(list) {
    const dlg = $('sendDlg');
    const urls = list.map(it => new URL(it.src, location.href).href);
    const noun = list.every(it => it.type === 'video') ? 'video' : list.every(it => it.type === 'image') ? 'photo' : 'item';
    const label = `${list.length} ${noun}${list.length === 1 ? '' : 's'}`;
    $('sendTitle').textContent = 'Send ' + label;
    $('sendLinks').value = urls.join('\n');
    $('sendEmail').href = 'mailto:?subject=' + encodeURIComponent(`${label} from ${TITLE}`)
      + '&body=' + encodeURIComponent(urls.join('\n'));
    $('sendCopy').textContent = 'Copy links';
    const shareBtn = $('sendShare');
    shareBtn.hidden = true;
    shareFiles = null;
    dlg.showModal();

    // Phones and some desktops can send the actual files (Messages, Mail, WhatsApp...).
    // Load them first; the Share button needs a fresh tap once they are ready.
    if (!navigator.canShare) return;
    shareBtn.hidden = false; shareBtn.disabled = true; shareBtn.textContent = 'Preparing…';
    try {
      const files = []; let total = 0;
      for (const it of list) {
        const r = await fetch(it.src);
        total += +(r.headers.get('content-length') || 0);
        if (total > SHARE_LIMIT) { r.body?.cancel(); throw new Error('too big'); }
        const b = await r.blob();
        files.push(new File([b], it.name, { type: b.type || (it.type === 'video' ? 'video/mp4' : 'image/jpeg') }));
      }
      if (!dlg.open) return;
      if (!navigator.canShare({ files })) throw new Error('unsupported');
      shareFiles = files;
      shareBtn.disabled = false; shareBtn.textContent = 'Share files…';
    } catch (e) {
      shareBtn.hidden = true;
      $('sendNote').textContent = e.message === 'too big'
        ? 'These files are too large to attach, so send the links instead.'
        : 'Copy the links into a message or email.';
    }
  }

  if (IS_ADMIN) {
    $('selectBtn').onclick = () => setSelecting(!selecting);
    $('selCancel').onclick = () => setSelecting(false);
    $('selAll').onclick = () => {
      const all = selected.size !== ITEMS.length;
      document.querySelectorAll('.tile').forEach(t => {
        const i = +t.dataset.i;
        all ? selected.add(i) : selected.delete(i);
        t.classList.toggle('sel', all);
      });
      updateSel();
    };
    const chosen = () => [...selected].sort((a, b) => a - b).map(i => ITEMS[i]);
    $('selSend').onclick = () => sendItems(chosen());
    $('selDelete').onclick = () => deleteItems(chosen());
    $('lbSend').onclick = () => { setSlideshow(false); sendItems([ITEMS[idx]]); };
    $('lbDelete').onclick = () => { setSlideshow(false); deleteItems([ITEMS[idx]], idx); };

    $('sendClose').onclick = () => $('sendDlg').close();
    $('sendDlg').addEventListener('close', () => { shareFiles = null; $('sendNote').textContent = 'Share the photos straight from this device, or copy the links into a message or email.'; });
    $('sendCopy').onclick = async () => {
      try { await navigator.clipboard.writeText($('sendLinks').value); }
      catch (e) { $('sendLinks').select(); document.execCommand('copy'); }
      $('sendCopy').textContent = 'Copied';
    };
    $('sendShare').onclick = async () => {
      if (!shareFiles) return;
      try { await navigator.share({ files: shareFiles, title: TITLE }); $('sendDlg').close(); }
      catch (e) { if (e.name !== 'AbortError') alert('Sharing failed. Use the links instead.'); }
    };
  }
  $('playAll')?.addEventListener('click', () => open(0, true));
  $('lbNext').onclick = next;
  $('lbPrev').onclick = prev;
  $('lbClose').onclick = close;
  $('lbPlay').onclick = () => setSlideshow(!slideshow);
  $('lbFs').onclick = () => document.fullscreenElement ? document.exitFullscreen() : lb.requestFullscreen?.();
  stage.addEventListener('click', e => { if (e.target === stage) close(); });

  document.addEventListener('keydown', e => {
    if (!lb.classList.contains('open') || $('sendDlg')?.open) return;
    const vid = stage.querySelector('video');
    switch (e.key) {
      case 'ArrowRight': next(); break;
      case 'ArrowLeft': prev(); break;
      case 'Escape': close(); break;
      case ' ': e.preventDefault(); setSlideshow(!slideshow); break;
      case 'f': $('lbFs').click(); break;
      case 'm': if (vid) vid.muted = !vid.muted; break;
      case 'Delete': if (IS_ADMIN) $('lbDelete').click(); break;
      default: return;
    }
    wake();
  });

  // Swipe on touch screens
  let sx = null, sy = null;
  lb.addEventListener('touchstart', e => { sx = e.touches[0].clientX; sy = e.touches[0].clientY; }, { passive: true });
  lb.addEventListener('touchend', e => {
    if (sx === null) return;
    const dx = e.changedTouches[0].clientX - sx, dy = e.changedTouches[0].clientY - sy;
    if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy)) dx < 0 ? next() : prev();
    else if (dy > 80 && Math.abs(dy) > Math.abs(dx)) close();
    sx = sy = null;
  });

  // Hide controls when the mouse is idle
  function wake() {
    lb.classList.remove('idle');
    clearTimeout(idleTimer);
    idleTimer = setTimeout(() => lb.classList.add('idle'), 2500);
  }
  lb.addEventListener('mousemove', wake);

  // Open directly to an item from a shared link like ?album=X#5
  const n = parseInt(location.hash.slice(1), 10);
  if (n >= 1) open(Math.min(n, ITEMS.length) - 1);
})();
</script>
</body>
</html>
