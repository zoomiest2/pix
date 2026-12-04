# Jones Clan Albums: drop-in photo & video gallery

One file: `index.php`. Put it in the web folder that holds your album folders:

    public_html/photos/
      index.php
      2026-11 Wedding/      -> album
      Birthday Party/       -> album
        Cake/               -> sub-album
      Hiking Trip/          -> album (photos and videos mixed)

Upload a new folder of photos or videos and it shows up as a new album the next time you open the page.
There is no database and nothing to rebuild.

## Files
- `index.php`: the gallery. This is the only file it needs.
- `set-admin-password.sh`: sets the admin password (see below).
- `config.sample.php`: example settings. Copy it to `config.php` to change titles, passwords and so on.
  `config.php` is not in this repository, so updating `index.php` never overwrites your settings.

## Requirements
- PHP 7.4 or newer, which almost every shared host has.
- GD extension (optional): used for fast thumbnails. Without it, the full-size images are shown in the grid.
- The folder must be writable so `.thumbs/` can be created for cached thumbnails. If it isn't, thumbnails are still made but not cached.

## Features
- **Albums:** each folder is an album, newest uploads first, with a "NEW" badge for 7 days. Nested folders become sub-albums.
- **Photos:** jpg, png, gif, webp, avif, bmp. Thumbnails follow phone (EXIF) rotation.
- **Videos:** mp4, m4v, webm, mov, ogv. They sit in the grid like photos, playing silently on a loop while on screen.
  Opened in the viewer, they autoplay (with sound if the browser allows it, otherwise muted) and loop.
- **Viewer:** arrow keys or swipe to move, `space` for the slideshow, `f` for fullscreen, `m` to mute, `esc` (or swipe down) to close.
  In the slideshow, photos show for 5 seconds and videos play to the end, then it moves on.
- **Links:** `?album=Wedding#12` opens straight to item 12.

## Gallery and list views
On any page that shows album folders, the **Gallery / List** switch at the top changes between cover pictures
and a compact list of folder names. Each browser remembers the choice.

## Admin login (delete and send)
Everyone else can view and download. The admin can also delete photos and videos, and send them to someone.

1. Copy `set-admin-password.sh` to the server, into the gallery folder next to `index.php`.
2. In that folder, run it and type a password (at least 8 characters):

       ./set-admin-password.sh

   It saves only a hash of the password, in `config.php`. Run it again to change the password.
3. In the gallery, tap the **lock icon** in the top-right corner and log in.

Once you're logged in:
- **One item:** open it, then use the **Send** (paper plane) or **Delete** (bin) button at the top.
  On a computer, the Delete key also works.
- **Several items:** in an album, tap **Select**, tap the photos you want, then **Send** or **Delete**.
- **Send** gives you the links to copy or email. On phones (and some computers) a **Share files** button
  also appears, which attaches the actual photos to Messages, Mail, WhatsApp and so on.
- **Delete** asks you to confirm, then removes the files from the server permanently.

### Delete needs write permission
The web server must be allowed to change the album folders. On an Ubuntu server with Apache, where the web server
runs as `www-data`, this gives it access to the gallery folder, and to every folder you upload later:

    sudo setfacl -R -m u:www-data:rwX /path/to/clan
    sudo setfacl -R -d -m u:www-data:rwX /path/to/clan

(`sudo apt install acl` if `setfacl` is missing.) Without this, Delete reports which files it couldn't remove.

## Settings (config.php)
`SITE_TITLE` (default "Jones Clan Albums"), `THUMB_SIZE`, `SLIDE_SECONDS`, `NEW_BADGE_DAYS`,
`SORT_ALBUMS` ('newest' or 'name'), and `PASSWORD`. Set `PASSWORD` to require a login for viewing pages.
(This protects the gallery pages only. Anyone with a file's direct URL can still open it.)

## Tips
- Folders starting with `.` are hidden. To hide an album, rename it `.Album`.
- iPhone HEIC photos don't display in most browsers. Export them as JPEG, or set the iPhone camera to
  "Most Compatible". The same goes for HEVC `.mov` videos: they play in Safari, but Chrome and Firefox
  may refuse them. H.264 `.mp4` plays everywhere.
- To clear the thumbnail cache, delete the `.thumbs` folder.
