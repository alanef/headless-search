<?php
/**
 * WordPress hooks for automatic indexing.
 *
 * @package HeadlessSearch
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class HSRCH_Hooks
 *
 * Handles WordPress hooks for post save/delete.
 */
class HSRCH_Hooks {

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
		add_action( 'save_post', array( $this, 'on_save_post' ), 10, 2 );
		add_action( 'delete_post', array( $this, 'on_delete_post' ) );
		add_action( 'wp_trash_post', array( $this, 'on_trash_post' ) );
		add_action( 'transition_post_status', array( $this, 'on_status_change' ), 10, 3 );
		add_action( 'set_object_terms', array( $this, 'on_terms_change' ), 10, 4 );
	}

	/**
	 * Handle post save.
	 *
	 * @param int     $post_id The post ID.
	 * @param WP_Post $post    The post object.
	 * @return void
	 */
	public function on_save_post( $post_id, $post ) {
		// Skip autosaves.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		// Skip revisions.
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		// Skip auto-drafts.
		if ( 'auto-draft' === $post->post_status ) {
			return;
		}

		// Only index published posts.
		if ( 'publish' !== $post->post_status ) {
			return;
		}

		// Index the post (will check if type is enabled and hash has changed).
		$this->embeddings->index_post( $post_id );
	}

	/**
	 * Handle post deletion.
	 *
	 * @param int $post_id The post ID.
	 * @return void
	 */
	public function on_delete_post( $post_id ) {
		$this->embeddings->delete_embedding( $post_id );
	}

	/**
	 * Handle post trash.
	 *
	 * @param int $post_id The post ID.
	 * @return void
	 */
	public function on_trash_post( $post_id ) {
		$this->embeddings->delete_embedding( $post_id );
	}

	/**
	 * Handle post status transitions.
	 *
	 * Remove embedding when post is unpublished.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Old post status.
	 * @param WP_Post $post       Post object.
	 * @return void
	 */
	public function on_status_change( $new_status, $old_status, $post ) {
		// If moving away from published, delete embedding.
		if ( 'publish' === $old_status && 'publish' !== $new_status ) {
			$this->embeddings->delete_embedding( $post->ID );
		}

		// If becoming published, index it.
		if ( 'publish' === $new_status && 'publish' !== $old_status ) {
			$this->embeddings->index_post( $post->ID );
		}
	}

	/**
	 * Re-index a published post when its terms change, since term names are embedded.
	 *
	 * The content hash includes the terms, so this only calls the API when they really changed.
	 *
	 * @param int    $object_id Object ID.
	 * @param array  $terms     Terms (unused).
	 * @param array  $tt_ids    Term taxonomy IDs (unused).
	 * @param string $taxonomy  Taxonomy slug.
	 * @return void
	 */
	public function on_terms_change( $object_id, $terms, $tt_ids, $taxonomy ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed
		$post = get_post( $object_id );
		if ( ! $post || 'publish' !== $post->post_status || wp_is_post_revision( $post ) ) {
			return;
		}
		$tax = get_taxonomy( $taxonomy );
		if ( ! $tax || ! $tax->public ) {
			return;
		}
		$this->embeddings->index_post( $post->ID );
	}
}
