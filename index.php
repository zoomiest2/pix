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
const SITE_TITLE      = 'Photo Albums';
const THUMB_SIZE      = 480;     // longest edge of grid thumbnails, px
const THUMB_QUALITY   = 80;      // JPEG quality for thumbnails
const THUMB_DIR       = '.thumbs'; // cache folder, created next to this file
const SLIDE_SECONDS   = 5;       // slideshow delay for photos (videos play to the end)
const NEW_BADGE_DAYS  = 7;       // albums changed within this many days get a "New" badge
const SORT_ALBUMS     = 'newest'; // 'newest' (recently uploaded first) or 'name'
const PASSWORD        = '';      // set a password to require login, '' = public

const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp'];
const VIDEO_EXT = ['mp4', 'm4v', 'webm', 'mov', 'ogv'];
const SKIP_DIRS = [THUMB_DIR, 'cgi-bin', '@eaDir', '__MACOSX'];

// ------------------------------------------------------------------ bootstrap
$BASE = realpath(__DIR__);
@ini_set('memory_limit', '512M');

if (PASSWORD !== '') {
    session_start();
    if (isset($_POST['password'])) {
        if (hash_equals(PASSWORD, (string)$_POST['password'])) {
            session_regenerate_id(true);
            $_SESSION['gallery_ok'] = true;
            header('Location: ' . strtok($_SERVER['REQUEST_URI'], '#'));
            exit;
        }
        $loginError = true;
    }
    if (empty($_SESSION['gallery_ok'])) {
        render_login(!empty($loginError));
        exit;
    }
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

function serve_thumb($rel) {
    global $BASE;
    $abs = safe_path($rel);
    if ($abs === null || !is_file($abs) || !is_image($abs)) { http_response_code(404); exit; }

    $ext = ext_of($abs);
    $canResize = extension_loaded('gd') && in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true);
    if (!$canResize) { redirect_original($rel); }

    $mtime = filemtime($abs);
    $key   = md5(rel_of($abs) . '|' . $mtime . '|' . filesize($abs) . '|' . THUMB_SIZE);
    $cacheDir = $BASE . '/' . THUMB_DIR;
    $cacheFile = $cacheDir . '/' . substr($key, 0, 2) . '/' . $key . '.jpg';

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
function render_login($error) { ?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title><?= h(SITE_TITLE) ?></title>
<style>
  body{margin:0;min-height:100vh;display:grid;place-items:center;background:#111;color:#eee;font:16px system-ui,sans-serif}
  form{background:#1c1c1c;padding:2rem;border-radius:12px;display:grid;gap:.75rem;width:min(320px,90vw)}
  input,button{font:inherit;padding:.7rem;border-radius:8px;border:1px solid #333;background:#111;color:#eee}
  button{background:#e8e8e8;color:#111;border:0;cursor:pointer;font-weight:600}
  .err{color:#ff8a80;font-size:.9rem}
</style></head><body>
<form method="post">
  <h1 style="margin:0 0 .5rem;font-size:1.3rem"><?= h(SITE_TITLE) ?></h1>
  <input type="password" name="password" placeholder="Password" autofocus required>
  <?php if ($error): ?><div class="err">Wrong password.</div><?php endif ?>
  <button>Open</button>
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
<style>
  :root{--bg:#0f0f10;--panel:#1a1a1c;--line:#2a2a2d;--text:#ececec;--muted:#9a9aa0;--accent:#ffd166;--gap:6px}
  *{box-sizing:border-box}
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
</header>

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
            <div class="title"><?= h($a['name']) ?></div>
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
    <a class="ib" id="lbDl" title="Download" download><svg viewBox="0 0 24 24"><path d="M12 3v13M6 11l6 6 6-6M4 21h16"/></svg></a>
    <button class="ib" id="lbFs" title="Fullscreen (f)"><svg viewBox="0 0 24 24"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg></button>
    <button class="ib" id="lbClose" title="Close (esc)"><svg viewBox="0 0 24 24"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
  </div>
  <button class="ib nav prev" id="lbPrev" title="Previous"><svg viewBox="0 0 24 24"><path d="M15 5l-7 7 7 7"/></svg></button>
  <button class="ib nav next" id="lbNext" title="Next"><svg viewBox="0 0 24 24"><path d="M9 5l7 7-7 7"/></svg></button>
  <div class="progress" id="lbProg"></div>
</div>

<script>
(() => {
  const ITEMS = <?= json_encode($items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  const SLIDE_MS = <?= (int)SLIDE_SECONDS * 1000 ?>;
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
  document.querySelectorAll('.tile').forEach(t => t.addEventListener('click', () => open(+t.dataset.i)));
  $('playAll')?.addEventListener('click', () => open(0, true));
  $('lbNext').onclick = next;
  $('lbPrev').onclick = prev;
  $('lbClose').onclick = close;
  $('lbPlay').onclick = () => setSlideshow(!slideshow);
  $('lbFs').onclick = () => document.fullscreenElement ? document.exitFullscreen() : lb.requestFullscreen?.();
  stage.addEventListener('click', e => { if (e.target === stage) close(); });

  document.addEventListener('keydown', e => {
    if (!lb.classList.contains('open')) return;
    const vid = stage.querySelector('video');
    switch (e.key) {
      case 'ArrowRight': next(); break;
      case 'ArrowLeft': prev(); break;
      case 'Escape': close(); break;
      case ' ': e.preventDefault(); setSlideshow(!slideshow); break;
      case 'f': $('lbFs').click(); break;
      case 'm': if (vid) vid.muted = !vid.muted; break;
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
  if (n >= 1 && n <= ITEMS.length) open(n - 1);
})();
</script>
</body>
</html>
