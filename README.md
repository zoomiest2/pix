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

### Setting the admin password
**On shared hosting (no command line needed):**
1. In the gallery, tap the **lock icon** in the top-right corner.
2. Choose a password (at least 8 characters) and press **Continue**. Nothing is saved yet.
3. The page shows a short piece of text. In your host's **File Manager**, create a file named `config.php`
   next to `index.php` and paste that text into it (or, if `config.php` already exists, add the line to the end).
4. Go back to the lock icon and log in.

Only a scrambled (hashed) form of the password is stored. To change the password, delete the
`ADMIN_PASSWORD_HASH` line from `config.php` and repeat these steps.

**With a command line:** run `./set-admin-password.sh` in the gallery folder instead. It writes `config.php` for you.

### Using it
- **One item:** open it, then use the **Send** (paper plane) or **Delete** (bin) button at the top.
  On a computer, the Delete key also works.
- **Several items:** in an album, tap **Select**, tap the photos you want, then **Send** or **Delete**.
- **Send** gives you the links to copy or email. On phones (and some computers) a **Share files** button
  also appears, which attaches the actual photos to Messages, Mail, WhatsApp and so on.
- **Delete** asks you to confirm, then removes the files from the server permanently.

### If Delete says it couldn't remove files
The web server needs permission to change the album folders.
- **Shared hosting:** PHP normally runs as your own account, so this just works. If it doesn't, ask your host
  whether PHP runs as your user. Don't set folders to 777.
- **Your own Ubuntu server with Apache** (runs as `www-data`):

      sudo setfacl -R -m u:www-data:rwX /path/to/clan
      sudo setfacl -R -d -m u:www-data:rwX /path/to/clan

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
