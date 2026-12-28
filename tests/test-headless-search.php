<?php
/**
 * Behaviour tests for Headless Search.
 *
 * OpenAI is stubbed with pre_http_request: each call returns a small vector derived from
 * the input text, and the inputs are recorded so tests can count calls and inspect text.
 *
 * @package HeadlessSearch
 */

class Test_Headless_Search extends WP_UnitTestCase {

	/** @var array Inputs sent to the stubbed OpenAI endpoint. */
	private $sent = array();

	/** @var int|null HTTP status the stub returns; null means 200. */
	private $fail_status = null;

	/** @var HSRCH_Embeddings */
	private $embeddings;

	public function set_up() {
		parent::set_up();
		$this->sent        = array();
		$this->fail_status = null;
		$this->embeddings  = new HSRCH_Embeddings();
		update_option( 'hsrch_openai_api_key', 'sk-test-SECRETKEYVALUE1234' );
		update_option( 'hsrch_indexed_post_types', array( 'post' ) );
		add_filter( 'pre_http_request', array( $this, 'stub_openai' ), 10, 3 );
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}hsrch_embeddings" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DELETE FROM {$wpdb->prefix}hsrch_query_cache" ); // phpcs:ignore WordPress.DB
		$GLOBALS['wp_settings_errors'] = array();
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%transient%hsrch%'" ); // phpcs:ignore WordPress.DB
		wp_cache_flush();
	}

	public function tear_down() {
		unset( $_POST['hsrch_clear_api_key'], $_POST['hsrch_clear_caller_key'] );
		remove_filter( 'pre_http_request', array( $this, 'stub_openai' ), 10 );
		parent::tear_down();
	}

	public function stub_openai( $pre, $args, $url ) {
		if ( false === strpos( $url, 'api.openai.com' ) ) {
			return $pre;
		}
		$input        = json_decode( $args['body'], true )['input'];
		$this->sent[] = $input;
		if ( $this->fail_status ) {
			return array(
				'response' => array( 'code' => $this->fail_status, 'message' => 'Error' ),
				'headers'  => array(),
				'cookies'  => array(),
				'body'     => wp_json_encode( array( 'error' => array( 'message' => 'Incorrect API key provided: sk-test-****1234' ) ) ),
			);
		}
		$vector = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$vector[] = hexdec( substr( md5( $input . $i ), 0, 4 ) ) / 65535;
		}
		return array(
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'headers'  => array(),
			'cookies'  => array(),
			'body'     => wp_json_encode( array( 'data' => array( array( 'embedding' => $vector ) ) ) ),
		);
	}

	private function row( $post_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}hsrch_embeddings WHERE post_id = %d", $post_id ) ); // phpcs:ignore WordPress.DB
	}

	private function search( $q, $params = array(), $headers = array() ) {
		$request = new WP_REST_Request( 'GET', '/hsrch/v1/search' );
		$request->set_param( 'q', $q );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		foreach ( $headers as $key => $value ) {
			$request->set_header( $key, $value );
		}
		return rest_do_request( $request );
	}

	private function ids( $response ) {
		return wp_list_pluck( $response->get_data()['results'], 'post_id' );
	}

	public function test_publishing_a_post_indexes_it() {
		$id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => 'How to set up recurring events' ) );
		$this->assertNotNull( $this->row( $id ) );
	}

	public function test_category_names_are_embedded() {
		$cat = self::factory()->category->create( array( 'name' => 'Eventbrite Integration' ) );
		$id  = self::factory()->post->create( array( 'post_status' => 'publish', 'post_category' => array( $cat ) ) );
		$this->assertStringContainsString( 'Eventbrite Integration', $this->embeddings->build_text( get_post( $id ) ) );
	}

	public function test_changing_category_reindexes() {
		$a  = self::factory()->category->create( array( 'name' => 'Alpha Topic' ) );
		$b  = self::factory()->category->create( array( 'name' => 'Beta Topic' ) );
		$id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_category' => array( $a ) ) );
		$before = $this->row( $id )->content_hash;
		$calls  = count( $this->sent );

		wp_set_post_categories( $id, array( $b ) );

		$this->assertNotSame( $before, $this->row( $id )->content_hash );
		$this->assertGreaterThan( $calls, count( $this->sent ) );
		$this->assertStringContainsString( 'Beta Topic', end( $this->sent ) );
	}

	public function test_unchanged_save_does_not_call_api() {
		$id    = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$calls = count( $this->sent );
		wp_update_post( array( 'ID' => $id ) );
		$this->assertSame( $calls, count( $this->sent ) );
	}

	public function test_password_protected_post_is_removed_and_not_indexed() {
		$id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => 'public text' ) );
		$this->assertNotNull( $this->row( $id ), 'control: the public post is indexed' );

		wp_update_post( array( 'ID' => $id, 'post_password' => 'pw', 'post_content' => 'private text' ) );
		$this->assertNull( $this->row( $id ) );
		$this->assertFalse( $this->embeddings->index_post( $id, true ) );
		$this->assertNull( $this->row( $id ) );
	}

	public function test_long_content_keeps_more_than_8000_characters() {
		$id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => str_repeat( 'word ', 3000 ) ) );
		$this->assertNotNull( $this->row( $id ) );
		$this->assertGreaterThan( 8000, mb_strlen( end( $this->sent ) ) );
		$this->assertLessThanOrEqual( 20000, mb_strlen( end( $this->sent ) ) );
	}

	public function test_trash_and_delete_remove_rows() {
		$a = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$b = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_trash_post( $a );
		wp_delete_post( $b, true );
		$this->assertNull( $this->row( $a ) );
		$this->assertNull( $this->row( $b ) );
	}

	public function test_anonymous_search_returns_ids_and_scores_only() {
		$id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_set_current_user( 0 );
		$response = $this->search( 'recurring events' );
		$this->assertSame( 200, $response->get_status() );
		$result = $response->get_data()['results'][0];
		$this->assertSame( array( 'post_id', 'post_type', 'score' ), array_slice( array_keys( $result ), 0, 3 ), 'existing fields come first, in order' );
		$this->assertSame( $id, $result['post_id'] );
	}

	public function test_overlong_query_is_rejected_before_calling_api() {
		$calls = count( $this->sent );
		$this->assertSame( 200, $this->search( str_repeat( 'a', 200 ) )->get_status(), 'control: 200 characters is accepted' );
		$this->assertSame( 400, $this->search( str_repeat( 'a', 201 ) )->get_status() );
		$this->assertSame( $calls + 1, count( $this->sent ) );
	}

	public function test_repeated_query_uses_cache() {
		$this->search( 'Recurring  events' );
		$calls = count( $this->sent );
		$this->assertSame( 200, $this->search( 'recurring events' )->get_status() );
		$this->assertSame( $calls, count( $this->sent ) );
	}

	public function test_per_ip_limit_applies_to_uncached_queries() {
		add_filter( 'hsrch_ip_rate_limit', function () { return array( 'requests' => 2, 'window' => 60 ); } );
		$this->assertSame( 200, $this->search( 'one' )->get_status() );
		$this->assertSame( 200, $this->search( 'two' )->get_status() );
		$this->assertSame( 429, $this->search( 'three' )->get_status() );
		$this->assertSame( 200, $this->search( 'one' )->get_status(), 'cached query is still served' );
	}

	public function test_openai_error_detail_is_not_returned_to_caller() {
		$this->fail_status = 401;
		$response          = $this->search( 'anything' );
		$this->assertSame( 503, $response->get_status() );
		$this->assertStringNotContainsString( 'sk-test', wp_json_encode( $response->get_data() ) );
	}

	public function test_settings_field_does_not_render_saved_key() {
		$settings = new HSRCH_Settings( $this->embeddings );
		ob_start();
		$settings->render_api_key_field();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'A key is saved', $html, 'control: the field knows a key is saved' );
		$this->assertStringNotContainsString( 'SECRETKEYVALUE', $html );
	}

	public function test_blank_key_submission_keeps_saved_key() {
		$settings = new HSRCH_Settings( $this->embeddings );
		$this->assertSame( 'sk-test-SECRETKEYVALUE1234', $settings->sanitize_api_key( '' ) );
		$this->assertSame( 'sk-proj-NEWKEYabcdefghij_0123456789-XYZ', $settings->sanitize_api_key( 'sk-proj-NEWKEYabcdefghij_0123456789-XYZ' ) );
		$_POST['hsrch_clear_api_key'] = '1';
		$this->assertSame( '', $settings->sanitize_api_key( '' ) );
		unset( $_POST['hsrch_clear_api_key'] );
	}

	public function test_browser_filled_password_does_not_replace_the_saved_key() {
		$settings = new HSRCH_Settings( $this->embeddings );
		$this->assertSame( 'sk-test-SECRETKEYVALUE1234', $settings->sanitize_api_key( 'MyAdminPassw0rd!' ) );
		$this->assertSame( 'sk-test-SECRETKEYVALUE1234', get_option( 'hsrch_openai_api_key' ) );
		$codes = wp_list_pluck( get_settings_errors( 'hsrch_openai_api_key' ), 'code' );
		$this->assertContains( 'hsrch_api_key_format', $codes, 'the admin is told the key was not saved' );
	}

	public function test_malformed_openai_keys_are_refused() {
		$settings = new HSRCH_Settings( $this->embeddings );
		foreach ( array( 'sk-short', 'sk-proj-abc def ghi jkl mno pqr stu', 'proj-abcdefghijklmnopqrstuvwxyz0123', 'sk-abcdefghijklmnopqrstuvwxyz!!', 'my sk-abcdefghijklmnopqrstuvwxyz0123' ) as $bad ) {
			$this->assertSame( 'sk-test-SECRETKEYVALUE1234', $settings->sanitize_api_key( $bad ), $bad );
		}
	}

	/**
	 * Every OpenAI key form saves: legacy sk-, project sk-proj-, service account sk-svcacct- and admin sk-admin-.
	 *
	 * @dataProvider openai_key_forms
	 *
	 * @param string $good A real-looking key of that form.
	 */
	public function test_real_looking_openai_keys_save( $good ) {
		$settings = new HSRCH_Settings( $this->embeddings );
		$this->assertSame( $good, $settings->sanitize_api_key( '  ' . $good . ' ' ), $good );
		$this->assertSame( $good, $settings->sanitize_api_key( $good ), $good );
		$this->assertEmpty( get_settings_errors( 'hsrch_openai_api_key' ), 'control: no error for a good key' );
	}

	/**
	 * One real-looking key per OpenAI key form.
	 *
	 * @return array
	 */
	public function openai_key_forms() {
		return array(
			'plain sk-'      => array( 'sk-abcdefghijklmnopqrstuvwxyz0123456789ABCDEFGHIJ' ),
			'project'        => array( 'sk-proj-Ab_cD-ef0123456789ghijklmnopQRSTUV_wxYZ-0123456789abcdefghij' ),
			'service account' => array( 'sk-svcacct-0123456789abcdefghijKLMNOP_qrst-UVWXyz0123456789' ),
			'admin'          => array( 'sk-admin-Ab0123456789cdefghijKLMNOPqrst_uvwx-YZ0123456789abcdef' ),
		);
	}

	public function test_key_fields_ask_password_managers_not_to_fill_them() {
		$settings = new HSRCH_Settings( $this->embeddings );
		foreach ( array( 'render_api_key_field', 'render_caller_key_field' ) as $render ) {
			ob_start();
			$settings->$render();
			$html = ob_get_clean();
			$this->assertStringContainsString( 'type="text"', $html, "control: $render rendered its input" );
			$this->assertStringNotContainsString( 'type="password"', $html, "$render: a browser would store a password field and refill an old key" );
			foreach ( array( '-webkit-text-security:disc', 'data-1p-ignore', 'data-lpignore="true"', 'data-bwignore="true"', 'data-form-type="other"', 'autocomplete="off"' ) as $attr ) {
				$this->assertStringContainsString( $attr, $html, "$render: $attr" );
			}
		}
	}

	/* ---- Results usable by an agent connector ---- */

	public function test_result_adds_title_url_excerpt_after_existing_fields() {
		$id     = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Events not showing', 'post_excerpt' => '', 'post_content' => 'Check the cache.' ) );
		$result = $this->search( 'events' )->get_data()['results'][0];
		$this->assertSame( array( 'post_id', 'post_type', 'score', 'title', 'url', 'excerpt' ), array_keys( $result ) );
		$this->assertIsInt( $result['post_id'] );
		$this->assertIsString( $result['post_type'] );
		$this->assertIsFloat( $result['score'] );
		$this->assertSame( 'Events not showing', $result['title'] );
		$this->assertSame( get_permalink( $id ), $result['url'] );
		$this->assertSame( 'Check the cache.', $result['excerpt'] );
	}

	public function test_empty_result_shape_is_unchanged() {
		$data = $this->search( 'nothing indexed' )->get_data();
		$this->assertSame( array( 'results' => array(), 'total' => 0, 'query' => 'nothing indexed' ), $data );
	}

	public function test_excerpt_is_plain_text_with_shortcodes_as_typed() {
		self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Tom &amp; Jerry', 'post_excerpt' => '', 'post_content' => '<!-- wp:paragraph --><p>Use <strong>[display_events limit="5"]</strong> &amp; check&nbsp;it&#8217;s on.</p><!-- /wp:paragraph -->' ) );
		$result = $this->search( 'shortcode' )->get_data()['results'][0];
		$this->assertSame( 'Use [display_events limit="5"] & check' . "\u{00A0}" . "it\u{2019}s on.", $result['excerpt'] );
		$this->assertSame( 'Tom & Jerry', $result['title'] );
	}

	public function test_manual_excerpt_is_preferred_and_long_content_is_trimmed() {
		self::factory()->post->create( array( 'post_status' => 'publish', 'post_excerpt' => 'Short summary.', 'post_content' => 'Body text.' ) );
		$this->assertSame( 'Short summary.', $this->search( 'a' )->get_data()['results'][0]['excerpt'] );
		self::factory()->post->create( array( 'post_status' => 'publish', 'post_excerpt' => '', 'post_content' => str_repeat( 'word ', 100 ) ) );
		add_filter( 'hsrch_excerpt_length', function () { return 3; } );
		$excerpts = wp_list_pluck( $this->search( 'b' )->get_data()['results'], 'excerpt' );
		$this->assertContains( 'word word word…', $excerpts );
	}

	public function test_stale_rows_are_dropped_whole_and_every_result_has_id_and_score() {
		global $wpdb;
		$keep  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$draft = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$pw    = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$gone  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		// Change posts behind the plugin's back, as an import or direct SQL would, so the index is stale.
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $draft ) ); // phpcs:ignore WordPress.DB
		$wpdb->update( $wpdb->posts, array( 'post_password' => 'pw' ), array( 'ID' => $pw ) ); // phpcs:ignore WordPress.DB
		$wpdb->delete( $wpdb->posts, array( 'ID' => $gone ) ); // phpcs:ignore WordPress.DB
		clean_post_cache( $draft );
		clean_post_cache( $pw );
		clean_post_cache( $gone );

		$data = $this->search( 'anything' )->get_data();
		$this->assertSame( array( $keep ), $this->ids( $this->search( 'anything' ) ) );
		$this->assertSame( 1, $data['total'] );
		foreach ( $data['results'] as $result ) {
			$this->assertIsInt( $result['post_id'] );
			$this->assertIsFloat( $result['score'] );
		}
	}

	public function test_term_filter_includes_child_terms_only() {
		$kb      = self::factory()->category->create( array( 'slug' => 'kb-one' ) );
		$section = self::factory()->category->create( array( 'slug' => 'kb-one-setup', 'parent' => $kb ) );
		$other   = self::factory()->category->create( array( 'slug' => 'kb-two' ) );
		$a       = self::factory()->post->create( array( 'post_status' => 'publish', 'post_category' => array( $kb ) ) );
		$b       = self::factory()->post->create( array( 'post_status' => 'publish', 'post_category' => array( $section ) ) );
		$c       = self::factory()->post->create( array( 'post_status' => 'publish', 'post_category' => array( $other ) ) );

		$this->assertEqualSets( array( $a, $b, $c ), $this->ids( $this->search( 'q' ) ), 'control: no filter returns all' );
		$this->assertEqualSets( array( $a, $b ), $this->ids( $this->search( 'q', array( 'taxonomy' => 'category', 'term' => 'kb-one' ) ) ) );
		$this->assertEqualSets( array( $a, $b ), $this->ids( $this->search( 'q', array( 'taxonomy' => 'category', 'term' => (string) $kb ) ) ), 'term by ID' );
		$response = $this->search( 'q', array( 'taxonomy' => 'category', 'term' => 'no-such-term' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data()['results'] );
	}

	public function test_term_filter_rejects_bad_taxonomy() {
		register_taxonomy( 'hsrch_private_tax', 'post', array( 'public' => false, 'show_in_rest' => false ) );
		$this->assertSame( 400, $this->search( 'q', array( 'taxonomy' => 'hsrch_private_tax', 'term' => 'x' ) )->get_status() );
		$this->assertSame( 400, $this->search( 'q', array( 'taxonomy' => 'no_such_tax', 'term' => 'x' ) )->get_status() );
		$this->assertSame( 400, $this->search( 'q', array( 'term' => 'x' ) )->get_status(), 'term needs a taxonomy' );
		$this->assertSame( 200, $this->search( 'q', array( 'taxonomy' => 'category', 'term' => 'x' ) )->get_status(), 'control: a public taxonomy is accepted' );
	}

	public function test_exclusions_filter_and_opt_in() {
		$log  = self::factory()->category->create( array( 'slug' => 'changelog' ) );
		$a    = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$b    = self::factory()->post->create( array( 'post_status' => 'publish', 'post_category' => array( $log ) ) );
		$c    = self::factory()->post->create( array( 'post_status' => 'publish', 'post_name' => 'change-log-plugin-x' ) );
		$this->assertEqualSets( array( $a, $b, $c ), $this->ids( $this->search( 'q' ) ), 'control: nothing is excluded by default' );

		add_filter(
			'hsrch_search_exclusions',
			function () {
				return array( 'terms' => array( 'category' => array( 'changelog' ) ), 'slug_prefixes' => array( 'change-log-' ) );
			}
		);
		$this->assertSame( array( $a ), $this->ids( $this->search( 'q' ) ) );
		$this->assertEqualSets( array( $a, $b, $c ), $this->ids( $this->search( 'q', array( 'include_excluded' => true ) ) ) );
	}

	public function test_missing_empty_or_zero_limit_uses_filterable_default() {
		self::factory()->post->create_many( 12, array( 'post_status' => 'publish' ) );
		$this->assertCount( 10, $this->search( 'q' )->get_data()['results'] );
		$this->assertCount( 10, $this->search( 'q', array( 'limit' => '' ) )->get_data()['results'] );
		$this->assertCount( 10, $this->search( 'q', array( 'limit' => '0' ) )->get_data()['results'] );
		$this->assertCount( 3, $this->search( 'q', array( 'limit' => '3' ) )->get_data()['results'], 'control: an explicit limit wins' );
		add_filter( 'hsrch_default_limit', function () { return 5; } );
		$this->assertCount( 5, $this->search( 'q', array( 'limit' => '' ) )->get_data()['results'] );
		$this->assertSame( 400, $this->search( 'q', array( 'limit' => 'abc' ) )->get_status() );
	}

	public function test_min_score_filter_drops_weak_matches() {
		self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->assertCount( 1, $this->search( 'q' )->get_data()['results'], 'control: off by default' );
		add_filter( 'hsrch_min_score', function () { return 1.01; } );
		$this->assertSame( array( 'results' => array(), 'total' => 0, 'query' => 'q' ), $this->search( 'q' )->get_data() );
	}

	private function caller_key() {
		$key = wp_generate_password( 32, false );
		update_option( 'hsrch_caller_key', $key );
		return $key;
	}

	public function test_caller_key_uses_its_own_limit_not_the_ip_limit() {
		$key = $this->caller_key();
		add_filter( 'hsrch_ip_rate_limit', function () { return array( 'requests' => 1, 'window' => 60 ); } );
		add_filter( 'hsrch_caller_rate_limit', function () { return array( 'requests' => 3, 'window' => 60 ); } );
		$h = array( 'X-HSRCH-Key' => $key );
		$this->assertSame( 200, $this->search( 'k1', array(), $h )->get_status() );
		$this->assertSame( 200, $this->search( 'k2', array(), array( 'X-HSRCH-Key' => 'Bearer ' . $key ) )->get_status(), 'Bearer prefix' );
		$this->assertSame( 200, $this->search( 'k3', array(), $h )->get_status() );
		$this->assertSame( 429, $this->search( 'k4', array(), $h )->get_status() );
		$this->assertSame( 200, $this->search( 'a1' )->get_status(), 'anonymous calls keep their own per-IP limit' );
		$this->assertSame( 429, $this->search( 'a2' )->get_status() );
		$this->assertSame( $this->search( 'a3' )->get_data(), $this->search( 'k5', array(), $h )->get_data(), 'both limits return the same body' );
	}

	public function test_wrong_key_is_401_and_looks_the_same_with_or_without_a_key_configured() {
		$calls = count( $this->sent );
		$this->caller_key();
		$configured = $this->search( 'q', array(), array( 'X-HSRCH-Key' => 'wrong' ) );
		delete_option( 'hsrch_caller_key' );
		$unconfigured = $this->search( 'q', array(), array( 'X-HSRCH-Key' => 'wrong' ) );
		$this->assertSame( 401, $configured->get_status() );
		$this->assertSame( 401, $unconfigured->get_status() );
		$this->assertSame( $configured->get_data(), $unconfigured->get_data() );
		$this->assertSame( $calls, count( $this->sent ), 'no OpenAI call for a refused key' );
		$this->assertSame( 200, $this->search( 'q' )->get_status(), 'control: no header is an anonymous call' );
	}

	public function test_caller_key_has_its_own_daily_cap() {
		$key = $this->caller_key();
		add_filter( 'hsrch_caller_daily_limit', function () { return 1; } );
		$h = array( 'X-HSRCH-Key' => $key );
		$this->assertSame( 200, $this->search( 'd1', array(), $h )->get_status() );
		$this->assertSame( 429, $this->search( 'd2', array(), $h )->get_status() );
		$this->assertSame( 200, $this->search( 'd3' )->get_status(), 'the caller cap does not stop anonymous searches' );
	}

	public function test_anonymous_searches_cannot_use_up_the_caller_daily_cap() {
		$key = $this->caller_key();
		add_filter( 'hsrch_daily_search_limit', function () { return 1; } );
		$this->assertSame( 200, $this->search( 'a1' )->get_status() );
		$this->assertSame( 429, $this->search( 'a2' )->get_status(), 'control: the anonymous daily cap is reached' );
		$this->assertSame( 200, $this->search( 'a3', array(), array( 'X-HSRCH-Key' => $key ) )->get_status() );
	}

	public function test_caller_searches_do_not_count_towards_the_anonymous_daily_cap() {
		$key = $this->caller_key();
		add_filter( 'hsrch_daily_search_limit', function () { return 1; } );
		$h = array( 'X-HSRCH-Key' => $key );
		$this->assertSame( 200, $this->search( 'c1', array(), $h )->get_status() );
		$this->assertSame( 200, $this->search( 'c2', array(), $h )->get_status() );
		$this->assertSame( 200, $this->search( 'c3' )->get_status() );
		$this->assertSame( 429, $this->search( 'c4' )->get_status(), 'control: the anonymous cap still applies' );
	}

	public function test_caller_daily_cap_defaults_to_2000() {
		$key = $this->caller_key();
		set_transient( 'hsrch_caller_daily_' . gmdate( 'Ymd' ), 1999, DAY_IN_SECONDS );
		$h = array( 'X-HSRCH-Key' => $key );
		$this->assertSame( 200, $this->search( 'e1', array(), $h )->get_status() );
		$this->assertSame( 429, $this->search( 'e2', array(), $h )->get_status() );
	}

	public function test_caller_key_field_is_write_only() {
		$settings = new HSRCH_Settings( $this->embeddings );
		update_option( 'hsrch_caller_key', 'CALLERKEYSECRET99' );
		ob_start();
		$settings->render_caller_key_field();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'A key is saved', $html, 'control: the field knows a key is saved' );
		$this->assertStringNotContainsString( 'CALLERKEYSECRET99', $html );
		$this->assertSame( 'CALLERKEYSECRET99', $settings->sanitize_caller_key( '' ) );
		$_POST['hsrch_clear_caller_key'] = '1';
		$this->assertSame( '', $settings->sanitize_caller_key( '' ) );
		unset( $_POST['hsrch_clear_caller_key'] );
	}

	public function test_registered_shortcodes_and_their_content_are_left_out_of_the_excerpt() {
		add_shortcode( 'hsrch_gate', function () { return 'RENDERED'; } );
		self::factory()->post->create( array( 'post_status' => 'publish', 'post_excerpt' => '', 'post_content' => 'Intro [hsrch_gate]members only text[/hsrch_gate] outro [display_events]' ) );
		self::factory()->post->create( array( 'post_status' => 'publish', 'post_excerpt' => 'Manual [hsrch_gate]hidden[/hsrch_gate] end', 'post_content' => 'Body' ) );
		$excerpts = wp_list_pluck( $this->search( 'gate' )->get_data()['results'], 'excerpt' );
		remove_shortcode( 'hsrch_gate' );
		$this->assertEqualSets( array( 'Intro outro [display_events]', 'Manual end' ), $excerpts, 'unregistered shortcodes stay as typed; registered ones go, content and all, never run' );
	}

	public function test_serve_time_check_covers_status_post_type_and_site_filter() {
		global $wpdb;
		register_post_type( 'hsrch_internal', array( 'public' => false ) );
		update_option( 'hsrch_indexed_post_types', array( 'post', 'page', 'hsrch_internal' ) );
		$keep     = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$page     = self::factory()->post->create( array( 'post_status' => 'publish', 'post_type' => 'page' ) );
		$internal = self::factory()->post->create( array( 'post_status' => 'publish', 'post_type' => 'hsrch_internal' ) );
		$private  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$future   = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$gated    = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->assertNotNull( $this->row( $internal ), 'fixture: the non-public type is in the index' );
		$this->assertEqualSets( array( $keep, $page, $private, $future, $gated ), $this->ids( $this->search( 'q' ) ), 'control: only the non-public type is dropped' );

		update_option( 'hsrch_indexed_post_types', array( 'post' ) );
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'private' ), array( 'ID' => $private ) ); // phpcs:ignore WordPress.DB
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future' ), array( 'ID' => $future ) ); // phpcs:ignore WordPress.DB
		clean_post_cache( $private );
		clean_post_cache( $future );
		add_filter( 'hsrch_is_servable', function ( $ok, $post ) use ( $gated ) { return $post->ID === $gated ? false : $ok; }, 10, 2 );
		$data = $this->search( 'q' )->get_data();
		$this->assertSame( array( $keep ), $this->ids( $this->search( 'q' ) ) );
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( array(), $this->ids( $this->search( 'q', array( 'type' => 'page,hsrch_internal' ) ) ), 'the type param cannot reach them' );
	}

	public function test_result_fields_are_built_only_for_returned_results() {
		self::factory()->post->create_many( 12, array( 'post_status' => 'publish' ) );
		$built = 0;
		add_filter( 'hsrch_excerpt_length', function ( $words ) use ( &$built ) { $built++; return $words; } );
		$data = $this->search( 'q', array( 'limit' => '2' ) )->get_data();
		$this->assertCount( 2, $data['results'] );
		$this->assertSame( 12, $data['total'], 'total still counts every servable result' );
		$this->assertSame( 2, $built );
	}

	public function test_wrong_keys_count_against_the_ip_limit() {
		$this->caller_key();
		add_filter( 'hsrch_ip_rate_limit', function () { return array( 'requests' => 2, 'window' => 60 ); } );
		$bad = array( 'X-HSRCH-Key' => 'guess' );
		$this->assertSame( 401, $this->search( 'q', array(), $bad )->get_status() );
		$this->assertSame( 401, $this->search( 'q', array(), $bad )->get_status() );
		$limited = $this->search( 'q', array(), $bad );
		$this->assertSame( 429, $limited->get_status() );
		$this->assertSame( $this->search( 'fresh' )->get_data(), $limited->get_data(), 'the same 429 body as an anonymous search' );
	}

	public function test_negative_limit_uses_the_default() {
		self::factory()->post->create_many( 12, array( 'post_status' => 'publish' ) );
		$this->assertCount( 10, $this->search( 'q', array( 'limit' => '-5' ) )->get_data()['results'] );
	}

	public function test_term_filter_needs_a_public_taxonomy_shown_in_rest() {
		register_taxonomy( 'hsrch_not_rest', 'post', array( 'public' => true, 'show_in_rest' => false ) );
		register_taxonomy( 'hsrch_not_public', 'post', array( 'public' => false, 'show_in_rest' => true ) );
		$this->assertSame( 400, $this->search( 'q', array( 'taxonomy' => 'hsrch_not_rest', 'term' => 'x' ) )->get_status() );
		$this->assertSame( 400, $this->search( 'q', array( 'taxonomy' => 'hsrch_not_public', 'term' => 'x' ) )->get_status() );
	}

	public function test_empty_shape_when_everything_is_excluded() {
		self::factory()->post->create( array( 'post_status' => 'publish', 'post_name' => 'change-log-a' ) );
		add_filter( 'hsrch_search_exclusions', function () { return array( 'terms' => array(), 'slug_prefixes' => array( 'change-log-' ) ); } );
		$this->assertSame( array( 'results' => array(), 'total' => 0, 'query' => 'q' ), $this->search( 'q' )->get_data() );
	}

	public function test_only_a_generated_caller_key_replaces_the_saved_one() {
		$settings = new HSRCH_Settings( $this->embeddings );
		$key      = HSRCH_Settings::generate_caller_key();
		$this->assertSame( $key, $settings->sanitize_caller_key( '  ' . $key . ' ' ), 'control: a generated key saves' );
		$this->assertEmpty( get_settings_errors( 'hsrch_caller_key' ), 'control: no error for a generated key' );
		update_option( 'hsrch_caller_key', $key );
		foreach ( array( 'short', 'a-long-admin-password-from-the-browser', 'x' . $key, $key . 'x', $key . '!', substr( $key, 0, -1 ), strtoupper( $key ) ) as $bad ) {
			$this->assertSame( $key, $settings->sanitize_caller_key( $bad ), $bad );
		}
		$this->assertContains( 'hsrch_caller_key_format', wp_list_pluck( get_settings_errors( 'hsrch_caller_key' ), 'code' ), 'the admin is told the key was not saved' );
		$this->assertNotSame( $key, HSRCH_Settings::generate_caller_key(), 'each generated key is new' );
	}

	public function test_a_caller_key_saved_before_the_new_format_keeps_working() {
		$settings = new HSRCH_Settings( $this->embeddings );
		$old      = 'Ab%41cd<ef  gh' . wp_generate_password( 12, false );
		update_option( 'hsrch_caller_key', $old );
		$this->assertSame( $old, $settings->sanitize_caller_key( '' ), 'blank keeps it' );
		$this->assertSame( $old, $settings->sanitize_caller_key( $old ), 'saving the same key again keeps it' );
		$this->assertEmpty( get_settings_errors( 'hsrch_caller_key' ) );
		$this->assertSame( 200, $this->search( 'old key', array(), array( 'X-HSRCH-Key' => $old ) )->get_status() );
		$this->assertSame( 401, $this->search( 'old key', array(), array( 'X-HSRCH-Key' => $old . 'x' ) )->get_status(), 'control: another key is refused' );
	}

	public function test_caller_key_field_offers_a_key_that_saves() {
		$settings = new HSRCH_Settings( $this->embeddings );
		ob_start();
		$settings->render_caller_key_field();
		$this->assertSame( 1, preg_match( '#<code>([^<]+)</code>#', ob_get_clean(), $m ) );
		$this->assertSame( $m[1], $settings->sanitize_caller_key( $m[1] ) );
		$this->assertSame( '', get_option( 'hsrch_caller_key', '' ), 'showing a key does not save it' );
	}

	public function test_only_a_model_name_replaces_the_saved_model() {
		( new HSRCH_Settings( $this->embeddings ) )->register_settings();
		update_option( 'hsrch_model_name', 'text-embedding-3-large' );
		$this->assertSame( 'text-embedding-3-large', get_option( 'hsrch_model_name' ), 'control: a model name saves' );
		foreach ( array( 'admin', 'admin@example.com', '', 'text-embedding-', 'my text-embedding-3-small', 'text-embedding-3-small admin' ) as $bad ) {
			update_option( 'hsrch_model_name', $bad );
			$this->assertSame( 'text-embedding-3-large', get_option( 'hsrch_model_name' ), "refused: $bad" );
		}
		$this->assertContains( 'hsrch_model_name_format', wp_list_pluck( get_settings_errors( 'hsrch_model_name' ), 'code' ), 'the admin is told the model was not saved' );
		foreach ( array( 'text-embedding-3-small', 'text-embedding-ada-002' ) as $good ) {
			update_option( 'hsrch_model_name', " $good " );
			$this->assertSame( $good, get_option( 'hsrch_model_name' ) );
		}
	}

	public function test_an_unusual_saved_model_can_be_saved_again_without_an_error() {
		update_option( 'hsrch_model_name', 'custom-model' );
		$this->assertSame( 'custom-model', ( new HSRCH_Settings( $this->embeddings ) )->sanitize_model_name( 'custom-model' ) );
		$this->assertEmpty( get_settings_errors( 'hsrch_model_name' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_caller_key_constant_of_any_shape_wins_over_the_saved_key() {
		$saved = $this->caller_key();
		define( 'HSRCH_CALLER_KEY', 'any shape of key, set in wp-config' );
		$this->assertSame( 200, $this->search( 'constant', array(), array( 'X-HSRCH-Key' => HSRCH_CALLER_KEY ) )->get_status() );
		$this->assertSame( 401, $this->search( 'constant', array(), array( 'X-HSRCH-Key' => $saved ) )->get_status() );
	}

	public function test_updates_come_from_the_public_repository() {
		$this->assertSame( 'https://github.com/alanef/headless-search', get_file_data( HSRCH_PATH . 'headless-search.php', array( 'u' => 'Update URI' ) )['u'] );
	}

	public function test_a_refused_model_falls_back_to_the_default_when_none_is_saved() {
		$settings = new HSRCH_Settings( $this->embeddings );
		update_option( 'hsrch_model_name', '' );
		$this->assertSame( 'text-embedding-3-small', $settings->sanitize_model_name( 'admin' ) );
	}

	public function test_model_field_asks_password_managers_not_to_fill_it() {
		ob_start();
		( new HSRCH_Settings( $this->embeddings ) )->render_model_field();
		$html = ob_get_clean();
		foreach ( array( 'type="text"', 'autocomplete="off"', 'data-1p-ignore', 'data-lpignore="true"', 'data-bwignore="true"', 'data-form-type="other"' ) as $attr ) {
			$this->assertStringContainsString( $attr, $html );
		}
	}

	public function test_stored_search_keys_are_salted() {
		global $wpdb;
		$before                 = $_SERVER['REMOTE_ADDR'] ?? null;
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		$this->search( 'salted' );
		$_SERVER['REMOTE_ADDR'] = $before;
		$this->assertSame( 1, (int) get_transient( 'hsrch_rl_' . wp_hash( '203.0.113.7' ) ) );
		$this->assertFalse( get_transient( 'hsrch_rl_' . md5( '203.0.113.7' ) ) );
		$model = get_option( 'hsrch_model_name', 'text-embedding-3-small' );
		$this->assertSame( array( wp_hash( $model . '|salted' ) ), $wpdb->get_col( "SELECT cache_key FROM {$wpdb->prefix}hsrch_query_cache" ) ); // phpcs:ignore WordPress.DB
	}

	public function test_upgrade_empties_the_query_cache_once() {
		( new HSRCH_Query_Cache() )->set( md5( 'old' ), array( 0.1, 0.2 ) );
		update_option( 'hsrch_db_version', '1.1' );
		hsrch_check_db_version();
		$this->assertSame( 0, $this->cache_rows() );
		( new HSRCH_Query_Cache() )->set( md5( 'new' ), array( 0.1, 0.2 ) );
		hsrch_activate();
		$this->assertSame( 1, $this->cache_rows(), 'control: reactivating keeps the cache' );
	}

	private function cache_rows() {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}hsrch_query_cache" ); // phpcs:ignore WordPress.DB
	}

	private function cosine( $a, $b ) {
		$method = new ReflectionMethod( 'HSRCH_REST_API', 'cosine_similarity' );
		$method->setAccessible( true );
		return $method->invoke( new HSRCH_REST_API( $this->embeddings ), $a, $b );
	}

	public function test_cached_vector_round_trip_keeps_scores_to_four_places() {
		mt_srand( 42 );
		$unit = function () {
			$v = array();
			for ( $i = 0; $i < 1536; $i++ ) {
				$v[] = ( mt_rand() / mt_getrandmax() - 0.5 ) / 10;
			}
			return $v;
		};
		$query  = $unit();
		$packed = HSRCH_Query_Cache::encode( $query );
		$back   = HSRCH_Query_Cache::decode( $packed );
		$this->assertCount( 1536, $back );
		$this->assertLessThan( 9000, strlen( $packed ), 'packed float32 is about 8 KB' );
		for ( $d = 0; $d < 5; $d++ ) {
			$doc = $unit();
			$this->assertEqualsWithDelta( $this->cosine( $query, $doc ), $this->cosine( $back, $doc ), 1e-6 );
		}
		$this->assertEqualsWithDelta( $this->cosine( $query, $query ), $this->cosine( $back, $query ), 1e-6 );
		mt_srand();
	}

	public function test_cached_search_scores_match_the_uncached_search() {
		self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Cache score A' ) );
		self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Cache score B' ) );
		$first = $this->search( 'score check' )->get_data()['results'];
		$this->assertCount( 2, $first, 'fixture: both posts are found' );
		$calls = count( $this->sent );
		$again = $this->search( 'score check' )->get_data()['results'];
		$this->assertSame( $calls, count( $this->sent ), 'control: the second search came from the cache' );
		$this->assertSame( 1, $this->cache_rows() );
		$this->assertSame( wp_list_pluck( $first, 'post_id' ), wp_list_pluck( $again, 'post_id' ) );
		foreach ( $first as $i => $result ) {
			$this->assertSame( round( $result['score'], 4 ), round( $again[ $i ]['score'], 4 ) );
		}
	}

	public function test_query_cache_stays_within_the_cap() {
		$cache = new HSRCH_Query_Cache();
		for ( $i = 0; $i < 1050; $i++ ) {
			$cache->set( md5( 'q' . $i ), array( 0.1, 0.2 ) );
		}
		$this->assertLessThanOrEqual( 1000, $this->cache_rows() );
		$this->assertGreaterThanOrEqual( 999, $this->cache_rows(), 'control: the cache is full, not emptied' );
	}

	public function test_query_cache_drops_the_oldest_entries() {
		global $wpdb;
		$table  = HSRCH_Query_Cache::table();
		$packed = HSRCH_Query_Cache::encode( array( 0.1, 0.2 ) );
		$values = array();
		for ( $i = 0; $i < 1000; $i++ ) {
			// Row 0 is the oldest; each later row is one minute newer.
			$values[] = $wpdb->prepare( '(%s, %s, %s)', md5( 'row' . $i ), $packed, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS * 20 + $i * 60 ) );
		}
		$wpdb->query( "INSERT INTO {$table} (cache_key, embedding, created_at) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB
		$cache = new HSRCH_Query_Cache();
		$cache->set( md5( 'newest' ), array( 0.1, 0.2 ) );
		$this->assertSame( 1000, $this->cache_rows() );
		$this->assertNull( $cache->get( md5( 'row0' ), DAY_IN_SECONDS ), 'the oldest entry is dropped' );
		$this->assertNotNull( $cache->get( md5( 'row1' ), DAY_IN_SECONDS ), 'the next oldest is kept' );
		$this->assertNotNull( $cache->get( md5( 'newest' ), DAY_IN_SECONDS ), 'the new entry is kept' );
	}

	public function test_query_cache_cap_is_filterable_through_search() {
		add_filter( 'hsrch_query_cache_max_entries', function () { return 2; } );
		foreach ( array( 'cap one', 'cap two', 'cap three', 'cap four' ) as $q ) {
			$this->assertSame( 200, $this->search( $q )->get_status() );
		}
		$this->assertSame( 2, $this->cache_rows() );
	}

	public function test_expired_cache_row_is_a_miss_and_is_overwritten() {
		global $wpdb;
		$this->search( 'expiry check' );
		$this->assertSame( 1, $this->cache_rows(), 'control: the query was cached' );
		$old = gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}hsrch_query_cache SET created_at = %s", $old ) ); // phpcs:ignore WordPress.DB
		$calls = count( $this->sent );
		$this->assertSame( 200, $this->search( 'expiry check' )->get_status() );
		$this->assertSame( $calls + 1, count( $this->sent ), 'an expired row calls OpenAI again' );
		$this->assertNotSame( $old, $wpdb->get_var( "SELECT created_at FROM {$wpdb->prefix}hsrch_query_cache" ) ); // phpcs:ignore WordPress.DB
	}

	public function test_unreadable_cache_row_is_a_miss() {
		global $wpdb;
		$this->search( 'corrupt check' );
		$wpdb->query( "UPDATE {$wpdb->prefix}hsrch_query_cache SET embedding = 'not base64 !!'" ); // phpcs:ignore WordPress.DB
		$calls = count( $this->sent );
		$this->assertSame( 200, $this->search( 'corrupt check' )->get_status() );
		$this->assertSame( $calls + 1, count( $this->sent ) );
		$this->assertNull( HSRCH_Query_Cache::decode( base64_encode( 'abc' ) ), 'a length that is not whole floats is refused' );
	}

	public function test_upgrade_removes_query_transients_from_prereleases() {
		global $wpdb;
		set_transient( 'hsrch_q_' . md5( 'old' ), array( 0.1, 0.2 ), DAY_IN_SECONDS );
		add_option( '_transient_timeout_hsrch_q_' . md5( 'orphan' ), time() + 60, '', 'no' );
		set_transient( 'hsrch_rl_' . md5( 'ip' ), 3, 600 );
		update_option( 'hsrch_db_version', '1.0' );
		hsrch_check_db_version();
		$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%hsrch\\_q\\_%'" ); // phpcs:ignore WordPress.DB
		$this->assertSame( 0, $left );
		$this->assertFalse( get_transient( 'hsrch_q_' . md5( 'old' ) ) );
		$this->assertSame( 3, (int) get_transient( 'hsrch_rl_' . md5( 'ip' ) ), 'control: other transients are kept' );
		$this->assertSame( HSRCH_DB_VERSION, get_option( 'hsrch_db_version' ) );
	}

	public function test_uninstall_drops_the_query_cache_table() {
		global $wpdb;
		$table = $wpdb->prefix . 'hsrch_query_cache';
		$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), 'control: the table exists' );
		// The test case turns DROP and CREATE into temporary-table statements; run the real ones.
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'headless-search/headless-search.php' );
		}
		include WP_PLUGIN_DIR . '/headless-search/uninstall.php';
		$dropped = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		hsrch_activate();
		add_filter( 'query', array( $this, '_create_temporary_tables' ) );
		add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->assertNull( $dropped );
		$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), 'restored for the other tests' );
	}
}
