<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @link       https://fullworksplugins.com
 * @since      1.0.0
 *
 * @package    HeadlessSearch
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Delete plugin options.
delete_option( 'hsrch_openai_api_key' );
delete_option( 'hsrch_caller_key' );
delete_option( 'hsrch_model_name' );
delete_option( 'hsrch_indexed_post_types' );
delete_option( 'hsrch_db_version' );

// Drop custom database table.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}hsrch_embeddings" );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}hsrch_query_cache" );

// Delete cached query embeddings and rate-limit counters.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_hsrch\\_%' OR option_name LIKE '\\_transient\\_timeout\\_hsrch\\_%'" );

// Clear any cached data.
wp_cache_flush();
