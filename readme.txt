=== OPImages ===
Contributors: openplugwp
Tags: webp, avif, compress images
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Makes lighter WebP and AVIF copies of your pictures on your own server, and shows those to visitors.

== Description ==

Pictures are usually the heaviest part of a page. OPImages makes lighter copies and shows them to visitors. Your files stay as they are.

= Features =

* Starts with one question: how light. You see three of your own photos before and after, with a line to drag, and choose between lightest, balanced and best quality.
* Makes a WebP and an AVIF copy of every size of each picture, and each browser gets the lightest it can open. A copy that is not lighter is not kept.
* Does the pictures already in the library in the background. It says how far it is and how long it takes, you can pause it, and close the page.
* Shows the copies in the whole page: photos in the texts, galleries, banners, sliders, backgrounds and the style sheets that page builders write. Your pages are not changed.
* Where a theme or a page builder prints only the largest photo, adds the smaller sizes, so that phones take one of their own.
* GIF and WebP pictures too. GIFs that move get a copy that moves, if the server has Imagick. When a picture can't be lighter, it says why.
* On each picture of the library: how much the original weighs, how much visitors receive, and the buttons to compare, do it again or keep the original.
* Writes author and copyright in the copies, and leaves out of them the place where the photo was taken.
* Pictures outside the library: those of the theme, and of galleries with folders of their own. Off until you choose the folders.
* Makes the giant photos of before smaller, only if you ask. What you uploaded is kept for 30 days, and you can put it back.
* Resizes new photos larger than you need. WordPress keeps the original file.
* Makes new copies when a picture is edited, replaced or resized again.
* Shows how much you saved, and deletes all the copies if you change your mind.

= What it leaves out =

* It does not compress the originals, except the giant photos you ask to make smaller.
* Backgrounds use WebP, never AVIF.
* What a page loads later with a script keeps the original pictures.
* Pictures that move, other than GIFs, are left alone, and so are SVGs and CMYK pictures, made for print.
* Links to a picture, emails, feeds and apps get the original.

= For developers =

* `openplug_images_converted` fires when a picture has been converted.
* `openplug_images_page` turns off the copies in the whole page, for one page.
* `openplug_images_credit` filters author and rights written in the copies.
* `openplug_images_folders` filters the folders outside the library.
* `openplug_images_clear_caches` fires when page caches should be emptied.

== Frequently Asked Questions ==

= Does it send my pictures anywhere? =

No. Everything happens on your server, with the image library WordPress already uses. To go on in the background, the site calls only itself.

= What about old browsers? =

Every browser released since 2020 shows WebP, and since 2024 AVIF. Who has an older one gets a file it can open: the original stays at its address.

= Why does a picture have no lighter copy? =

Because the copy would be heavier or would not look the same, for example with colors for print or a color profile the server can't keep. Or because the picture is damaged, too large for the memory of the server, or next to a file that already has the name of the copy, such as `photo.jpg.webp`. The page of the plugin lists them one by one, and says why.

= Does it need more room on the disk? =

Yes: the copies are added to the originals. With both formats they usually take less than half of what the originals do. If the disk is full the work stops by itself, and says so.

= A banner looks wrong. What do I do? =

In the settings, turn off "In the whole page": the photos in your texts stay light. Your pages were not changed, so there is nothing to repair.

= Do I have to clear the page cache? =

The page caches people use most are emptied when the work ends. If yours is another one, clear it then, and also after deleting the plugin: its pages may still ask for the copies.

== Changelog ==

= 1.1.0 =
* From openplugwp.com: new versions show in Dashboard, Updates, and install with a click. Each one is signed, and one that is not ours is refused.

= 1.0.1 =
* Ready for the WordPress.org directory: the actions for AI tools are offered only where WordPress knows them.
* A long turn of work no longer brings back scheduled jobs that were removed meanwhile, or removes those of other plugins.

= 1.0.0 =
* First public version.
