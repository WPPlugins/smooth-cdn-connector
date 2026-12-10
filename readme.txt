=== Smooth CDN Connector ===
Contributors: smoothcdn
Tags: cdn, media, offload, performance, image optimization
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.5.15
License: GPLv2 or later

Sync, offload, protect, and deliver WordPress media and site assets through Smooth Bundle.

== Description ==
Connect an owned domain in Smooth Bundle project settings on a paid plan. After DNS and HTTPS verification, refresh the project connection to use it for new URLs. Smooth Bundle subdomains are available on Free and paid accounts, not Guest.

Smooth CDN Connector lets you sync, optimize, offload, and deliver WordPress Media Library assets through Smooth Bundle CDN without changing how editors use WordPress.

Keep working with the standard Media Library while selected images, downloads, generated image sizes, and supported site assets are synced to Smooth Bundle and served through CDN URLs.

Use it to reduce local media storage, improve asset delivery, manage protected files, restore offloaded assets when needed, and keep better control over media used across your WordPress site.

The plugin is focused on real WordPress files and assets: uploads, generated image sizes, selected Media Library files, and supported JS/CSS assets from active themes and plugins.

For REST API acceleration, use Smooth API Accelerator instead.

== Useful for ==
* WordPress sites with large or growing Media Libraries
* Agencies managing media-heavy client websites
* Sites that want to offload selected media from local hosting
* Projects that need CDN delivery without changing the existing WordPress workflow
* Sites that need protected delivery for selected files

== Features ==
* CDN delivery for selected WordPress media and site assets
* Media offload with restore support
* Automatic URL rewriting for synced media and supported site assets
* Support for uploaded media files and generated image sizes
* Manual and scheduled sync
* Automatic re-sync when attachments change
* Protected asset delivery with access management
* Unused assets view based on synced assets cross-checked against Smooth Bundle usage logs
* Support for selected JS/CSS assets from active themes and plugins
* Media Library based asset management directly in wp-admin
* Controlled rollout, so assets can stay disabled, sync only, use rewritten URLs, or be offloaded

== External services ==
This plugin connects to Smooth Bundle to authenticate the site, upload and delete synced media assets, manage protected asset access, fetch account and usage information, and optionally restore offloaded files from Smooth Bundle URLs.

When you connect the plugin, it sends your site domain to Smooth Bundle so the service can authenticate and prepare the connection.

When you sync media, it sends selected files and related asset metadata such as filenames, paths, hashes, protection settings, and project identifiers to Smooth Bundle so the assets can be uploaded, updated, delivered, and managed.

When you revoke, grant, or inspect protected asset access, it sends the relevant project identifiers, access identifiers, recipient email address, selected asset paths, and optional expiration date to Smooth Bundle to manage protected delivery.

When local offload restore is used, the plugin downloads the previously synced asset file from its Smooth Bundle delivery URL back to your WordPress uploads directory.

This service is provided by Smooth Bundle:
Terms of Service: https://smoothbundle.com/terms
Privacy Policy: https://smoothbundle.com/privacy

== Changelog ==

= 1.5.15 =
* Keep connection sessions outside transient caches, with a fresh 15-minute expiry on every connection attempt.
* Explicitly confirm subdomain removal when updating project settings, keeping uploads from clearing it accidentally.

= 1.5.14 =
* Skip thumbnail regeneration when the original image has been offloaded but the scaled copy remains local.
* Allow horizontal scrolling of the connection summary table on narrow screens.

= 1.5.13 =
* Use the active custom domain from the Smooth Bundle project for asset URLs; clear removed domains on project/status refresh.
* Allow custom Smooth Bundle subdomains on Free and paid accounts, excluding Guest.


= 1.5.12 =
* Use /integrate for Playground account connections so users can choose or create their Smooth Bundle project.
* Poll the local integration callback result and preserve the selected project, without using CLI authentication.
* Reject mismatched or already consumed integration callback states.

= 1.5.11 =
* Automatically open the final authentication URL in a new tab in Playground. Show a manual login link only if the browser blocks the tab.

= 1.5.10 =
* Use a direct authentication link in Playground instead of navigating a blank popup, which sandbox permissions can block.
* Normalize leading slashes in authentication URLs while preserving the session key.

= 1.5.9 =
* Exclude Playground session scopes from media and code asset upload paths and identifiers.
* Show only the onboarding menu before connecting to Smooth Bundle.
* Authenticate Sandbox accounts in a separate tab without scoped external redirects.

= 1.5.8 =
* Automatically resume large-file uploads across sync requests without reporting time-budget pauses as failures.
* Hide the background sync banner when synchronization finishes.
* Include pending local media offload in manual sync, even for files already present in Smooth Bundle.
* Verify local file removal correctly on WordPress versions before 6.7. Scaled image copies remain local.

= 1.5.7 =
* Sync all file types accepted by WordPress, optimizing supported formats through Smooth Bundle.
* Align Media Library file size limits with the connected Smooth Bundle plan.
* Upload large files in bounded chunks and split oversized sync batches.

= 1.5.6 =
* Allow up to 60 seconds for uploads in Playground.
* Sync one source asset with its variants per manual or background batch in Playground.
* Check the upload time budget between sequential Playground requests.

= 1.5.5 =
* Use cURL for binary uploads in Playground when available, preserving WordPress HTTP filters.
* Use Playground's configured CA bundle to verify its internal TLS bridge.

= 1.5.4 =
* Route batch uploads through WordPress HTTP hooks in Playground.
* Clarify Playground upload transport errors involving binary files.

= 1.5.3 =
* Regenerate missing WordPress image sub-sizes before syncing media variants.

= 1.5.2 =
* Treat Smooth Bundle bulk upload "already exists" responses as successful asset references.

= 1.5.1 =
* Fixed frontend attachment image source rewrite for full-size featured images and scaled WordPress originals in FSE templates.

= 1.5.0 =
* Improved rewrite coverage for late-rendered blocks, attachment image HTML, and post thumbnails.
* Improved theme and plugin asset resync detection with file hash checks.

= 1.4.9 =
* Limited Restore assets to CDN files that belong to wp-content paths.

= 1.4.8 =
* Added thumbnails to the Restore assets view.

= 1.4.7 =
* Added Media Library sync controls and active background sync preview.

= 1.4.6 =
* Improved CDN restore handling for deleted Media Library assets.
* Improved Media Library CDN action labels.

= 1.4.5 =
* Maintenance update.

= 1.4.4 =
* Maintenance update.

= 1.4.3 =
* Improved media upload speed.

= 1.4.2 =
* Improved admin card layout consistency.
* Improved media upload chunking and sync retry handling.

= 1.4.1 =
* Improved account storage limit messaging and guest upgrade flow.
* Improved background sync status visibility.
* Improved upload-triggered image sync timing.

= 1.4.0 =
* Replaced asset amount quota display with account storage support.

= 1.3.2 =
* Fixed collaborator permission keys sent to Smooth Bundle.

= 1.3.1 =
* Restored the Smooth Bundle account connection button on the settings screen.

= 1.3.0 =
* Rebranded from Smooth CDN to Smooth Bundle.

= 1.2.3 =
* Updated plugin catalogue description.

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

= 1.5.12 =
Restores project selection through /integrate when connecting a Smooth Bundle account in Playground.

= 1.5.11 =
Opens Playground account authentication automatically, with a fallback for blocked popups.

= 1.5.10 =
Fixes account connection blocked by Playground popup navigation permissions.

= 1.5.9 =
Fixes Sandbox account connection and simplifies onboarding navigation.

= 1.5.8 =
Fixes large-file upload continuation, background sync status, and local media offload while preserving scaled image copies.

= 1.5.7 =
Adds plan-based Media Library upload limits and chunked large-file uploads. Requires the matching Smooth Bundle upload API update.

= 1.5.6 =
Gives Playground uploads more time to finish and uses smaller sync batches for slow uploads.

= 1.5.5 =
Fixes binary uploads in Playground environments with cURL networking support while keeping TLS verification enabled.

= 1.5.4 =
Improves Playground upload routing and error diagnostics. Binary upload compatibility still requires verification.

= 1.5.3 =
Regenerates missing WordPress image sub-sizes before syncing media variants.

= 1.5.2 =
Treats existing CDN assets returned during bulk upload as successful sync results.

= 1.5.1 =
Fixes frontend attachment image source rewrite for full-size featured images and scaled WordPress originals in FSE templates.

= 1.5.0 =
Adds improved rewrite coverage and hash-based resync detection for theme and plugin assets.

= 1.4.9 =
Limits Restore assets to CDN files that belong to wp-content paths.

= 1.4.8 =
Adds thumbnails to the Restore assets view.

= 1.4.7 =
Adds Media Library sync controls and active background sync preview.

= 1.4.5 =
Maintenance update.

= 1.4.4 =
Maintenance update.

= 1.4.3 =
Improves upload speed.

= 1.4.2 =
Improves admin layout consistency and upload stability.

= 1.4.1 =
Improves account storage messaging, guest upgrade flow, and background sync feedback.

= 1.4.0 =
Adds account storage display in the connection summary.

= 1.3.2 =
Fixes collaborator permission assignment.

= 1.3.1 =
Restores the account connection button on the settings screen.

= 1.3.0 =
Rebranded from Smooth CDN to Smooth Bundle.

= 1.2.3 =
Maintenance update.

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
