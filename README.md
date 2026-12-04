# Drop-in Photo & Video Gallery

One file: `index.php`. Put it in the web folder that holds your album folders:

    public_html/photos/
      index.php
      2026-11 Wedding/      -> album
      Birthday Party/       -> album
        Cake/               -> sub-album
      Hiking Trip/          -> album (photos and videos mixed)

Upload a new folder of photos or videos and it shows up as a new album the next time you open the page.
There is no database and nothing to rebuild.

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

## Settings (top of index.php)
`SITE_TITLE`, `THUMB_SIZE`, `SLIDE_SECONDS`, `NEW_BADGE_DAYS`, `SORT_ALBUMS` ('newest' or 'name'),
and `PASSWORD`. Set `PASSWORD` to require a login for viewing pages.
(This protects the gallery pages only. Anyone with a file's direct URL can still open it.)

## Tips
- Folders starting with `.` are hidden. To hide an album, rename it `.Album`.
- iPhone HEIC photos don't display in most browsers. Export them as JPEG, or set the iPhone camera to
  "Most Compatible". The same goes for HEVC `.mov` videos: they play in Safari, but Chrome and Firefox
  may refuse them. H.264 `.mp4` plays everywhere.
- To clear the thumbnail cache, delete the `.thumbs` folder.
