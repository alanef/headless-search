<?php
/**
 * REST API endpoints for semantic search.
 *
 * @package HeadlessSearch
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class HSRCH_REST_API
 *
 * Registers REST API endpoints for search and status.
 */
class HSRCH_REST_API {

	/**
	 * Embeddings service instance.
	 *
	 * @var HSRCH_Embeddings
	 */
	private $embeddings;

	/**
	 * Constructor.
	 *
	 * @param HSRCH_Embeddings $embeddings Embeddings service instance.
	 */
	public function __construct( HSRCH_Embeddings $embeddings ) {
		$this->embeddings = $embeddings;
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST API routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			'hsrch/v1',
			'/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'search' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'q'     => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => array( $this, 'validate_query' ),
						'description'       => __( 'Search query', 'headless-search' ),
					),
					'type'  => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'description'       => __( 'Comma-separated list of post types to search', 'headless-search' ),
					),
					'limit'            => array(
						'required'          => false,
						'validate_callback' => array( $this, 'validate_limit' ),
						'sanitize_callback' => array( $this, 'sanitize_limit' ),
						'description'       => __( 'Maximum number of results (max 50). Missing, empty, 0 or negative uses the default.', 'headless-search' ),
					),
					'taxonomy'         => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
						'description'       => __( 'Taxonomy for the term filter. Must be public and shown in REST.', 'headless-search' ),
					),
					'term'             => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'description'       => __( 'Term slug or ID. Results are limited to posts in this term or its child terms.', 'headless-search' ),
					),
					'include_excluded' => array(
						'required'    => false,
						'type'        => 'boolean',
						'default'     => false,
						'description' => __( 'Include posts the site excludes from search by default.', 'headless-search' ),
					),
				),
			)
		);

		register_rest_route(
			'hsrch/v1',
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_status' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Handle search request.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response|WP_Error Response or error.
	 */
	public function search( $request ) {
		$search_query = $request->get_param( 'q' );
		$types        = $request->get_param( 'type' );
		$limit        = (int) $request->get_param( 'limit' );
		if ( $limit <= 0 ) {
			/**
			 * Filter the number of results when the caller sends no limit, an empty one or 0.
			 *
			 * @param int             $limit   Default 10.
			 * @param WP_REST_Request $request The request.
			 */
			$limit = (int) apply_filters( 'hsrch_default_limit', 10, $request );
		}
		$limit = max( 1, min( $limit, 50 ) ); // Max 50.

		if ( empty( trim( $search_query ) ) ) {
			return new WP_Error(
				'empty_query',
				__( 'Search query cannot be empty', 'headless-search' ),
				array( 'status' => 400 )
			);
		}

		// Checked before any work, so a refused key costs nothing.
		$is_caller = $this->is_caller( $request );
		if ( is_wp_error( $is_caller ) ) {
			// A refused key counts against the per-IP limit, so keys cannot be guessed freely.
			$limited = $this->count_against_ip_limit();
			return is_wp_error( $limited ) ? $limited : $is_caller;
		}

		$term_posts = $this->term_post_ids( $request );
		if ( is_wp_error( $term_posts ) ) {
			return $term_posts;
		}

		$query_embedding = $this->get_query_embedding( $search_query, $is_caller );

		if ( is_wp_error( $query_embedding ) ) {
			return $query_embedding;
		}

		// Get all embeddings (filtered by type if specified).
		global $wpdb;

		if ( ! empty( $types ) ) {
			$type_array   = array_map( 'trim', explode( ',', $types ) );
			$type_array   = array_map( 'sanitize_key', $type_array );
			$placeholders = implode( ',', array_fill( 0, count( $type_array ), '%s' ) );

			// Build the SQL with dynamic placeholders for IN clause.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$sql = $wpdb->prepare(
				"SELECT post_id, post_type, embedding FROM {$wpdb->prefix}hsrch_embeddings WHERE post_type IN ({$placeholders})",
				$type_array
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$results = $wpdb->get_results( $sql, ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$results = $wpdb->get_results(
				"SELECT post_id, post_type, embedding FROM {$wpdb->prefix}hsrch_embeddings",
				ARRAY_A
			);
		}

		if ( empty( $results ) ) {
			return rest_ensure_response(
				array(
					'results' => array(),
					'total'   => 0,
					'query'   => $search_query,
				)
			);
		}

		if ( is_array( $term_posts ) ) {
			$results = array_values(
				array_filter(
					$results,
					function ( $row ) use ( $term_posts ) {
						return isset( $term_posts[ (int) $row['post_id'] ] );
					}
				)
			);
		}

		/**
		 * Filter the minimum score a result needs. Null (the default) means no minimum.
		 *
		 * @param float|null      $min_score Minimum cosine similarity, -1 to 1.
		 * @param WP_REST_Request $request   The request.
		 */
		$min_score = apply_filters( 'hsrch_min_score', null, $request );
		$excluded  = $request->get_param( 'include_excluded' ) ? array() : $this->excluded_post_ids( $results, $request );

		// Calculate cosine similarity for each.
		$scored = array();
		foreach ( $results as $row ) {
			if ( isset( $excluded[ (int) $row['post_id'] ] ) ) {
				continue;
			}
			$embedding = json_decode( $row['embedding'], true );
			if ( ! is_array( $embedding ) ) {
				continue;
			}
			$score = $this->cosine_similarity( $query_embedding, $embedding );
			if ( is_numeric( $min_score ) && $score < (float) $min_score ) {
				continue;
			}
			$scored[] = array(
				'post_id'   => (int) $row['post_id'],
				'post_type' => $row['post_type'],
				'score'     => round( $score, 4 ),
			);
		}

		// Sort by score descending.
		usort(
			$scored,
			function ( $a, $b ) {
				return $b['score'] <=> $a['score'];
			}
		);

		// The index can be stale (imports, direct SQL), so each result is checked as servable
		// now. A row that fails is dropped whole: every returned result has all its fields.
		_prime_post_caches( wp_list_pluck( $scored, 'post_id' ), false, false );
		$servable     = array();
		$public_check = new HSRCH_Public_Check();
		foreach ( $scored as $item ) {
			$post = get_post( $item['post_id'] );
			if ( $post && $this->is_servable( $post, $request, $public_check ) ) {
				$servable[] = $item;
			}
		}

		// Top N. Existing fields keep their order; new fields only ever follow them.
		$returned = array_slice( $servable, 0, $limit );
		foreach ( $returned as $i => $item ) {
			$post                      = get_post( $item['post_id'] );
			$returned[ $i ]['title']   = $this->plain_text( get_the_title( $post ) );
			$returned[ $i ]['url']     = (string) get_permalink( $post );
			$returned[ $i ]['excerpt'] = $this->excerpt( $post );
		}

		return rest_ensure_response(
			array(
				'results' => $returned,
				'total'   => count( $servable ),
				'query'   => $search_query,
			)
		);
	}

	/**
	 * Validate the limit: empty, or a whole number.
	 *
	 * @param mixed $value Limit value.
	 * @return true|WP_Error
	 */
	public function validate_limit( $value ) {
		if ( '' === $value || null === $value || ( is_numeric( $value ) && (int) $value == $value ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- "5" equals 5.
			return true;
		}
		return new WP_Error( 'invalid_limit', __( 'Limit must be a whole number', 'headless-search' ), array( 'status' => 400 ) );
	}

	/**
	 * Sanitize the limit to an integer; 0 or less means the default.
	 *
	 * @param mixed $value Limit value.
	 * @return int
	 */
	public function sanitize_limit( $value ) {
		return (int) $value;
	}

	/**
	 * Post IDs in the requested term and its child terms, keyed by ID.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array|null|WP_Error Null when no term filter was asked for.
	 */
	private function term_post_ids( $request ) {
		$taxonomy = (string) $request->get_param( 'taxonomy' );
		$term     = (string) $request->get_param( 'term' );
		if ( '' === $taxonomy && '' === $term ) {
			return null;
		}
		$tax = '' === $taxonomy ? null : get_taxonomy( $taxonomy );
		if ( '' === $term || ! $tax || ! $tax->public || ! $tax->show_in_rest ) {
			return new WP_Error( 'invalid_term_filter', __( 'The term filter needs a public taxonomy and a term', 'headless-search' ), array( 'status' => 400 ) );
		}
		$found = ctype_digit( $term ) ? get_term( (int) $term, $taxonomy ) : get_term_by( 'slug', $term, $taxonomy );
		if ( ! $found || is_wp_error( $found ) ) {
			return array();
		}
		$term_ids = array_merge( array( (int) $found->term_id ), array_map( 'intval', (array) get_term_children( $found->term_id, $taxonomy ) ) );
		$ids      = get_objects_in_term( $term_ids, $taxonomy );
		return is_wp_error( $ids ) ? array() : array_fill_keys( array_map( 'intval', $ids ), true );
	}

	/**
	 * Post IDs the site excludes from search by default, keyed by ID.
	 *
	 * @param array           $rows    Index rows being searched.
	 * @param WP_REST_Request $request The request.
	 * @return array
	 */
	private function excluded_post_ids( $rows, $request ) {
		/**
		 * Filter what is left out of results unless the caller sends include_excluded.
		 *
		 * @param array $exclusions {
		 *     @type array $terms         Term slugs to exclude, keyed by taxonomy. Child terms are excluded too.
		 *     @type array $slug_prefixes Post slug prefixes to exclude.
		 * }
		 * @param WP_REST_Request $request The request.
		 */
		$exclusions = (array) apply_filters( 'hsrch_search_exclusions', array( 'terms' => array(), 'slug_prefixes' => array() ), $request );
		$excluded   = array();

		foreach ( (array) ( $exclusions['terms'] ?? array() ) as $taxonomy => $slugs ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}
			$term_ids = array();
			foreach ( (array) $slugs as $slug ) {
				$found = get_term_by( 'slug', $slug, $taxonomy );
				if ( $found ) {
					$term_ids[] = (int) $found->term_id;
					$term_ids   = array_merge( $term_ids, array_map( 'intval', (array) get_term_children( $found->term_id, $taxonomy ) ) );
				}
			}
			if ( $term_ids ) {
				$ids = get_objects_in_term( $term_ids, $taxonomy );
				if ( ! is_wp_error( $ids ) ) {
					$excluded += array_fill_keys( array_map( 'intval', $ids ), true );
				}
			}
		}

		$prefixes = array_filter( array_map( 'strval', (array) ( $exclusions['slug_prefixes'] ?? array() ) ) );
		if ( $prefixes ) {
			_prime_post_caches( wp_list_pluck( $rows, 'post_id' ), false, false );
			foreach ( $rows as $row ) {
				$post = get_post( (int) $row['post_id'] );
				if ( ! $post ) {
					continue;
				}
				foreach ( $prefixes as $prefix ) {
					if ( 0 === strpos( $post->post_name, $prefix ) ) {
						$excluded[ (int) $post->ID ] = true;
						break;
					}
				}
			}
		}
		return $excluded;
	}

	/**
	 * Plain text: tags removed, entities decoded, whitespace collapsed. Shortcodes stay as typed.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function plain_text( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( preg_replace( '/[ \t\r\n]+/', ' ', $text ) );
	}

	/**
	 * Whether a post may be returned now: indexable, of a type that is still indexed,
	 * readable by a signed-out visitor, and not refused by the site.
	 *
	 * @param WP_Post            $post         Post.
	 * @param WP_REST_Request    $request      The request.
	 * @param HSRCH_Public_Check $public_check Check shared by the results of one search.
	 * @return bool
	 */
	private function is_servable( $post, $request, $public_check ) {
		$types = get_option( 'hsrch_indexed_post_types', array() );
		if ( ! $this->embeddings->is_indexable( $post )
			|| ! is_array( $types ) || ! in_array( $post->post_type, $types, true )
			|| ! $public_check->is_public( $post ) ) {
			return false;
		}
		/**
		 * Filter whether a published post may be returned, for example when a membership
		 * plugin restricts it by role. Search is public, so judge it as an anonymous visitor.
		 *
		 * @param bool            $servable Default true.
		 * @param WP_Post         $post     The post.
		 * @param WP_REST_Request $request  The request.
		 */
		return (bool) apply_filters( 'hsrch_is_servable', true, $post, $request );
	}

	/**
	 * Plain-text excerpt: the manual excerpt if set, otherwise the start of the content.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private function excerpt( $post ) {
		$source = '' !== trim( $post->post_excerpt ) ? $post->post_excerpt : $post->post_content;
		/**
		 * Filter the excerpt length in words.
		 *
		 * @param int     $words Default 55.
		 * @param WP_Post $post  The post.
		 */
		$words = max( 1, (int) apply_filters( 'hsrch_excerpt_length', 55, $post ) );
		// Registered shortcodes are removed with any content they enclose, and never run.
		return $this->plain_text( wp_trim_words( $this->plain_text( strip_shortcodes( $source ) ), $words, '…' ) );
	}

	/**
	 * Whether the request carries the site's caller key.
	 *
	 * No header is an anonymous call. A header that does not match is refused with the same
	 * error whether or not a key is configured, so the response does not reveal which.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return bool|WP_Error
	 */
	private function is_caller( $request ) {
		/**
		 * Filter the header that carries the caller key.
		 *
		 * @param string $header Default X-HSRCH-Key.
		 */
		$header = (string) apply_filters( 'hsrch_caller_key_header', 'X-HSRCH-Key' );
		$sent   = $request->get_header( $header );
		if ( null === $sent || '' === $sent ) {
			return false;
		}
		$sent = preg_replace( '/^Bearer\s+/i', '', trim( (string) $sent ) );
		$key  = HSRCH_Settings::get_caller_key();
		if ( '' !== $key && hash_equals( $key, $sent ) ) {
			return true;
		}
		return new WP_Error( 'invalid_caller_key', __( 'Invalid key', 'headless-search' ), array( 'status' => 401 ) );
	}

	/**
	 * Maximum query length in characters.
	 *
	 * @return int
	 */
	private function max_query_length() {
		/**
		 * Filter the maximum search query length in characters.
		 *
		 * @param int $length Maximum length. Default 200.
		 */
		return max( 1, (int) apply_filters( 'hsrch_max_query_length', 200 ) );
	}

	/**
	 * Validate the search query length.
	 *
	 * @param mixed $value Query value.
	 * @return true|WP_Error
	 */
	public function validate_query( $value ) {
		if ( ! is_string( $value ) ) {
			return new WP_Error( 'invalid_query', __( 'Search query must be a string', 'headless-search' ), array( 'status' => 400 ) );
		}
		if ( mb_strlen( $value ) > $this->max_query_length() ) {
			return new WP_Error(
				'query_too_long',
				/* translators: %d: maximum number of characters */
				sprintf( __( 'Search query must be %d characters or fewer', 'headless-search' ), $this->max_query_length() ),
				array( 'status' => 400 )
			);
		}
		return true;
	}

	/**
	 * Get the embedding for a search query, from cache when possible.
	 *
	 * Uncached queries call OpenAI, so they count against a per-IP and a site-wide daily limit.
	 * Errors from OpenAI are logged for the site owner and not passed to the caller.
	 *
	 * @param string $search_query The query.
	 * @param bool   $is_caller    Whether the request carries the site's caller key.
	 * @return array|WP_Error
	 */
	private function get_query_embedding( $search_query, $is_caller = false ) {
		$model     = get_option( 'hsrch_model_name', 'text-embedding-3-small' );
		$normal    = trim( preg_replace( '/\s+/', ' ', $search_query ) );
		$normal    = function_exists( 'mb_strtolower' ) ? mb_strtolower( $normal ) : strtolower( $normal );
		$cache_key = wp_hash( $model . '|' . $normal );
		/**
		 * Filter how long a query embedding is cached, in seconds.
		 *
		 * @param int $ttl Seconds. Default one day.
		 */
		$ttl    = (int) apply_filters( 'hsrch_query_cache_ttl', DAY_IN_SECONDS );
		$cache  = new HSRCH_Query_Cache();
		$cached = $cache->get( $cache_key, $ttl );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$limited = $this->check_rate_limits( $is_caller );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}

		$embedding = $this->embeddings->generate_embedding( $search_query );
		if ( is_wp_error( $embedding ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'Headless Search: query embedding failed (' . $embedding->get_error_code() . ')' );
			}
			return new WP_Error( 'search_unavailable', __( 'Search is temporarily unavailable', 'headless-search' ), array( 'status' => 503 ) );
		}

		if ( $ttl > 0 ) {
			$cache->set( $cache_key, $embedding );
		}
		return $embedding;
	}

	/**
	 * Count an OpenAI call against the per-IP (or caller) limit and its daily limit.
	 *
	 * Calls with the caller key have their own daily limit, so anonymous traffic cannot use it up.
	 *
	 * The IP is REMOTE_ADDR only. Proxy headers are never read, because clients can set them;
	 * a site behind a proxy restores the real client IP at the web server.
	 *
	 * @param bool $is_caller Whether the request carries the site's caller key.
	 * @return true|WP_Error
	 */
	private function check_rate_limits( $is_caller = false ) {
		$ip_limit = $this->bucket_limit( $is_caller );
		if ( $is_caller ) {
			/**
			 * Filter the daily limit on uncached searches for calls that carry the caller key.
			 * These calls do not count towards the anonymous daily limit. 0 disables it.
			 *
			 * @param int $limit Default 2000.
			 */
			$daily_limit = (int) apply_filters( 'hsrch_caller_daily_limit', 2000 );
		} else {
			/**
			 * Filter the site-wide daily limit on uncached searches without the caller key. 0 disables it.
			 *
			 * @param int $limit Default 5000.
			 */
			$daily_limit = (int) apply_filters( 'hsrch_daily_search_limit', 5000 );
		}

		$ip_key = $is_caller ? 'hsrch_rl_caller' : $this->ip_bucket_key();
		$count  = (int) get_transient( $ip_key );
		if ( ! empty( $ip_limit['requests'] ) && $count >= (int) $ip_limit['requests'] ) {
			return $this->rate_limited();
		}

		$day_key = ( $is_caller ? 'hsrch_caller_daily_' : 'hsrch_daily_' ) . gmdate( 'Ymd' );
		$day     = (int) get_transient( $day_key );
		if ( $daily_limit > 0 && $day >= $daily_limit ) {
			return new WP_Error( 'rate_limited', __( 'Too many searches, please try again later', 'headless-search' ), array( 'status' => 429 ) );
		}

		set_transient( $ip_key, $count + 1, max( 1, (int) ( $ip_limit['window'] ?? 600 ) ) );
		set_transient( $day_key, $day + 1, DAY_IN_SECONDS );
		return true;
	}

	/**
	 * Count a request against the per-IP limit only (not the daily OpenAI limit).
	 *
	 * @return true|WP_Error
	 */
	private function count_against_ip_limit() {
		$ip_limit = $this->bucket_limit( false );
		$ip_key   = $this->ip_bucket_key();
		$count    = (int) get_transient( $ip_key );
		if ( ! empty( $ip_limit['requests'] ) && $count >= (int) $ip_limit['requests'] ) {
			return $this->rate_limited();
		}
		set_transient( $ip_key, $count + 1, max( 1, (int) ( $ip_limit['window'] ?? 600 ) ) );
		return true;
	}

	/**
	 * The per-IP bucket key. The IP is REMOTE_ADDR only.
	 *
	 * @return string
	 */
	private function ip_bucket_key() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		return 'hsrch_rl_' . wp_hash( $ip );
	}

	/**
	 * The same error for every short-window limit, so the response does not reveal which applied.
	 *
	 * @return WP_Error
	 */
	private function rate_limited() {
		return new WP_Error( 'rate_limited', __( 'Too many searches, please try again shortly', 'headless-search' ), array( 'status' => 429 ) );
	}

	/**
	 * The short-window limit for the caller bucket or a per-IP bucket.
	 *
	 * @param bool $is_caller Whether the request carries the site's caller key.
	 * @return array
	 */
	private function bucket_limit( $is_caller ) {
		if ( $is_caller ) {
			/**
			 * Filter the shared limit on uncached searches for calls that carry the caller key.
			 *
			 * @param array $limit { @type int $requests, @type int $window seconds }. Default 300 per 10 minutes.
			 */
			$ip_limit = (array) apply_filters( 'hsrch_caller_rate_limit', array( 'requests' => 300, 'window' => 10 * MINUTE_IN_SECONDS ) );
		} else {
			/**
			 * Filter the per-IP limit on uncached searches.
			 *
			 * @param array $limit { @type int $requests, @type int $window seconds }. Default 30 per 10 minutes.
			 */
			$ip_limit = (array) apply_filters( 'hsrch_ip_rate_limit', array( 'requests' => 30, 'window' => 10 * MINUTE_IN_SECONDS ) );
		}
		return $ip_limit;
	}

	/**
	 * Get index status.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response Response.
	 */
	public function get_status( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$stats = $this->embeddings->get_stats();

		return rest_ensure_response(
			array(
				'indexed_by_type' => $stats['by_type'],
				'total_indexed'   => $stats['total'],
				'model'           => get_option( 'hsrch_model_name', 'text-embedding-3-small' ),
				'api_configured'  => '' !== HSRCH_Embeddings::get_api_key(),
			)
		);
	}

	/**
	 * Calculate cosine similarity between two vectors.
	 *
	 * @param array $a First vector.
	 * @param array $b Second vector.
	 * @return float Similarity score between -1 and 1.
	 */
	private function cosine_similarity( $a, $b ) {
		$length = min( count( $a ), count( $b ) );
		if ( 0 === $length ) {
			return 0;
		}

		$dot   = 0;
		$mag_a = 0;
		$mag_b = 0;

		for ( $i = 0; $i < $length; $i++ ) {
			$dot   += $a[ $i ] * $b[ $i ];
			$mag_a += $a[ $i ] * $a[ $i ];
			$mag_b += $b[ $i ] * $b[ $i ];
		}

		$mag_a = sqrt( $mag_a );
		$mag_b = sqrt( $mag_b );

		if ( 0.0 === $mag_a * $mag_b ) {
			return 0;
		}

		return $dot / ( $mag_a * $mag_b );
	}
}
