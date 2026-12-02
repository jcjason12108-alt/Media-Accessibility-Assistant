# Media Accessibility Assistant

A standalone WordPress plugin that fills missing image metadata over time. It never renames, moves, deletes, or replaces media files, and never changes media URLs or links in posts.

## What it does

- Scans existing image attachments in batches, one image per scheduled run. Formats the site's WordPress image editor cannot open are shown as failures for review.
- The dashboard shows the full image count, how many have been scanned into the rolling queue, and how many have yet to be queued. The pending count is only the current queue, not the whole library.
- A count badge appears beside **Media → Image Review** when suggestions require human review. The count has a screen-reader label.
- Review cards have checkboxes and a select-all control for the current page, so administrators can approve up to 20 selected suggestions at once. Empty suggested alt text requires individual review.
- Prioritizes newly uploaded images while the existing library is still processing.
- Generates alternative text, caption, description, and separate **Media Tags** with one vision request per image. Choose a direct OpenAI, Claude, or Gemini connection, OpenRouter, or a custom OpenAI-compatible endpoint.
- Media Tags stay in WordPress administration and are not exposed through a public REST taxonomy endpoint.
- Writes only to empty fields. Existing metadata is never overwritten by the worker.
- Sends uncertain images (charts, diagrams, text-heavy images, functional icons, possibly decorative images) to an accessible review screen. Administrators decide whether a decorative image should have empty alt text.
- Keeps a before/after snapshot for a safe restore. Restore is refused if someone edited the metadata after the plugin saved it.
- Retries temporary failures up to three times; remaining failures can be retried from the dashboard.
- Supports WordPress's normal plugin updater through public GitHub releases.

## Install

1. Download `media-accessibility-assistant.zip` from the [latest release](https://github.com/jcjason12108-alt/Media-Accessibility-Assistant/releases/latest).
2. In WordPress, open **Plugins → Add New → Upload Plugin**, upload the ZIP, and activate.
3. Open **Media → Image Review**. Choose a provider, enter its API key, choose a model, interval, fields, and approval mode. Keys are saved in non-autoloaded WordPress options and are never displayed again. Alternatively, define `MAA_OPENAI_API_KEY` in `wp-config.php` for the OpenAI connection.
4. Select **Start / Resume**. The plugin begins scanning the existing library and then continues with new uploads. It stops scheduling work after the backlog is complete and remains ready for new uploads.

The default connection is **OpenAI** with **GPT-5.4 mini**. Each connection has its own key. The selected provider's model catalog is refreshed every six hours or on demand, and the picker defaults to curated image-metadata candidates. A test button sends one image preview without saving any metadata. If the selected model disappears from a successfully refreshed catalog, the queue pauses and the dashboard asks for a new selection. The plugin never silently switches models. A custom connection must use a public HTTPS OpenAI-compatible Chat Completions API with `/models` and `/chat/completions` under its base URL.

Each request sends a temporary JPEG preview at most 1024 pixels on either side, the image title, and the title of a published parent post when available. The temporary preview is deleted after the request is built. The plugin does not send draft or private post content. Provider billing and data practices vary; OpenAI's complimentary tokens apply only to eligible direct OpenAI API calls.

## Scheduling

The default interval is one minute. The setting accepts 30-second steps from 30 seconds to 60 minutes. Existing installations at the old five-minute default move to one minute on upgrade; other chosen intervals are preserved. Each run still processes one image. WordPress's built-in WP-Cron is traffic-driven: if the site receives no visits, processing may run late. For predictable 30-second timing on a quiet site, a server cron or equivalent scheduler must invoke `wp-cron.php` at least every 30 seconds. The plugin does not change global cron settings.

## Updates

The `Update URI` plugin header points to this repository. WordPress checks the latest public GitHub release and downloads its `media-accessibility-assistant.zip` asset when a newer version is available. Enable **auto-updates** for this plugin in WordPress's Plugins screen if you want unattended code updates. The updater does not touch attachments or metadata.

The plugin's row on **Plugins** includes **Check for updates**. It refreshes the GitHub release and WordPress update check, then shows whether an update is available. Checking does not install anything.

The ZIP always installs under `wp-content/plugins/media-accessibility-assistant/`. If an earlier copy was installed under a different folder name, install the release ZIP and activate the canonical copy before using auto-updates. Settings and queued jobs are preserved on deactivation and reactivation.

The updater accepts only the versioned ZIP asset URL for this repository. The release workflow pins its build actions to specific commits.

## Accessibility notes

Alt text should communicate an image's purpose in its page context. AI suggestions can be wrong. A decorative image should use an intentional empty alt attribute; only a human editor can make that judgment reliably. Complex charts and diagrams may need a longer description in the page content. This plugin flags those cases for review. It does not rewrite alt attributes already embedded directly in post content or blocks; audit those separately.

## Privacy and safety

- Only administrators can change settings or approve suggestions. All actions use WordPress nonces.
- The API key never appears in the review page HTML or GitHub repository.
- A key is used only with its explicitly selected provider. Custom endpoints must be public HTTPS URLs and are checked by WordPress's safe HTTP client.
- The queue and change snapshots are stored in a dedicated database table.
- Deactivation cancels scheduled work. Reactivation preserves settings, queued jobs, and saved metadata.
- This plugin adds only its own settings, queue, and media-tag taxonomy. It does not change other plugin, theme, media, or WordPress settings.

## Releasing

Push a version bump in the plugin header and `MAA_Plugin::VERSION`, then tag `vX.Y.Z`. The GitHub Actions release workflow builds the ZIP with the correct top-level directory and attaches it to the GitHub release. The first release may also be created with the same ZIP manually.
