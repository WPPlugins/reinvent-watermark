=== Reinvent Watermark ===
Contributors: reinventwp
Tags: watermark, image watermark, protect images, logo, photos
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Add a text or logo watermark to your images on upload or in bulk, and remove it any time: the original is always kept.

== Description ==

Put your name or logo on your photos, so they keep your credit when they are shared or copied. **Reinvent Watermark** adds the watermark when you upload, or to your whole Media Library in one click.

**You can always take it back.** Before an image gets a watermark, its original is copied to a private folder. Remove the watermark from one image or from all of them, and the exact originals come back. There's no backup setting to remember to turn on first.

**Change your mind without double watermarks.** New logo, different corner? Apply again: each image goes back to its original first and then gets the new watermark, so you never end up with two.

**See it before you change anything.** The settings page shows a live preview on your own images as you adjust the watermark.

= Everything is free =

* Text watermark (your words or "©" and your site name) with color, size and opacity
* Image or logo watermark (a transparent PNG works best) with size and opacity
* 9 positions and a distance from the edge
* Choose which image sizes get the watermark, and skip small images
* Watermark new uploads automatically
* "Watermark all images" and "Remove from all", with a progress bar
* Add, redo or remove the watermark on one image from the Media Library
* JPEG, PNG, WebP and AVIF (when your server supports it)

= Safe by design =

* The original of every watermarked file is kept until you remove the watermark.
* Applying again starts from the original, so watermarks never stack.
* GIFs are skipped, so animations aren't broken.
* The watermark image itself never gets a watermark.
* Deleting an image also deletes its kept original.

Tip: keep a recent backup of your site, like with any tool that changes files.

== External services ==

Watermarks are added on your server. Your images are never uploaded anywhere. The plugin connects to one external service, operated by us:

**Reinvent WP Services** (services.reinventwp.com), used for three things:

1. The list of Reinvent WP apps on the **Reinvent WP → Dashboard** page. The plugin shows a built-in list there and contacts no one to show it. Only when an administrator clicks **Refresh** on that page does your site download the current list from Reinvent WP Services (services.reinventwp.com) and keep a copy for 30 days. That request carries your server's IP address, as every web request does, and nothing else about your site or you.
2. The assistant (the **Describe a problem with your site** field) on the **Reinvent WP → Dashboard** page and on this plugin's page. Nothing is sent until you open it. Once it's open (it stays open on later admin pages until you close it), your browser asks Reinvent WP Services whether the assistant is available, which shares your IP address. When you send a question, it is sent with any screenshots or text files you attach to it (of a file, only its newest part, with emails, IP addresses, passwords and keys hidden by your browser first), the last few messages of the conversation and the list of Reinvent WP plugins on your site (whether each is active, inactive or not installed, and its version), so the answer can point to the right plugin and setting. Nothing is stored; the conversation stays in your browser tab. If you send feedback from the assistant's form, your email, site address and message go to the Reinvent WP team, like the feedback form.
3. Site report. To improve the plugin and help us debug when you report an error, the plugin's settings page (**Media → Watermark**) sends your site address, your email and display name, your site language, the plugin version and the plugin's settings (no passwords or keys) when the page loads, which includes after you save the settings. Your images are never sent.

Reinvent WP Services: [Terms of use](https://reinventwp.com/terms-and-conditions), [Privacy policy](https://reinventwp.com/privacy).

== Source Code ==

The Reinvent WP → Dashboard page and the assistant (`public/hub`) are built from https://github.com/reinventwp/reinventwp-apps.

== Installation ==

1. Install the plugin from **Plugins → Add New**, or upload the zip.
2. Activate it and open **Media → Watermark**.
3. Choose a text or an image, check the preview, and click **Save Changes**.
4. Turn on "Add the watermark to every image I upload", or click **Watermark all images**.

== Frequently Asked Questions ==

= Can I remove the watermark later? =

Yes, always. Use "Remove from all" on the settings page, or "Remove watermark" on one image in the Media Library (list view or the image details). The original files are put back exactly as they were.

= I changed my logo. Will my images get two watermarks? =

No. Click **Watermark all images** again: each image goes back to its original first and then gets the new watermark.

= Where are the originals kept? =

In a private folder inside your uploads folder (`reinvent-watermark-originals-` followed by a random code). It has an `.htaccess` file and an unguessable name, so the originals aren't linked or listed anywhere. They use extra disk space, about the size of the files that got a watermark.

= Which images get a watermark? =

The full image and the sizes you choose (by default, every size at least 768 pixels wide). Images narrower than the limit you set (300 pixels by default) and GIFs are skipped. WordPress also keeps an unchanged copy of very large uploads (the file without "-scaled"), which isn't shown on your site; Reinvent Watermark leaves it as it is.

= Does it work on images I uploaded before? =

Yes. Click **Watermark all images** on the settings page, or use the "Add watermark" bulk action in the Media Library list view.

= What does my server need? =

The PHP GD image library, which almost every host has. Text watermarks also need GD's font support (FreeType); without it, use an image watermark. WebP and AVIF work when your server's GD supports them.

= What happens if I delete the plugin? =

Its settings are removed. Your watermarked images and their kept originals stay, so nothing is lost. If you want your originals back, click **Remove from all** before deleting the plugin.

= Does the plugin send any data anywhere? =

Your images never leave your server; watermarks are added there. The settings page sends a short site report (site address, your email, plugin version and settings) to help us improve the plugin and debug reported errors, and the Reinvent WP Dashboard page reads the list of apps. See External services above.

== Screenshots ==

1. Settings with a live preview of the watermark on your own image.
2. Watermark your whole library, or remove it from all images, with a progress bar.
3. Add or remove the watermark on one image from the Media Library.

== Changelog ==

= 1.1.2 =
* The Reinvent WP Dashboard has a new look: a short intro, a summary of your apps, and the assistant on the page, which waits until you press Start chatting.

= 1.1.1 =
* Updated the Reinvent WP Apps page and the assistant.

= 1.1.0 =
* With AI Agent, the Reinvent WP Assistant can add or remove watermarks for you.
* Improved the Reinvent WP Apps page and assistant.

= 1.0.9 =
* The Reinvent WP Assistant can now read and change Watermark settings for you (you approve every change): on the Watermark page, and on every admin page when AI Agent is active.

= 1.0.8 =
* Fixed: "Remove from all" could report fewer images than it promised (for example 32 of 34) when two images share the same files. Those images got their originals back too; they are now counted.

= 1.0.7 =
* The Reinvent WP → Dashboard page is new: the plugins every site needs first, the rest of our plugins by category, and your installed apps.

= 1.0.6 =
* Fixed: a big text size could make the text wider than the photo, so it ran off the edge. Text that doesn't fit is now made smaller to fit inside the margins, in the preview too.
* Fixed: "Watermark all images" said an image was too small when its file was missing from the uploads folder. It now says the file is missing, and the summary shows how many images each reason skipped.

= 1.0.5 =
* Fixed: the live preview of an image that already has a watermark showed the old mark next to the new one. It now previews on the kept original, the same way a re-apply draws.

= 1.0.4 =
* The settings page now sends a short site report (site address, your email, plugin version and settings) to help us improve the plugin and debug reported errors. See External services in the readme.

= 1.0.3 =
* Fixed: after choosing a new logo, the live preview no longer shows the logo on itself; it moves to another image. The preview strip also skips images whose file is missing.

= 1.0.2 =
* Fix: when two Media Library entries use the same image file (common after imports or with duplicate-media plugins), "Remove from all" now puts the clean original back for both, and the file is never watermarked twice.
* Fix: deleting one of those entries no longer deletes the original the other entry still needs.

= 1.0.1 =
* New: describe a problem with your site on the Reinvent WP → Dashboard page or on this plugin's page, and the assistant suggests the Reinvent WP app that fixes it.
* New: the Reinvent WP → Dashboard page shows your Reinvent WP apps first, then the others you can install, from an up-to-date list (read once a day, with a built-in list as fallback).

= 1.0.0 =
* First release.

== Credits ==

Text watermarks use the DejaVu Sans Bold font (Bitstream Vera license with DejaVu changes in the public domain). The license is in `fonts/LICENSE-DejaVu.txt`.
