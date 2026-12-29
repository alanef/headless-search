<?php
/**
 * Whether a signed-out visitor can already read a post.
 *
 * @package HeadlessSearch
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class HSRCH_Public_Check
 *
 * A post is public when its type has public pages, or when the WordPress REST API shows it
 * to signed-out visitors. Anything that cannot be decided counts as not public.
 *
 * Use a new instance for each search: what it learns about a type is kept for its lifetime.
 */
class HSRCH_Public_Check {

	/**
	 * REST routes by namespace.
	 *
	 * @var array
	 */
	private $routes = array();

	/**
	 * What was learned about each post type.
	 *
	 * @var array
	 */
	private $types = array();

	/**
	 * Whether a signed-out visitor can read the post. The caller checks its status and password.
	 *
	 * @param WP_Post $post The post.
	 * @return bool
	 */
	public function is_public( $post ) {
		if ( is_post_type_viewable( $post->post_type ) ) {
			return true;
		}
		$type = get_post_type_object( $post->post_type );
		// WordPress's own types without public pages (menus, templates, patterns) are not content.
		if ( ! $type || $type->_builtin || ! $type->show_in_rest ) {
			return false;
		}

		$user_id = get_current_user_id();
		try {
			if ( $user_id ) {
				wp_set_current_user( 0 );
			}
			return $this->rest_shows_text( $post, $type ) && $this->rest_allows( $post );
		} catch ( Throwable $e ) {
			return false;
		} finally {
			if ( get_current_user_id() !== $user_id ) {
				wp_set_current_user( $user_id );
			}
		}
	}

	/**
	 * Whether the REST response has a field for every text the post stores, since search
	 * matches on that text and returns an excerpt of it.
	 *
	 * @param WP_Post      $post The post.
	 * @param WP_Post_Type $type Its type.
	 * @return bool
	 */
	private function rest_shows_text( $post, $type ) {
		if ( ! isset( $this->types[ $type->name ] ) ) {
			$controller = $type->get_rest_controller();
			$schema     = $controller ? $controller->get_item_schema() : array();
			$shown      = array();
			foreach ( array( 'title', 'content', 'excerpt' ) as $field ) {
				$shown[ $field ] = isset( $schema['properties'][ $field ] )
					&& in_array( 'view', (array) ( $schema['properties'][ $field ]['context'] ?? array( 'view' ) ), true );
			}
			$this->types[ $type->name ] = $shown;
		}
		$shown = $this->types[ $type->name ];
		return ( $shown['title'] || '' === trim( $post->post_title ) )
			&& ( $shown['content'] || '' === trim( $post->post_content ) )
			&& ( $shown['excerpt'] || '' === trim( $post->post_excerpt ) );
	}

	/**
	 * Ask the permission check of the post's own REST route. Runs as the current user.
	 *
	 * The route's check is used, not the controller's, because a site can replace it.
	 *
	 * @param WP_Post $post The post.
	 * @return bool
	 */
	private function rest_allows( $post ) {
		$path = rest_get_route_for_post( $post );
		if ( ! $path ) {
			return false;
		}
		foreach ( $this->routes_for( $path ) as $route => $handlers ) {
			if ( ! preg_match( '@^' . $route . '$@i', $path, $matches ) ) {
				continue;
			}
			foreach ( $handlers as $handler ) {
				if ( empty( $handler['methods']['GET'] ) ) {
					continue;
				}
				// As in WordPress, the first route that answers GET decides.
				if ( empty( $handler['permission_callback'] ) || ! is_callable( $handler['permission_callback'] ) ) {
					return false;
				}
				$request = new WP_REST_Request( 'GET', $path );
				$request->set_url_params( array_filter( $matches, 'is_string', ARRAY_FILTER_USE_KEY ) );
				$request->set_attributes( $handler );
				$defaults = array();
				foreach ( (array) ( $handler['args'] ?? array() ) as $name => $arg ) {
					if ( isset( $arg['default'] ) ) {
						$defaults[ $name ] = $arg['default'];
					}
				}
				$request->set_default_params( $defaults );
				if ( true !== $request->has_valid_params() || true !== $request->sanitize_params() ) {
					return false;
				}
				return true === call_user_func( $handler['permission_callback'], $request );
			}
		}
		return false;
	}

	/**
	 * The REST routes of every namespace that matches a path, in the order WordPress tries them.
	 *
	 * @param string $path REST path, such as /wp/v2/posts/1.
	 * @return array
	 */
	private function routes_for( $path ) {
		$server = rest_get_server();
		$routes = array();
		foreach ( $server->get_namespaces() as $namespace ) {
			if ( 0 === strpos( ltrim( $path, '/' ), $namespace . '/' ) ) {
				if ( ! isset( $this->routes[ $namespace ] ) ) {
					$this->routes[ $namespace ] = $server->get_routes( $namespace );
				}
				$routes += $this->routes[ $namespace ];
			}
		}
		return $routes;
	}
}
