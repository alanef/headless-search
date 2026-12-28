<?php
/**
 * Bounded cache of search query embeddings.
 *
 * Vectors are stored as packed float32 in the plugin's own table, so the cache has a hard
 * size limit and stays out of wp_options.
 *
 * @package HeadlessSearch
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Query embedding cache.
 */
class HSRCH_Query_Cache {

	/**
	 * The cache table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'hsrch_query_cache';
	}

	/**
	 * Pack a vector as base64 of little-endian float32.
	 *
	 * @param array $vector Floats.
	 * @return string
	 */
	public static function encode( $vector ) {
		return base64_encode( pack( 'g*', ...array_map( 'floatval', array_values( $vector ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Unpack a stored vector.
	 *
	 * @param mixed $stored The stored value.
	 * @return array|null The vector, or null when it cannot be unpacked.
	 */
	public static function decode( $stored ) {
		if ( ! is_string( $stored ) || '' === $stored ) {
			return null;
		}
		$bin = base64_decode( $stored, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $bin || '' === $bin || 0 !== strlen( $bin ) % 4 ) {
			return null;
		}
		$vector = unpack( 'g*', $bin );
		if ( ! is_array( $vector ) ) {
			return null;
		}
		foreach ( $vector as $value ) {
			if ( ! is_finite( $value ) ) {
				return null;
			}
		}
		return array_values( $vector );
	}

	/**
	 * Get a cached vector. An expired or unreadable row is a miss.
	 *
	 * @param string $key Cache key (32 hex characters).
	 * @param int    $ttl Seconds an entry stays valid.
	 * @return array|null
	 */
	public function get( $key, $ttl ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT embedding, created_at FROM {$table} WHERE cache_key = %s", $key ) );
		if ( ! $row ) {
			return null;
		}
		$created = strtotime( $row->created_at . ' UTC' );
		if ( false === $created || $created + max( 0, (int) $ttl ) <= time() ) {
			return null;
		}
		return self::decode( $row->embedding );
	}

	/**
	 * Store a vector, then trim the oldest entries above the cap.
	 *
	 * @param string $key    Cache key (32 hex characters).
	 * @param array  $vector The embedding.
	 * @return void
	 */
	public function set( $key, $vector ) {
		global $wpdb;
		/**
		 * Filter the most query embeddings kept in the cache. 0 or less turns the cache off.
		 *
		 * @param int $max Default 1000.
		 */
		$max = (int) apply_filters( 'hsrch_query_cache_max_entries', 1000 );
		if ( $max < 1 || empty( $vector ) ) {
			return;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->replace(
			$table,
			array(
				'cache_key'  => $key,
				'embedding'  => self::encode( $vector ),
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s' )
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		if ( $count > $max ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} ORDER BY created_at ASC, cache_key ASC LIMIT %d", $count - $max ) );
		}
	}
}
