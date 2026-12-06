=== Patronis Image Optimizer ===
Contributors: patronis
Tags: image optimization, compress images, webp, avif, image compression
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Compress images and convert JPEG and PNG to WebP or AVIF in the background. Image URLs in your content are updated automatically.

== Description ==

**Patronis Image Optimizer** compresses the JPEG and PNG images of your Media Library and converts them to **WebP** or **AVIF**, or simply compresses them in their current format. Smaller images mean faster pages, better PageSpeed / Core Web Vitals scores and less bandwidth.

Unlike plugins that only serve a converted copy, it updates the references to each image in your database, so posts, page builders, theme options and widgets use the new files directly.

The plugin is built for real sites: images are converted **in the background, in small sets**, so even a library with thousands of images is optimized without timeouts and without keeping a browser tab open.

= Key features =

* **Convert to WebP or AVIF**, or compress only (same format). The main file, every thumbnail size and the original before "-scaled" are processed. AVIF needs WordPress 6.5+ and GD or Imagick with AVIF support; if the server cannot create AVIF, WebP can be used instead.
* **Three compression levels** with guidance (Light – highest quality, Balanced – recommended, Strong – smallest files) or your own quality per format. Optional maximum dimension, and files that would get larger are skipped.
* **Bulk optimization in the background** with a progress bar, pause, resume and cancel.
* **New uploads** are optimized automatically, in the background right after the upload or during it. An optional hourly run picks up images that were left behind.
* **Keep or replace originals.** Keep the original files as a backup, optionally only the main original (the other sizes are recreated from it on restore), or replace them to save disk space. In replace mode the originals of new uploads are deleted only after 24 hours and a final database check.
* **Undo.** When originals are kept, every image can be restored with one click, and the list of completed conversions lets you restore selected images or a whole run in the background. Failed restores are listed so you can retry them.
* **Automatic database update:** post content, post meta, options and term meta, plus the attachment's file, metadata, MIME type and GUID. Safe for serialized data, JSON with escaped slashes, URL-encoded paths and base64 attributes.
* **Page builder compatibility:** Elementor (data, page and kit settings, CSS regeneration), Divi 4 and Divi 5 (shortcodes, block data, Theme Builder, theme options) and tagDiv Composer (shortcodes, base64 CSS, templates and theme options).
* **Link guard:** when a page is saved, old image URLs are rewritten to the new files, so a link to a file that will be deleted never ends up in a page.
* **Cache clearing** once at the end of a run: Elementor, Divi, WP Rocket, W3 Total Cache, WP Super Cache, LiteSpeed Cache, SiteGround Optimizer and Breeze.
* **Animated images are skipped:** animated GIF, WebP and PNG (APNG) are detected, so no animation is lost.
* **Exclude rules** for folders or files (`2024/03/`, `*-logo.png`, `banner`).
* **Diagnostics:** a log of the plugin's own actions for the last 24 hours, plus your server's image support (GD / Imagick, WebP / AVIF), downloadable as JSON for troubleshooting.
* **WP-CLI:** `wp patronis-io stats`, `wp patronis-io optimize --all`, `wp patronis-io optimize --ids=1,2`, `wp patronis-io restore --ids=1`.
* **Translation ready:** all texts can be translated on translate.wordpress.org. An "Admin language" setting lets each site use the plugin in English or in any installed translation, independent of the site language; "Automatic" follows the WordPress language of each user.
* **No account, no API key, no limits.** Images are processed on your own server and are never uploaded anywhere.
* **Security first:** capability checks, nonces, sanitized input and escaped output everywhere; file operations are limited to the uploads folder.

**Important:** take a full backup (files and database) before the first bulk run, especially in "replace" mode.

= Why WebP and AVIF? =

WebP and AVIF images are typically much smaller than JPEG and PNG at the same visual quality. Serving them is one of the most effective ways to improve page speed, Largest Contentful Paint (LCP) and the image recommendations in Google PageSpeed Insights.

= Server requirements =

Conversion uses the image libraries already on your server (GD or Imagick). WebP is supported by almost every host. AVIF requires GD or Imagick built with AVIF support; the "Server & compatibility" tab shows exactly what your server supports.

Background processing uses requests from your site to its own REST API and WP-Cron. If your site blocks requests to itself, the bulk run continues while the Bulk optimization screen is open.

= For developers =

Filters: `patronis_io_avif_speed`, `patronis_io_set_time_budget`, `patronis_io_max_pixels`, `patronis_io_exclude_patterns`, `patronis_io_delete_delay`, `patronis_io_guard_meta_keys`, `patronis_io_single_capability`, `patronis_io_bg_cron_interval`. Actions: `patronis_io_optimized`, `patronis_io_restored`, `patronis_io_after_db_replace`, `patronis_io_purge_page_cache`, `patronis_io_clear_tagdiv_cache`.

= More from Patronis =

Patronis Image Optimizer is made by [Patronis](https://patronis.gr), the WordPress plugin team of IPS, a web agency building websites since 1999. The plugin's Dashboard screen shows a small built-in banner about our other plugins (it is part of the plugin, makes no request and can be closed), and you can find them at [patronis.gr/plugins](https://patronis.gr/plugins/).

== External services ==

Image optimization runs entirely on your own server and does not use any external service.

The plugin can also show announcements and a list of other Patronis plugins on the plugin's own Dashboard screen. This is **off by default**. It is turned on only when an administrator clicks "Yes, show them" on that screen or enables "Show news and plugins from Patronis Web Services" in Settings, and it can be turned off there at any time.

* **Service:** Patronis news & plugins feed, provided by Patronis Web Services (https://patronis.gr).
* **What it is used for:** displaying announcements and presentations of other Patronis plugins (title, short description, price, link and image) on the plugin's Dashboard screen only.
* **When data is sent:** only after the feature is turned on, and only when an administrator opens the plugin's Dashboard screen (or clicks "Refresh" there) and the saved copy is older than 12 hours. The site then requests `https://patronis.gr/wp-json/wpat-plugin-licences/v2/feed/wpat_image_optimizer` in the background. The answer is saved in the database and reused; if the request fails, the last saved copy (or none) is shown.
* **What data is sent:** a plain HTTP GET request with the User-Agent `Patronis-Image-Optimizer/<version>`. No personal data, site address, site content, licence key, statistics or installation ID are sent, and installations are not tracked. As with any web request, the patronis.gr server receives the requesting server's IP address.
* **Images:** while the feature is on, the administrator's browser loads the plugin images shown on the Dashboard from `https://patronis.gr`, so that server receives the administrator's IP address and browser details, as with any image on the web.
* Terms of use: https://patronis.gr/wpat-plugin-terms/
* Privacy policy: https://patronis.gr/privacy-policy/

== Installation ==

1. In your WordPress admin go to **Plugins > Add New**, search for **Patronis Image Optimizer** and click **Install Now**, then **Activate**.
2. Or upload the `patronis-image-optimizer` folder to `/wp-content/plugins/` and activate it from the **Plugins** screen.
3. Open **Image Optimizer > Settings**, choose WebP or AVIF, the compression level and whether to keep the original images.
4. Open the **Bulk optimization** tab and press **Start**. Conversion runs in the background, so you can keep working or close the page.

== Frequently Asked Questions ==

= How do I convert images to WebP in WordPress? =

Install the plugin, choose WebP in Settings and start the bulk optimization. Existing images are converted in the background, new uploads are converted automatically, and image URLs in your content are updated.

= How do I convert images to AVIF? =

Choose AVIF in Settings. Your server must support AVIF (GD or Imagick with AVIF support) and WordPress must be 6.5 or newer. Open the "Server & compatibility" tab to check before you start.

= Where are the original images stored? =

It depends on the settings:

* **Conversion to WebP/AVIF with "Keep originals":** the original JPEG/PNG files stay exactly where they were, in your uploads folder (usually `wp-content/uploads/YYYY/MM/`), next to the new `.webp` / `.avif` files. With "Keep only the main original", only the main file is kept there and the other sizes are recreated from it when you restore.
* **Compression only (same format) with "Keep originals":** the originals are copied to `wp-content/uploads/patronis-io-backup/YYYY/MM/`. Sites that used a version before 2.0.0 keep their existing `wp-content/uploads/wpatio-backup/` folder. The folder contains an `index.php` and an `.htaccess` file, so its files are not listed or served on Apache/LiteSpeed servers. On Nginx, add a rule that denies access to this folder.
* **"Replace originals":** the originals are deleted after the conversion (for new uploads, after 24 hours and a final database check), so they cannot be restored.

= Will my original images be deleted? =

Only if you choose "Replace originals". By default the originals are kept, so you can restore any image.

= Can I undo a conversion? =

Yes, as long as the originals were kept. Each converted image has a "Restore original" button, and the list of completed conversions lets you restore selected images or a whole run in the background.

= Does it work with Elementor, Divi and tagDiv Composer? =

Yes. Image references stored by these page builders are updated together with the rest of your content. References in custom tables can be handled with the `patronis_io_after_db_replace` action.

= My site has thousands of images. Will it time out? =

No. Images are processed in small sets in the background, each set within a safe part of your server's time limit, and the progress is saved after every image.

= Are my images uploaded to an external server? =

No. All compression and conversion happens on your own server. There are no quotas, credits or API keys.

= What does Diagnostics store? =

Only the plugin's own actions (image processed, sizes, timings, errors, database changes, cache clearing, settings changes) in a table of your own database. Entries older than 24 hours are deleted automatically. Nothing is sent anywhere; an administrator can download or copy the log as JSON, for example to ask for support. The export also contains non-secret server details (PHP and WordPress versions, image libraries, memory limit, active plugins). It never contains passwords or keys.

= What is removed when I delete the plugin? =

Its settings, transients, scheduled events, user choices and the diagnostics log table. Your images and the kept originals are never touched, and the per-image data is kept so a reinstall still knows which originals belong to which image.

= Is there a Pro version? =

A premium edition with more features and integrations with other Patronis plugins is planned. This free version is fully functional on its own and has no limits.

== Screenshots ==

1. Dashboard: statistics and the optional list of other Patronis plugins (shown only after opt-in).
2. Settings: output format, compression level, keep or replace originals and admin language.
3. Bulk optimization running in the background, with progress bar, pause and cancel.
4. Completed run and the list of completed conversions, where selected images or a whole run can be restored.
5. Server & compatibility: GD / Imagick support for WebP and AVIF on your server.

== Changelog ==

= 2.0.0 =
* First release on the WordPress.org plugin directory.
* All internal names now use the `patronis_io_` prefix. Settings and per-image data of earlier versions are migrated automatically on the first load (the 24-hour diagnostics log starts empty); images are not touched.
* Admin menu renamed to "Image Optimizer". Notices appear only on the plugin's own screens and can be dismissed.
* The optional news feed is requested only when the plugin's Dashboard is opened.
* The originals folder of "compression only" runs is protected with an `.htaccess` file as well as an `index.php`.
* Translations are provided through translate.wordpress.org; the plugin no longer ships its own translation files.
* Earlier versions (1.x) were distributed by Patronis outside WordPress.org.

== Upgrade Notice ==

= 2.0.0 =
First WordPress.org release. Settings and per-image data of earlier versions are migrated automatically; images are not touched.
