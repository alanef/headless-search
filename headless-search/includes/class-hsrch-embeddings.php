<?php
/**
 * Embeddings service for generating and storing OpenAI embeddings.
 *
 * @package HeadlessSearch
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class HSRCH_Embeddings
 *
 * Handles embedding generation via OpenAI API and database storage.
 */
class HSRCH_Embeddings {

	/**
	 * Get the OpenAI API key.
	 *
	 * The HSRCH_OPENAI_API_KEY constant in wp-config.php takes precedence over the saved option,
	 * so the key can be kept out of the database.
	 *
	 * @return string API key, or an empty string when none is configured.
	 */
	public static function get_api_key() {
		if ( defined( 'HSRCH_OPENAI_API_KEY' ) && is_string( HSRCH_OPENAI_API_KEY ) && '' !== HSRCH_OPENAI_API_KEY ) {
			return HSRCH_OPENAI_API_KEY;
		}
		return (string) get_option( 'hsrch_openai_api_key', '' );
	}

	/**
	 * Whether the API key comes from the wp-config.php constant.
	 *
	 * @return bool
	 */
	public static function key_is_constant() {
		return defined( 'HSRCH_OPENAI_API_KEY' ) && is_string( HSRCH_OPENAI_API_KEY ) && '' !== HSRCH_OPENAI_API_KEY;
	}

	/**
	 * Build the text that is embedded for a post.
	 *
	 * Title, excerpt, the names of the post's terms in every public taxonomy (so categories
	 * carry meaning in search) and the content without tags or shortcodes.
	 *
	 * @param WP_Post $post The post object.
	 * @return string
	 */
	public function build_text( $post ) {
		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy ) {
			if ( ! $taxonomy->public || 'post_format' === $taxonomy->name ) {
				continue;
			}
			$names = wp_get_object_terms( $post->ID, $taxonomy->name, array( 'fields' => 'names' ) );
			if ( ! is_wp_error( $names ) ) {
				$terms = array_merge( $terms, $names );
			}
		}
		sort( $terms );

		$parts = array(
			$post->post_title,
			$post->post_excerpt,
			implode( ', ', $terms ),
			wp_strip_all_tags( strip_shortcodes( $post->post_content ) ),
		);

		/**
		 * Filter the text embedded for a post.
		 *
		 * @param string  $text Text to embed.
		 * @param WP_Post $post The post.
		 */
		return (string) apply_filters( 'hsrch_post_text', trim( preg_replace( '/\s+/', ' ', implode( "\n", array_filter( $parts ) ) ) ), $post );
	}

	/**
	 * Generate content hash for change detection.
	 *
	 * @param WP_Post $post The post object.
	 * @return string MD5 hash of the text that would be embedded.
	 */
	public function generate_hash( $post ) {
		return md5( $this->build_text( $post ) );
	}

	/**
	 * Whether a post may be indexed: published and not password protected.
	 *
	 * @param WP_Post $post The post object.
	 * @return bool
	 */
	public function is_indexable( $post ) {
		return 'publish' === $post->post_status && '' === $post->post_password;
	}

	/**
	 * Check if post needs re-indexing.
	 *
	 * @param int $post_id The post ID.
	 * @return bool True if re-indexing is needed.
	 */
	public function needs_reindex( $post_id ) {
		global $wpdb;
		$post         = get_post( $post_id );
		$current_hash = $this->generate_hash( $post );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$stored_hash = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT content_hash FROM {$wpdb->prefix}hsrch_embeddings WHERE post_id = %d",
				$post_id
			)
		);

		return $stored_hash !== $current_hash;
	}

	/**
	 * Call OpenAI API to generate embedding.
	 *
	 * @param string $text The text to generate embedding for.
	 * @return array|WP_Error Embedding array or error.
	 */
	public function generate_embedding( $text ) {
		$api_key = self::get_api_key();
		$model   = get_option( 'hsrch_model_name', 'text-embedding-3-small' );

		if ( '' === $api_key ) {
			return new WP_Error( 'no_api_key', __( 'OpenAI API key not configured', 'headless-search' ) );
		}

		/**
		 * Filter the maximum number of characters sent for one embedding.
		 *
		 * The embedding models accept 8191 tokens; 20000 characters stays inside that for
		 * typical English documentation.
		 *
		 * @param int $max_chars Maximum characters.
		 */
		$max_chars = (int) apply_filters( 'hsrch_max_input_chars', 20000 );
		$text      = mb_substr( $text, 0, max( 1, $max_chars ) );

		// The WordPress AI Client needs WordPress 7.0; this plugin supports 5.8 and keeps its own key.
		$response = wp_remote_post( // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
			'https://api.openai.com/v1/embeddings',
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'input' => $text,
						'model' => $model,
					)
				),
				'timeout' => 30,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $status_code ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'Headless Search: OpenAI request failed with HTTP status ' . (int) $status_code );
			}
			$error_message = isset( $body['error']['message'] ) ? $body['error']['message'] : __( 'Unknown OpenAI error', 'headless-search' );
			return new WP_Error( 'openai_error', $error_message, array( 'status' => (int) $status_code ) );
		}

		if ( ! isset( $body['data'][0]['embedding'] ) || ! is_array( $body['data'][0]['embedding'] ) ) {
			return new WP_Error( 'invalid_response', __( 'Invalid response from OpenAI', 'headless-search' ) );
		}

		return $body['data'][0]['embedding'];
	}

	/**
	 * Index a single post.
	 *
	 * @param int  $post_id The post ID.
	 * @param bool $force   Force re-index regardless of hash.
	 * @return bool|WP_Error True on success, false if skipped, WP_Error on failure.
	 */
	public function index_post( $post_id, $force = false ) {
		$post          = get_post( $post_id );
		$indexed_types = get_option( 'hsrch_indexed_post_types', array() );

		if ( ! $post ) {
			return new WP_Error( 'invalid_post', __( 'Post not found', 'headless-search' ) );
		}

		// Ensure indexed_types is an array.
		if ( ! is_array( $indexed_types ) ) {
			$indexed_types = array();
		}

		// Check if post type should be indexed.
		if ( ! in_array( $post->post_type, $indexed_types, true ) ) {
			return false;
		}

		// Drafts, private and password-protected posts never stay in the index.
		if ( ! $this->is_indexable( $post ) ) {
			$this->delete_embedding( $post_id );
			return false;
		}

		// Check if re-indexing needed (unless forced).
		if ( ! $force && ! $this->needs_reindex( $post_id ) ) {
			return false;
		}

		$text      = $this->build_text( $post );
		$embedding = $this->generate_embedding( $text );

		if ( is_wp_error( $embedding ) ) {
			return $embedding;
		}

		// Store in database.
		global $wpdb;
		$table = $wpdb->prefix . 'hsrch_embeddings';
		$hash  = md5( $text );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->replace(
			$table,
			array(
				'post_id'      => $post_id,
				'post_type'    => $post->post_type,
				'content_hash' => $hash,
				'embedding'    => wp_json_encode( $embedding ),
				'updated_at'   => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);

		return true;
	}

	/**
	 * Delete embedding when post is deleted.
	 *
	 * @param int $post_id The post ID.
	 * @return void
	 */
	public function delete_embedding( $post_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'hsrch_embeddings', array( 'post_id' => $post_id ), array( '%d' ) );
	}

	/**
	 * Get embedding for a post.
	 *
	 * @param int $post_id The post ID.
	 * @return array|null Embedding array or null if not found.
	 */
	public function get_embedding( $post_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT embedding FROM {$wpdb->prefix}hsrch_embeddings WHERE post_id = %d",
				$post_id
			)
		);

		if ( ! $result ) {
			return null;
		}

		return json_decode( $result, true );
	}

	/**
	 * Get index statistics.
	 *
	 * @return array Statistics array.
	 */
	public function get_stats() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$counts = $wpdb->get_results(
			"SELECT post_type, COUNT(*) as count FROM {$wpdb->prefix}hsrch_embeddings GROUP BY post_type",
			ARRAY_A
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}hsrch_embeddings" );

		return array(
			'by_type' => $counts ? $counts : array(),
			'total'   => (int) $total,
		);
	}
}
