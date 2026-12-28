=== GDPRess | Eliminate external requests to increase GDPR compliance ===
Contributors: DaanvandenBergh
Tags: gdpr, dsgvo, avg, external, 3rd party, requests, minimize
Requires at least: 5.9
Tested up to: 7.2
Stable tag: 1.3.4
Requires PHP: 7.4
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

== Description ==

**GDPRess can be downloaded for free without any paid subscription from [the official WordPress repository](https://wordpress.org/plugins/gdpr-press/).**

In January 2022 [a German court ruled](https://daan.dev/blog/gdpr/google-fonts-violates-gdpr-germany/) that a website owner was in breach of GDPR and should pay a € 100,- fine, because embedded Google Fonts were used, essentially transferring the user's personal data (IP address) without the user's prior consent.

= What's embedding? =

When an external (i.e., loaded from another server, besides your own) resource is embedded into a webpage, it basically means that the resource behaves as if it's loaded from the same server hosting the webpage.

= Why is using embedded resources in breach of GDPR? =

Because of [the way the internet works](https://daan.dev/blog/how-to/google-fonts-gdpr/#h-how-the-internet-works). When a browser (i.e., computer) requests a file (e.g., an image or a font file), the server needs the IP address of that computer to send it back. All these requests (including the IP address) are logged in a so-called `access.log`.

Once this IP address leaves the European Union, your website is violating the GDPR.

= What does this plugin do? =

GDPRess scans your homepage for third party scripts (JS) and stylesheets (CSS), and:

* Allows you to download or exclude them from downloading.
* Parses the stylesheets for loaded font files, downloads them, and rewrites the stylesheet to use the local copies.
* Makes sure the local copies of each script/stylesheet are used in your site's frontend.

In short, it makes sure no requests are made to external/embedded/3rd party scripts and stylesheets, except for the ones that are excluded or can't be downloaded.

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/gdpr-press` directory or install the plugin through WordPress Plugins screen directly.
2. Activate the plugin through the 'Plugins' screen in WordPress
3. Use the Settings -> GDPRess screen to configure the plugin

== Frequently Asked Questions ==

= Can I remove/preload stylesheets and/or scripts with this plugin? =

No, because there are other plugins (like Asset Cleanup or Autoptimize) that are already excellent at that.

= GDPRess downloaded a stylesheet/script, but I'm still seeing requests to font files loaded by the stylesheet? =

GDPRess parses the stylesheet for defined src urls. But if it somehow missed it, I'd love to hear about that, because that might be a bug. Please head over to the support forum and submit a ticket, and include the full URL to the external stylesheet.

= Will this plugin allow me to use Google Analytics in compliance with GDPR? =

No, because much more is needed than *just* downloading analytics.js/gtag.js to your server. To [use Google Analytics in compliance with GDPR](https://daan.dev/blog/gdpr/google-analytics-compliance-gdpr/), you need [CAOS Pro](https://daan.dev/wordpress/caos-pro/).

== Screenshots ==

1. GDPRess' Start screen, click Scan Website to start.
2. After running the initial scan, external requests are listed. Exclude a file when e.g., you suspect it might not work properly when it's downloaded.
3. Google Analytics is automatically excluded because simply downloading the file is not enough to use it in compliance with GDPR. Click on the link in the tooltip for more information.
4. Google Fonts are supported, but when many font families and/or font styles are detected, GDPRess will offer an alternative approach to optimize the request.
5. When the selected files are downloaded, the URLs of the local copies are listed.

== Changelog ==

= 1.3.4 =
* Fixed: Hardened local copies, so a resource can't be stored under an unexpected file extension, and only administrators (or the scan) can trigger downloads.
* Fixed: Fonts with a query string or fragment in their URL (e.g. Font Awesome) weren't loaded locally.
* Improved: New resources on pages other than the homepage are downloaded when an administrator views the page.
* Improved: On update, existing local copies are moved to their new location, and files GDPRess doesn't use are removed from its cache directory.

= 1.3.3 =
* Improved: Bunny Fonts are now automatically excluded, with a suggestion to use OMGF instead. If OMGF is active, they're ignored, like Google Fonts.
* Improved: Excluded hosts are now matched regardless of letter case.
* Improved: GDPRess now requires PHP 7.4.
* Improved: The `bin` directory, which is only used for testing, is no longer part of the release.
* Fixed: OMGF wasn't detected anymore, so Google Fonts stylesheets weren't ignored while OMGF was active.
* Fixed: A PHP 8.1+ deprecation notice was logged after every scan or cache flush.
* Improved: Tested up to WordPress 7.2.

= 1.3.2 =
* Added: hCaptcha and the Apple Pay SDK are now automatically excluded, because they're known to break when locally hosted.
* Fixed: Files hosted on the site itself are no longer marked as external if the URL's scheme or www-prefix differs. Existing entries are removed automatically.
* Fixed: Files with the same path on different hosts no longer share the same local copy. Existing local copies are moved automatically.
* Fixed: URL parameters are now preserved in the local URL, because some scripts depend on them.
* Fixed: If a download fails, the external URL is now left in place, instead of being replaced with an empty URL.
* Fixed: Some files (e.g., `/sdk/js`) couldn't be saved locally.
* Fixed: The number of downloaded stylesheets and scripts is now displayed correctly.
* Improved: Requests which only differ in their URL parameters are now listed as one. Excluding it, excludes all variants.

= 1.3.1 =
* Improved: PayPal SDK and Cloudflare Turnstile are now automatically excluded.
* Tested with WP 7.0.

= 1.3.0 | The "He is risen!" Release =
* Added: Admin bar menu with "Scan this page" option to trigger a scan on the current page.
* Added: An exclusion list — known resources that break when locally hosted (e.g., Google Analytics, Stripe.js, Usercentrics) are now automatically excluded, with a tooltip explaining why.
* Added: Google Fonts and Web Font Loader requests are highlighted with a suggestion to use OMGF (Pro) for more advanced optimization.
* Added: Web Font Loader (`webfont.js`) is now detected and downloaded locally.
* Improved: "Re-scan" button replaces "Scan again" — clears the cache and rescans in one click.
* Improved: Settings page restyled to match the look and feel of other Daan.dev plugins.
* Improved: "Save Changes & Download" renamed to "Process Changes" — also deletes locally hosted files for excluded resources.
* Fixed: Protocol-relative URLs (`//`) are now correctly detected as external resources.
* Fixed: Non-external URI schemes (`data:`, `blob:`, `javascript:`) are no longer mistakenly processed.
* Fixed: CSS paths are now correctly rewritten after a stylesheet is downloaded.
* Fixed: Test Mode can now always be toggled.
* Tested up to WordPress 6.9.

= 1.2.3 =
* Fixed: call to undefined function download_url().

= 1.2.2 =
* Fixed: GDPRess now runs before OMGF/CAOS, so e.g., OMGF Pro can optimize previously externally hosted stylesheets.

= 1.2.1 =
* Fixed: Protocol (//) and Root (/) relative URLs shouldn't be interpreted as external URLs.
* Fixed: Let CAOS/OMGF handle their files, if these plugins are active.

= 1.2.0 =
* Added: Run a quick scan on each page to see if new external (third party) requests are present on that page!
* Added: Test Mode (enabled by Default) to allow users to first test the optimizations before releasing them to the public.
* Fixed: Don't use WP_Filesystem to get and put file contents.

= 1.1.0 =
* Added: Google Fonts support
  - When many Font Families or Font Styles are detected, GDPR Press will suggest to use OMGF to optimize the request before downloading it.
* Fixed several bugs, notices, and warnings.

= 1.0.2 =
* Added: tooltip next to a success message.
* Fixed: tooltip-icon line height.

= 1.0.1 =
* Fixed: Conflicts with some caching/optimization plugins:
  - Autoptimize
  - WP Rocket
  - W3 Total Cache
  - WP Optimize
* Fixed: several warnings and notices.

= 1.0 =
* First release!