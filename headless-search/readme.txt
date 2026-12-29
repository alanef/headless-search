=== Headless Search ===
Contributors: alanef
Donate link: https://github.com/sponsors/alanef
Tags: search, semantic, ai, embeddings, headless
Requires at least: 5.8
Tested up to: 7.2
Stable tag: 1.1.3
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI-powered semantic search using OpenAI embeddings for headless WordPress sites.

== Description ==

Headless Search provides AI-powered semantic search for WordPress sites using OpenAI embeddings. Unlike traditional keyword-based search, semantic search understands the meaning and context of search queries, delivering more relevant results.

= Key Features =

* **Semantic Search**: Uses OpenAI embeddings to understand search intent, not just keywords
* **REST API Endpoint**: Perfect for headless WordPress and decoupled architectures
* **Multi-Post Type Support**: Index posts, pages, and custom post types
* **Smart Indexing**: Only re-indexes content when it changes (content hash detection)
* **Settings Page**: Easy configuration for API key, model selection, and post type selection
* **Bulk Re-index**: Manual re-index functionality for initial setup or content migration

= How It Works =

1. When posts are published or updated, the plugin generates embeddings using OpenAI's API
2. Embeddings are stored efficiently in a custom database table
3. When a search query is made via the REST API, it's converted to an embedding
4. Results are ranked by cosine similarity (semantic relevance)

= REST API Endpoints =

**Search:**
`GET /wp-json/hsrch/v1/search?q=your+query&type=post,page&limit=10`

Parameters: `q` (required), `type` (comma-separated post types), `limit` (up to 50; missing, empty, 0 or negative uses the default of 10), `taxonomy` and `term` (only posts in that term or its child terms; the taxonomy must be public and shown in the REST API), and `include_excluded` (include posts the site leaves out by default).

Each result has `post_id`, `post_type` and `score`, then `title`, `url` and a plain-text `excerpt`. Only published posts without a password, of an indexed post type, are returned. The type must have public pages, or the permission check of its own WordPress REST API route must allow signed-out visitors. For a type without public pages, use `post_id` to build your own link, because `url` does not lead to a page. If your site restricts posts in another way, leave them out with the filter `hsrch_is_servable`. Registered shortcodes and the text they enclose are left out of the excerpt.

**Status:**
`GET /wp-json/hsrch/v1/status`

= Perfect For =

* Headless WordPress sites needing better search
* Knowledge bases and documentation sites
* Blogs with large content archives
* Any site where keyword search isn't sufficient

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/headless-search`
2. Activate the plugin through the 'Plugins' screen in WordPress
3. Go to Settings > Headless Search
4. Enter your OpenAI API key
5. Select which post types to index
6. Click "Re-index All" to generate embeddings for existing content

== Frequently Asked Questions ==

= Can I keep the API key out of the database? =

Yes. Define `HSRCH_OPENAI_API_KEY` in wp-config.php and the settings field is replaced by a note. A key saved in settings is never shown again: leave the field blank to keep it.

= Are searches limited? =

Query embeddings are cached for a day in the plugin's own table, so a repeated search does not call OpenAI. The cache keeps at most 1000 queries (about 8 MB) and drops the oldest first. Uncached searches are limited to 30 per visitor every 10 minutes and 5000 per site per day, and queries are limited to 200 characters. The filters `hsrch_ip_rate_limit`, `hsrch_daily_search_limit`, `hsrch_max_query_length`, `hsrch_query_cache_ttl` and `hsrch_query_cache_max_entries` change these. The per-visitor limit uses the connecting IP address, so behind a proxy or CDN the server must restore the real client IP (for example Apache mod_remoteip or nginx real_ip); otherwise all visitors share one limit. The plugin never reads proxy headers such as X-Forwarded-For itself, because clients can set them.

= How should a server-side caller search? =

A headless front end, an app server or an agent sends every search from one or a few server addresses, so it would share one per-visitor limit for all its users. Set a caller key: copy the new key shown under Settings > Headless Search into the field and save it, or define `HSRCH_CALLER_KEY` in wp-config.php. The caller sends it in the `X-HSRCH-Key` header (a `Bearer ` prefix is accepted; the filter `hsrch_caller_key_header` changes the header name). Calls with the key share one limit, 300 uncached searches every 10 minutes by default (filter `hsrch_caller_rate_limit`), and have their own daily limit of 2000 (filter `hsrch_caller_daily_limit`), so searches without the key never use up the caller's allowance and keyed calls do not count towards the per-site daily limit. A call with a wrong key is refused with 401 and counts against the per-visitor limit. A key set in wp-config.php can be any value; make it long and random, at least 16 characters. Calls without the header are limited per visitor as before.

= Can I change what is returned? =

Yes, with filters:

* `hsrch_default_limit`: results returned when the caller sends no limit (default 10).
* `hsrch_search_exclusions`: posts left out unless the caller sends `include_excluded`. Return `array( 'terms' => array( 'my_taxonomy' => array( 'term-slug' ) ), 'slug_prefixes' => array( 'archive-' ) )`. Child terms are excluded too. Nothing is excluded by default.
* `hsrch_min_score`: the lowest score a result may have, so a weak match returns no results. Off by default.
* `hsrch_excerpt_length`: excerpt length in words (default 55).
* `hsrch_is_servable`: return false to leave a published post out of results, for example one a membership plugin restricts by role. Search is public, so judge each post as an anonymous visitor would.

= What text is indexed? =

The title, excerpt, the names of the post's categories and other public terms, and the content without HTML or shortcodes, up to 20000 characters (filter `hsrch_max_input_chars`, or `hsrch_post_text` to change the text). Password-protected posts are not indexed.

= Do I need an OpenAI account? =

Yes, you need an OpenAI API key to generate embeddings. Sign up at https://platform.openai.com

= How much does it cost? =

OpenAI's text-embedding-3-small model costs approximately $0.02 per 1 million tokens. For most sites, this is just a few cents per month.

= Does it replace WordPress default search? =

No, this plugin provides a separate REST API endpoint for semantic search. It's designed for headless sites that consume WordPress via the REST API.

= Can I use it with a regular WordPress theme? =

Yes, but you'll need to implement custom search functionality that calls the REST API endpoint instead of using the default search.

= What embedding models are supported? =

The default is `text-embedding-3-small`. You can also use `text-embedding-3-large` or `text-embedding-ada-002` by changing the model name in settings.

= Does it work with custom post types? =

Yes. Tick the type in settings. It does not need public pages of its own: a type that signed-out visitors can only read through the WordPress REST API, as on many headless sites, is found too. For such a type, a post is left out if it has a title, content or excerpt that the type does not show in the REST API. WordPress's own internal types, such as menus and templates, are never found.

== Screenshots ==

1. Settings page with API configuration
2. Index status showing posts indexed by type
3. REST API search response

== Changelog ==

[See the changelog](https://github.com/alanef/headless-search/blob/main/headless-search/changelog.txt)

== Upgrade Notice ==

= 1.0.0 =
Initial release of Headless Search.

== Developer Resources ==

* [GitHub Repository](https://github.com/alanef/headless-search)
* [Report Issues](https://github.com/alanef/headless-search/issues)
