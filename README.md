# OPImages

**Shows visitors lighter WebP and AVIF copies of your pictures.**

Pictures are usually the heaviest part of a page. OPImages makes lighter copies and shows them to visitors. Your files stay as they are.

Requires WordPress 6.4 and PHP 7.4, or newer. Tested up to WordPress 7.2. Part of OpenPlugWP: open source WordPress plugins, written from scratch.

![Choosing how light the pictures should be: the original on one side of the line, the lighter copy on the other](.github/screenshot.png)

## What it does

- Starts with one question, how light, and shows three of your own photos before and after, with a line to drag.
- Makes a WebP and an AVIF copy of every size of each picture: each browser gets the lightest it can open. Keeps a copy only if it is lighter than the original, and never writes over a file that is not its own.
- Does the pictures already in the library in the background, with pause, how far it is and how long it takes. Where the scheduled jobs of WordPress don't run, it goes on while the page is open, and says so.
- Shows the copies in the whole page: photos in the texts, galleries, banners, sliders, backgrounds and the style sheets that page builders write. Only the page that goes out changes, never your content.
- Adds the smaller sizes where a theme or a page builder prints only the largest photo.
- GIF and WebP pictures too. GIFs that move get a copy that moves, if the server has Imagick.
- On each picture of the library: what it weighs, what visitors receive, and buttons to compare, do it again or keep the original. When there is no copy, the reason.
- Writes author and copyright in the copies, and leaves out the place where the photo was taken. The smallest copies carry them only in part, or they would weigh more than the picture.
- Pictures outside the library, of the theme and of galleries, in the folders you choose.
- Makes the giant photos of before smaller, only if you ask, and keeps what you uploaded for 30 days.
- Resizes new photos larger than you need. WordPress keeps the original file.
- Makes new copies when a picture is edited, replaced or resized again.
- Shows how much you saved, and deletes all the copies if you change your mind.

## Install

Clone the repository into the plugins folder of your site, then activate OPImages from the Plugins page:

```
git clone https://github.com/openplugwp/openplug-images.git wp-content/plugins/openplug-images
```

Without git: **Code → Download ZIP**, unzip it, rename the folder to `openplug-images` and copy it to `wp-content/plugins`.

## First steps

1. Go to **OpenPlugWP → Pictures**, drag the line on your photos and choose how light they should be.
2. Press **Make my pictures lighter**. You can close the page: it goes on by itself.
3. New pictures are done after the upload.

## Your data

- The lighter copies, next to the originals, and what is known of them in the data of each picture.
- A folder, `openplug-images`, among the uploads: copies of the pictures outside the library, copies of the style sheets with lighter backgrounds, and for 30 days the large photos you asked to make smaller.
- One table, with the list of the files, and a few options.
- For its work it contacts no other server. To go on in the background, the site calls itself.
- Deleting the plugin removes all of this. Your originals stay, and the large photos still kept go back in their place. If your site has a page cache, clear it: its pages may still ask for the copies.
- The copy from openplugwp.com asks our site for the list of the new versions, when WordPress looks for its own. The list is the same for everybody: the question does not say which site asks, nor which plugins it has. `add_filter( 'openplug_updates', '__return_false' );` turns it off.

## What it leaves out

- It does not compress the originals, except the giant photos you ask to make smaller.
- Backgrounds use WebP, never AVIF.
- What a page loads later with a script keeps the original pictures.
- Pictures that move, other than GIFs, are left alone, and so are SVGs and CMYK pictures, made for print.
- Links to a picture, emails, feeds and apps get the original.
- Pictures on another server, when the uploads are kept there, are shown but their style sheets are not changed.

## For developers

- What the plugin can do is described for programs and AI too: `GET /wp-json/openplug/v1/actions` lists every action with what it needs, `POST /wp-json/openplug/v1/actions/openplug-images/{action}` does it. With WP-CLI: `wp openplug actions --user=<login>`. From WordPress 6.9 they are also abilities. Always with the permissions of who is signed in.
- `openplug_images_converted` fires when a picture has been converted, with its ID, the files that have a copy, and the bytes saved.
- `openplug_images_page` returns false to leave the page being shown as it is, except its small script.
- `openplug_images_credit` filters author and rights before they are written in the copies of a picture.
- `openplug_images_folders` filters the folders outside the library: `u:` and a path among the uploads, or `c:` and a path in the content folder.
- `openplug_images_free_space` gives the free room on the disk, for hosts that give each site a share.
- `openplug_images_clear_caches` fires when page caches should be emptied.

## Tests

They need Node 22, WP-CLI and a throwaway WordPress with only this plugin active, user and password `admin`. **Never run them on a real site**: they change content, and at the end they delete the plugin.

```
SITE_URL=http://localhost:8080 SITE_PATH=/path/to/wordpress WP=wp node tests/test.mjs
```

## Contributing

Issues and pull requests are welcome, in English. For a new feature, open an issue first: every plugin does one job, and stays small on purpose.

Some files are the same in every OpenPlugWP plugin and are not changed here: `includes/suite.php`, `includes/actions.php`, `includes/settings.php`, `includes/settings.css`, `includes/settings.js`, `includes/leave.php` and `tests/lib.mjs`.

What changed in each version is in the changelog of [readme.txt](readme.txt).

## License

[GPL-2.0-or-later](LICENSE)
