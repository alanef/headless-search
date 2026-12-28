<?php
/**
 * Settings page for Headless Search plugin.
 *
 * @package HeadlessSearch
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class HSRCH_Settings
 *
 * Handles the admin settings page.
 */
class HSRCH_Settings {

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
		add_action( 'admin_menu', array( $this, 'add_settings_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
	}

	/**
	 * Add settings page to admin menu.
	 *
	 * @return void
	 */
	public function add_settings_page() {
		add_options_page(
			__( 'Headless Search', 'headless-search' ),
			__( 'Headless Search', 'headless-search' ),
			'manage_options',
			'headless-search',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Register plugin settings.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			'hsrch_settings',
			'hsrch_openai_api_key',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_api_key' ),
				'default'           => '',
			)
		);

		register_setting(
			'hsrch_settings',
			'hsrch_caller_key',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_caller_key' ),
				'default'           => '',
			)
		);

		register_setting(
			'hsrch_settings',
			'hsrch_model_name',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_model_name' ),
				'default'           => 'text-embedding-3-small',
			)
		);

		register_setting(
			'hsrch_settings',
			'hsrch_indexed_post_types',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_post_types' ),
				'default'           => array(),
			)
		);

		// API Settings section.
		add_settings_section(
			'hsrch_api_section',
			__( 'API Settings', 'headless-search' ),
			array( $this, 'render_api_section' ),
			'headless-search'
		);

		add_settings_field(
			'hsrch_openai_api_key',
			__( 'OpenAI API Key', 'headless-search' ),
			array( $this, 'render_api_key_field' ),
			'headless-search',
			'hsrch_api_section'
		);

		add_settings_field(
			'hsrch_model_name',
			__( 'Embedding Model', 'headless-search' ),
			array( $this, 'render_model_field' ),
			'headless-search',
			'hsrch_api_section'
		);

		add_settings_field(
			'hsrch_caller_key',
			__( 'Caller key (optional)', 'headless-search' ),
			array( $this, 'render_caller_key_field' ),
			'headless-search',
			'hsrch_api_section'
		);

		// Indexing Settings section.
		add_settings_section(
			'hsrch_indexing_section',
			__( 'Indexing Settings', 'headless-search' ),
			array( $this, 'render_indexing_section' ),
			'headless-search'
		);

		add_settings_field(
			'hsrch_indexed_post_types',
			__( 'Post Types to Index', 'headless-search' ),
			array( $this, 'render_post_types_field' ),
			'headless-search',
			'hsrch_indexing_section'
		);
	}

	/**
	 * Sanitize the API key.
	 *
	 * The field is write-only: a blank submission keeps the saved key, and the
	 * "remove saved key" checkbox clears it.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public function sanitize_api_key( $value ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php has verified the settings nonce.
		if ( ! empty( $_POST['hsrch_clear_api_key'] ) ) {
			return '';
		}
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $value ) {
			return (string) get_option( 'hsrch_openai_api_key', '' );
		}
		// A browser password manager can fill this field on save; refuse anything that is not shaped like an OpenAI key.
		if ( ! preg_match( '/\Ask-[A-Za-z0-9_-]{20,}\z/', $value ) ) {
			if ( function_exists( 'add_settings_error' ) ) {
				add_settings_error( 'hsrch_openai_api_key', 'hsrch_api_key_format', __( 'The OpenAI API key was not saved: it should start with "sk-" and contain no spaces. The saved key is unchanged.', 'headless-search' ) );
			}
			return (string) get_option( 'hsrch_openai_api_key', '' );
		}
		return $value;
	}

	/**
	 * Attributes that ask browser password managers not to fill a field.
	 *
	 * Key fields are masked text inputs, not password inputs: a browser stores the value of a
	 * password input and can fill an old key back in later.
	 *
	 * @param bool $masked Whether to mask what is typed.
	 * @return void
	 */
	private function render_no_autofill_attributes( $masked = true ) {
		if ( $masked ) {
			echo 'style="-webkit-text-security:disc" spellcheck="false" ';
		}
		echo 'autocomplete="off" data-1p-ignore data-lpignore="true" data-bwignore="true" data-form-type="other"';
	}

	/**
	 * The caller key: the HSRCH_CALLER_KEY constant in wp-config.php, else the saved option.
	 *
	 * @return string Key, or an empty string when none is configured.
	 */
	public static function get_caller_key() {
		if ( self::caller_key_is_constant() ) {
			return HSRCH_CALLER_KEY;
		}
		return (string) get_option( 'hsrch_caller_key', '' );
	}

	/**
	 * Whether the caller key comes from the wp-config.php constant.
	 *
	 * @return bool
	 */
	public static function caller_key_is_constant() {
		return defined( 'HSRCH_CALLER_KEY' ) && is_string( HSRCH_CALLER_KEY ) && '' !== HSRCH_CALLER_KEY;
	}

	/**
	 * Generate a caller key. Only keys of this shape can be saved in settings, so a browser password
	 * manager cannot replace the saved one.
	 *
	 * @return string
	 */
	public static function generate_caller_key() {
		return 'hsrch_' . wp_generate_password( 40, false );
	}

	/**
	 * Sanitize the caller key. Write-only, like the API key: blank keeps it, the checkbox clears it.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public function sanitize_caller_key( $value ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php has verified the settings nonce.
		if ( ! empty( $_POST['hsrch_clear_caller_key'] ) ) {
			return '';
		}
		$value = is_string( $value ) ? trim( $value ) : '';
		$saved = (string) get_option( 'hsrch_caller_key', '' );
		// A key saved by an earlier version may have any shape, and stays valid.
		if ( '' === $value || $value === $saved ) {
			return $saved;
		}
		if ( ! preg_match( '/\Ahsrch_[A-Za-z0-9]{40}\z/', $value ) ) {
			if ( function_exists( 'add_settings_error' ) ) {
				add_settings_error( 'hsrch_caller_key', 'hsrch_caller_key_format', __( 'The caller key was not saved: copy the new key shown under the field. The saved key is unchanged.', 'headless-search' ) );
			}
			return $saved;
		}
		return $value;
	}

	/**
	 * Render the caller key field.
	 *
	 * @return void
	 */
	public function render_caller_key_field() {
		if ( self::caller_key_is_constant() ) {
			echo '<p>' . esc_html__( 'The caller key is set by the HSRCH_CALLER_KEY constant in wp-config.php.', 'headless-search' ) . '</p>';
			return;
		}
		$has_key = '' !== (string) get_option( 'hsrch_caller_key', '' );
		?>
		<input type="text"
			name="hsrch_caller_key"
			id="hsrch_caller_key"
			value=""
			class="regular-text"
			<?php $this->render_no_autofill_attributes(); ?>
			placeholder="<?php echo $has_key ? esc_attr__( 'A key is saved. Leave blank to keep it.', 'headless-search' ) : ''; ?>"
		/>
		<?php if ( $has_key ) : ?>
			<label style="display:block;margin-top:6px">
				<input type="checkbox" name="hsrch_clear_caller_key" value="1" />
				<?php esc_html_e( 'Remove the saved key', 'headless-search' ); ?>
			</label>
		<?php endif; ?>
		<p class="description">
			<?php esc_html_e( 'For server-side callers, such as a headless front end or an agent. A call that sends this key in the X-HSRCH-Key header uses one shared search limit instead of the per-visitor one. You can instead define HSRCH_CALLER_KEY in wp-config.php to keep it out of the database.', 'headless-search' ); ?>
		</p>
		<p class="description">
			<?php esc_html_e( 'To set or change the key, copy this new one into the field and save. It is not saved until you do, and it will not be shown again.', 'headless-search' ); ?>
			<br /><code><?php echo esc_html( self::generate_caller_key() ); ?></code>
		</p>
		<?php
	}

	/**
	 * Sanitize the model name. Anything that is not an OpenAI embedding model name is refused.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public function sanitize_model_name( $value ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		$saved = (string) get_option( 'hsrch_model_name', '' );
		if ( '' !== $value && $value === $saved ) {
			return $saved;
		}
		if ( ! preg_match( '/\Atext-embedding-[a-z0-9][a-z0-9.-]*\z/', $value ) ) {
			if ( function_exists( 'add_settings_error' ) ) {
				add_settings_error( 'hsrch_model_name', 'hsrch_model_name_format', __( 'The embedding model was not changed: enter an OpenAI embedding model name, such as text-embedding-3-small.', 'headless-search' ) );
			}
			return '' !== $saved ? $saved : 'text-embedding-3-small';
		}
		return $value;
	}

	/**
	 * Sanitize post types array.
	 *
	 * @param array $value Input value.
	 * @return array Sanitized array.
	 */
	public function sanitize_post_types( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}
		return array_map( 'sanitize_key', $value );
	}

	/**
	 * Render API section description.
	 *
	 * @return void
	 */
	public function render_api_section() {
		echo '<p>' . esc_html__( 'Configure your OpenAI API credentials for generating embeddings.', 'headless-search' ) . '</p>';
	}

	/**
	 * Render indexing section description.
	 *
	 * @return void
	 */
	public function render_indexing_section() {
		echo '<p>' . esc_html__( 'Select which post types should be indexed for semantic search.', 'headless-search' ) . '</p>';
	}

	/**
	 * Render API key field.
	 *
	 * @return void
	 */
	public function render_api_key_field() {
		if ( HSRCH_Embeddings::key_is_constant() ) {
			echo '<p>' . esc_html__( 'The API key is set by the HSRCH_OPENAI_API_KEY constant in wp-config.php.', 'headless-search' ) . '</p>';
			return;
		}
		$has_key = '' !== (string) get_option( 'hsrch_openai_api_key', '' );
		?>
		<input type="text"
			name="hsrch_openai_api_key"
			id="hsrch_openai_api_key"
			value=""
			class="regular-text"
			<?php $this->render_no_autofill_attributes(); ?>
			placeholder="<?php echo $has_key ? esc_attr__( 'A key is saved. Leave blank to keep it.', 'headless-search' ) : ''; ?>"
		/>
		<?php if ( $has_key ) : ?>
			<label style="display:block;margin-top:6px">
				<input type="checkbox" name="hsrch_clear_api_key" value="1" />
				<?php esc_html_e( 'Remove the saved key', 'headless-search' ); ?>
			</label>
		<?php endif; ?>
		<p class="description">
			<?php
			printf(
				/* translators: %s: OpenAI API keys URL */
				esc_html__( 'Get your API key from %s. You can instead define HSRCH_OPENAI_API_KEY in wp-config.php to keep it out of the database.', 'headless-search' ),
				'<a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener noreferrer">OpenAI</a>'
			);
			?>
		</p>
		<?php
	}

	/**
	 * Render model name field.
	 *
	 * @return void
	 */
	public function render_model_field() {
		$value = get_option( 'hsrch_model_name', 'text-embedding-3-small' );
		?>
		<input type="text"
			name="hsrch_model_name"
			id="hsrch_model_name"
			value="<?php echo esc_attr( $value ); ?>"
			class="regular-text"
			<?php $this->render_no_autofill_attributes( false ); ?>
		/>
		<p class="description">
			<?php esc_html_e( 'Default: text-embedding-3-small. Other options: text-embedding-3-large, text-embedding-ada-002', 'headless-search' ); ?>
		</p>
		<?php
	}

	/**
	 * Render post types checkboxes.
	 *
	 * @return void
	 */
	public function render_post_types_field() {
		$indexed_types = get_option( 'hsrch_indexed_post_types', array() );
		if ( ! is_array( $indexed_types ) ) {
			$indexed_types = array();
		}

		// Get all post types that are available in REST API (don't require public).
		$post_types = get_post_types(
			array(
				'show_in_rest' => true,
			),
			'objects'
		);

		foreach ( $post_types as $post_type ) {
			$checked = in_array( $post_type->name, $indexed_types, true );
			?>
			<label style="display: block; margin-bottom: 8px;">
				<input type="checkbox"
					name="hsrch_indexed_post_types[]"
					value="<?php echo esc_attr( $post_type->name ); ?>"
					<?php checked( $checked ); ?>
				/>
				<?php echo esc_html( $post_type->labels->name ); ?>
				<code><?php echo esc_html( $post_type->name ); ?></code>
			</label>
			<?php
		}
	}

	/**
	 * Render the settings page.
	 *
	 * @return void
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$stats = $this->embeddings->get_stats();
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<form action="options.php" method="post">
				<?php
				settings_fields( 'hsrch_settings' );
				do_settings_sections( 'headless-search' );
				submit_button();
				?>
			</form>

			<hr />

			<h2><?php esc_html_e( 'Index Status', 'headless-search' ); ?></h2>

			<table class="widefat" style="max-width: 400px;">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Post Type', 'headless-search' ); ?></th>
						<th><?php esc_html_e( 'Indexed', 'headless-search' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $stats['by_type'] ) ) : ?>
						<tr>
							<td colspan="2"><?php esc_html_e( 'No posts indexed yet.', 'headless-search' ); ?></td>
						</tr>
					<?php else : ?>
						<?php foreach ( $stats['by_type'] as $row ) : ?>
							<tr>
								<td><code><?php echo esc_html( $row['post_type'] ); ?></code></td>
								<td><?php echo esc_html( $row['count'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
				<tfoot>
					<tr>
						<th><?php esc_html_e( 'Total', 'headless-search' ); ?></th>
						<th><?php echo esc_html( $stats['total'] ); ?></th>
					</tr>
				</tfoot>
			</table>

			<h3><?php esc_html_e( 'Test API Connection', 'headless-search' ); ?></h3>
			<p><?php esc_html_e( 'Test your OpenAI API key by generating a sample embedding.', 'headless-search' ); ?></p>

			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<?php wp_nonce_field( 'hsrch_test_api' ); ?>
				<input type="hidden" name="action" value="hsrch_test_api" />
				<?php submit_button( __( 'Test API Connection', 'headless-search' ), 'secondary', 'submit', false ); ?>
			</form>

			<h3><?php esc_html_e( 'Re-index All Posts', 'headless-search' ); ?></h3>
			<p><?php esc_html_e( 'Force re-index all posts of the selected types. This will regenerate embeddings for all posts regardless of content changes.', 'headless-search' ); ?></p>

			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<?php wp_nonce_field( 'hsrch_reindex_all' ); ?>
				<input type="hidden" name="action" value="hsrch_reindex_all" />
				<?php submit_button( __( 'Re-index All', 'headless-search' ), 'secondary', 'submit', false ); ?>
			</form>

			<hr />

			<h2><?php esc_html_e( 'REST API Endpoints', 'headless-search' ); ?></h2>
			<p><?php esc_html_e( 'Use these endpoints to search and check status:', 'headless-search' ); ?></p>
			<ul>
				<li>
					<strong><?php esc_html_e( 'Search:', 'headless-search' ); ?></strong>
					<code>GET <?php echo esc_url( rest_url( 'hsrch/v1/search' ) ); ?>?q=your+query&amp;type=post,page&amp;limit=10</code>
				</li>
				<li>
					<strong><?php esc_html_e( 'Status:', 'headless-search' ); ?></strong>
					<code>GET <?php echo esc_url( rest_url( 'hsrch/v1/status' ) ); ?></code>
				</li>
			</ul>
		</div>
		<?php
	}
}
