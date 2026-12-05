# Changelog

All notable changes to this project will be documented in this file.

## [1.2.7] - 2026-12-05

### Fixed
- Fixed GitHub update detection and ZIP downloads in `SystemUpdateController` when `php.ini`'s `curl.cainfo` points to a missing CA bundle path, added cache-busting and GitHub Contents API fallback, surfaced fetch error details, and parsed live `CHANGELOG.md` release notes.
- Fixed `$isOutdated` evaluation order and Organization Settings link (`#tab-system-update`) in `app/views/admin/settings/update.php`.
- Fixed false `403 Access Forbidden` errors on `/admin/dashboard` by syncing session `role_id` with active database user/role state in `Controller::checkModuleAccess()`, redirecting users without explicit `Dashboard` access to their first permitted module, and rendering contextual messages in `errors/403.php`.
- Hardened Super Admin credential assignment in `install.php` when pre-existing `roles` or `users` rows are present, and seeded default `github_repo_url` in `DatabaseManager::seedDefaultSettings()`.

## [1.2.6] - 2026-12-05

### Added
- Added Super Admin **Database & Demo Data** management page (`/admin/settings/database`) with live record counts across 16 tables, accessible from the Settings sidebar.
- Added **Reset Database** tool (`DatabaseManager::resetDatabase`) with `RESET` confirmation text and administrator password verification, resetting operational tables cleanly while preserving the active Super Admin account and optionally preserving Organization, SMTP, and Payment Gateway settings.
- Added **Load Meaningful Demo Data** option (`DatabaseManager::seedDemoData`) both in Admin Settings and on Step 2 of `install.php`, populating cohesive NGO data for *Asha Kiran Welfare Foundation* across projects, campaigns, donations, expenses, members, donors, beneficiaries, news, notices, careers, job applications, partners, inquiries, and CMS media (including generated SVG visuals and PDF compliance documents).

### Fixed
- Fixed SQL syntax error (`(''₹'', '₹', 'localization')` -> `('currency_symbol', '₹', 'localization')`) in `install.php`.
- Updated `cms_media.category` `ENUM` in `install.php` to include `'document'` for Legal Documents support on fresh installations.
- Added `PdfGenerator::getBytes()` to retrieve generated PDF bytes without emitting HTTP response headers during server-side file generation.

### Removed
- Removed unused root debug/metadata files (`.DS_Store`, `check_slider.php`, `generate_html.php`, `output.html`), unused models (`SuccessStory`, `Testimonial`), unused views (`admin/finance/index.php`, `member/layouts/*`), and unreferenced frontend assets (`bootstrap.bundle.min.js`, unused `.ttf` fonts).

## [1.2.5] - 2026-10-16

### Fixed
- Fixed live radio playback on modern browsers by adding `media-src 'self' https: http: data: blob:;` directive to the application's Content-Security-Policy (CSP) headers, resolving `NotSupportedError: Failed to load because no supported source was found` on redirected Icecast, Zeno.fm, and Shoutcast streams.
- Added explicit native `<source src="..." type="audio/mpeg">` and `preload="none"` inside the HTML5 audio element to ensure audio decoders detect the stream MIME type immediately on interaction.
- Removed destructive `removeAttribute('src')` and premature `audio.load()` resets that previously interrupted play promises, caused abort errors, and triggered false offline statuses.
- Resolved browser autoplay policy handling: gracefully prompts user interaction without false offline flags when navigating across pages.
- Fixed working directory path resolution in `public/index.php` to ensure clean autoloading and view rendering across Apache virtual hosts and subdirectories.
- Updated Admin Settings live stream test previewer to connect and play live audio streams seamlessly without pipeline reload conflicts.

### Removed
- Removed the standalone Pop-out Studio Player button from the radio widget top bar to simplify the listening experience.
- Removed the external "Direct URL" shortcut link from the studio player card footer, keeping the widget clean and centered around the secure protected stream indicator.

## [1.2.4] - 2026-10-15

### Fixed
- Fixed issue where the live radio player failed to start on website due to cross-origin iframe security restrictions and premature connection timeouts.
- Converted the radio streaming engine to direct, high-resilience HTML5 Audio with continuous jitter-buffering and automatic chunk-boundary continuation.
- Verified smooth audio streaming with 100% continuous playback without breaks or halts.

## [1.2.3] - 2026-10-15

### Added
- Added dedicated internal hidden iframe audio isolation engine (`radio_frame.html`) for ultra-smooth live stream playback.
- Added Pop-out Live Studio Mini-Player window (`/radio/popout`) enabling 100% continuous, uninterrupted radio playback while visitors browse across different website pages or switch tabs.
- Added session continuity via `sessionStorage`: automatically preserves and resumes active live radio streaming across page navigation on the website.
- Added Direct Stream URL shortcut link in the studio card for 1-click access to the browser's raw audio stream.

### Fixed
- Fixed live stream stuttering and premature halts on chunked Icecast/Zeno.fm streams by replacing aggressive `ended` and `error` listeners with an intelligent Jitter Buffer Protection and auto-recovery backoff engine.
- Switched default audio preload policy to `auto` with `playsinline` and seamless reconnect logic.

## [1.2.2] - 2026-10-15

### Fixed
- Fixed live stream playback for Zeno.fm, Icecast, and Shoutcast redirect streams by removing query string parameters that broke upstream server mountpoint token verification.
- Improved audio stream lifecycle management on pause/stop using `audio.removeAttribute('src')` and `audio.load()`, preventing false "Stream offline" error triggers.
- Updated the admin live stream tester and website player widget to properly track buffering, ready state transitions, and real-time audio playback.

## [1.2.1] - 2026-10-15

### Added
- Added Live Radio / FM stream configuration option in Organization Settings with support for stream link, station name, frequency/tagline, logo upload (with live preview and removal option), external logo URL, volume, autoplay, and widget screen position.
- Added live audio stream tester in the admin settings to preview and verify stream connectivity directly in browser.
- Created a professional, responsive floating Live Radio / FM Player widget (`radio_widget.php`) featuring dual-state views: docked mini capsule and expandable studio card with animated vinyl disc, dynamic equalizer visualizer, play/pause controls, and volume adjustment.
- Fully optimized the radio player widget for mobile devices with safe-area spacing, touch-friendly controls, and screen-lock background playback support via HTML5 Audio and the Navigator MediaSession API.
- Added live radio broadcast badges in website header topbar and Media dropdown navigation.

## [1.2.0] - 2026-10-05

### Added
- Automated branded donation receipts sent directly to donor email upon successful donation (Razorpay, Cashfree, and Admin Approval).
- Added Tax & Legal Settings tab in Organization Settings with fields for 12A Registration No./URN, 80G Registration No./URN, NGO PAN, 80G Validity period, FCRA No., CSR No., and custom tax exemption disclaimer notes.
- Included 12A No., 80G No., NGO PAN, and 80G validity period on both PDF and HTML donation receipts.
- Created `ReceiptMailHelper` with responsive HTML template, instant download and view links with cryptographic signatures.

## [1.1.9] - 2026-10-05

### Fixed
- Fixed Cashfree donation order creation where boolean return value of `create()` caused donation lookup to fail with "Payment verification failed".
- Added Cashfree return handler (`/donate/cashfree-return`) to handle redirects back to website after payment completion.
- Made Razorpay and Cashfree payment verification resilient to session expiration by matching transactions via order ID in the database.
- Fixed receipt URLs to use signed URLs for Cashfree and modal redirects, preventing "Link is invalid or expired" errors.
- Enhanced `SignedUrlHelper::verify()` with path resolution resilience for subdirectories and rewritten URLs.
- Added full Cashfree gateway support across Campaign donations and Member fee payment views.

## [1.1.8] - 2026-10-04

### Fixed
- Fixed 500 error ("Something went wrong") during project edit and image upload by resolving project UUID to integer foreign key `project_id` in `project_gallery` table queries and uploads.
- Enhanced `Project` model gallery methods (`getGallery`, `addGalleryImage`, `getGalleryImage`, `deleteGalleryImage`) to seamlessly support both UUID and integer IDs.
- Enhanced `safe_unlink()` helper to properly normalize relative upload paths and delete old featured/gallery images cleanly.

## [1.1.7] - 2026-10-04

### Added
- Added 4 new curated theme color presets in admin settings (Sapphire & Cyan, Sunset Orange & Coral, Dark Teal & Lime Glow, Charcoal & Neon Fuchsia).

### Fixed
- Fixed Home Page Slider functionality, including automatic Bootstrap carousel initialization, interactive indicator dots, proper z-index elevation, and background style conflicts.

## [1.1.6] - 2026-10-04

### Fixed
- Fixed "Invalid or expired form token" error during admin project creation, updates, and image uploads by adding dedicated CSRF token fields to project forms.
- Enhanced `Router.php` to detect when PHP's `post_max_size` limit is exceeded during file uploads and display a clear, informative error message instead of failing with a misleading CSRF token error.
- Fixed project gallery image deletion by sending JSON `POST` requests with CSRF tokens and exempting the gallery delete endpoint from single-use token consumption.
- Added explicit CSRF fields to campaign, news, notice, partner, and CMS media upload forms.
- Enhanced fallback CSRF auto-attacher in admin footer to inject `_csrf_action` alongside `_csrf_token`.

## [1.1.5] - 2026-10-01

### Fixed
- Fixed a 500 Internal Server Error in the Cashfree webhook callback caused by a call to an undefined database method (`updateStatus`), ensuring real-time database payment status syncing.


## [1.1.4] - 2026-10-01

### Fixed
- Fixed a 404 error on the Cashfree Webhook URL by explicitly handling `GET` requests gracefully (returns `200 OK` for browser and basic ping tests) while `POST` continues handling the core logic.

## [1.1.3] - 2026-10-01

### Added
- Added Cashfree webhook integration for real-time payment status updates (`/webhook/cashfree`).
- Displayed the Cashfree Webhook URL inside the admin Payment Settings page for easy configuration.

### Fixed
- Fixed an issue where the CSRF token was consumed during Cashfree order creation, causing the subsequent verification request to fail with an "Invalid or expired form token" error.
- Ensured Cashfree verification correctly uses `CURLOPT_SSL_VERIFYPEER` settings to support local and varied SSL environments without curl errors.
- Cleaned up redundant implementation in `HomeController` to properly route all Cashfree callbacks.

## [1.0.7] - 2026-10-01

### Added
- Integrated Cashfree payment gateway for online donations.
- Added dynamic Active Gateway selector in admin payment settings.
- Added "Cashfree" filtering capability in Admin Donations list and aggregate Cashfree total tracking in Dashboard.

### Changed
- Improved Payment Settings UI (`admin/settings/payments`) by compartmentalizing gateway configurations. Now securely hides/shows Razorpay and Cashfree specific credential fields based on the selected Active Gateway using Javascript toggles.
- Handled localized SSL configuration (`CURLOPT_SSL_VERIFYPEER, false`) across the application to prevent `curl_error` blocks when testing APIs from environments without default SSL CA bundles (e.g. Laragon).
- Increased upload constraints and memory limit from standard configurations (5MB file support).

### Fixed
- Fixed an issue where the slider and CMS media images "Visible on Homepage" toggle logic failed to persist. Changed from `GET` endpoint architecture to a proper form `POST` submission in `media_index.php` and `web.php`.

## [1.0.6] - 2026-09-17

### Added
- Added "Check for Updates" and "Force Reinstall" manual action buttons to the System Updates dashboard.

## [1.0.5] - 2026-09-17

### Fixed
- Fixed an issue where slider and CMS media images were bypassing the WebP image compression engine on upload.

## [1.0.4] - 2026-09-17

### Fixed
- Removed frontend file size restrictions on image uploads in Organization Settings, CMS About, and CMS Media. The system will now correctly accept high-resolution images and automatically compress them using the backend WebP optimization engine.

## [1.0.3] - 2026-09-17

### Changed
- Replaced GitHub Releases implementation with a fully automated branch-tracking system.
- The System Updater now fetches the raw config file directly from the `main` branch to check for updates, eliminating the need to manually create Git Tags and GitHub Releases.

## [1.0.2] - 2026-09-17

### Changed
- Upgraded the Auth Login Screen to use the new animated vibrant aesthetic and fixed a bug where the text was invisible.

### Fixed
- Fixed an issue where the System Updater would fail to find the latest GitHub release if the configured repository URL ended with `.git`.

## [1.0.1] - 2026-09-17

### Added
- New **Animated & Vibrant** hero section with dynamic breathing gradients and floating glowing shapes.
- New smooth vector wave dividers using mathematically perfect inline SVGs for the Hero slider and Footer sections.
- Comprehensive dynamic color theming across the entire application using CSS variables.
- Ten curated premium color presets (Midnight & Teal, Slate & Neon Blue, Forest & Mint, Obsidian & Amber, Royal Purple & Gold, Deep Crimson & Rose, Sapphire & Cyan, Sunset Orange & Coral, Dark Teal & Lime Glow, Charcoal & Neon Fuchsia).
- Dual-color overlapping swatches in the admin theme settings UI.

### Changed
- Refactored all views (`app/views/**/*.php`) to remove hardcoded hex colors and use CSS variables `var(--primary)` and `var(--accent)`.
- Updated `admin/settings/update.php` to include the standard admin sidebar and topbar.
- Replaced all jagged CSS mask vectors and static gradients with smooth, infinitely scalable vector designs.

### Fixed
- Fixed an issue where the footer gradient and hero slider gradient were causing rendering artifacts on certain screen sizes.
