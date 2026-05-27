=== Smooth CDN Connector ===
Contributors: smoothcdn
Tags: cdn, media, assets, performance
Requires at least: 6.0
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.2.2
License: GPLv2 or later

Connect WordPress assets to Smooth CDN for faster delivery, cleaner asset control, and flexible media sync from wp-admin.

== Description ==
Smooth CDN Connector helps you move asset delivery closer to your visitors without turning your WordPress workflow upside down.

Connect your site to Smooth CDN, choose which assets should be managed, and control sync, URL rewriting, offload, and protected delivery directly from wp-admin.

The plugin creates or reuses a connector project for the current site, keeps a local record of asset sync state, and gives you clear admin views for media items, codebase assets, access management, and cleanup workflows.

This plugin does not scan REST API endpoints or generate JSON snapshots. It is focused on real site assets.

== Why use Smooth CDN Connector? ==
* Deliver media and selected site assets through Smooth CDN instead of relying only on local WordPress file delivery
* Keep control in wp-admin with selective sync, asset visibility, maintenance tools, and access management
* Rewrite WordPress asset URLs to Smooth CDN without rebuilding your site architecture
* Offload synced media from local storage while keeping restore and unsync flows available
* Protect selected assets and grant time-limited access when private delivery matters
* Monitor synced assets and review unused assets to keep your CDN footprint tidy

Useful for:
* WordPress sites with growing media libraries
* Teams that want a controlled CDN workflow without changing their publishing process overnight
* Projects that need protected delivery for selected files
* Sites that want to serve uploads and selected codebase assets from Smooth CDN
* Installations that want to reduce local media storage through offload

== How it works ==
1. Connect your site to Smooth CDN with account or guest mode
2. The plugin creates or reuses a connector project for the current WordPress site
3. The plugin indexes WordPress media items and detects supported codebase JS/CSS assets from active themes and plugins
4. You choose which assets should stay disabled, sync to Smooth CDN, or be managed through the enabled-assets workflow
5. Synced media files, generated image sizes, and supported codebase assets are uploaded to Smooth CDN
6. Depending on settings, assets can stay local, use rewritten Smooth CDN URLs, or be offloaded and restored later when needed

== Features ==
* Smooth CDN account and guest authentication flows
* Automatic project creation with type `cdn_connector`
* Media-library based asset management instead of endpoint scanning
* Manual and scheduled sync for enabled assets
* Automatic re-sync when attachments change
* URL rewriting for uploaded media and detected codebase JS/CSS assets
* Offload mode for synced media-library files
* Protected asset delivery with access grant and revoke flows
* Unused assets view based on synced assets cross-checked against Smooth CDN usage logs

== Settings overview ==
Key settings that affect sync behavior:

* Guest connection lets you authenticate the connector without choosing an existing Smooth CDN account session.
* `Auto sync frequency` controls how often scheduled WP-Cron sync runs. Available values: `hourly`, `daily`, `weekly`.
* `Asset mode` controls whether synced assets stay local, use rewritten URLs, or whether synced media-library files are offloaded after upload.
* `Custom subdomain` lets you use your Smooth CDN custom subdomain when the connected plan supports it.

When `Asset mode` is changed to offload, the plugin syncs enabled media and can remove local media-library files after upload. When offload is turned off, the plugin restores local media files from Smooth CDN.

== External services ==
This plugin connects to Smooth CDN to authenticate the site, create or reuse a connector project, upload and delete synced media assets, manage protected asset access, and optionally restore offloaded files from Smooth CDN URLs.

When you connect the plugin, it sends your site domain to Smooth CDN so the service can authenticate the session and create or reuse the related connector project.

When you sync media, it sends selected media files and related asset metadata such as filenames, paths, hashes, protection settings, and project identifiers to Smooth CDN so the assets can be uploaded, updated, delivered, and managed.

When you revoke, grant, or inspect protected asset access, it sends the relevant project identifiers, access identifiers, recipient email address, selected asset paths, and optional expiration date to Smooth CDN to manage protected delivery.

When local offload restore is used, the plugin downloads the previously synced asset file from its Smooth CDN delivery URL back to your WordPress uploads directory.

This service is provided by Smooth CDN:
Terms of Service: https://smoothcdn.com/terms
Privacy Policy: https://smoothcdn.com/privacy

== Changelog ==

= 1.2.2 =
* Improved sync lock expiration handling.

= 1.2.1 =
* Hardened synchronization and unsync process handling.

= 1.2.0 =
* Added a guided setup wizard for first-time plugin configuration.
* Adjusted synchronization process.

= 1.1.2 =
* Small bug fixed.

= 1.1.1 =
* Improved restore asset filtering for media variants that still belong to existing WordPress attachments.

= 1.1.0 =
* Added configurable CDN deletion sync for Media Library deletions.
* Added a Restore assets view for CDN assets missing from the WordPress Media Library.
* Improved restore handling for original asset downloads and image metadata.
* Improved media offload handling for WordPress original and scaled image files.

= 1.0.6 =
* Adjusted restore for offloaded protected assets.

= 1.0.5 =
* Removed project level tokens.

= 1.0.4 =
* Fixed SVG bug.

= 1.0.3 =
* Added support for uploading additional video file formats.

= 1.0.2 =
* Fixed the Unused assets list so unsynced assets are no longer shown there.

= 1.0.1 =
* Refreshed the plugin readme to reflect the current feature set and positioning.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.2.2 =
Improves sync lock expiration handling.

= 1.2.1 =
Hardens synchronization and unsync process handling.

= 1.2.0 =
Adds a guided setup wizard for first-time plugin configuration and adjusted synchronization process.

= 1.1.2 =
Improves restore asset filtering for existing media variants.

== License ==
GPLv2 or later
