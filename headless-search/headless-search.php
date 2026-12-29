<?php
/**
 * Plugin Name:       Headless Search
 * Plugin URI:        https://github.com/alanef/headless-search
 * Description:       AI-powered semantic search using OpenAI embeddings for headless WordPress.
 * Version:           1.1.2
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Update URI:        https://github.com/alanef/headless-search
 * Author:            Alan Fuller
 * Author URI:        https://fullworksplugins.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       headless-search
 * Domain Path:       /languages
 *
 * @package HeadlessSearch
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

// Define plugin constants.
define( 'HSRCH_VERSION', '1.1.2' );
define( 'HSRCH_DB_VERSION', '1.2' );
define( 'HSRCH_PATH', plugin_dir_path( __FILE__ ) );
define( 'HSRCH_URL', plugin_dir_url( __FILE__ ) );
define( 'HSRCH_BASENAME', plugin_basename( __FILE__ ) );

/**
 * The code that runs during plugin activation.
 * Creates the custom database table for storing embeddings.
 *
 * @return void
 */
function hsrch_activate() {
	global $wpdb;

	$table_name      = $wpdb->prefix . 'hsrch_embeddings';
	$charset_collate = $wpdb->get_charset_collate();

	$sql = "CREATE TABLE $table_name (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		post_id bigint(20) unsigned NOT NULL,
		post_type varchar(100) NOT NULL,
		content_hash varchar(32) NOT NULL,
		embedding longtext NOT NULL,
		created_at datetime DEFAULT CURRENT_TIMESTAMP,
		updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
		PRIMARY KEY (id),
		UNIQUE KEY post_idx (post_id),
		KEY post_type_idx (post_type)
	) $charset_collate;";

	$cache_table = $wpdb->prefix . 'hsrch_query_cache';
	$cache_sql   = "CREATE TABLE $cache_table (
		cache_key char(32) NOT NULL,
		embedding mediumtext NOT NULL,
		created_at datetime NOT NULL,
		PRIMARY KEY  (cache_key),
		KEY created_idx (created_at)
	) $charset_collate;";

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( $sql );
	dbDelta( $cache_sql );

	hsrch_delete_legacy_query_transients();

	// The cache key format changed in 1.2, so older rows can no longer be found.
	if ( version_compare( (string) get_option( 'hsrch_db_version', '0' ), '1.2', '<' ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM {$cache_table}" );
	}

	update_option( 'hsrch_db_version', HSRCH_DB_VERSION );

	// Set default options.
	if ( false === get_option( 'hsrch_model_name' ) ) {
		update_option( 'hsrch_model_name', 'text-embedding-3-small' );
	}
	if ( false === get_option( 'hsrch_indexed_post_types' ) ) {
		update_option( 'hsrch_indexed_post_types', array() );
	}
}

/**
 * Delete query embeddings cached as transients by 1.1.0 prereleases.
 *
 * @return void
 */
function hsrch_delete_legacy_query_transients() {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_hsrch\\_q\\_%'" );
	foreach ( $names as $name ) {
		delete_transient( substr( $name, strlen( '_transient_' ) ) );
	}
	// The rows themselves, in case a persistent object cache was turned on after they were written.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_hsrch\\_q\\_%' OR option_name LIKE '\\_transient\\_timeout\\_hsrch\\_q\\_%'" );
	foreach ( $names as $name ) {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( '_transient_timeout_' . substr( $name, strlen( '_transient_' ) ), 'options' );
	}
}

/**
 * The code that runs during plugin deactivation.
 *
 * @return void
 */
function hsrch_deactivate() {
	// Clean up temporary data if needed.
	// Note: We don't delete the table on deactivation to preserve data.
}

/**
 * The code that runs during plugin uninstall.
 * This is handled in uninstall.php for safety.
 *
 * @return void
 */
function hsrch_uninstall() {
	global $wpdb;

	// Delete options.
	delete_option( 'hsrch_openai_api_key' );
	delete_option( 'hsrch_model_name' );
	delete_option( 'hsrch_indexed_post_types' );
	delete_option( 'hsrch_db_version' );

	// Drop the custom table.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}hsrch_embeddings" );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}hsrch_query_cache" );
}

// Plugin activation/deactivation hooks.
register_activation_hook( __FILE__, 'hsrch_activate' );
register_deactivation_hook( __FILE__, 'hsrch_deactivate' );

/**
 * Check if database needs upgrade.
 *
 * @return void
 */
function hsrch_check_db_version() {
	if ( get_option( 'hsrch_db_version' ) !== HSRCH_DB_VERSION ) {
		hsrch_activate();
	}
}
add_action( 'plugins_loaded', 'hsrch_check_db_version' );

/**
 * Load plugin classes.
 *
 * @return void
 */
function hsrch_load_classes() {
	require_once HSRCH_PATH . 'includes/class-hsrch-embeddings.php';
	require_once HSRCH_PATH . 'includes/class-hsrch-query-cache.php';
	require_once HSRCH_PATH . 'includes/class-hsrch-settings.php';
	require_once HSRCH_PATH . 'includes/class-hsrch-hooks.php';
	require_once HSRCH_PATH . 'includes/class-hsrch-public-check.php';
	require_once HSRCH_PATH . 'includes/class-hsrch-rest-api.php';
	require_once HSRCH_PATH . 'includes/class-hsrch-admin.php';
}

/**
 * Initialize the plugin.
 *
 * @return void
 */
function hsrch_init() {
	hsrch_load_classes();

	// Create single instance of embeddings service.
	$embeddings = new HSRCH_Embeddings();

	// Initialize all components with shared embeddings instance.
	new HSRCH_Settings( $embeddings );
	new HSRCH_Hooks( $embeddings );
	new HSRCH_REST_API( $embeddings );
	new HSRCH_Admin( $embeddings );
}
add_action( 'plugins_loaded', 'hsrch_init' );

/**
 * Add settings link to plugins page.
 *
 * @param array $links Existing plugin links.
 * @return array Modified plugin links.
 */
function hsrch_plugin_action_links( $links ) {
	$settings_link = '<a href="' . admin_url( 'options-general.php?page=headless-search' ) . '">' . __( 'Settings', 'headless-search' ) . '</a>';
	array_unshift( $links, $settings_link );
	return $links;
}
add_filter( 'plugin_action_links_' . HSRCH_BASENAME, 'hsrch_plugin_action_links' );

// Self-update from GitHub releases. Managed by wordpress-plugin-boilerplate/tooling: present only
// while readme.txt has no Type: header (GitHub-only release).
if ( file_exists( __DIR__ . '/includes/class-github-updater.php' ) ) {
	require_once __DIR__ . '/includes/class-github-updater.php';
}
