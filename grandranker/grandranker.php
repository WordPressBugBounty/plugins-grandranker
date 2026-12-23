<?php
/**
 * Plugin Name: Grandranker
 * Plugin URI:  https://grandranker.com
 * Description: Automatically publish and update SEO-optimized articles from Grandranker — the AI content platform that helps you rank higher on Google and AI search engines.
 * Version:     1.9.6
 * Author:      Grandranker
 * License:     MIT
 */

defined('ABSPATH') || exit;

const GRANDRANKER_VERSION       = '1.9.6';
const GRANDRANKER_API_BASE      = 'https://app.grandranker.com';
// Body images on these hosts are copied into the Media Library (task 934).
const GRANDRANKER_IMAGE_HOSTS   = ['cdn.grandranker.com'];
// One request downloads at most this many new images, and starts none after
// this many seconds, so a post with many images answers inside Grandranker's
// 60 s timeout. The rest keep their CDN URL until the next push or
// mirror-images call; images already copied are reused, never downloaded again.
const GRANDRANKER_MAX_DOWNLOADS_PER_REQUEST = 8;
const GRANDRANKER_DOWNLOAD_SECONDS_PER_REQUEST = 30;
const GRANDRANKER_DOWNLOAD_TIMEOUT = 20;
const GRANDRANKER_OPT_TOKEN  = 'grandranker_api_token';
const GRANDRANKER_OPT_SECRET = 'grandranker_signing_secret';
const GRANDRANKER_OPT_SITE_URL = 'grandranker_site_url';
const GRANDRANKER_OPT_DEFAULT_AUTHOR = 'grandranker_default_author';
const GRANDRANKER_OPT_POST_STATUS    = 'grandranker_post_status';
const GRANDRANKER_OPT_SEO_PLUGIN     = 'grandranker_seo_plugin';
const GRANDRANKER_OPT_INDEXNOW_KEY   = 'grandranker_indexnow_key';
const GRANDRANKER_OPT_CONNECT_STATE  = 'grandranker_connect_state';
const GRANDRANKER_TRANSIENT_ACTIVATION_REDIRECT = 'grandranker_activation_redirect';

// ---------------------------------------------------------------------------
// IndexNow — Grandranker sends the site's key with each article, and this
// plugin serves it as /{key}.txt so Bing & co. can verify ownership before
// crawling newly published articles.
// ---------------------------------------------------------------------------

function grandranker_store_indexnow_key($payload) {
    $key = $payload['data']['indexnow_key'] ?? null;
    if ($key && preg_match('/^[a-f0-9]{8,128}$/i', $key)) {
        update_option(GRANDRANKER_OPT_INDEXNOW_KEY, $key);
    }
}

add_action('init', function () {
    $key = get_option(GRANDRANKER_OPT_INDEXNOW_KEY);
    if (empty($key)) return;

    $path = trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
    if ($path !== $key . '.txt') return;

    // Stray output from another plugin would corrupt the key file's contents.
    if (headers_sent()) return;

    header('Content-Type: text/plain; charset=utf-8');
    echo $key;
    exit;
});

// ---------------------------------------------------------------------------
// Connect — exchange the API token for an HMAC signing secret.
// ---------------------------------------------------------------------------

function grandranker_is_connected(): bool {
    return !empty(get_option(GRANDRANKER_OPT_SECRET));
}

/**
 * A site disconnected in Grandranker keeps its old secret here, so the settings
 * page asks. Only a clear "not connected" counts: with no answer, the page shows
 * what this site knows.
 */
function grandranker_disconnected_in_app(): bool {
    $response = wp_remote_get(GRANDRANKER_API_BASE . '/api/v1/plugin/status', [
        'timeout' => 5,
        'headers' => [
            'Authorization' => 'Bearer ' . get_option(GRANDRANKER_OPT_TOKEN, ''),
            'Accept'        => 'application/json',
        ],
    ]);

    if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) return false;

    $body = json_decode((string) wp_remote_retrieve_body($response), true);
    return ($body['data']['connected'] ?? null) === false;
}

function grandranker_connect($api_token) {
    update_option(GRANDRANKER_OPT_TOKEN, $api_token);
    update_option(GRANDRANKER_OPT_SITE_URL, home_url());

    $response = wp_remote_post(GRANDRANKER_API_BASE . '/api/v1/plugin/connect', [
        'timeout' => 20,
        'headers' => [
            'Authorization' => 'Bearer ' . $api_token,
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
        ],
        'body' => wp_json_encode(['site_url' => home_url()]),
    ]);

    if (is_wp_error($response)) {
        return new WP_Error('grandranker_connect_failed', $response->get_error_message());
    }

    $code = wp_remote_retrieve_response_code($response);
    $body = json_decode(wp_remote_retrieve_body($response), true);

    if ($code < 200 || $code >= 300 || empty($body['data']['signing_secret'])) {
        return new WP_Error(
            'grandranker_connect_failed',
            $body['error'] ?? "Connect failed (HTTP {$code})"
        );
    }

    update_option(GRANDRANKER_OPT_SECRET, $body['data']['signing_secret']);
    return true;
}

// ---------------------------------------------------------------------------
// Self-connect — after activation the site visits GrandRanker, which sends it
// back with a one-time code. The plugin trades the code for the same
// credentials the connection key gives. The state ties the return to this
// site's own request.
// ---------------------------------------------------------------------------

function grandranker_new_connect_state(): string {
    $state = wp_generate_password(32, false);
    update_option(GRANDRANKER_OPT_CONNECT_STATE, ['state' => $state, 'expires' => time() + 900]);
    return $state;
}

function grandranker_connect_url(): string {
    $stored = get_option(GRANDRANKER_OPT_CONNECT_STATE, []);
    $state  = is_array($stored) ? (string) ($stored['state'] ?? '') : '';

    return GRANDRANKER_API_BASE . '/wordpress/connect?site=' . rawurlencode(home_url())
        . '&state=' . rawurlencode($state)
        . '&return=' . rawurlencode(admin_url('admin.php?page=grandranker'));
}

/** Returns true, or a WP_Error whose code is 'expired', 'paused' or 'failed'. */
function grandranker_complete_connect(string $code, string $state) {
    $stored   = get_option(GRANDRANKER_OPT_CONNECT_STATE, []);
    $expected = is_array($stored) ? (string) ($stored['state'] ?? '') : '';
    $expires  = is_array($stored) ? (int) ($stored['expires'] ?? 0) : 0;

    if ($expected === '' || !hash_equals($expected, $state)) {
        return new WP_Error('failed', 'The connect state does not match.');
    }
    if ($expires < time()) {
        return new WP_Error('expired', 'The connect link expired.');
    }

    $response = wp_remote_post(GRANDRANKER_API_BASE . '/api/v1/plugin/exchange', [
        'timeout' => 15,
        'headers' => [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
        ],
        'body' => wp_json_encode(['code' => $code, 'state' => $state, 'site_url' => home_url()]),
    ]);

    if (is_wp_error($response)) {
        return new WP_Error('failed', $response->get_error_message());
    }

    $status = (int) wp_remote_retrieve_response_code($response);
    $body   = json_decode((string) wp_remote_retrieve_body($response), true);

    if ($status === 410) return new WP_Error('expired', 'The connect code was used or expired.');
    if ($status === 402) return new WP_Error('paused', 'The GrandRanker plan is paused.');
    // The exchange replies with top-level keys (no `data` wrapper, unlike /plugin/connect).
    if ($status !== 200 || empty($body['signing_secret']) || empty($body['api_token'])) {
        return new WP_Error('failed', "Connect failed (HTTP {$status})");
    }

    update_option(GRANDRANKER_OPT_TOKEN, $body['api_token']);
    update_option(GRANDRANKER_OPT_SECRET, $body['signing_secret']);
    update_option(GRANDRANKER_OPT_SITE_URL, home_url());
    delete_option(GRANDRANKER_OPT_CONNECT_STATE);
    return true;
}

function grandranker_get_default_author() {
    $author_id = (int) get_option(GRANDRANKER_OPT_DEFAULT_AUTHOR, 0);
    if ($author_id && get_userdata($author_id)) {
        return $author_id;
    }
    return 0;
}

// Signed deliveries run with no logged-in user, so an unset author left posts
// with post_author 0 and no byline. Fall back to the user whose display name
// matches the article's author, then to the first administrator.
function grandranker_resolve_author($article) {
    $default_author = grandranker_get_default_author();
    if ($default_author) {
        return $default_author;
    }

    $name = trim((string) ($article['author_name'] ?? ''));
    if ($name !== '') {
        $match = get_users(['search' => $name, 'search_columns' => ['display_name'], 'number' => 1, 'fields' => 'ID']);
        if (!empty($match)) {
            return (int) $match[0];
        }
    }

    $admins = get_users(['role' => 'administrator', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1, 'fields' => 'ID']);
    return empty($admins) ? 0 : (int) $admins[0];
}

// ---------------------------------------------------------------------------
// REST endpoints exposed to Grandranker.
// ---------------------------------------------------------------------------

add_action('rest_api_init', function () {
    register_rest_route('grandranker/v1', '/articles', [
        'methods'             => 'POST',
        'callback'            => 'grandranker_receive_article',
        'permission_callback' => 'grandranker_verify_signature',
    ]);

    register_rest_route('grandranker/v1', '/article-intents', [
        'methods'             => 'POST',
        'callback'            => 'grandranker_receive_intent',
        'permission_callback' => 'grandranker_verify_signature',
    ]);

    register_rest_route('grandranker/v1', '/articles/(?P<id>\d+)', [
        'methods'             => 'DELETE',
        'callback'            => 'grandranker_unpublish_article',
        'permission_callback' => 'grandranker_verify_signature',
    ]);

    register_rest_route('grandranker/v1', '/articles/(?P<id>\d+)/schema', [
        'methods'             => 'POST',
        'callback'            => 'grandranker_update_schema',
        'permission_callback' => 'grandranker_verify_signature',
    ]);

    register_rest_route('grandranker/v1', '/articles/(?P<id>\d+)/mirror-images', [
        'methods'             => 'POST',
        'callback'            => 'grandranker_mirror_images',
        'permission_callback' => 'grandranker_verify_signature',
    ]);

    register_rest_route('grandranker/v1', '/articles/(?P<id>\d+)/image-alt', [
        'methods'             => 'POST',
        'callback'            => 'grandranker_fill_image_alts',
        'permission_callback' => 'grandranker_verify_signature',
    ]);

    register_rest_route('grandranker/v1', '/media/dedupe', [
        'methods'             => 'POST',
        'callback'            => 'grandranker_dedupe_media',
        'permission_callback' => 'grandranker_verify_signature',
    ]);

    register_rest_route('grandranker/v1', '/language-alternates', [
        'methods'             => 'POST',
        'callback'            => 'grandranker_sync_language_alternates',
        'permission_callback' => 'grandranker_verify_timed_signature',
    ]);

    register_rest_route('grandranker/v1', '/ping', [
        'methods'             => 'POST',
        'callback'            => 'grandranker_ping',
        'permission_callback' => 'grandranker_verify_signature',
    ]);

    register_rest_route('grandranker/v1', '/seo/read', [
        'methods'             => 'POST',
        'callback'            => 'grandranker_seo_read',
        'permission_callback' => 'grandranker_verify_timed_signature',
    ]);

    register_rest_route('grandranker/v1', '/seo/apply', [
        'methods'             => 'POST',
        'callback'            => 'grandranker_seo_apply',
        'permission_callback' => 'grandranker_verify_timed_signature',
    ]);
});

function grandranker_ping() {
    // 1.9.0: Grandranker publishes extra-language articles only into Polylang or WPML.
    return [
        'ok'           => true,
        'version'      => GRANDRANKER_VERSION,
        'multilingual' => grandranker_multilingual_plugin(),
        'languages'    => grandranker_site_languages(),
        'capabilities' => ['language_alternates_changed' => grandranker_can_sync_alternates()],
    ];
}

// ---------------------------------------------------------------------------
// Multilanguage (1.9.0) — an article in another language than the site's main
// one (url_prefix "/es") is filed in that Polylang/WPML language and linked to
// its same-topic article in the other language. Main-language posts are left
// to the multilingual plugin's default, as before.
// ---------------------------------------------------------------------------

function grandranker_multilingual_plugin() {
    if (function_exists('pll_set_post_language')) return 'polylang';
    if (defined('ICL_SITEPRESS_VERSION')) return 'wpml';
    return null;
}

/** Language codes the multilingual plugin serves, or null without one. */
function grandranker_site_languages() {
    switch (grandranker_multilingual_plugin()) {
        case 'polylang':
            $slugs = function_exists('pll_languages_list') ? pll_languages_list(['fields' => 'slug']) : [];
            return array_values(array_map('strval', (array) $slugs));
        case 'wpml':
            $languages = apply_filters('wpml_active_languages', null, ['skip_missing' => 0]);
            return is_array($languages) ? array_values(array_map('strval', array_keys($languages))) : [];
    }
    return null;
}

/** The plugin's code for a Grandranker language ("es", "pt-BR" → "pt-br" or "pt"), or null. */
function grandranker_language_slug($code) {
    $languages = grandranker_site_languages();
    if (!is_array($languages) || !is_string($code) || $code === '') return null;

    $code = strtolower($code);
    $base = strtok($code, '-');
    foreach ([$code, str_replace('-', '_', $code), $base] as $candidate) {
        foreach ($languages as $language) {
            if (strtolower($language) === $candidate) return $language;
        }
    }
    return null;
}

/** An extra-language article: refuse it before insert when the site cannot file it in its language. */
function grandranker_language_refusal($article) {
    // The server's url_prefix decides: only an extra language gets one (a main article stored as
    // "en" on an en-GB site gets none), and it always needs Polylang or WPML.
    if (empty($article['url_prefix'])) return null;

    if (grandranker_multilingual_plugin() === null) {
        return 'Install Polylang or WPML to publish articles in other languages.';
    }
    if (grandranker_language_slug($article['language_code'] ?? '') === null) {
        return 'Add the language "' . ($article['language_code'] ?? '') . '" in Polylang or WPML first.';
    }
    return null;
}

function grandranker_can_sync_alternates() {
    return grandranker_multilingual_plugin() === 'polylang'
        && function_exists('pll_get_post_language') && function_exists('pll_get_post_translations')
        && function_exists('pll_save_post_translations');
}

/**
 * Change only Polylang relationships for a complete set of known posts. Never edit the post,
 * assign a language or detach an unrelated translation. A non-acknowledgement asks for review.
 */
function grandranker_sync_language_alternates(WP_REST_Request $request) {
    $payload = $request->get_json_params();
    $rows = $payload['data']['articles'] ?? null;
    $refuse = new WP_REST_Response(['code' => 'language_review_required'], 409);
    if (!grandranker_can_sync_alternates() || ($payload['event_type'] ?? '') !== 'language_alternates_changed'
        || !is_string($payload['event_id'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $payload['event_id'])
        || !is_array($rows) || !$rows || count($rows) > 100) return $refuse;

    $posts = $groups = $languages = [];
    foreach ($rows as $row) {
        $uuid = $row['id'] ?? null;
        if (!is_string($uuid) || $uuid === '' || isset($posts[$uuid]) || !is_array($row['hreflang_alternatives'] ?? null)
            || !array_key_exists('hreflang_group_id', $row)) return $refuse;
        $matches = get_posts([
            'meta_key' => '_grandranker_id', 'meta_value' => $uuid, 'post_type' => 'post',
            'post_status' => 'publish', 'numberposts' => 2, 'fields' => 'ids', 'lang' => '',
        ]);
        if (count($matches) !== 1) return $refuse;
        $post = (int) $matches[0];
        $language = grandranker_language_slug($row['hreflang_code'] ?? '');
        if (!$language || pll_get_post_language($post, 'slug') !== $language) return $refuse;
        $group = $row['hreflang_group_id'];
        if ($group === null) {
            if ($row['hreflang_alternatives'] !== []) return $refuse;
            $group = 'single:' . $uuid;
        } elseif (!is_string($group) || !$group || !$row['hreflang_alternatives']) {
            return $refuse;
        }
        if (isset($groups[$group][$language])) return $refuse;
        $groups[$group][$language] = $post;
        $posts[$uuid] = $post;
        $languages[$uuid] = $language;
    }

    // Reject partial groups before making any change. An external translation belongs to the site owner.
    foreach ($rows as $row) {
        $uuid = $row['id'];
        $post = $posts[$uuid];
        $current = (array) pll_get_post_translations($post);
        if (array_diff($current, $posts)) return $refuse;
        $expected = [$languages[$uuid] => $post];
        foreach ($row['hreflang_alternatives'] as $peer) {
            $id = $peer['id'] ?? null;
            if (!is_string($id) || !isset($posts[$id]) || isset($expected[$languages[$id]])) return $refuse;
            $expected[$languages[$id]] = $posts[$id];
        }
        if ($expected != $groups[$row['hreflang_group_id'] ?? 'single:' . $uuid]) return $refuse;
    }

    foreach ($groups as $translations) {
        pll_save_post_translations($translations);
    }
    foreach ($groups as $translations) {
        foreach ($translations as $post) {
            $actual = (array) pll_get_post_translations($post);
            if ($actual != $translations && !(count($translations) === 1 && !$actual)) return $refuse;
            // Do not let old fallback markup reappear if the translation plugin is later disabled.
            delete_post_meta($post, '_grandranker_hreflang');
        }
    }

    return new WP_REST_Response(['success' => true, 'event_id' => $payload['event_id']], 200);
}

/** File the post in its language and link it to its same-topic articles in the other languages. */
function grandranker_apply_language($post_id, $article) {
    $plugin = grandranker_multilingual_plugin();
    $alternates = is_array($article['hreflang_alternatives'] ?? null) ? $article['hreflang_alternatives'] : [];
    if ($plugin === null || (empty($article['url_prefix']) && $alternates === [])) return;

    $slug = grandranker_language_slug($article['language_code'] ?? '');
    if ($slug === null) return;

    $partners = [];
    foreach ($alternates as $alternate) {
        $partner_slug = grandranker_language_slug($alternate['language_code'] ?? '');
        if (empty($alternate['id']) || $partner_slug === null || $partner_slug === $slug) continue;
        $found = get_posts([
            'meta_key'    => '_grandranker_id',
            'meta_value'  => $alternate['id'],
            'post_type'   => 'post',
            'post_status' => 'any',
            'numberposts' => 1,
            'fields'      => 'ids',
        ]);
        if (!empty($found)) $partners[$partner_slug] = (int) $found[0];
    }

    if ($plugin === 'polylang') {
        pll_set_post_language($post_id, $slug);
        if ($partners !== [] && function_exists('pll_save_post_translations')) {
            $translations = function_exists('pll_get_post_translations') ? (array) pll_get_post_translations(reset($partners)) : [];
            pll_save_post_translations(array_merge($translations, $partners, [$slug => (int) $post_id]));
        }
        return;
    }

    // WPML: join the partner's translation group (trid), or start a new one.
    $trid = null;
    $source = null;
    foreach ($partners as $partner_slug => $partner_id) {
        $trid = apply_filters('wpml_element_trid', null, $partner_id, 'post_post');
        if ($trid) { $source = $partner_slug; break; }
    }
    do_action('wpml_set_element_language_details', [
        'element_id'           => (int) $post_id,
        'element_type'         => 'post_post',
        'trid'                 => $trid ?: false,
        'language_code'        => $slug,
        'source_language_code' => $source,
    ]);
}

function grandranker_verify_signature(WP_REST_Request $request) {
    $secret = get_option(GRANDRANKER_OPT_SECRET);
    if (empty($secret)) {
        return new WP_Error('grandranker_not_connected', 'Plugin is not connected.', ['status' => 401]);
    }

    $provided = $request->get_header('x-connector-signature');
    if (empty($provided)) $provided = $request->get_header('x-grandranker-signature'); // @brand-strip
    if (empty($provided)) {
        return new WP_Error('grandranker_missing_signature', 'Missing signature header.', ['status' => 401]);
    }

    $body = $request->get_body();
    $expected = hash_hmac('sha256', $body, $secret);

    if (!hash_equals($expected, $provided)) {
        return new WP_Error('grandranker_invalid_signature', 'Invalid signature.', ['status' => 401]);
    }

    return true;
}

/**
 * The site-fix routes change the customer's own pages, so a captured request
 * must not work again later: the signature covers "timestamp.body" and the
 * timestamp must be within 5 minutes of the site's clock.
 */
function grandranker_verify_timed_signature(WP_REST_Request $request) {
    $secret = get_option(GRANDRANKER_OPT_SECRET);
    if (empty($secret)) {
        return new WP_Error('grandranker_not_connected', 'Plugin is not connected.', ['status' => 401]);
    }

    $provided = $request->get_header('x-connector-signature');
    if (empty($provided)) $provided = $request->get_header('x-grandranker-signature'); // @brand-strip
    $timestamp = (string) $request->get_header('x-connector-timestamp');
    if (empty($provided) || !preg_match('/^\d{9,11}$/', $timestamp)) {
        return new WP_Error('grandranker_missing_signature', 'Missing signature or timestamp header.', ['status' => 401]);
    }

    if (abs(time() - (int) $timestamp) > GRANDRANKER_SIGNATURE_MAX_AGE) {
        return new WP_Error('stale_request', 'The request is too old.', ['status' => 401]);
    }

    $expected = hash_hmac('sha256', $timestamp . '.' . $request->get_body(), $secret);
    if (!hash_equals($expected, (string) $provided)) {
        return new WP_Error('grandranker_invalid_signature', 'Invalid signature.', ['status' => 401]);
    }

    return true;
}

// ---------------------------------------------------------------------------
// Site fixes (1.8.0): GrandRanker reads and writes a fixed set of head-level
// SEO fields on the customer's own pages, only after the customer approved a
// Before -> After in the app. Never the page body, title shown on the page or
// excerpt: no code below calls wp_update_post().
// ---------------------------------------------------------------------------

const GRANDRANKER_SIGNATURE_MAX_AGE = 300;
const GRANDRANKER_SEO_READ_MAX_URLS = 50;
const GRANDRANKER_SEO_APPLY_MAX_CHANGES = 20;
const GRANDRANKER_SEO_FIELDS = ['meta_title', 'meta_description', 'image_alt', 'json_ld', 'robots_noindex', 'llms_txt'];
const GRANDRANKER_OPT_LLMS_TXT = 'grandranker_llms_txt';

/** Front page first (url_to_postid() returns 0 for it), then any published post, page, product or CPT. */
function grandranker_resolve_page_url(string $url): int {
    // A URL on another host (the audited main site when WordPress runs on a
    // blog subdomain) is never this site's page.
    $bare = fn ($u) => preg_replace('/^www\./i', '', strtolower((string) wp_parse_url($u, PHP_URL_HOST)));
    if ($bare($url) !== $bare(home_url('/'))) {
        return 0;
    }

    $path = trim((string) wp_parse_url($url, PHP_URL_PATH), '/');
    $home_path = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');

    if ($path === $home_path) {
        $front = get_option('show_on_front') === 'page' ? (int) get_option('page_on_front') : 0;

        return $front;
    }

    // KY-1218: the WooCommerce shop page is a product archive, so
    // url_to_postid() returns 0 for it and its fixes were never drafted.
    $shop = grandranker_shop_page_id();
    if ($shop && trim((string) wp_parse_url(get_permalink($shop), PHP_URL_PATH), '/') === $path) {
        return $shop;
    }

    return (int) url_to_postid($url);
}

/**
 * KY-1264: the taxonomy of a category, tag or other term archive URL
 * (/category/blog/), or null. Its title and description live on the term,
 * not on a post, so /seo/read names it instead of calling it not a page.
 */
function grandranker_term_archive_taxonomy(string $url) {
    $bare = fn ($u) => preg_replace('/^www\./i', '', strtolower((string) wp_parse_url($u, PHP_URL_HOST)));
    if ($bare($url) !== $bare(home_url('/')) || !function_exists('get_term_by')) {
        return null;
    }

    $home_path = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
    $path = trim((string) wp_parse_url($url, PHP_URL_PATH), '/');
    if ($home_path !== '' && strpos($path . '/', $home_path . '/') === 0) {
        $path = trim(substr($path, strlen($home_path)), '/');
    }
    $path = preg_replace('#/page/\d+$#', '', $path);
    // WordPress puts the permalink front (/blog/ in /blog/%postname%/, or /index.php/) before the default
    // category base and every tag or custom taxonomy base, so match the path with and without it.
    $structure = (string) get_option('permalink_structure');
    $front = trim(strpos($structure, '%') !== false ? substr($structure, 0, strpos($structure, '%')) : '', '/');
    $paths = [$path];
    if ($front !== '' && strpos($path . '/', $front . '/') === 0) {
        $paths[] = trim(substr($path, strlen($front)), '/');
    }

    $bases = [
        'category' => trim((string) get_option('category_base'), '/') ?: 'category',
        'post_tag' => trim((string) get_option('tag_base'), '/') ?: 'tag',
    ];
    if (function_exists('get_taxonomies')) {
        foreach (get_taxonomies(['public' => true], 'objects') as $name => $taxonomy) {
            $slug = is_array($taxonomy->rewrite ?? null) ? trim((string) ($taxonomy->rewrite['slug'] ?? ''), '/') : '';
            if ($slug !== '' && !isset($bases[$name])) $bases[$name] = $slug;
        }
    }

    foreach ($paths as $candidate) {
        foreach ($bases as $taxonomy => $base) {
            if (strpos($candidate, $base . '/') !== 0) continue;
            if (get_term_by('slug', basename($candidate), $taxonomy)) return $taxonomy;
        }
    }

    return null;
}

/** The WooCommerce shop page id, or 0 without WooCommerce or a shop page. */
function grandranker_shop_page_id(): int {
    $id = function_exists('wc_get_page_id') ? (int) wc_get_page_id('shop') : 0;

    return max($id, 0);
}

/** The post whose head tags the current request prints: a single post or page, or the shop page on the shop archive. */
function grandranker_head_post_id(): int {
    if (is_singular()) return (int) get_the_ID();

    return function_exists('is_shop') && is_shop() ? grandranker_shop_page_id() : 0;
}

function grandranker_is_fixable_post(int $post_id): bool {
    $post = $post_id ? get_post($post_id) : null;

    return $post && $post->post_status === 'publish' && !in_array($post->post_type, ['attachment', 'revision', 'nav_menu_item'], true);
}

/** The meta key the active SEO plugin reads for a field, or null when no SEO plugin is active. */
function grandranker_seo_key(string $field) {
    $keys = [
        'yoast'    => ['meta_title' => '_yoast_wpseo_title', 'meta_description' => '_yoast_wpseo_metadesc'],
        'rankmath' => ['meta_title' => 'rank_math_title', 'meta_description' => 'rank_math_description'],
        'aioseo'   => ['meta_title' => '_aioseo_title', 'meta_description' => '_aioseo_description'],
        'seopress' => ['meta_title' => '_seopress_titles_title', 'meta_description' => '_seopress_titles_desc'],
    ];
    $seo = grandranker_active_seo_plugin();

    return $seo ? ($keys[$seo][$field] ?? null) : null;
}

function grandranker_own_seo_key(string $field): string {
    return $field === 'meta_title' ? '_grandranker_meta_title' : '_grandranker_meta_description';
}

/**
 * KY-1258: SEOPress prints the <title> and the description only while its
 * "Titles & Metas" module is on. With the module off nothing of SEOPress's
 * reaches the head, so we keep printing ours there.
 */
function grandranker_seopress_prints_head(): bool {
    if (!defined('SEOPRESS_VERSION') && !is_plugin_active('wp-seopress/seopress.php')) return false;

    $toggle = get_option('seopress_toggle');

    return is_array($toggle) && (string) ($toggle['toggle-titles'] ?? '') === '1';
}

function grandranker_seopress_prints_og(): bool {
    if (!defined('SEOPRESS_VERSION') && !is_plugin_active('wp-seopress/seopress.php')) return false;
    $toggle = get_option('seopress_toggle');
    $social = get_option('seopress_social_option_name');

    return is_array($toggle) && (string) ($toggle['toggle-social'] ?? '') === '1'
        && is_array($social) && (string) ($social['seopress_social_facebook_og'] ?? '') === '1';
}

// KY-1258: up to 1.8.5 the plugin did not know SEOPress, so on an SEOPress site
// our description went only to our own key and our wp_head tag printed it, as
// the first of two. From 1.8.6 SEOPress alone prints the head, from its own
// keys: copy ours across once, so the page keeps the description it showed
// (now once) and undo still finds the value it wrote. A value already set in
// SEOPress is the customer's and stays. SEOPress's <title> always won over
// ours, so only a title the customer approved as a site fix is copied; article
// SEO titles reach SEOPress on the article's next update, as with the other
// SEO plugins.
// Never on a visitor's page request: it runs on our one-minute WP-Cron event
// and on publish and wp-admin page loads, in batches under a short lock. A cursor saved
// after every post lets a batch that dies half-way continue on the next run.
// It is marked done, and every page purged from the page caches once, only
// when no post is left; only the document title waits for that point.
const GRANDRANKER_SEOPRESS_ADOPT_BATCH = 100;
add_action('grandranker_poll_deliveries', 'grandranker_adopt_seopress_values', 5);
add_action('admin_init', function () {
    if (!wp_doing_ajax()) grandranker_adopt_seopress_values();
});
function grandranker_adopt_seopress_values(): void {
    if (get_option('grandranker_seopress_adopted') || grandranker_active_seo_plugin() !== 'seopress') return;
    if (get_transient('grandranker_seopress_adopt_lock')) return;
    set_transient('grandranker_seopress_adopt_lock', 1, 60);

    global $wpdb;
    $cursor = (int) get_option('grandranker_seopress_adopt_cursor', 0);
    $ids = array_map('intval', $wpdb->get_col($wpdb->prepare(
        // Real posts only, as get_posts(post_status any) chose them: never a
        // revision (update_post_meta() on a revision writes to its parent),
        // trash, auto-draft or meta left behind by a deleted post.
        "SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key IN ('_grandranker_meta_description', '_grandranker_meta_title') AND p.post_type <> 'revision' AND p.post_status NOT IN ('trash', 'auto-draft') AND pm.post_id > %d ORDER BY pm.post_id LIMIT %d",
        $cursor,
        GRANDRANKER_SEOPRESS_ADOPT_BATCH
    )));
    update_meta_cache('post', $ids);

    foreach ($ids as $id) {
        foreach (['meta_description', 'meta_title'] as $field) {
            $value = (string) get_post_meta($id, grandranker_own_seo_key($field), true);
            $key = grandranker_seo_key($field);
            $copy = $value !== '' && (string) get_post_meta($id, $key, true) === ''
                && ($field === 'meta_description' || (string) get_post_meta($id, '_grandranker_sf_applied_meta_title', true) !== '');
            if ($copy && update_post_meta($id, $key, wp_slash($value))) {
                update_post_meta($id, '_grandranker_last_' . $key, wp_slash($value));
            }
        }
        update_option('grandranker_seopress_adopt_cursor', $id, false);
    }

    if (count($ids) < GRANDRANKER_SEOPRESS_ADOPT_BATCH) {
        // Autoloaded: every request on an SEOPress site reads it.
        update_option('grandranker_seopress_adopted', '1', true);
        delete_option('grandranker_seopress_adopt_cursor');
        // Our tag leaves every page that held it: one purge of the whole
        // LiteSpeed / WP Rocket cache, or cached pages keep both tags.
        grandranker_refresh_page_caches(0);
    }

    delete_transient('grandranker_seopress_adopt_lock');
}

/** The value a field holds now, as the app compares it ("" = nothing set). */
function grandranker_seo_raw(string $field, int $id): string {
    switch ($field) {
        case 'meta_title':
        case 'meta_description':
            return grandranker_provider_value($id, $field, grandranker_aioseo_post($id));
        case 'image_alt':
            return (string) get_post_meta($id, '_wp_attachment_image_alt', true);
        case 'json_ld':
            return (string) get_post_meta($id, '_grandranker_schema', true);
        case 'robots_noindex':
            return grandranker_is_noindex($id) ? '1' : '0';
        case 'llms_txt':
            return (string) get_option(GRANDRANKER_OPT_LLMS_TXT, '');
    }

    return '';
}

function grandranker_is_noindex(int $id): bool {
    switch (grandranker_active_seo_plugin()) {
        case 'yoast':
            return (string) get_post_meta($id, '_yoast_wpseo_meta-robots-noindex', true) === '1';
        case 'rankmath':
            return in_array('noindex', (array) get_post_meta($id, 'rank_math_robots', true), true);
    }

    return false;
}

/** Attachments shown on the page (body + featured image) whose alt text is empty. */
function grandranker_images_missing_alt(int $id): array {
    $ids = [];
    $content = (string) get_post_field('post_content', $id);
    if (preg_match_all('/wp-image-(\d+)/', $content, $m)) {
        $ids = array_map('intval', $m[1]);
    }
    $thumb = (int) get_post_thumbnail_id($id);
    if ($thumb) $ids[] = $thumb;

    $missing = [];
    foreach (array_unique($ids) as $attachment_id) {
        if (trim((string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true)) !== '') continue;
        $src = wp_get_attachment_url($attachment_id);
        if ($src) $missing[] = ['attachment_id' => $attachment_id, 'src' => $src];
    }

    return $missing;
}

function grandranker_schema_types(int $id): array {
    $schema = json_decode((string) get_post_meta($id, '_grandranker_schema', true), true);
    if (!is_array($schema)) return [];

    $nodes = isset($schema['@graph']) && is_array($schema['@graph']) ? $schema['@graph'] : [$schema];
    $types = [];
    foreach ($nodes as $node) {
        foreach ((array) ($node['@type'] ?? []) as $type) {
            if (is_string($type)) $types[] = $type;
        }
    }

    return array_values(array_unique($types));
}

function grandranker_seo_read(WP_REST_Request $request) {
    $urls = (array) (((array) $request->get_json_params())['urls'] ?? []);
    if (count($urls) > GRANDRANKER_SEO_READ_MAX_URLS) {
        return new WP_REST_Response(['code' => 'too_many_urls', 'max' => GRANDRANKER_SEO_READ_MAX_URLS], 422);
    }

    $pages = [];
    foreach ($urls as $url) {
        $url = (string) $url;
        $id = grandranker_resolve_page_url($url);
        if (!grandranker_is_fixable_post($id)) {
            $taxonomy = $id ? null : grandranker_term_archive_taxonomy($url);
            $pages[] = $taxonomy
                ? ['url' => $url, 'found' => false, 'reason' => 'unsupported_page_type', 'page_type' => 'term_archive', 'taxonomy' => $taxonomy]
                : ['url' => $url, 'found' => false, 'reason' => 'not_a_wordpress_page'];
            continue;
        }

        $model = grandranker_aioseo_post($id);
        $title = grandranker_provider_value($id, 'meta_title', $model);
        $description = grandranker_provider_value($id, 'meta_description', $model);
        $effective = $description !== '' ? $description : (string) get_post_meta($id, '_grandranker_meta_description', true);
        $pages[] = [
            'url' => $url,
            'found' => true,
            'target' => ['type' => 'wp_post', 'id' => $id, 'post_type' => get_post($id)->post_type],
            'seo_plugin' => grandranker_active_seo_plugin() ?? 'none',
            'fields' => [
                'meta_title' => ['raw' => $title, 'effective' => $title !== '' ? $title : (string) get_the_title($id)],
                'meta_description' => ['raw' => $description, 'effective' => $effective],
                'json_ld' => ['raw' => grandranker_seo_raw('json_ld', $id)],
                'robots_noindex' => grandranker_is_noindex($id),
            ],
            'images_missing_alt' => grandranker_images_missing_alt($id),
            'schema_types' => grandranker_schema_types($id),
            'head_sources' => grandranker_head_sources($id, $description),
        ];
    }

    return new WP_REST_Response([
        'pages' => $pages,
        'llms_txt' => (string) get_option(GRANDRANKER_OPT_LLMS_TXT, ''),
    ], 200);
}

/**
 * KY-1218: who prints the description and <title> on this page, so support can
 * explain a second description tag or a title our fix did not change.
 * "theme" = neither an SEO plugin nor we print it; a second description tag
 * next to ours then comes from the theme or another plugin.
 */
function grandranker_head_sources(int $id, string $description): array {
    $seo = grandranker_active_seo_plugin();
    $own = fn (string $field) => (string) get_post_meta($id, grandranker_own_seo_key($field), true) !== '';

    // A classic theme without title-tag support prints its own <title>; WordPress,
    // SEO plugins and our title filter never reach it. A block theme gets its
    // <title> from WordPress (wp_get_document_title) with or without that support.
    if (!current_theme_supports('title-tag') && !(function_exists('wp_is_block_theme') && wp_is_block_theme())) {
        $title = 'theme';
    } else {
        $title = $seo ?? ($own('meta_title') ? 'grandranker' : 'wordpress');
    }

    $fallback = (!$seo || $description === '') && $own('meta_description');
    return [
        'meta_description' => $fallback ? 'grandranker' : ($seo ?? 'theme'),
        'meta_title' => $title,
    ];
}

function grandranker_seo_apply(WP_REST_Request $request) {
    $changes = (array) (((array) $request->get_json_params())['changes'] ?? []);
    if (count($changes) > GRANDRANKER_SEO_APPLY_MAX_CHANGES) {
        return new WP_REST_Response(['code' => 'too_many_changes', 'max' => GRANDRANKER_SEO_APPLY_MAX_CHANGES], 422);
    }

    $results = [];
    foreach ($changes as $change) {
        $results[] = grandranker_seo_apply_one((array) $change);
    }

    return new WP_REST_Response(['results' => $results], 200);
}

function grandranker_seo_apply_one(array $change): array {
    $change_id = (string) ($change['change_id'] ?? '');
    $field = (string) ($change['field'] ?? '');
    $target = (array) ($change['target'] ?? []);
    $id = (int) ($target['id'] ?? 0);
    $new = (string) ($change['new_value'] ?? '');
    $reply = fn ($result, $extra = []) => ['change_id' => $change_id, 'result' => $result] + $extra;

    if (!in_array($field, GRANDRANKER_SEO_FIELDS, true)) {
        return $reply('unsupported_field');
    }

    $type = (string) ($target['type'] ?? '');
    $valid_target = ($field === 'llms_txt' && $type === 'wp_site')
        || ($field === 'image_alt' && $type === 'wp_attachment' && ($post = get_post($id)) && $post->post_type === 'attachment')
        || (!in_array($field, ['llms_txt', 'image_alt'], true) && $type === 'wp_post' && grandranker_is_fixable_post($id));
    if (!$valid_target) {
        return $reply('not_found');
    }

    // A retry after a timed-out call: the first call already wrote it. Answer
    // applied, not drift, so the app can still undo it and close the issue.
    // Only for a write this plugin made: the same value typed by hand is the
    // customer's own change, so it stays drift and undo never touches it.
    $is_meta = in_array($field, ['meta_title', 'meta_description'], true);
    $model = $is_meta ? grandranker_aioseo_post($id) : null;
    // Never approve a fix or undo against an unverified compatibility copy.
    if ($model === false) return $reply('unsupported_field');
    $live = $is_meta ? grandranker_provider_value($id, $field, $model) : grandranker_seo_raw($field, $id);
    if ($live === $new && grandranker_seo_applied_marker($field, $id) === grandranker_seo_change_hash($change_id, $new)) {
        // The first call may have timed out before its cache refresh finished.
        grandranker_refresh_yoast_indexable($field, $id, $new);
        if ($field !== 'llms_txt') {
            grandranker_refresh_page_caches($field === 'image_alt' ? 0 : $id);
        }

        return $reply('applied', ['previous' => (string) ($change['expected_previous'] ?? ''), 'already' => true]);
    }

    if ($field === 'robots_noindex' && !grandranker_noindex_change_allowed($id, $new)) {
        return $reply(in_array(grandranker_active_seo_plugin(), [null, 'aioseo', 'seopress'], true) ? 'unsupported_field' : 'unsupported_value');
    }

    if ($field === 'json_ld' && $new !== '') {
        $decoded = json_decode($new, true);
        if (!is_array($decoded) || $decoded === []) {
            return $reply('invalid_value');
        }
    }

    // An alt of only spaces counts as empty, the same as the read reports it.
    if (($field === 'image_alt' ? trim($live) : $live) !== (string) ($change['expected_previous'] ?? '')) {
        return $reply('drift', ['live' => $live]);
    }

    if (!grandranker_seo_write($field, $id, $new, $model)) return $reply('unsupported_field');
    grandranker_seo_mark_applied($field, $id, grandranker_seo_change_hash($change_id, $new));
    if ($field !== 'llms_txt') {
        grandranker_refresh_page_caches($field === 'image_alt' ? 0 : $id);
    }

    return $reply('applied', ['previous' => $live]);
}

function grandranker_seo_change_hash(string $change_id, string $new): string {
    return md5($change_id . '|' . $new);
}

function grandranker_seo_applied_marker(string $field, int $id): string {
    return $field === 'llms_txt'
        ? (string) get_option('grandranker_sf_applied_llms_txt', '')
        : (string) get_post_meta($id, '_grandranker_sf_applied_' . $field, true);
}

function grandranker_seo_mark_applied(string $field, int $id, string $hash): void {
    if ($field === 'llms_txt') {
        update_option('grandranker_sf_applied_llms_txt', $hash, false);
    } else {
        update_post_meta($id, '_grandranker_sf_applied_' . $field, $hash);
    }
}

/**
 * We only ever take noindex off. Putting it back is allowed only as the undo of
 * our own removal, so the plugin can never hide a page Google could see.
 */
function grandranker_noindex_change_allowed(int $id, string $new): bool {
    $seo = grandranker_active_seo_plugin();
    if ($seo !== 'yoast' && $seo !== 'rankmath') return false;
    if ($new === '0') return true;

    // The marker names the SEO plugin we removed it in: after a switch to
    // another SEO plugin, undo must not add noindex there.
    $marker = (string) get_post_meta($id, '_grandranker_noindex_removed', true);

    return $new === '1' && ($marker === $seo || ($marker === '1' && $seo === 'yoast'));
}

function grandranker_seo_write(string $field, int $id, string $value, $model = null): bool {
    switch ($field) {
        case 'meta_title':
        case 'meta_description':
            $model = $model ?? grandranker_aioseo_post($id);
            if ($model === false || ($model && !grandranker_save_aioseo($model, [$field => $value]))) return false;
            $keys = array_filter([grandranker_own_seo_key($field), grandranker_seo_key($field)]);
            foreach ($keys as $key) {
                if ($value === '') {
                    delete_post_meta($id, $key);
                } else {
                    update_post_meta($id, $key, wp_slash($value));
                }
            }
            break;
        case 'image_alt':
            if ($value === '') {
                delete_post_meta($id, '_wp_attachment_image_alt');
                delete_post_meta($id, '_grandranker_alt_fixed');
            } else {
                update_post_meta($id, '_wp_attachment_image_alt', wp_slash($value));
                update_post_meta($id, '_grandranker_alt_fixed', '1');
            }
            break;
        case 'json_ld':
            if ($value === '') {
                delete_post_meta($id, '_grandranker_schema');
            } else {
                update_post_meta($id, '_grandranker_schema', wp_slash(wp_json_encode(json_decode($value, true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
            }
            break;
        case 'robots_noindex':
            grandranker_write_noindex($id, $value === '1');
            break;
        case 'llms_txt':
            // Not autoloaded: only the /llms.txt request reads it.
            update_option(GRANDRANKER_OPT_LLMS_TXT, $value, false);
            break;
    }

    grandranker_refresh_yoast_indexable($field, $id, $value);
    return true;
}

function grandranker_write_noindex(int $id, bool $noindex): void {
    if (grandranker_active_seo_plugin() === 'yoast') {
        if ($noindex) {
            update_post_meta($id, '_yoast_wpseo_meta-robots-noindex', '1');
        } else {
            delete_post_meta($id, '_yoast_wpseo_meta-robots-noindex');
        }
    } else {
        $robots = array_values(array_diff((array) get_post_meta($id, 'rank_math_robots', true), ['noindex', 'index', '']));
        $robots[] = $noindex ? 'noindex' : 'index';
        update_post_meta($id, 'rank_math_robots', $robots);
    }

    if ($noindex) {
        delete_post_meta($id, '_grandranker_noindex_removed');
    } else {
        update_post_meta($id, '_grandranker_noindex_removed', (string) grandranker_active_seo_plugin());
    }
}

/**
 * Yoast prints from its indexables table, not post meta, so a meta write alone
 * changes nothing on the page until Yoast rebuilds the row. Update the row we
 * changed; any Yoast internals error is ignored (the app checks the live page).
 */
function grandranker_refresh_yoast_indexable(string $field, int $id, string $value): void {
    do_action('grandranker_seo_field_written', $field, $id, $value);

    if (grandranker_active_seo_plugin() !== 'yoast' || !function_exists('YoastSEO') || $field === 'llms_txt') return;

    $columns = ['meta_title' => 'title', 'meta_description' => 'description', 'robots_noindex' => 'is_robots_noindex'];
    if (!isset($columns[$field])) return;

    try {
        $repository = YoastSEO()->classes->get('Yoast\WP\SEO\Repositories\Indexable_Repository');
        $indexable = $repository ? $repository->find_by_id_and_type($id, 'post', false) : null;
        if ($indexable) {
            $indexable->{$columns[$field]} = $field === 'robots_noindex' ? ($value === '1' ? true : null) : ($value === '' ? null : $value);
            $indexable->save();
        }
    } catch (\Throwable $e) {
        // The verify step in the app reports "not visible yet" instead.
    }
}

function grandranker_refresh_page_caches(int $id): void {
    if ($id) {
        clean_post_cache($id);
        do_action('litespeed_purge_post', $id);
        if (function_exists('rocket_clean_post')) rocket_clean_post($id);
    } else {
        // An image can sit on any page: purge everything the cache plugins allow.
        do_action('litespeed_purge_all');
        if (function_exists('rocket_clean_domain')) rocket_clean_domain();
    }
}

/**
 * Fill alt text on render for images whose attachment alt we fixed, when the
 * block HTML has none. post_content is never edited.
 */
function grandranker_fill_img_alt($tag, $context = '', $attachment_id = 0) {
    $attachment_id = (int) $attachment_id;
    if (!$attachment_id && preg_match('/wp-image-(\d+)/', (string) $tag, $m)) {
        $attachment_id = (int) $m[1];
    }
    if (!$attachment_id || (string) get_post_meta($attachment_id, '_grandranker_alt_fixed', true) !== '1') return $tag;

    $alt = trim((string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true));
    if ($alt === '') return $tag;

    // Walk the real attributes, so text inside another attribute's quotes
    // (title="... alt='' ...") is never taken for the alt attribute.
    if (!preg_match('/^<img\b/i', $tag)) return $tag;
    preg_match_all('/([^\s=\/>"\']+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'>]+))?/', $tag, $attrs, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, 4);
    foreach ($attrs as $attr) {
        if (strtolower($attr[1][0]) !== 'alt') continue;
        $value = isset($attr[2]) ? trim($attr[2][0], "\"' ") : '';
        if (trim($value) !== '') return $tag;

        return substr($tag, 0, $attr[0][1]) . 'alt="' . esc_attr($alt) . '"' . substr($tag, $attr[0][1] + strlen($attr[0][0]));
    }

    return preg_replace('/^<img\b/i', '<img alt="' . esc_attr($alt) . '"', $tag, 1);
}
add_filter('wp_content_img_tag', 'grandranker_fill_img_alt', 10, 3);

/** /llms.txt from the plugin option, unless the site has a real file (the web server serves that first). */
function grandranker_serve_llms_txt(): void {
    $path = trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
    if ($path !== 'llms.txt') return;

    $text = (string) get_option(GRANDRANKER_OPT_LLMS_TXT, '');
    if ($text === '' || headers_sent()) return;

    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text file, not HTML.
    exit;
}
add_action('init', 'grandranker_serve_llms_txt');

/**
 * wp_insert_post() gives an existing post today's date unless the date is
 * passed back in, so every update moved a live post to the top of the blog.
 * A draft is left alone: it should get its date when it goes live.
 */
function grandranker_kept_post_date($post_id): array {
    if (!in_array(get_post_status($post_id), ['publish', 'future'], true)) {
        return [];
    }

    return [
        'post_date'     => get_post_field('post_date', $post_id),
        'post_date_gmt' => get_post_field('post_date_gmt', $post_id),
    ];
}

// A plugin without this route must never receive a private send as a normal publish.
function grandranker_receive_intent(WP_REST_Request $request) {
    $payload = $request->get_json_params();
    if (empty($payload['data']['articles'][0]['wordpress_send'])) {
        return new WP_Error('grandranker_missing_intent', 'Missing WordPress post status.', ['status' => 422]);
    }
    return grandranker_receive_article($request);
}

function grandranker_insert_article($post_data, $article) {
    if (empty($post_data['ID']) && array_key_exists('wordpress_send', $article)) {
        // WordPress converts future to publish inside the next minute. A late
        // collection must leave a draft, even if media preparation took time.
        $post_data['post_status'] = 'draft';
        $when = $article['wordpress_send'];
        if (is_string($when) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:00Z$/D', $when)
            && strtotime($when) > time() + 60) {
            $post_data['post_status'] = 'future';
            $post_data['post_date_gmt'] = gmdate('Y-m-d H:i:s', strtotime($when));
            $post_data['post_date'] = get_date_from_gmt($post_data['post_date_gmt']);
        }
    }
    return wp_insert_post(wp_slash($post_data), true);
}

// WP_Query excludes Trash from 'any'. Prefer an active match, then check
// Trash explicitly before either the REST or pull path creates a new post.
function grandranker_publish_target($article_id) {
    if (!$article_id) return null;

    $query = [
        'meta_key'    => '_grandranker_id',
        'meta_value'  => $article_id,
        'post_type'   => 'post',
        'numberposts' => 1,
        'fields'      => 'ids',
        'lang'        => '',
    ];
    $matches = get_posts($query + ['post_status' => 'any']);
    if ($matches) return $matches[0];

    if (get_posts($query + ['post_status' => 'trash'])) {
        return new WP_Error('article_in_trash', 'This post is in the WordPress Trash. Restore it in WordPress before sending the article again.', ['status' => 409]);
    }

    return null;
}

function grandranker_receive_article(WP_REST_Request $request) {
    $payload = $request->get_json_params();
    $article = $payload['data']['articles'][0] ?? null;

    if (!$article || empty($article['title'])) {
        return new WP_Error('grandranker_bad_payload', 'No article in payload.', ['status' => 400]);
    }

    $language_refusal = grandranker_language_refusal($article);
    if ($language_refusal) {
        return new WP_Error('grandranker_language_missing', $language_refusal, ['status' => 422]);
    }

    grandranker_store_indexnow_key($payload);

    $existing_id = grandranker_publish_target($article['id'] ?? null);
    if (is_wp_error($existing_id)) {
        return $existing_id;
    }

    $post_data = [
        'post_title'   => wp_strip_all_tags($article['title']),
        'post_name'    => sanitize_title($article['slug'] ?? $article['title']),
        'post_content' => grandranker_clean_content_html($article['content_html'] ?? ''),
        'post_excerpt' => $article['meta_description'] ?? '',
        'post_status'  => grandranker_post_status_for($existing_id),
        'post_type'    => 'post',
        'meta_input'   => grandranker_build_meta_input($article),
    ];

    if ($existing_id) {
        $post_data['ID'] = $existing_id;
        $post_data += grandranker_kept_post_date($existing_id);
    }

    // Updates keep the post's current author unless a Default author is set.
    $author = $existing_id ? grandranker_get_default_author() : grandranker_resolve_author($article);
    if ($author) {
        $post_data['post_author'] = $author;
    }

    if (!empty($article['category'])) {
        $cat_id = grandranker_ensure_category($article['category']);
        if ($cat_id) $post_data['post_category'] = [$cat_id];
    }

    // wp_insert_post() expects slashed data and strips one level of slashes,
    // which corrupts backslashes in the JSON-LD schema meta (\" and \uXXXX).
    $post_id = grandranker_insert_article($post_data, $article);

    if (is_wp_error($post_id)) {
        return new WP_Error('grandranker_insert_failed', $post_id->get_error_message(), ['status' => 500]);
    }

    grandranker_publish_seo($post_id, $post_data['meta_input']);
    grandranker_apply_language($post_id, $article);

    if (!empty($article['tags']) && is_array($article['tags'])) {
        wp_set_post_tags($post_id, $article['tags']);
    }

    $media = grandranker_attach_media($post_id, $article);

    $status = $existing_id ? 200 : 201;
    return new WP_REST_Response([
        'post_id'        => $post_id,
        'url'            => get_permalink($post_id),
        'post_status'    => get_post_status($post_id),
        'scheduled_at' => grandranker_scheduled_at($post_id),
        'updated'        => (bool) $existing_id,
        'featured_image' => $media['featured_image'],
        'content_images' => $media['content_images'],
    ], $status);
}

function grandranker_clean_content_html($html) {
    $html = preg_replace('/<script\s+type=["\']application\/ld\+json["\']>.*?<\/script>\s*/s', '', $html);
    // hreflang in the body is ignored by search engines. 1.9.0 keeps the tags
    // Grandranker sends in hreflang_tags and prints them in the head instead,
    // unless Polylang or WPML prints its own (see grandranker_hreflang_links()).
    $html = preg_replace('/<link\s+rel=["\']alternate["\']\s+hreflang=["\'][^"\']*["\']\s+href=["\'][^"\']*["\']\s*\/?>\s*/i', '', $html);
    return ltrim($html);
}

// The setting applies only when creating a post. Editors own its visibility thereafter.
function grandranker_post_status_for($existing_id): string {
    return ($existing_id ? get_post_status($existing_id) : false) ?: grandranker_get_post_status();
}

function grandranker_scheduled_at($post_id) {
    if (get_post_status($post_id) !== 'future') return null;
    $date = get_post_field('post_date_gmt', $post_id);
    return $date && $date !== '0000-00-00 00:00:00' ? str_replace(' ', 'T', $date) . 'Z' : null;
}

function grandranker_get_post_status() {
    $status = get_option(GRANDRANKER_OPT_POST_STATUS, 'publish');
    $allowed = ['publish', 'draft', 'pending'];
    return in_array($status, $allowed, true) ? $status : 'publish';
}

function grandranker_detect_seo_plugin() {
    return grandranker_active_seo_plugin() ?? 'none';
}

// AIOSEO 4 reads aioseo_posts. Null means post meta is authoritative,
// false means the model failed and only a compatibility copy is available.
function grandranker_aioseo_post(int $id) {
    if (grandranker_active_seo_plugin() !== 'aioseo') return null;

    try {
        if (!is_callable([\AIOSEO\Plugin\Common\Models\Post::class, 'getPost'])) {
            if (function_exists('aioseo')) throw new RuntimeException('Missing AIOSEO post API');
            return null;
        }
        $post = \AIOSEO\Plugin\Common\Models\Post::getPost($id);
        if (!is_object($post)) throw new RuntimeException('Missing post model');
        if (empty($post->post_id)) $post->post_id = $id;
        if ((int) $post->post_id !== $id) throw new RuntimeException('Unexpected post ID');
        // Resolve magic properties inside the guard as well.
        return ['post' => $post, 'meta_title' => (string) ($post->title ?? ''), 'meta_description' => (string) ($post->description ?? '')];
    } catch (Throwable $e) {
        error_log('GrandRanker: AIOSEO read failed for post ' . $id . ': ' . $e->getMessage());
        return false;
    }
}

function grandranker_provider_value(int $id, string $field, $model): string {
    if ($model) return $model[$field];

    return (string) get_post_meta($id, grandranker_seo_key($field) ?? grandranker_own_seo_key($field), true);
}

function grandranker_save_aioseo(array $model, array $values): bool {
    try {
        $post = $model['post'];
        foreach ($values as $field => $value) {
            $column = $field === 'meta_title' ? 'title' : 'description';
            $post->$column = $value;
        }
        if ($post->save() === false) throw new RuntimeException('Save failed');
        return true;
    } catch (Throwable $e) {
        error_log('GrandRanker: AIOSEO write failed: ' . $e->getMessage());
        return false;
    }
}

// Both delivery paths wait for a real post ID before touching editor fields.
// The fallback changes on every send, so track ownership separately per provider.
function grandranker_publish_seo(int $id, array $meta): void {
    $model = grandranker_aioseo_post($id);
    $values = [];
    foreach (['meta_title', 'meta_description'] as $field) {
        $key = grandranker_seo_key($field);
        $own = grandranker_own_seo_key($field);
        if (!$key || !isset($meta[$own])) continue;

        $live = grandranker_provider_value($id, $field, $model);
        if ($live !== '' && $live !== (string) get_post_meta($id, '_grandranker_last_' . $key, true)) continue;
        $values[$field] = (string) $meta[$own];
    }

    // Save both fields together so a partial update cannot discard the other.
    $saved = $model !== false && (!$model || !$values || grandranker_save_aioseo($model, $values));
    foreach ($values as $field => $value) {
        $key = grandranker_seo_key($field);
        if ($value === '') {
            delete_post_meta($id, $key);
        } else {
            update_post_meta($id, $key, wp_slash($value));
        }
        if ($saved && ($model || get_post_meta($id, $key, true) === $value)) {
            update_post_meta($id, '_grandranker_last_' . $key, wp_slash($value));
        }
        if (grandranker_active_seo_plugin() === 'yoast') grandranker_refresh_yoast_indexable($field, $id, $value);
    }

    grandranker_adopt_seopress_values();
}

function grandranker_build_meta_input($article) {
    $meta = [
        '_grandranker_id' => $article['id'] ?? null,
    ];

    $seo = grandranker_detect_seo_plugin();

    // Keep the fallback for deactivation. Publish to the same fields as site fixes.
    foreach (['meta_title', 'meta_description'] as $field) {
        if (array_key_exists($field, $article)) {
            $meta[grandranker_own_seo_key($field)] = (string) $article[$field];
        }
    }

    // Focus keyword — without it the SEO plugin's Focus Keyword field is empty
    // and every keyword check fails, even when the content is optimized.
    // (AIOSEO stores keyphrases in its own table, not post meta, so skip it.)
    $focus_keyword = $article['focus_keyword'] ?? '';
    if ($focus_keyword && $seo !== 'none') {
        switch ($seo) {
            case 'rankmath':
                $meta['rank_math_focus_keyword'] = $focus_keyword;
                break;
            case 'yoast':
                $meta['_yoast_wpseo_focuskw'] = $focus_keyword;
                break;
            case 'seopress':
                $meta['_seopress_analysis_target_kw'] = $focus_keyword;
                break;
        }
    }

    // No schema (the "SEO plugin handles it" switch) must also empty what an
    // earlier send left, or the old block keeps printing.
    $meta['_grandranker_schema'] = !empty($article['json_ld_schema'])
        ? wp_json_encode($article['json_ld_schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        : '';

    // 1.9.0: same-topic articles in other languages, printed in the head (below).
    // Empty when there is none, so a send without partners clears an old list.
    $meta['_grandranker_hreflang'] = is_string($article['hreflang_tags'] ?? null) ? $article['hreflang_tags'] : '';

    return $meta;
}

/**
 * 1.9.0: the hreflang links Grandranker sent, rebuilt from their values so
 * only <link rel="alternate" hreflang> tags reach the head. Polylang and WPML
 * print their own, so this stays quiet while either is active.
 */
function grandranker_hreflang_links($stored) {
    if (!is_string($stored) || $stored === '') return '';

    preg_match_all('/<link\s+rel=["\']alternate["\']\s+hreflang=["\']([A-Za-z0-9-]+)["\']\s+href=["\']([^"\']+)["\']\s*\/?>/i', $stored, $matches, PREG_SET_ORDER);
    $links = '';
    foreach ($matches as $match) {
        $href = esc_url(html_entity_decode($match[2], ENT_QUOTES));
        if ($href === '') continue;
        $links .= '<link rel="alternate" hreflang="' . esc_attr($match[1]) . '" href="' . $href . '" />' . "\n";
    }
    return $links;
}

function grandranker_print_hreflang() {
    if (!is_singular('post') || grandranker_multilingual_plugin() !== null) return;

    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each value is escaped in grandranker_hreflang_links().
    echo grandranker_hreflang_links(get_post_meta(get_the_ID(), '_grandranker_hreflang', true));
}
add_action('wp_head', 'grandranker_print_hreflang', 1);

// 1.8.0: any singular page, not only posts. Only pages that hold our key print
// anything, and site fixes store it only after the customer approved it.
add_action('wp_head', function () {
    $post_id = grandranker_head_post_id();
    if (!$post_id) return;

    $schema = get_post_meta($post_id, '_grandranker_schema', true);
    if (empty($schema)) return;

    // Schema saved by plugin versions < 1.5.3 may have had its backslashes
    // stripped on save; never output JSON that no longer parses.
    $decoded_schema = json_decode($schema, true);
    if ($decoded_schema === null) return;

    $safe_schema = wp_json_encode(
        $decoded_schema,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );

    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Re-encoded JSON must not be HTML-escaped or the schema becomes invalid.
    echo '<script type="application/ld+json">' . "\n" . $safe_schema . "\n" . '</script>' . "\n";
}, 1);

// An empty editor field can still produce a template description. Only while
// falling back, check the head for that tag before adding another one.
add_action('wp_head', function () {
    $id = grandranker_head_post_id();
    if (!$id) return;
    $description = (string) get_post_meta($id, '_grandranker_meta_description', true);
    if ($description === '') return;

    $tag = '<meta name="description" content="' . esc_attr($description) . '" />' . "\n";
    if (!grandranker_active_seo_plugin()) {
        echo $tag;
        return;
    }
    if (grandranker_seo_raw('meta_description', $id) !== '') return;

    if (ob_start()) $GLOBALS['grandranker_description_buffer'] = [ob_get_level(), $tag];
}, PHP_INT_MIN);

add_action('wp_head', function () {
    if (!isset($GLOBALS['grandranker_description_buffer'])) return;
    [$level, $tag] = $GLOBALS['grandranker_description_buffer'];
    unset($GLOBALS['grandranker_description_buffer']);
    if (ob_get_level() !== $level) return;
    $head = ob_get_clean();
    // Keep template output in place and preserve unrelated head tags.
    $html = preg_replace_callback('~<meta\b[^>]*?\sname\s*=\s*["\']description["\'][^>]*>~i', function () use ($tag) {
        return $tag;
    }, $head, 1, $count);
    echo $count ? $html : $head . $tag;
}, PHP_INT_MAX);

// SEOPress controls Open Graph independently of Titles & Metas.
add_action('wp_head', function () {
    $post_id = grandranker_head_post_id();
    if (!$post_id) return;
    $seo = grandranker_active_seo_plugin();

    // Site fixes on pages and products never add Open Graph tags.
    if (!is_singular('post') || ($seo && $seo !== 'seopress') || grandranker_seopress_prints_og()) return;

    $title = get_post_meta($post_id, '_grandranker_meta_title', true) ?: get_the_title($post_id);
    $description = get_post_meta($post_id, '_grandranker_meta_description', true);
    $og = [
        'og:type' => 'article',
        'og:title' => $title,
        'og:description' => $description,
        'og:url' => get_permalink($post_id),
        'og:image' => get_the_post_thumbnail_url($post_id, 'full'),
    ];
    foreach ($og as $property => $content) {
        if ($content) {
            echo '<meta property="' . $property . '" content="' . esc_attr($content) . '" />' . "\n";
        }
    }
}, 1);

// Ticket 2678: without an SEO plugin WordPress builds <title> from the post
// title, so an SEO title fixed in GrandRanker (Apply Fix) never reached the page.
// 1.8.0: any singular page, so a site fix on a page or product reaches <title> too.
// KY-1218: the WooCommerce shop archive uses the shop page's fixes.
function grandranker_document_title($title) {
    $post_id = grandranker_head_post_id();
    if (!$post_id) return $title;
    // Keep the existing document title until older site fixes have been copied.
    $seo = grandranker_active_seo_plugin();
    if ($seo !== null && ($seo !== 'seopress' || get_option('grandranker_seopress_adopted'))) return $title;

    $meta_title = get_post_meta($post_id, '_grandranker_meta_title', true);

    // WordPress prints this value inside <title> without escaping it.
    return $meta_title !== '' ? esc_html(wp_strip_all_tags($meta_title)) : $title;
}
add_filter('pre_get_document_title', 'grandranker_document_title');

function grandranker_active_seo_plugin() {
    $setting = get_option(GRANDRANKER_OPT_SEO_PLUGIN, 'auto');
    if (!function_exists('is_plugin_active')) {
        include_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    if ($setting === 'none') return null;

    // A stale selection must not suppress the fallback or mask another provider.
    $active = [
        'yoast' => defined('WPSEO_VERSION') || is_plugin_active('wordpress-seo/wp-seo.php'),
        'rankmath' => defined('RANK_MATH_VERSION') || is_plugin_active('seo-by-rank-math/rank-math.php'),
        'aioseo' => function_exists('aioseo') || is_plugin_active('all-in-one-seo-pack/all_in_one_seo_pack.php'),
        'seopress' => grandranker_seopress_prints_head(),
    ];

    return !empty($active[$setting]) ? $setting : array_key_first(array_filter($active));
}

function grandranker_unpublish_article(WP_REST_Request $request) {
    $post_id = (int) $request['id'];

    $refusal = grandranker_unpublish_refusal($post_id, $request['grandranker_id']);
    if ($refusal) {
        return ['deleted' => false, 'error' => $refusal];
    }

    $result = wp_delete_post($post_id, false);
    return ['deleted' => (bool) $result];
}

/**
 * Why Grandranker must not delete $post_id, or null when nothing stops it.
 *
 * Grandranker unpublishes by the post id it stored at publish. After a site
 * moves (staging to live, a rebuild, an import, a restore that reuses ids) that
 * id can name the site's own content: on holidaylightstore.com three stored ids
 * were media files, and wp_delete_post() deletes an attachment for good,
 * skipping the trash (ticket 3333). So only a post carrying the _grandranker_id
 * this plugin writes on create may go, and when Grandranker sends the
 * article's uuid, only that article's post.
 *
 * A missing id is not refused: there is nothing to delete, and Grandranker
 * reads the plain `deleted: false` reply as already gone, so an article whose
 * post was removed by hand can still be unpublished.
 */
function grandranker_unpublish_refusal($post_id, $grandranker_id = null) {
    $post = $post_id > 0 ? get_post($post_id) : null;
    if (!$post) {
        return null;
    }

    if ($post->post_type !== 'post') {
        return sprintf('Not deleted: item %d on this site is not a post (type "%s"), so Grandranker did not publish it.', $post_id, $post->post_type);
    }

    $owner = (string) get_post_meta($post_id, '_grandranker_id', true);
    if ($owner === '') {
        return sprintf('Not deleted: post %d on this site was not published by Grandranker.', $post_id);
    }

    if (!empty($grandranker_id) && $owner !== (string) $grandranker_id) {
        return sprintf('Not deleted: post %d on this site belongs to a different Grandranker article.', $post_id);
    }

    return null;
}

function grandranker_ensure_category($category_name) {
    $name = str_replace(['-', '_'], ' ', $category_name);
    $name = ucwords(trim($name));
    if (empty($name)) return null;

    $term = term_exists($name, 'category');
    if ($term) return (int) $term['term_id'];

    $result = wp_insert_term($name, 'category', ['slug' => sanitize_title($category_name)]);
    if (is_wp_error($result)) return null;

    return (int) $result['term_id'];
}

// ---------------------------------------------------------------------------
// Media — every image Grandranker sends is stored once (task 955) and body
// images are copied off our CDN (task 934). An attachment remembers the URL it
// came from in _grandranker_source_url, which is what makes it reusable.
// ---------------------------------------------------------------------------

/**
 * Featured image and body images for a post Grandranker just wrote.
 */
function grandranker_attach_media($post_id, $article) {
    grandranker_start_download_budget();

    return [
        'featured_image' => empty($article['image_url']) ? null : grandranker_attach_featured_image($post_id, $article['image_url'], (string) ($article['image_alt'] ?? '')),
        'content_images' => grandranker_mirror_content_images($post_id),
    ];
}

/**
 * The attachment holding $url, sideloaded under $post_id only when no
 * attachment came from that URL yet. $reused tells the caller which happened.
 *
 * @return int|WP_Error
 */
function grandranker_sideload_once($url, $post_id, &$reused = null) {
    $existing = get_posts([
        'post_type'   => 'attachment',
        'post_status' => 'inherit',
        'meta_key'    => '_grandranker_source_url',
        'meta_value'  => $url,
        'numberposts' => 1,
        'fields'      => 'ids',
    ]);
    $reused = !empty($existing);
    if ($reused) {
        return (int) $existing[0];
    }

    if (!grandranker_take_download()) {
        return new WP_Error('grandranker_deferred', 'download deferred: per-request limit reached');
    }

    if (!function_exists('download_url')) require_once ABSPATH . 'wp-admin/includes/file.php';
    if (!function_exists('media_handle_sideload')) require_once ABSPATH . 'wp-admin/includes/media.php';
    if (!function_exists('wp_generate_attachment_metadata')) require_once ABSPATH . 'wp-admin/includes/image.php';

    $tmp = download_url($url, GRANDRANKER_DOWNLOAD_TIMEOUT);
    if (is_wp_error($tmp)) {
        return new WP_Error('grandranker_download_failed', 'download: ' . $tmp->get_error_message());
    }

    $file = ['name' => basename((string) wp_parse_url($url, PHP_URL_PATH)), 'tmp_name' => $tmp];
    $attachment_id = media_handle_sideload($file, $post_id);

    if (is_wp_error($attachment_id)) {
        wp_delete_file($tmp);
        return new WP_Error('grandranker_sideload_failed', 'sideload: ' . $attachment_id->get_error_message());
    }

    update_post_meta($attachment_id, '_grandranker_source_url', $url);
    return (int) $attachment_id;
}

/**
 * Start this request's download allowance (GRANDRANKER_MAX_DOWNLOADS_PER_REQUEST
 * new images, none started after GRANDRANKER_DOWNLOAD_SECONDS_PER_REQUEST).
 */
function grandranker_start_download_budget() {
    $GLOBALS['grandranker_download_budget'] = [
        'left'  => GRANDRANKER_MAX_DOWNLOADS_PER_REQUEST,
        'until' => microtime(true) + GRANDRANKER_DOWNLOAD_SECONDS_PER_REQUEST,
    ];
}

/**
 * Whether one more download may start, counting it when it may. Without a
 * started allowance every download may.
 */
function grandranker_take_download() {
    $budget = $GLOBALS['grandranker_download_budget'] ?? null;
    if ($budget === null) {
        return true;
    }

    if ($budget['left'] <= 0 || microtime(true) >= $budget['until']) {
        return false;
    }

    $GLOBALS['grandranker_download_budget']['left']--;
    return true;
}

/**
 * Set $image_url as the post's featured image, downloading it only when the
 * site has no copy yet, and give it $alt when it has none (KY-1233). Returns
 * what happened, so a failure reaches Grandranker instead of leaving a post
 * without its image unnoticed (882).
 */
function grandranker_attach_featured_image($post_id, $image_url, $alt = '') {
    $current = (int) get_post_thumbnail_id($post_id);
    if ($current && grandranker_thumbnail_is_image($current, $image_url)) {
        return ['status' => 'unchanged', 'attachment_id' => $current, 'error' => null, 'alt' => grandranker_fill_attachment_alt($current, $alt)];
    }

    $attachment_id = grandranker_sideload_once($image_url, $post_id, $reused);
    if (is_wp_error($attachment_id)) {
        return ['status' => 'failed', 'attachment_id' => null, 'error' => $attachment_id->get_error_message()];
    }

    if (!set_post_thumbnail($post_id, $attachment_id)) {
        return ['status' => 'failed', 'attachment_id' => $attachment_id, 'error' => 'set_post_thumbnail returned false'];
    }

    return ['status' => $reused ? 'reused' : 'attached', 'attachment_id' => $attachment_id, 'error' => null, 'alt' => grandranker_fill_attachment_alt($attachment_id, $alt)];
}

/**
 * Write $alt as the attachment's alt text unless it already has one, so an
 * alt the site owner typed or a site fix set is never overwritten.
 *
 * @return string 'set', 'kept' (it had one), 'missing' (none either way) or
 *                'failed' (the write did not land)
 */
function grandranker_fill_attachment_alt($attachment_id, $alt) {
    if (trim((string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true)) !== '') {
        return 'kept';
    }

    $alt = sanitize_text_field(html_entity_decode((string) $alt, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($alt === '') {
        return 'missing';
    }

    // false: the write did not land, so the image still has no alt.
    return update_post_meta($attachment_id, '_wp_attachment_image_alt', wp_slash($alt)) ? 'set' : 'failed';
}

/**
 * Whether the post's current thumbnail is already $image_url.
 *
 * Plugin 1.5.10 and older stored no source URL, so a thumbnail without one is
 * adopted when its file is that image or a "-N" copy WordPress named after it
 * (beste-dag-1791502402-1.jpg for beste-dag-1791502402.jpg). Adopting writes
 * the source URL, so the next push matches it directly.
 */
function grandranker_thumbnail_is_image($attachment_id, $image_url) {
    $source = (string) get_post_meta($attachment_id, '_grandranker_source_url', true);
    if ($source !== '') {
        return $source === $image_url;
    }

    $url_stem = pathinfo((string) wp_parse_url($image_url, PHP_URL_PATH), PATHINFO_FILENAME);
    $file_stem = pathinfo((string) get_attached_file($attachment_id), PATHINFO_FILENAME);
    if ($url_stem === '' || ($file_stem !== $url_stem && preg_replace('/-\d+$/', '', $file_stem) !== $url_stem)) {
        return false;
    }

    update_post_meta($attachment_id, '_grandranker_source_url', $image_url);
    return true;
}

/**
 * Copy every body <img> served from GRANDRANKER_IMAGE_HOSTS into the Media
 * Library and point its src at the copy. Works on the post's current content,
 * so edits made in WordPress survive. An image that cannot be copied keeps its
 * CDN URL: never a broken src. So does one past this request's download
 * allowance (counted as deferred); the next push or mirror-images call copies it.
 * Each copy gets its <img> alt where it has none; alt_failed, sent only when
 * not 0, counts the copies whose alt write did not land (KY-1233).
 */
function grandranker_mirror_content_images($post_id) {
    $counts = ['mirrored' => 0, 'reused' => 0, 'failed' => 0, 'deferred' => 0];
    $alt_failed = 0;
    $content = (string) get_post_field('post_content', $post_id);
    $alts = grandranker_img_alts_in($content);

    $replacements = [];
    foreach (grandranker_cdn_images_in($content) as $src) {
        $attachment_id = grandranker_sideload_once($src, $post_id, $reused);
        if (is_wp_error($attachment_id) && $attachment_id->get_error_code() === 'grandranker_deferred') {
            $counts['deferred']++;
            continue;
        }

        $local = is_wp_error($attachment_id) ? false : wp_get_attachment_url($attachment_id);
        if (!$local) {
            $counts['failed']++;
            continue;
        }

        $counts[$reused ? 'reused' : 'mirrored']++;
        $replacements[$src] = $local;

        if (isset($alts[$src]) && grandranker_fill_attachment_alt($attachment_id, $alts[$src]) === 'failed') {
            $alt_failed++;
        }
    }

    if ($replacements && !grandranker_replace_post_content($post_id, strtr($content, $replacements))) {
        $counts['failed'] += $counts['mirrored'] + $counts['reused'];
        $counts['mirrored'] = $counts['reused'] = 0;
    }

    if ($alt_failed) {
        $counts['alt_failed'] = $alt_failed;
    }

    return $counts;
}

/**
 * Give an existing post's featured image image_alt, and each body image copy
 * the alt of its <img>, where the attachment has none (KY-1233). For posts
 * published before 1.8.4; downloads nothing and never overwrites an alt.
 */
function grandranker_fill_image_alts(WP_REST_Request $request) {
    $post_id = (int) $request['id'];
    $params = (array) $request->get_json_params();

    $refusal = grandranker_ownership_refusal($post_id, $params['grandranker_id'] ?? null);
    if ($refusal) return $refusal;

    $thumbnail = (int) get_post_thumbnail_id($post_id);
    $featured = $thumbnail ? grandranker_fill_attachment_alt($thumbnail, (string) ($params['image_alt'] ?? '')) : 'none';

    $body = ['set' => 0, 'kept' => 0, 'missing' => 0, 'failed' => 0];
    foreach (grandranker_img_alts_in(get_post_field('post_content', $post_id)) as $src => $alt) {
        $attachment_id = grandranker_attachment_for_src($src);
        if ($attachment_id) {
            $body[grandranker_fill_attachment_alt($attachment_id, $alt)]++;
        }
    }

    return new WP_REST_Response(['post_id' => $post_id, 'featured_image' => $featured, 'content_images' => $body], 200);
}

/**
 * The Media Library copy this plugin made of a body image: found by its CDN
 * URL, or by its local URL once the post was rewritten to the copy. 0 for an
 * image the plugin did not copy, so the owner's own images are left alone.
 */
function grandranker_attachment_for_src($src) {
    $ids = get_posts([
        'post_type'   => 'attachment',
        'post_status' => 'inherit',
        'meta_key'    => '_grandranker_source_url',
        'meta_value'  => $src,
        'numberposts' => 1,
        'fields'      => 'ids',
    ]);
    if ($ids) return (int) $ids[0];

    $id = (int) attachment_url_to_postid($src);

    return $id && get_post_meta($id, '_grandranker_source_url', true) !== '' ? $id : 0;
}

/**
 * The alt of each body <img> as plain text (HTML entities decoded), keyed by
 * its src (the first non-empty alt when one src appears more than once), so a
 * copied image keeps its description in the Media Library too.
 *
 * @return array<string, string>
 */
function grandranker_img_alts_in($content) {
    $alts = [];
    if (!preg_match_all('/<img\b[^>]*>/i', (string) $content, $tags)) return $alts;

    foreach ($tags[0] as $tag) {
        if (!preg_match('/\ssrc=(["\'])(.*?)\1/i', $tag, $src) || !preg_match('/\salt=(["\'])(.*?)\1/i', $tag, $alt)) {
            continue;
        }

        $text = html_entity_decode($alt[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (trim($text) !== '' && !isset($alts[$src[2]])) {
            $alts[$src[2]] = $text;
        }
    }

    return $alts;
}

/**
 * The distinct body image URLs served from GRANDRANKER_IMAGE_HOSTS, in order
 * of appearance: <img> src values, then every candidate of an <img> or
 * <source> srcset, so no width variant keeps loading from our CDN.
 *
 * @return string[]
 */
function grandranker_cdn_images_in($content) {
    $content = (string) $content;
    $urls = [];

    if (preg_match_all('/<img\b[^>]*?\ssrc=(["\'])(.*?)\1/i', $content, $matches)) {
        $urls = $matches[2];
    }

    if (preg_match_all('/<(?:img|source)\b[^>]*?\ssrcset=(["\'])(.*?)\1/is', $content, $matches)) {
        foreach ($matches[2] as $srcset) {
            foreach (explode(',', $srcset) as $candidate) {
                $url = strtok(trim($candidate), " \t\n\r");
                if ($url !== false && $url !== '') $urls[] = $url;
            }
        }
    }

    return array_values(array_filter(array_unique($urls), function ($src) {
        return in_array(strtolower((string) wp_parse_url($src, PHP_URL_HOST)), GRANDRANKER_IMAGE_HOSTS, true);
    }));
}

/**
 * Save content whose only change is image src values. kses is held off for
 * this one save: these requests run with no user, and on a post the site owner
 * edited it would strip markup they were allowed to add.
 */
function grandranker_replace_post_content($post_id, $content) {
    $kses = has_filter('content_save_pre', 'wp_filter_post_kses');
    if ($kses !== false) remove_filter('content_save_pre', 'wp_filter_post_kses', $kses);

    $result = wp_update_post(wp_slash(['ID' => $post_id, 'post_content' => $content] + grandranker_kept_post_date($post_id)), true);

    if ($kses !== false) add_filter('content_save_pre', 'wp_filter_post_kses', $kses);

    return $result && !is_wp_error($result);
}

// ---------------------------------------------------------------------------
// Maintenance endpoints, each driven by an artisan command after a human has
// reviewed its dry run.
// ---------------------------------------------------------------------------

/**
 * A reply refusing to touch $post_id, or null when it is $grandranker_id's
 * own post. Same rule as an unpublish (grandranker_unpublish_refusal).
 */
function grandranker_ownership_refusal($post_id, $grandranker_id) {
    $post = $post_id > 0 ? get_post($post_id) : null;
    if (!$post || $post->post_type !== 'post') {
        return new WP_REST_Response(['error' => 'post not found'], 404);
    }

    if (empty($grandranker_id) || grandranker_unpublish_refusal($post_id, $grandranker_id)) {
        return new WP_REST_Response(['error' => 'post belongs to another article'], 409);
    }

    return null;
}

/**
 * Replace only the post's JSON-LD (task 873). The post itself is not saved, so
 * its content and modified date stay exactly as they are.
 */
function grandranker_update_schema(WP_REST_Request $request) {
    $post_id = (int) $request['id'];
    $params = (array) $request->get_json_params();
    $schema = $params['json_ld_schema'] ?? null;
    $clear = array_key_exists('json_ld_schema', $params) && ($schema === null || $schema === []);

    if (!$clear && (!is_array($schema) || $schema === [] || array_keys($schema) === range(0, count($schema) - 1))) {
        return new WP_REST_Response(['error' => 'json_ld_schema must be an object'], 400);
    }

    $refusal = grandranker_ownership_refusal($post_id, $params['grandranker_id'] ?? null);
    if ($refusal) {
        return $refusal;
    }

    if ($clear) {
        delete_post_meta($post_id, '_grandranker_schema');

        return new WP_REST_Response(['post_id' => $post_id, 'updated' => true], 200);
    }

    // update_post_meta() strips one level of slashes, like wp_insert_post().
    update_post_meta($post_id, '_grandranker_schema', wp_slash(wp_json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));

    return new WP_REST_Response(['post_id' => $post_id, 'updated' => true], 200);
}

/**
 * Copy an existing post's CDN body images into the Media Library without
 * Grandranker resending the post. Dry run unless dry_run is false (1.6.1): the
 * dry run lists the CDN images the post shows and whether a copy already
 * exists, and downloads and saves nothing.
 */
function grandranker_mirror_images(WP_REST_Request $request) {
    $post_id = (int) $request['id'];
    $params = (array) $request->get_json_params();
    $dry_run = !array_key_exists('dry_run', $params) || !empty($params['dry_run']);

    $refusal = grandranker_ownership_refusal($post_id, $params['grandranker_id'] ?? null);
    if ($refusal) {
        return $refusal;
    }

    if (!$dry_run) {
        grandranker_start_download_budget();
        return new WP_REST_Response(['post_id' => $post_id, 'dry_run' => false, 'content_images' => grandranker_mirror_content_images($post_id)], 200);
    }

    $images = [];
    foreach (grandranker_cdn_images_in(get_post_field('post_content', $post_id)) as $src) {
        $existing = get_posts([
            'post_type'   => 'attachment',
            'post_status' => 'inherit',
            'meta_key'    => '_grandranker_source_url',
            'meta_value'  => $src,
            'numberposts' => 1,
            'fields'      => 'ids',
        ]);
        $images[] = ['src' => $src, 'action' => empty($existing) ? 'mirror' : 'reuse'];
    }

    return new WP_REST_Response(['post_id' => $post_id, 'dry_run' => true, 'images' => $images], 200);
}

/**
 * Remove the copies of featured images that plugin 1.5.10 and older made on
 * every push. Dry run unless dry_run is false; deletes at most `limit` per call.
 *
 * With `after_post_id` (1.6.1) only one page is scanned: the next `post_limit`
 * Grandranker posts (default 50) with a higher id, so no single request scans
 * and hashes a whole large site. `next_post_id` is where the next page starts,
 * null once the last post was scanned. Without `after_post_id` every post is
 * scanned, as before.
 *
 * With `attachment_limit` as well (1.6.4) the page is one post, and only the
 * next `attachment_limit` possible copies of it above `after_attachment_id`
 * are checked, so a post with many copies is checked over several requests.
 * `next_attachment_id` is where the next request starts inside the same post
 * (with the same after_post_id), null once the post is done.
 */
function grandranker_dedupe_media(WP_REST_Request $request) {
    $params = (array) $request->get_json_params();
    $dry_run = !array_key_exists('dry_run', $params) || !empty($params['dry_run']);
    $limit = max(1, (int) ($params['limit'] ?? 200));

    $posts = grandranker_own_post_ids();
    $next_post_id = null;
    $after_attachment_id = 0;
    $attachment_limit = null;
    $next_attachment_id = null;
    if (array_key_exists('after_post_id', $params)) {
        $after = max(0, (int) $params['after_post_id']);
        $post_limit = min(500, max(1, (int) ($params['post_limit'] ?? 50)));
        if (array_key_exists('attachment_limit', $params)) {
            $attachment_limit = min(500, max(1, (int) $params['attachment_limit']));
            $after_attachment_id = max(0, (int) ($params['after_attachment_id'] ?? 0));
            $post_limit = 1;
        }
        $posts = array_values(array_filter($posts, function ($id) use ($after) {
            return $id > $after;
        }));
        if (count($posts) > $post_limit) {
            $posts = array_slice($posts, 0, $post_limit);
            $next_post_id = end($posts);
        }
    }

    $duplicates = grandranker_duplicate_attachments($posts, $after_attachment_id, $attachment_limit, $next_attachment_id);
    if ($next_attachment_id !== null) {
        $next_post_id = $after;
    }
    $deleted = [];

    if (!$dry_run) {
        foreach (array_slice(array_keys($duplicates), 0, $limit) as $attachment_id) {
            if (wp_delete_attachment($attachment_id, true)) {
                $deleted[] = $attachment_id;
            }
        }
    }

    return new WP_REST_Response([
        'duplicates' => array_keys($duplicates),
        'deleted'    => $deleted,
        'bytes'      => array_sum($duplicates),
        'remaining'  => count($duplicates) - count($deleted),
        'scanned_posts' => count($posts),
        'next_post_id'  => $next_post_id,
        'next_attachment_id' => $next_attachment_id,
    ], 200);
}

/**
 * Ids of every post Grandranker wrote, ascending.
 *
 * @return int[]
 */
function grandranker_own_post_ids() {
    $ids = array_map('intval', get_posts([
        'post_type'   => 'post',
        'post_status' => 'any',
        'meta_key'    => '_grandranker_id',
        'numberposts' => -1,
        'fields'      => 'ids',
        'orderby'     => 'ID',
        'order'       => 'ASC',
    ]));
    sort($ids);

    return $ids;
}

/**
 * Attachments safe to delete as copies, as [attachment id => bytes].
 *
 * Only attachments of a Grandranker post count: files with no parent post
 * (WordPress's "Unattached") are never looked at. Within one post, files whose
 * name is another file's name plus "-N" form a group with it (as do two "-N"
 * files of the same name once the original is gone). The group keeps the
 * post's thumbnail, else its lowest (oldest) id. Any other member is a copy
 * only when all of these hold (1.6.1, SEO safety):
 * - Grandranker made it: it carries _grandranker_source_url, or the group's
 *   name ends in the Unix timestamp every Grandranker image file name ends in
 *   (beste-dag-1791502402.jpg), which plugins before 1.6.0 kept on download;
 * - its bytes match the kept file;
 * - it is in use nowhere: no post's thumbnail, and no post content, post meta
 *   or site option shows its id or its file name, original or any size
 *   (grandranker_is_referenced). A deleted file that something still showed
 *   would be a broken image on a live page and a 404 in image search.
 *
 * Looks only under $posts (Grandranker post ids; default all of them). Sizes
 * are compared before any file is hashed, and the kept file is hashed only
 * when a member of its size exists.
 *
 * With $attachment_limit (1.6.4, for one post with many copies) only the next
 * $attachment_limit possible copies above $after_attachment_id are checked, in
 * id order; $next_attachment_id is then set to the last one checked when more
 * are left, else null.
 */
function grandranker_duplicate_attachments($posts = null, $after_attachment_id = 0, $attachment_limit = null, &$next_attachment_id = null) {
    global $wpdb;

    $thumbnails = array_flip(array_map('intval', $wpdb->get_col("SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id'")));
    $posts = $posts ?? grandranker_own_post_ids();

    $candidate_groups = [];
    $candidates = [];
    $next_attachment_id = null;
    foreach ($posts as $post_id) {
        $children = get_posts([
            'post_type'   => 'attachment',
            'post_status' => 'inherit',
            'post_parent' => $post_id,
            'numberposts' => -1,
            'fields'      => 'ids',
        ]);
        if (count($children) < 2) continue;
        // 1.6.5 (task 1285): one query for the files of a post with 1,000+ copies.
        update_meta_cache('post', $children);

        $files = [];
        $stems = [];
        foreach ($children as $attachment_id) {
            $files[(int) $attachment_id] = (string) get_attached_file($attachment_id);
            $stems[(int) $attachment_id] = pathinfo($files[(int) $attachment_id], PATHINFO_FILENAME);
        }

        // x-1.jpg, x-2.jpg are copies of x.jpg, and stay one group once x.jpg is gone.
        $bases = [];
        foreach ($stems as $attachment_id => $stem) {
            $base = preg_replace('/-\d+$/', '', $stem);
            if ($base !== $stem) $bases[$attachment_id] = $base;
        }
        $copies_per_base = array_count_values($bases);

        $groups = [];
        foreach ($stems as $attachment_id => $stem) {
            $base = $bases[$attachment_id] ?? null;
            $is_copy = $base !== null && (in_array($base, $stems, true) || $copies_per_base[$base] > 1);
            $groups[$is_copy ? $base : $stem][] = $attachment_id;
        }

        $thumbnail = (int) get_post_thumbnail_id($post_id);
        $keeps = [];
        $todo = [];
        foreach ($groups as $base => $ids) {
            if (count($ids) < 2) continue;

            $keep = in_array($thumbnail, $ids, true) ? $thumbnail : min($ids);
            if (!is_file($files[$keep])) continue;
            $keeps[$base] = ['id' => $keep, 'size' => filesize($files[$keep]), 'md5' => null];
            foreach ($ids as $attachment_id) {
                if ($attachment_id === $keep || isset($thumbnails[$attachment_id])) continue;
                if ($attachment_id > $after_attachment_id) $todo[$attachment_id] = $base;
            }
        }

        // 1.6.4 (task 1120): a post with many copies is checked a slice at a time.
        ksort($todo);
        if ($attachment_limit !== null && count($todo) > $attachment_limit) {
            $todo = array_slice($todo, 0, $attachment_limit, true);
            $next_attachment_id = (int) array_key_last($todo);
        }

        foreach ($todo as $attachment_id => $base) {
            $ids = $groups[$base];
            $keep = $keeps[$base]['id'];
            $keep_size = $keeps[$base]['size'];
            $grandranker_name = preg_match('/-\d{10}$/', (string) $base) === 1;
            $group = $post_id . ':' . $base;
            if (!$grandranker_name && (string) get_post_meta($attachment_id, '_grandranker_source_url', true) === '') continue;
            if (!is_file($files[$attachment_id]) || filesize($files[$attachment_id]) !== $keep_size) continue;
            $keep_md5 = $keeps[$base]['md5'] = $keeps[$base]['md5'] ?? md5_file($files[$keep]);
            if (!$keep_md5 || md5_file($files[$attachment_id]) !== $keep_md5) continue;

            $own_stems = grandranker_attachment_stems($attachment_id, $files[$attachment_id]);
            $candidate_groups[$group]['ids'] = $ids;
            $candidate_groups[$group]['checked'][] = $attachment_id;
            $candidate_groups[$group]['stems'] = array_values(array_unique(array_merge($candidate_groups[$group]['stems'] ?? [(string) $base], $own_stems)));
            $candidates[$attachment_id] = [
                'group'    => $group,
                'file'     => $files[$attachment_id],
                'stems'    => $own_stems,
                'siblings' => array_values(array_diff_key(array_intersect_key($stems, array_flip($ids)), [$attachment_id => true])),
            ];
        }
    }

    // 1.6.3: one set of reference queries for the whole page, not one per
    // group (task 1120: ~10 s per group on fly.nl, so a page timed out).
    $texts = grandranker_texts_mentioning($candidate_groups);
    $duplicates = [];
    foreach ($candidates as $attachment_id => $candidate) {
        if (grandranker_is_referenced($attachment_id, $candidate['stems'], $texts[$candidate['group']], $candidate['siblings'])) continue;

        $duplicates[$attachment_id] = (int) filesize($candidate['file']);
    }

    ksort($duplicates);
    return $duplicates;
}

/**
 * For each group (['stems' => file name stems, 'ids' => attachment ids,
 * 'checked' => the ids of it being checked]),
 * every text on the site that may show a file named after one of its stems
 * (the group's name, and each copy's original and sizes) or one of its ids:
 * post content
 * (pages, products, templates… anything but revisions and attachments), post
 * meta (page builders, galleries, SEO plugins' Open Graph images) and site
 * options (theme settings, site icon). Meta of the group's own attachments
 * (their file name, sizes, source URL) is no use and left out, as is the file
 * meta of every other attachment (_wp_attached_file and its sizes name that
 * attachment's own file, not a use of ours). An id counts in options only in
 * the site icon and theme settings.
 * Each table is read once for all groups, with LIKE instead of REGEXP (1.6.3).
 * Only the ids being checked (['checked']) are searched for (1.6.5, task 1285):
 * a group of 1,208 copies on fly.nl put every id in the LIKE list and timed
 * out even for a slice of one; grandranker_is_referenced() looks only for the
 * copy's own id, so the other ids found nothing it uses.
 * A coarse filter; grandranker_is_referenced() checks exactly.
 *
 * @return array<string, string[]> keyed like $groups
 */
function grandranker_texts_mentioning($groups) {
    global $wpdb;

    $result = array_fill_keys(array_keys($groups), []);
    if (!$groups) return $result;

    $terms = [];
    foreach ($groups as $group) {
        foreach ($group['stems'] as $stem) $terms[] = strtolower((string) $stem);
        foreach ($group['checked'] as $id) $terms[] = (string) (int) $id;
    }
    // x-300x200 is already found by LIKE '%x%'; each term costs a pass per row.
    $terms = array_values(array_filter(array_unique($terms), function ($term) use ($terms) {
        foreach ($terms as $other) {
            if ($other !== $term && $other !== '' && stripos($term, $other) !== false) return false;
        }
        return $term !== '';
    }));
    $likes = array_map(function ($term) use ($wpdb) {
        return '%' . $wpdb->esc_like($term) . '%';
    }, $terms);
    $any = function ($column) use ($terms) {
        return '(' . implode(' OR ', array_fill(0, count($terms), "$column LIKE %s")) . ')';
    };

    $contents = $wpdb->get_col($wpdb->prepare(
        "SELECT post_content FROM {$wpdb->posts} WHERE post_type NOT IN ('revision', 'attachment') AND " . $any('post_content'),
        $likes
    ));
    $meta = $wpdb->get_results($wpdb->prepare(
        "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key NOT IN ('_edit_lock', '_edit_last', '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes') AND " . $any('meta_value'),
        $likes
    ), ARRAY_N);
    $options = $wpdb->get_results($wpdb->prepare(
        "SELECT option_name, option_value FROM {$wpdb->options} WHERE " . $any('option_value'),
        $likes
    ), ARRAY_N);

    foreach ($groups as $key => $group) {
        $ids = array_map('intval', $group['ids']);
        $checked = array_map('intval', $group['checked']);
        $has_stem = function ($text) use ($group) {
            foreach ($group['stems'] as $stem) {
                if (stripos((string) $text, (string) $stem) !== false) return true;
            }
            return false;
        };
        $has_id = function ($text) use ($checked) {
            foreach ($checked as $id) {
                if (strpos((string) $text, (string) $id) !== false) return true;
            }
            return false;
        };

        foreach ((array) $contents as $text) {
            if ($has_stem($text) || $has_id($text)) $result[$key][] = $text;
        }
        foreach ((array) $meta as $row) {
            if (in_array((int) $row[0], $ids, true)) continue;
            if ($has_stem($row[1]) || $has_id($row[1])) $result[$key][] = $row[1];
        }
        foreach ((array) $options as $row) {
            $id_option = $row[0] === 'site_icon' || strpos((string) $row[0], 'theme_mods_') === 0;
            if ($has_stem($row[1]) || ($id_option && $has_id($row[1]))) $result[$key][] = $row[1];
        }
    }

    return $result;
}

/**
 * File name stems an attachment is served under: its file, the original of a
 * scaled or edited image, and every generated size.
 *
 * @return string[]
 */
function grandranker_attachment_stems($attachment_id, $file) {
    $stems = [pathinfo($file, PATHINFO_FILENAME)];
    $metadata = wp_get_attachment_metadata($attachment_id);

    if (is_array($metadata)) {
        foreach (['file', 'original_image'] as $key) {
            if (!empty($metadata[$key])) $stems[] = pathinfo((string) $metadata[$key], PATHINFO_FILENAME);
        }
        foreach ((array) ($metadata['sizes'] ?? []) as $size) {
            if (!empty($size['file'])) $stems[] = pathinfo((string) $size['file'], PATHINFO_FILENAME);
        }
    }

    return array_values(array_unique(array_filter($stems, 'strlen')));
}

/**
 * Whether any of $texts shows the attachment: by id (wp-image-<id>, a gallery
 * or page-builder id, a serialized or JSON id), or by a file name built on one
 * of its $stems, in any size or format (name-300x200.jpg, name.jpg.webp).
 * Errs on the side of keeping a file. A name that is really another group
 * member's ($sibling_stems: x-3.jpg is copy 3 of x.jpg, not a size of x) does
 * not count for this one.
 */
function grandranker_is_referenced($attachment_id, $stems, $texts, $sibling_stems = []) {
    $suffix = '(-[A-Za-z0-9]+)*\.[A-Za-z0-9]';
    $id_pattern = '/(?<![0-9A-Za-z])' . (int) $attachment_id . '(?![0-9A-Za-z])/';
    $file_patterns = array_map(function ($stem) use ($suffix) {
        return '#(?<![A-Za-z0-9_.-])' . preg_quote($stem, '#') . $suffix . '#i';
    }, $stems);

    // Group members whose name starts with one of ours plus "-".
    $sibling_patterns = [];
    foreach ($sibling_stems as $sibling) {
        foreach ($stems as $stem) {
            if (stripos((string) $sibling, $stem . '-') === 0) {
                $sibling_patterns[] = '#^' . preg_quote((string) $sibling, '#') . $suffix . '#i';
                break;
            }
        }
    }

    foreach ($texts as $text) {
        $text = (string) $text;
        if (preg_match($id_pattern, $text)) {
            return true;
        }
        foreach ($file_patterns as $pattern) {
            if (!preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) continue;
            foreach ($matches[0] as $match) {
                $rest = substr($text, $match[1]);
                $siblings_name = false;
                foreach ($sibling_patterns as $sibling_pattern) {
                    if (preg_match($sibling_pattern, $rest)) {
                        $siblings_name = true;
                        break;
                    }
                }
                if (!$siblings_name) {
                    return true;
                }
            }
        }
    }

    return false;
}

// ---------------------------------------------------------------------------
// Admin settings page — wp-admin → Grandranker (top-level menu item).
// ---------------------------------------------------------------------------

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    array_unshift(
        $links,
        '<a href="' . esc_url(admin_url('admin.php?page=grandranker')) . '">Settings</a>'
    );

    return $links;
});

add_action('admin_menu', function () {
    $icon = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA1MDAwIDUwMDAiIHdpZHRoPSIyMCIgaGVpZ2h0PSIyMCI+CjxnIHRyYW5zZm9ybT0idHJhbnNsYXRlKDAsNTAwMCkgc2NhbGUoMSwtMSkiIGZpbGw9IndoaXRlIiBzdHJva2U9Im5vbmUiPgo8cGF0aCBkPSJNMzgzNSA0MzM5IGMtNDQxIC0xMzQgLTEwMjEgLTQ1NyAtMTQ3MyAtODIyIGwtODEgLTY2IC0xNzggLTIxCmMtMzcxIC00MyAtNzc1IC0xMTMgLTk3MiAtMTY2IC0xOTIgLTUyIC0yNjEgLTg4IC0yODcgLTE1MCAtNDAgLTk2IDYgLTUxMgoxMjAgLTEwODYgNTEgLTI1NiAxNDggLTY4OSAxNTMgLTY4NCAyIDIgMTQgNzcgMjggMTY3IDgxIDU0OSAyMDMgOTk1IDMxMQoxMTM2IDc1IDk5IDMzNyAxNTkgODA0IDE4MyBsMjE1IDEyIDEyMCAxMTYgYzE4MiAxNzcgMzYyIDMwNSA1MjYgMzcyIDkyIDM4Cjk5IDM4IDk0IC0yIC0zMSAtMjU1IC03NSAtMzgyIC0yNTUgLTczOSBsLTQ4IC05NSAyOCAtMTI1IGMxMDAgLTQzNSAxNDMgLTgzMwoxMDEgLTkyNCAtMzcgLTgyIC0yMzMgLTIzMyAtNTA2IC0zOTAgLTk3IC01NiAtNDM5IC0yMjggLTU4MCAtMjkyIGwtNzAgLTMyCjE1NSA1IGM3NTEgMjQgMTM1MSA4MCAxNTE1IDE0MSA0MSAxNSA1NCAyNiA3MyA2MyAyNCA0NSAyNCA0NiAxOCAzMTUgLTMgMTYwCi0xNCAzNDkgLTI2IDQ2NSAtMjggMjY5IC02MCA1OTIgLTY3IDY3MCAtNSA2MSAtMiA3MyA0NyAxOTQgMjA2IDUxNSAzMTggMTAwMAozNTAgMTUyMyAxMyAyMjUgMTMgMjYzIC0yIDI2MiAtNyAwIC01OCAtMTQgLTExMyAtMzB6Ii8+CjwvZz4KPC9zdmc+';

    add_menu_page(
        'Grandranker',
        'Grandranker',
        'manage_options',
        'grandranker',
        'grandranker_render_settings_page',
        $icon,
        80
    );
});

add_action('admin_post_grandranker_save', function () {
    if (!current_user_can('manage_options')) wp_die('Forbidden');
    check_admin_referer('grandranker_save');

    $connection_key = sanitize_text_field(wp_unslash($_POST['grandranker_connection_key'] ?? ''));

    if (empty($connection_key)) {
        $result = new WP_Error('grandranker_invalid_key', 'Please enter a connection key.');
    } else {
        $result = grandranker_connect($connection_key);
    }

    $args = ['page' => 'grandranker'];
    if (is_wp_error($result)) {
        $args['grandranker_error'] = rawurlencode($result->get_error_message());
    } else {
        $args['grandranker_connected'] = '1';
    }
    wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
    exit;
});

add_action('admin_post_grandranker_start_connect', function () {
    if (!current_user_can('manage_options')) wp_die('Forbidden');
    check_admin_referer('grandranker_start_connect');

    grandranker_new_connect_state();
    wp_redirect(grandranker_connect_url());
    exit;
});

add_action('admin_post_grandranker_save_settings', function () {
    if (!current_user_can('manage_options')) wp_die('Forbidden');
    check_admin_referer('grandranker_save_settings');

    $author_id = absint(wp_unslash($_POST['grandranker_default_author'] ?? 0));
    if ($author_id && !get_userdata($author_id)) {
        $author_id = 0;
    }
    update_option(GRANDRANKER_OPT_DEFAULT_AUTHOR, $author_id);

    $post_status = sanitize_text_field(wp_unslash($_POST['grandranker_post_status'] ?? 'publish'));
    $allowed_statuses = ['publish', 'draft', 'pending'];
    update_option(GRANDRANKER_OPT_POST_STATUS, in_array($post_status, $allowed_statuses, true) ? $post_status : 'publish');

    $seo_plugin = sanitize_text_field(wp_unslash($_POST['grandranker_seo_plugin'] ?? 'auto'));
    $allowed_seo = ['auto', 'yoast', 'rankmath', 'aioseo', 'none'];
    update_option(GRANDRANKER_OPT_SEO_PLUGIN, in_array($seo_plugin, $allowed_seo, true) ? $seo_plugin : 'auto');

    wp_safe_redirect(add_query_arg([
        'page' => 'grandranker',
        'grandranker_settings_saved' => '1',
    ], admin_url('admin.php')));
    exit;
});

function grandranker_render_settings_page() {
    $connected      = grandranker_is_connected() && !grandranker_disconnected_in_app();
    $connection_key = (string) get_option(GRANDRANKER_OPT_TOKEN, '');
    $error          = isset($_GET['grandranker_error'])
        ? sanitize_text_field(rawurldecode(wp_unslash($_GET['grandranker_error'])))
        : '';
    $success        = !empty($_GET['grandranker_connected']);
    $settings_saved = !empty($_GET['grandranker_settings_saved']);
    $disconnected   = !empty($_GET['grandranker_disconnected']);

    $just_connected = false;
    $connect_error  = null;
    if (!$connected && isset($_GET['grandranker_code'], $_GET['grandranker_state']) && current_user_can('manage_options')) {
        $result = grandranker_complete_connect(
            sanitize_text_field(wp_unslash($_GET['grandranker_code'])),
            sanitize_text_field(wp_unslash($_GET['grandranker_state']))
        );
        if ($result === true) {
            $connected = $just_connected = true;
            // Read after the exchange saved it, or the page warns "a connection key is required".
            $connection_key = (string) get_option(GRANDRANKER_OPT_TOKEN, '');
        } else {
            $connect_error = $result->get_error_code();
        }
    }
    $connect_reason = [
        'expired' => 'The connect link expired. Click the button and it takes a few seconds.',
        'paused'  => 'Your GrandRanker plan is paused.',
    ][$connect_error] ?? 'Something went wrong. Click the button to try again.';
    ?>
    <div class="wrap">
        <style>
            .grandranker-status {
                display: inline-flex;
                align-items: center;
                gap: 5px;
                margin-left: 4px;
                padding: 3px 9px;
                border-radius: 999px;
                font-size: 12px;
                line-height: 1.4;
                font-weight: 600;
                vertical-align: middle;
            }
            .grandranker-status-connected {
                color: #005c12;
                background: #edfaef;
                border: 1px solid #68de7c;
            }
            .grandranker-key-toggle { margin: 12px 0; }
            .grandranker-key-toggle summary { cursor: pointer; color: #2271b1; }
            .grandranker-key-toggle summary:hover { color: #135e96; }
        </style>
        <h1>Grandranker</h1>
        <?php if ($disconnected): ?>
            <div class="notice notice-info"><p>Disconnected from Grandranker.</p></div>
        <?php elseif ($settings_saved): ?>
            <div class="notice notice-success"><p>Settings saved.</p></div>
        <?php elseif ($success): ?>
            <div class="notice notice-success"><p>Connected to Grandranker.</p></div>
        <?php elseif ($error): ?>
            <div class="notice notice-error"><p><?php echo esc_html($error); ?></p></div>
        <?php endif; ?>

        <?php if ($just_connected): ?>
            <div class="card">
                <h2>Connected to GrandRanker</h2>
                <p>New articles for <?php echo esc_html((string) parse_url(home_url(), PHP_URL_HOST)); ?> appear in Posts. You don't need to do anything else.</p>
                <p><a class="button button-primary" href="<?php echo esc_url(GRANDRANKER_API_BASE . '/dashboard'); ?>">Back to GrandRanker</a></p>
            </div>
        <?php elseif (!$connected): ?>
            <?php if ($connect_error !== null): ?>
                <div class="notice notice-error inline">
                    <p><strong>Not connected yet</strong></p>
                    <p><?php echo esc_html($connect_reason); ?></p>
                </div>
            <?php else: ?>
                <div class="card">
                    <h2>Connect to GrandRanker</h2>
                    <p>Connect this site to publish your GrandRanker articles here.</p>
                </div>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="grandranker_start_connect" />
                <?php wp_nonce_field('grandranker_start_connect'); ?>
                <button type="submit" class="button button-primary">Connect to GrandRanker</button>
            </form>
            <details class="grandranker-key-toggle"<?php echo ($error !== '' || $connection_key !== '') ? ' open' : ''; ?>>
                <summary>Use a connection key instead</summary>
        <?php endif; ?>

        <p>
            Status:
            <?php if ($connected): ?>
                <span class="grandranker-status grandranker-status-connected"><span aria-hidden="true">●</span> Connected</span>
            <?php else: ?>
                <strong>Not connected</strong>
            <?php endif; ?>
        </p>

        <?php if (empty($connection_key)): ?>
            <div class="notice notice-warning inline">
                <p>
                    A connection key is required. Open the
                    <a href="<?php echo esc_url(GRANDRANKER_API_BASE . '/integrations/create/wp-connect'); ?>" target="_blank" rel="noopener noreferrer">Grandranker WordPress Plugin page</a>,
                    copy your connection key, and paste it below.
                </p>
            </div>
        <?php endif; ?>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="grandranker_save" />
            <?php wp_nonce_field('grandranker_save'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="grandranker_connection_key">Connection key</label></th>
                    <td>
                        <input type="password" id="grandranker_connection_key" name="grandranker_connection_key" value="<?php echo esc_attr($connection_key); ?>" class="regular-text" autocomplete="off" spellcheck="false" />
                        <p class="description">Paste the connection key from your Grandranker integrations page.</p>
                    </td>
                </tr>
            </table>
            <?php submit_button('Save & Connect'); ?>
        </form>
        <?php if (!$connected): ?>
            </details>
        <?php endif; ?>

        <?php if ($connected): ?>
        <hr />
        <h2>Publishing Settings</h2>
        <?php
            $current_author = (int) get_option(GRANDRANKER_OPT_DEFAULT_AUTHOR, 0);
            $current_status = get_option(GRANDRANKER_OPT_POST_STATUS, 'publish');
            $current_seo    = get_option(GRANDRANKER_OPT_SEO_PLUGIN, 'auto');
            $detected_seo   = grandranker_detect_seo_plugin();
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="grandranker_save_settings" />
            <?php wp_nonce_field('grandranker_save_settings'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="grandranker_default_author">Default author</label></th>
                    <td>
                        <?php wp_dropdown_users([
                            'name'             => 'grandranker_default_author',
                            'id'               => 'grandranker_default_author',
                            'selected'         => $current_author,
                            'show_option_none' => '— WordPress default —',
                            'option_none_value' => 0,
                            'capability'       => ['edit_posts'],
                        ]); ?>
                        <p class="description">Author assigned to articles published by Grandranker.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="grandranker_post_status">Post status</label></th>
                    <td>
                        <select name="grandranker_post_status" id="grandranker_post_status">
                            <option value="publish" <?php selected($current_status, 'publish'); ?>>Published</option>
                            <option value="draft" <?php selected($current_status, 'draft'); ?>>Draft</option>
                            <option value="pending" <?php selected($current_status, 'pending'); ?>>Pending Review</option>
                        </select>
                        <p class="description">Status assigned to new articles. Use Draft or Pending to review before publishing.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="grandranker_seo_plugin">SEO plugin</label></th>
                    <td>
                        <select name="grandranker_seo_plugin" id="grandranker_seo_plugin">
                            <option value="auto" <?php selected($current_seo, 'auto'); ?>>Auto-detect (<?php echo esc_html($detected_seo); ?>)</option>
                            <option value="yoast" <?php selected($current_seo, 'yoast'); ?>>Yoast SEO</option>
                            <option value="rankmath" <?php selected($current_seo, 'rankmath'); ?>>Rank Math</option>
                            <option value="aioseo" <?php selected($current_seo, 'aioseo'); ?>>All in One SEO</option>
                            <option value="none" <?php selected($current_seo, 'none'); ?>>None</option>
                        </select>
                        <p class="description">Which SEO plugin to write meta descriptions to. Auto-detect works for most sites.</p>
                    </td>
                </tr>
            </table>
            <?php submit_button('Save Settings'); ?>
        </form>

        <?php endif; ?>

        <?php if (grandranker_is_connected()): // Also when disconnected in Grandranker: the saved key can still be removed here. ?>
        <hr />
        <h2>Disconnect</h2>
        <p>Remove all Grandranker data from this site and stop polling for articles.</p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:4px;">
            <input type="hidden" name="action" value="grandranker_disconnect" />
            <?php wp_nonce_field('grandranker_disconnect'); ?>
            <?php submit_button('Disconnect', 'delete'); ?>
        </form>
        <?php endif; ?>
    </div>
    <?php
}

add_action('admin_post_grandranker_disconnect', function () {
    if (!current_user_can('manage_options')) wp_die('Forbidden');
    check_admin_referer('grandranker_disconnect');

    delete_option(GRANDRANKER_OPT_TOKEN);
    delete_option(GRANDRANKER_OPT_SECRET);
    delete_option(GRANDRANKER_OPT_SITE_URL);
    delete_option(GRANDRANKER_OPT_DEFAULT_AUTHOR);
    delete_option(GRANDRANKER_OPT_POST_STATUS);
    delete_option(GRANDRANKER_OPT_SEO_PLUGIN);
    // Stop serving the ownership-proof key file for a site that revoked us.
    delete_option(GRANDRANKER_OPT_INDEXNOW_KEY);
    delete_option(GRANDRANKER_OPT_CONNECT_STATE);
    wp_clear_scheduled_hook('grandranker_poll_deliveries');

    wp_safe_redirect(add_query_arg([
        'page' => 'grandranker',
        'grandranker_disconnected' => '1',
    ], admin_url('admin.php')));
    exit;
});

// ---------------------------------------------------------------------------
// Pull-based delivery polling — hybrid push/pull system.
// Push is the fast path; if it fails (WAF, timeout, etc.), Grandranker
// queues the article and this plugin pulls it on the next poll cycle.
// ---------------------------------------------------------------------------

add_filter('cron_schedules', function ($schedules) {
    $schedules['grandranker_one_minute'] = [
        'interval' => 60,
        'display'  => 'Every minute (Grandranker)',
    ];
    return $schedules;
});

register_activation_hook(__FILE__, function () {
    if (!wp_next_scheduled('grandranker_poll_deliveries')) {
        wp_schedule_event(time(), 'grandranker_one_minute', 'grandranker_poll_deliveries');
    }
    grandranker_new_connect_state();
    set_transient(GRANDRANKER_TRANSIENT_ACTIVATION_REDIRECT, 1, 300);
});

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('grandranker_poll_deliveries');
});

add_action('init', function () {
    if (!wp_next_scheduled('grandranker_poll_deliveries')) {
        wp_schedule_event(time(), 'grandranker_one_minute', 'grandranker_poll_deliveries');
    }
});

add_action('admin_init', function () {
    if (!get_transient(GRANDRANKER_TRANSIENT_ACTIVATION_REDIRECT)) return;
    if (wp_doing_ajax() || wp_doing_cron()) return;

    // A bulk activation of several plugins must not send the admin away.
    delete_transient(GRANDRANKER_TRANSIENT_ACTIVATION_REDIRECT);
    if (isset($_GET['activate-multi']) || is_network_admin()) return;
    if (!current_user_can('manage_options') || grandranker_is_connected()) return;

    wp_redirect(grandranker_connect_url());
    exit;
});

add_action('admin_init', function () {
    if (!get_option(GRANDRANKER_OPT_TOKEN)) return;
    if (get_transient('grandranker_admin_poll_lock')) return;
    set_transient('grandranker_admin_poll_lock', 1, 30);
    grandranker_poll_deliveries();
});

add_action('grandranker_poll_deliveries', 'grandranker_poll_deliveries');

add_filter('heartbeat_received', function ($response) {
    if (!get_option(GRANDRANKER_OPT_TOKEN)) return $response;
    if (get_transient('grandranker_heartbeat_lock')) return $response;
    set_transient('grandranker_heartbeat_lock', 1, 14);
    grandranker_poll_deliveries();
    $response['grandranker_poll'] = 'ok';
    return $response;
}, 10, 1);

// An editor can schedule a post after the delivery reply. Read its current
// status at send time so rapid edits and retries cannot replay an old status.
add_action('transition_post_status', 'grandranker_visibility_changed', 10, 3);
function grandranker_visibility_changed($new, $old, $post) {
    if (($new === $old && $new !== 'future') || in_array($old, ['new', 'auto-draft'], true) || $post->post_type !== 'post' || !get_post_meta($post->ID, '_grandranker_id', true)) return;
    if (!in_array($new, ['future', 'private', 'draft', 'pending', 'publish', 'trash'], true)) return;

    wp_schedule_single_event(time(), 'grandranker_report_visibility', [$post->ID, 0]);
}

// Capture the UUID before WordPress deletes post metadata.
add_action('before_delete_post', 'grandranker_before_delete');
function grandranker_before_delete($post_id) {
    $id = get_post_meta($post_id, '_grandranker_id', true);
    if ($id) wp_schedule_single_event(time() + 10, 'grandranker_report_visibility', [$post_id, 0, $id]);
}

add_action('grandranker_report_visibility', 'grandranker_report_visibility', 10, 3);
function grandranker_report_visibility($post_id, $attempt, $deleted_id = null) {
    $token = get_option(GRANDRANKER_OPT_TOKEN);
    $status = get_post_status($post_id);
    $article_id = $status ? get_post_meta($post_id, '_grandranker_id', true) : $deleted_id;
    if (!$status && $deleted_id) $status = 'deleted';
    if (!$token || !$article_id || !in_array($status, ['future', 'private', 'draft', 'pending', 'publish', 'trash', 'deleted'], true)) return;

    $body = ['article_uuid' => $article_id, 'post_id' => $post_id, 'post_status' => $status];
    if ($status === 'publish') $body['url'] = get_permalink($post_id);
    if ($status === 'future') $body['scheduled_at'] = grandranker_scheduled_at($post_id);
    $response = wp_remote_post(GRANDRANKER_API_BASE . '/api/v1/plugin/post-status', [
        'timeout' => 10,
        'headers' => [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ],
        'body' => wp_json_encode($body),
    ]);
    $code = is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response);
    if ($attempt < 16 && (!$code || $code >= 500 || in_array($code, [408, 429], true))) {
        $delay = min(86400, 120 * (2 ** $attempt));
        wp_schedule_single_event(time() + $delay, 'grandranker_report_visibility', [$post_id, $attempt + 1, $deleted_id]);
    }
}

function grandranker_poll_deliveries() {
    $token = get_option(GRANDRANKER_OPT_TOKEN);
    if (empty($token)) return;

    if (get_transient('grandranker_poll_lock')) return;
    set_transient('grandranker_poll_lock', 1, 60);

    $response = wp_remote_get(GRANDRANKER_API_BASE . '/api/v1/plugin/deliveries', [
        'timeout' => 15,
        'headers' => [
            'X-Connector-Send-Zone' => wp_timezone_string(),
            'Authorization' => 'Bearer ' . $token,
            'Accept'        => 'application/json',
        ],
    ]);

    if (is_wp_error($response)) return;
    if (wp_remote_retrieve_response_code($response) !== 200) return;

    $body = json_decode(wp_remote_retrieve_body($response), true);
    $deliveries = $body['data'] ?? [];

    foreach ($deliveries as $delivery) {
        grandranker_process_delivery($delivery, $token);
    }
}

function grandranker_process_delivery($delivery, $token) {
    $id     = $delivery['id'] ?? null;
    $action = $delivery['action'] ?? null;
    if (!$id || !$action) return;

    $result = ['post_id' => null, 'url' => null, 'error' => null];

    if ($action === 'publish') {
        $result = grandranker_process_publish_delivery($delivery);
    } elseif ($action === 'unpublish') {
        $result = grandranker_process_unpublish_delivery($delivery);
    }

    wp_remote_post(GRANDRANKER_API_BASE . '/api/v1/plugin/deliveries/' . $id . '/confirm', [
        'timeout' => 15,
        'headers' => [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
        ],
        'body' => wp_json_encode($result),
    ]);
}

function grandranker_process_publish_delivery($delivery) {
    $article = $delivery['payload']['data']['articles'][0] ?? null;
    if (!$article || empty($article['title'])) {
        return ['error' => 'No article in payload'];
    }

    $language_refusal = grandranker_language_refusal($article);
    if ($language_refusal) {
        return ['error' => $language_refusal];
    }

    grandranker_store_indexnow_key($delivery['payload']);

    $existing_id = grandranker_publish_target($article['id'] ?? null);
    if (is_wp_error($existing_id)) {
        return ['code' => $existing_id->get_error_code(), 'error' => $existing_id->get_error_message()];
    }

    $post_data = [
        'post_title'   => wp_strip_all_tags($article['title']),
        'post_name'    => sanitize_title($article['slug'] ?? $article['title']),
        'post_content' => grandranker_clean_content_html($article['content_html'] ?? ''),
        'post_excerpt' => $article['meta_description'] ?? '',
        'post_status'  => grandranker_post_status_for($existing_id),
        'post_type'    => 'post',
        'meta_input'   => grandranker_build_meta_input($article),
    ];

    if ($existing_id) {
        $post_data['ID'] = $existing_id;
        $post_data += grandranker_kept_post_date($existing_id);
    }

    // Updates keep the post's current author unless a Default author is set.
    $author = $existing_id ? grandranker_get_default_author() : grandranker_resolve_author($article);
    if ($author) {
        $post_data['post_author'] = $author;
    }

    if (!empty($article['category'])) {
        $cat_id = grandranker_ensure_category($article['category']);
        if ($cat_id) $post_data['post_category'] = [$cat_id];
    }

    // wp_insert_post() expects slashed data — see grandranker_publish_article().
    $post_id = grandranker_insert_article($post_data, $article);

    if (is_wp_error($post_id)) {
        return ['error' => $post_id->get_error_message()];
    }

    grandranker_publish_seo($post_id, $post_data['meta_input']);
    grandranker_apply_language($post_id, $article);

    if (!empty($article['tags']) && is_array($article['tags'])) {
        wp_set_post_tags($post_id, $article['tags']);
    }

    $media = grandranker_attach_media($post_id, $article);

    // A missing featured image is reported, not raised as `error`: the post
    // exists, so the delivery must be confirmed rather than retried.
    return [
        'post_id'              => $post_id,
        'url'                  => get_permalink($post_id),
        // Draft or Pending Review is not public, so its link answers 404 by
        // design: Grandranker must not report it as a broken publish (KY-1168).
        'post_status'          => get_post_status($post_id),
        'scheduled_at' => grandranker_scheduled_at($post_id),
        'updated'              => (bool) $existing_id,
        'error'                => null,
        'featured_image'       => $media['featured_image'],
        'content_images'       => $media['content_images'],
        'featured_image_error' => $media['featured_image']['error'] ?? null,
    ];
}

function grandranker_process_unpublish_delivery($delivery) {
    $external_id = $delivery['payload']['external_platform_id'] ?? null;
    if (!$external_id) {
        return ['error' => 'No post ID to unpublish'];
    }

    $refusal = grandranker_unpublish_refusal((int) $external_id, $delivery['payload']['grandranker_id'] ?? null);
    if ($refusal) {
        return ['post_id' => (int) $external_id, 'url' => null, 'error' => $refusal];
    }

    $result = wp_delete_post((int) $external_id, false);
    return ['post_id' => (int) $external_id, 'url' => null, 'error' => $result ? null : 'Failed to trash post'];
}
