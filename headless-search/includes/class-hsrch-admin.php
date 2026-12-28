<?php
/**
 * Admin functionality for Headless Search.
 *
 * @package HeadlessSearch
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class HSRCH_Admin
 *
 * Handles admin actions like re-indexing.
 */
class HSRCH_Admin {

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
		add_action( 'admin_post_hsrch_reindex_all', array( $this, 'handle_reindex_all' ) );
		add_action( 'admin_post_hsrch_test_api', array( $this, 'handle_test_api' ) );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
	}

	/**
	 * Handle test API connection.
	 *
	 * @return void
	 */
	public function handle_test_api() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'headless-search' ) );
		}

		check_admin_referer( 'hsrch_test_api' );

		// Try to generate a simple embedding.
		$result = $this->embeddings->generate_embedding( 'Test connection to OpenAI API' );

		if ( is_wp_error( $result ) ) {
			set_transient( 'hsrch_api_error_' . get_current_user_id(), $result->get_error_message(), 5 * MINUTE_IN_SECONDS );
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'         => 'headless-search',
						'hsrch_notice' => 'api_error',
					),
					admin_url( 'options-general.php' )
				)
			);
		} else {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'         => 'headless-search',
						'hsrch_notice' => 'api_success',
						'dimensions'   => count( $result ),
					),
					admin_url( 'options-general.php' )
				)
			);
		}
		exit;
	}

	/**
	 * Handle re-index all action.
	 *
	 * @return void
	 */
	public function handle_reindex_all() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'headless-search' ) );
		}

		check_admin_referer( 'hsrch_reindex_all' );

		$indexed_types = get_option( 'hsrch_indexed_post_types', array() );

		if ( empty( $indexed_types ) || ! is_array( $indexed_types ) ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'         => 'headless-search',
						'hsrch_notice' => 'no_types',
					),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		$posts = get_posts(
			array(
				'post_type'      => $indexed_types,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);

		$indexed = 0;
		$errors  = 0;

		foreach ( $posts as $post_id ) {
			$result = $this->embeddings->index_post( $post_id, true );
			if ( true === $result ) {
				++$indexed;
			} elseif ( is_wp_error( $result ) ) {
				++$errors;
			}
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'headless-search',
					'hsrch_notice' => 'indexed',
					'indexed'      => $indexed,
					'errors'       => $errors,
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Display admin notices.
	 *
	 * @return void
	 */
	public function admin_notices() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['hsrch_notice'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = sanitize_key( $_GET['hsrch_notice'] );

		switch ( $notice ) {
			case 'indexed':
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$indexed = isset( $_GET['indexed'] ) ? absint( $_GET['indexed'] ) : 0;
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$errors = isset( $_GET['errors'] ) ? absint( $_GET['errors'] ) : 0;

				if ( $errors > 0 ) {
					?>
					<div class="notice notice-warning is-dismissible">
						<p>
							<?php
							printf(
								/* translators: 1: number of posts indexed, 2: number of errors */
								esc_html__( 'Re-indexed %1$d posts with %2$d errors. Check your API key and try again.', 'headless-search' ),
								(int) $indexed,
								(int) $errors
							);
							?>
						</p>
					</div>
					<?php
				} else {
					?>
					<div class="notice notice-success is-dismissible">
						<p>
							<?php
							printf(
								/* translators: %d: number of posts indexed */
								esc_html__( 'Successfully re-indexed %d posts.', 'headless-search' ),
								(int) $indexed
							);
							?>
						</p>
					</div>
					<?php
				}
				break;

			case 'no_types':
				?>
				<div class="notice notice-error is-dismissible">
					<p><?php esc_html_e( 'No post types selected for indexing. Please select at least one post type.', 'headless-search' ); ?></p>
				</div>
				<?php
				break;

			case 'api_success':
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$dimensions = isset( $_GET['dimensions'] ) ? absint( $_GET['dimensions'] ) : 0;
				?>
				<div class="notice notice-success is-dismissible">
					<p>
						<?php
						printf(
							/* translators: %d: number of embedding dimensions */
							esc_html__( 'API connection successful! Generated test embedding with %d dimensions.', 'headless-search' ),
							(int) $dimensions
						);
						?>
					</p>
				</div>
				<?php
				break;

			case 'api_error':
				$error_msg = get_transient( 'hsrch_api_error_' . get_current_user_id() );
				delete_transient( 'hsrch_api_error_' . get_current_user_id() );
				if ( ! is_string( $error_msg ) || '' === $error_msg ) {
					break;
				}
				?>
				<div class="notice notice-error is-dismissible">
					<p>
						<strong><?php esc_html_e( 'API Error:', 'headless-search' ); ?></strong>
						<?php echo esc_html( $error_msg ); ?>
					</p>
				</div>
				<?php
				break;
		}
	}
}
