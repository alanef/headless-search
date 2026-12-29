<?php
/**
 * Which posts without public pages a search returns.
 *
 * @package HeadlessSearch
 */

/** REST controller of a type that refuses signed-out visitors. */
class HSRCH_Test_Members_Controller extends WP_REST_Posts_Controller {
	public function get_item_permissions_check( $request ) {
		return current_user_can( 'edit_posts' ) ? true : new WP_Error( 'rest_forbidden', 'No', array( 'status' => 401 ) );
	}
}

/** REST controller that fails while it checks. */
class HSRCH_Test_Broken_Controller extends WP_REST_Posts_Controller {
	public function get_item_permissions_check( $request ) {
		throw new RuntimeException( 'broken' );
	}
}

/** REST controller whose response has no content field. */
class HSRCH_Test_No_Content_Controller extends WP_REST_Posts_Controller {
	public function get_item_schema() {
		$schema = parent::get_item_schema();
		unset( $schema['properties']['content'] );
		return $schema;
	}
}

/** REST controller that shows content only to editors. */
class HSRCH_Test_Edit_Context_Controller extends WP_REST_Posts_Controller {
	public function get_item_schema() {
		$schema = parent::get_item_schema();
		$schema['properties']['content']['context'] = array( 'edit' );
		return $schema;
	}
}

class Test_Rest_Only_Types extends WP_UnitTestCase {

	const KEY = 'hsrch_abcdefghijabcdefghijabcdefghijabcdefghij';

	/** @var string[] Types registered by a test. */
	private $types = array();

	public function set_up() {
		parent::set_up();
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}hsrch_embeddings" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DELETE FROM {$wpdb->prefix}hsrch_query_cache" ); // phpcs:ignore WordPress.DB
		update_option( 'hsrch_openai_api_key', 'sk-test-SECRETKEYVALUE1234' );
		update_option( 'hsrch_caller_key', self::KEY );
		add_filter( 'pre_http_request', array( $this, 'stub_openai' ), 10, 3 );
		$GLOBALS['wp_rest_server'] = null;
	}

	public function tear_down() {
		foreach ( $this->types as $type ) {
			unregister_post_type( $type );
		}
		$this->types               = array();
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	public function stub_openai( $pre, $args, $url ) {
		if ( false === strpos( $url, 'api.openai.com' ) ) {
			return $pre;
		}
		return array(
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'headers'  => array(),
			'cookies'  => array(),
			'body'     => wp_json_encode( array( 'data' => array( array( 'embedding' => array( 0.1, 0.2, 0.3 ) ) ) ) ),
		);
	}

	/** Register a type like Headless Knowledgebase's: in REST, with no public pages. */
	private function type( $name, $args = array() ) {
		register_post_type(
			$name,
			array_merge(
				array(
					'public'             => false,
					'publicly_queryable' => false,
					'show_in_rest'       => true,
					'rest_base'          => $name . '-items',
					'supports'           => array( 'title', 'editor', 'excerpt' ),
				),
				$args
			)
		);
		$this->types[] = $name;
		update_option( 'hsrch_indexed_post_types', array_merge( array( 'post' ), $this->types ) );
	}

	private function make( $type, $args = array() ) {
		$id = self::factory()->post->create( array_merge( array( 'post_type' => $type, 'post_status' => 'publish' ), $args ) );
		$this->force_row( $id, $type );
		return $id;
	}

	/** Put a post in the index whatever its state, so only the check at search time can leave it out. */
	private function force_row( $id, $type ) {
		global $wpdb;
		$wpdb->replace( $wpdb->prefix . 'hsrch_embeddings', array( 'post_id' => $id, 'post_type' => $type, 'embedding' => '[0.1,0.2,0.3]', 'content_hash' => 'x' ) ); // phpcs:ignore WordPress.DB
	}

	private function found( $params = array(), $key = false ) {
		$request = new WP_REST_Request( 'GET', '/hsrch/v1/search' );
		$request->set_query_params( array_merge( array( 'q' => 'q', 'limit' => 50 ), $params ) );
		if ( $key ) {
			$request->set_header( 'X-HSRCH-Key', self::KEY );
		}
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$ids = wp_list_pluck( $response->get_data()['results'], 'post_id' );
		$this->assertSame( count( $ids ), $response->get_data()['total'] );
		return $ids;
	}

	/** Signed out, as an administrator and with the caller key, with and without type=. */
	private function assert_found_by_everyone( $expected, $type ) {
		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'administrator' ) ) ) as $user ) {
			foreach ( array( false, true ) as $key ) {
				foreach ( array( array(), array( 'type' => $type ) ) as $params ) {
					wp_set_current_user( $user );
					$this->assertEqualSets( $expected, $this->found( $params, $key ), wp_json_encode( array( $user, $key, $params ) ) );
					$this->assertSame( $user, get_current_user_id(), 'the user is put back' );
				}
			}
		}
	}

	public function test_a_type_in_rest_without_public_pages_is_found() {
		$this->type( 'hsrch_kb' );
		$this->assertFalse( is_post_type_viewable( 'hsrch_kb' ), 'fixture: no public pages' );
		$this->assert_found_by_everyone( array( $this->make( 'hsrch_kb' ) ), 'hsrch_kb' );
	}

	public function test_a_type_whose_rest_permissions_refuse_visitors_is_never_found() {
		$this->type( 'hsrch_members', array( 'rest_controller_class' => 'HSRCH_Test_Members_Controller' ) );
		$this->type( 'hsrch_kb' );
		$id = $this->make( 'hsrch_members' );
		$kb = $this->make( 'hsrch_kb' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 200, rest_do_request( '/wp/v2/hsrch_members-items/' . $id )->get_status(), 'control: an administrator can read it in REST' );
		$this->assert_found_by_everyone( array( $kb ), 'hsrch_members,hsrch_kb' );
	}

	public function test_a_permission_check_replaced_on_the_route_is_respected() {
		$this->type( 'hsrch_kb' );
		$this->make( 'hsrch_kb' );
		add_filter(
			'rest_endpoints',
			function ( $endpoints ) {
				foreach ( $endpoints as $route => &$handlers ) {
					if ( 0 === strpos( $route, '/wp/v2/hsrch_kb-items/' ) ) {
						foreach ( $handlers as $i => &$handler ) {
							if ( is_int( $i ) ) {
								$handler['permission_callback'] = 'is_user_logged_in';
							}
						}
					}
				}
				return $endpoints;
			}
		);
		$this->assert_found_by_everyone( array(), 'hsrch_kb' );
	}

	/** @dataProvider data_unanswerable_routes */
	public function test_a_route_that_cannot_give_an_answer_leaves_the_post_out( $change ) {
		$this->type( 'hsrch_kb' );
		$this->make( 'hsrch_kb' );
		add_filter(
			'rest_endpoints',
			function ( $endpoints ) use ( $change ) {
				foreach ( $endpoints as $route => &$handlers ) {
					if ( 0 === strpos( $route, '/wp/v2/hsrch_kb-items/' ) ) {
						foreach ( $handlers as $i => &$handler ) {
							if ( is_int( $i ) ) {
								$handler = $change( $handler );
							}
						}
					}
				}
				return $endpoints;
			}
		);
		$this->assert_found_by_everyone( array(), 'hsrch_kb' );
	}

	public function data_unanswerable_routes() {
		return array(
			'no permission check'  => array( function ( $h ) { $h['permission_callback'] = null; return $h; } ),
			'not callable'         => array( function ( $h ) { $h['permission_callback'] = 'hsrch_no_such_function'; return $h; } ),
			'answer is not a bool' => array( function ( $h ) { $h['permission_callback'] = function () { return 'yes'; }; return $h; } ),
			'missing parameter'    => array( function ( $h ) { $h['args']['token'] = array( 'required' => true ); return $h; } ),
		);
	}

	public function test_a_route_removed_from_rest_is_not_found() {
		$this->type( 'hsrch_kb' );
		$this->make( 'hsrch_kb' );
		add_filter(
			'rest_endpoints',
			function ( $endpoints ) {
				foreach ( array_keys( $endpoints ) as $route ) {
					if ( 0 === strpos( $route, '/wp/v2/hsrch_kb-items' ) ) {
						unset( $endpoints[ $route ] );
					}
				}
				return $endpoints;
			}
		);
		$this->assert_found_by_everyone( array(), 'hsrch_kb' );
	}

	public function test_a_check_that_fails_leaves_the_post_out_and_puts_the_user_back() {
		$this->type( 'hsrch_broken', array( 'rest_controller_class' => 'HSRCH_Test_Broken_Controller' ) );
		$this->type( 'hsrch_kb' );
		$this->make( 'hsrch_broken' );
		$this->assert_found_by_everyone( array( $this->make( 'hsrch_kb' ) ), 'hsrch_broken,hsrch_kb' );
	}

	public function test_a_type_not_in_rest_and_without_public_pages_is_never_found() {
		$this->type( 'hsrch_hidden', array( 'show_in_rest' => false ) );
		$this->make( 'hsrch_hidden' );
		$this->assert_found_by_everyone( array(), 'hsrch_hidden' );
	}

	public function test_a_type_with_public_pages_but_not_in_rest_is_still_found() {
		$this->type( 'hsrch_pages', array( 'public' => true, 'publicly_queryable' => true, 'show_in_rest' => false ) );
		$this->assert_found_by_everyone( array( $this->make( 'hsrch_pages' ) ), 'hsrch_pages' );
	}

	public function test_wordpress_internal_types_are_never_found() {
		$internal = array();
		foreach ( get_post_types( array( '_builtin' => true ) ) as $type ) {
			if ( ! is_post_type_viewable( $type ) ) {
				$internal[] = $type;
			}
		}
		$this->assertContains( 'wp_block', $internal );
		$this->assertContains( 'wp_template', $internal );
		$this->assertContains( 'wp_navigation', $internal );
		$post = $this->make( 'post' );
		foreach ( $internal as $type ) {
			$last = $this->make( $type, array( 'post_excerpt' => '' ) ); // Menus have no excerpt field.
			if ( 'wp_navigation' === $type ) {
				$this->assertSame( 200, rest_do_request( '/wp/v2/navigation/' . $last )->get_status(), 'control: REST alone would allow a menu' );
			}
		}
		update_option( 'hsrch_indexed_post_types', array_merge( array( 'post' ), $internal ) );
		$this->assert_found_by_everyone( array( $post ), 'post,' . implode( ',', $internal ) );
	}

	public function test_drafts_private_and_password_protected_posts_are_never_found() {
		$this->type( 'hsrch_kb' );
		foreach ( array( 'draft', 'private', 'pending', 'future', 'trash' ) as $status ) {
			$args = 'future' === $status ? array( 'post_date' => '2099-01-01 00:00:00' ) : array();
			$this->make( 'hsrch_kb', array_merge( $args, array( 'post_status' => $status ) ) );
		}
		$this->make( 'hsrch_kb', array( 'post_password' => 'pw' ) );
		$this->assert_found_by_everyone( array( $this->make( 'hsrch_kb' ) ), 'hsrch_kb' );
	}

	public function test_an_unticked_type_and_the_site_filter_still_apply() {
		$this->type( 'hsrch_kb' );
		$keep  = $this->make( 'hsrch_kb' );
		$gated = $this->make( 'hsrch_kb' );
		add_filter( 'hsrch_is_servable', function ( $ok, $post ) use ( $gated ) { return $post->ID === $gated ? false : $ok; }, 10, 2 );
		$this->assertSame( array( $keep ), $this->found() );
		update_option( 'hsrch_indexed_post_types', array( 'post' ) );
		$this->assertSame( array(), $this->found( array( 'type' => 'hsrch_kb' ) ) );
	}

	public function test_text_that_rest_does_not_show_keeps_a_post_out() {
		$this->type( 'hsrch_titles', array( 'supports' => array( 'title' ) ) );
		$this->type( 'hsrch_nocontent', array( 'rest_controller_class' => 'HSRCH_Test_No_Content_Controller' ) );
		$this->make( 'hsrch_titles', array( 'post_title' => 'A', 'post_content' => 'stored but not shown', 'post_excerpt' => '' ) );
		$this->make( 'hsrch_titles', array( 'post_title' => 'A', 'post_content' => '', 'post_excerpt' => 'stored but not shown' ) );
		$this->make( 'hsrch_nocontent', array( 'post_content' => 'stored but not shown' ) );
		$this->type( 'hsrch_editonly', array( 'rest_controller_class' => 'HSRCH_Test_Edit_Context_Controller' ) );
		$this->make( 'hsrch_editonly', array( 'post_content' => 'shown to editors only' ) );
		$this->type( 'hsrch_notitle', array( 'supports' => array( 'editor' ) ) );
		$this->make( 'hsrch_notitle', array( 'post_title' => 'stored but not shown', 'post_excerpt' => '' ) );
		$plain = $this->make( 'hsrch_titles', array( 'post_title' => 'Only a title', 'post_content' => '', 'post_excerpt' => '' ) );
		$this->assert_found_by_everyone( array( $plain ), 'hsrch_titles,hsrch_nocontent,hsrch_editonly,hsrch_notitle' );
	}

	public function test_several_hundred_results_are_checked_quickly() {
		$this->type( 'hsrch_kb' );
		$ids = self::factory()->post->create_many( 300, array( 'post_type' => 'hsrch_kb', 'post_status' => 'publish' ) );
		$request = new WP_REST_Request( 'GET', '/hsrch/v1/search' );
		$request->set_query_params( array( 'q' => 'q', 'limit' => 5 ) );
		rest_do_request( $request );
		wp_cache_flush();
		$queries = get_num_queries();
		$this->assertSame( count( $ids ), rest_do_request( $request )->get_data()['total'] );
		$this->assertLessThan( 20, get_num_queries() - $queries, 'the check does not query the database for each result' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$queries = get_num_queries();
		$this->assertSame( count( $ids ), rest_do_request( $request )->get_data()['total'] );
		$this->assertLessThan( 20, get_num_queries() - $queries, 'nor when an administrator searches' );
	}
}
