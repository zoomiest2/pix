<?php
// Copy this file to config.php (next to index.php) and change what you need.
// config.php is never overwritten when you update index.php.
// Delete any line you don't need: the default is used instead.

define('SITE_TITLE', 'Jones Clan Albums');
define('SLIDE_SECONDS', 5);       // seconds each photo shows in the slideshow
define('NEW_BADGE_DAYS', 7);      // albums changed within this many days show "NEW"
define('SORT_ALBUMS', 'newest');  // 'newest' or 'name'
define('THUMB_SIZE', 480);        // thumbnail size in pixels

// A password everyone must type to view the gallery. '' = anyone with the link can view.
define('PASSWORD', '');

// The admin password is set by running ./set-admin-password.sh, which adds a line like:
// define('ADMIN_PASSWORD_HASH', '$2y$10$...');
