# AI Auto Poster

A WordPress plugin that generates and publishes posts with AI on a WP-Cron schedule.

- Text: **Groq** (key `gsk_…`) or **xAI Grok** (key `xai-…`). The provider is detected from the key.
- Images (optional): **AI Horde** (free, no sign-up; volunteer GPUs, so it can take from 30 seconds to 20 minutes or more when busy; a free personal key gives priority over anonymous jobs, and images that time out are retried automatically), **Cloudflare Workers AI** (free daily allowance), **OpenAI** or **xAI**.
- Tasks: master prompt + keywords, length in characters (the article always ends logically), publish or save as draft, image on/off, category, author, schedule.
- **Facebook tasks**: watch a Facebook page and copy its new posts into a chosen category, as they are (the first line becomes the title) or rewritten into an article by the AI, with translations, a link to the original and the post's picture as the featured image (or a generated image when the post has none, made in the background). See [Facebook tasks](#facebook-tasks).
- **Polylang or WPML**: the article is written in the main language and translated into the others; the posts are linked as translations. Polylang is used when both are active. WPML support goes through its public hooks (`wpml_active_languages`, `wpml_set_element_language_details`, …) and is covered by tests against a simulated WPML only — check it on a staging site first. A "Translate into missing languages" action in the Posts list works for any post. When a translation fails (the API is down, or the reply hits the model's output limit), the post is published without it and that language is tried again in the background, up to 3 attempts 15 minutes apart. A reply cut off by the output limit is first redone in smaller requests: the title and the short fields on their own, and the content split into parts on block boundaries.
- **Generate image**: the Posts list gets an "Image" column (it can be hidden in Screen Options) with the featured image thumbnail and a "Generate" / "Regenerate" link or the current progress, plus a bulk action; the post editor gets a button in the "AI Auto Poster" box of the post editor, while an image service is configured. The editor box shows the progress and puts the finished image into the editor's featured image field. The image description is the one saved when the post was generated, or is written by the text model from the title and text. The image is also set on the post's translations that have none. Posts that already have one can regenerate it (list and editor): the new image replaces the old one on the post and on translations that show the same or another generated image; an image chosen by hand for a translation is kept, and old images stay in the Media Library.
- **Post types**: in Settings, choose the standard and custom post types (posts, pages, any registered type with an admin screen) that get the Image column, the editor box, image generation and "Translate into missing languages". Posts only by default. Translations keep the type, page template, menu order, the parent (when it is already translated) and the terms of other taxonomies, mapped to their translations where Polylang or WPML translates the taxonomy. Generation tasks always create posts.
- **Cyr2Lat**: slugs are transliterated with the table of the post's language.
- **Yoast SEO**: meta description and focus keyphrase are filled in.
- Test generation with a preview, and a run log. The log page also shows what is queued or running right now (task runs, translations, images) with the current step, e.g. the AI Horde queue position, and refreshes itself.

The interface is in English with a Ukrainian translation included. WordPress picks the language from **Settings → General → Site Language**, or from the user's own **Language** in their profile.

## Installation

1. Download `ai-auto-poster.zip` from the [latest release](https://github.com/slc1/ai-auto-poster/releases/latest), upload it in **Plugins → Add New → Upload Plugin** and activate it (or copy the folder to `wp-content/plugins/ai-auto-poster/`).
2. **AI Auto Poster → Settings**: paste the API key, click **Check connection** and pick a model (`openai/gpt-oss-120b` is recommended for Groq).
3. Optionally set up an image service.
4. Check the output on **Test generation**, then create a task.

API keys can be defined in `wp-config.php` instead of the database:

```php
define( 'GAP_API_KEY', 'gsk_...' );          // Groq or xAI
define( 'GAP_OPENAI_API_KEY', 'sk-...' );    // OpenAI images
define( 'GAP_CF_API_TOKEN', '...' );         // Cloudflare images
define( 'GAP_HORDE_API_KEY', '...' );        // AI Horde images (optional)
```

## Updates

The plugin updates itself from the [GitHub releases](https://github.com/slc1/ai-auto-poster/releases) through the usual WordPress screens: a newer release shows up in **Dashboard → Updates** and on the Plugins screen, with its notes under "View details", and "Enable auto-updates" works too. WordPress checks GitHub at most every 12 hours ("Check again" on the Updates screen checks right away). A copy that is a git checkout (has a `.git` folder) is never updated this way.

Releasing a version: bump `Version` in `ai-auto-poster.php` and `GAP_VERSION`, push, then

```sh
git tag vX.Y.Z && git push origin vX.Y.Z
git archive --format=zip --prefix=ai-auto-poster/ -o ai-auto-poster.zip vX.Y.Z
gh release create vX.Y.Z ai-auto-poster.zip --title X.Y.Z --notes "..."
```

The zip leaves out `tests/` (see `.gitattributes`).

## Scheduling

WP-Cron runs when the site gets visits. For an exact schedule, add a system cron job, e.g.:

```
*/5 * * * * curl -s https://example.com/wp-cron.php > /dev/null
```

If a queued job stays waiting for more than a minute, the log page checks why WP-Cron does not start it — `DISABLE_WP_CRON` without a server cron, a site that cannot reach its own `wp-cron.php` (Basic Auth, firewall, SSL), or another plugin's event stuck at the head of the queue — and offers **Run now**, which runs the job in the browser request instead of WP-Cron.

## Facebook tasks

Choose **Copy new posts of a Facebook page** as the task type. Each run (every 15 or 30 minutes is a good schedule) reads the page's latest 25 posts and copies the ones it has not seen yet, oldest first, up to the "Posts per check" limit. By default the first check only remembers the posts already on the page, so the task copies posts published after it was created; set "Earlier posts to copy" (up to 25) to also copy that many of the latest existing posts. **Check source** in the task list reads the page without copying anything.

Two ways to read the page:

- **Graph API** — for a page you manage. Create an app at developers.facebook.com, open the Graph API Explorer, get a *page* access token with `pages_read_engagement`, and paste it with the page ID (or the page address). A page token made from a long-lived user token does not expire. Facebook does not give other pages' posts to the API without its "Page Public Content Access" review.
- **RSS feed** — for any public page. Create the page's feed in a service such as rss.app, FetchRSS or a self-hosted RSS-Bridge, and paste the feed address. How fresh and complete the posts are depends on that service (free plans often refresh only every few hours).

Copying someone else's content may need their permission; the link to the original can be added automatically. Posts without text (a shared link or a photo only) are skipped. A post that fails three checks in a row is skipped, so it does not block the others. The plugin never copies the same Facebook post twice: the WordPress post keeps its source ID in `_gap_source_id`.

## Translations

Files are in `languages/`: the template `ai-auto-poster.pot`, plus `ai-auto-poster-uk.po` with its compiled `.mo` and `.l10n.php` files. To add a language, create `ai-auto-poster-{locale}.po` from the template (e.g. with Poedit), then compile it. After changing strings in the code, regenerate the files with [WP-CLI](https://wp-cli.org/):

```
wp i18n make-pot . languages/ai-auto-poster.pot
wp i18n update-po languages/ai-auto-poster.pot languages
wp i18n make-mo languages
wp i18n make-php languages
```

The default master prompt is translated too, so new installs get it in the site language. A prompt that was already saved in the settings stays as it is.

## Tests

Unit tests run with plain PHP, without WordPress or a database: each test file stubs the WordPress functions it uses.

```
php tests/run.php
```

`test-slug-locale.php` needs the Cyr2Lat plugin. It looks for it next to this plugin (`wp-content/plugins/cyr2lat`) or at the path in the `CYR2LAT_DIR` environment variable, and is skipped if Cyr2Lat is not found.

## Important

Deleting the plugin with the **Delete** button in wp-admin runs `uninstall.php`, which **erases tasks, the log and the settings** (generated posts are kept). To update, replace the files instead of deleting the plugin.

## Requirements

WordPress 6.0+, PHP 7.4+. Optional: Polylang 3.7+ or WPML 4.5+, Cyr2Lat, Yoast SEO.

## License

[GPL-2.0-or-later](LICENSE), the same license as WordPress.
