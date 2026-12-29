<?php
/**
 * Supporters-only content: whole posts, the gate block and [kreosus_gate], and every path that could leak them.
 *
 * @package Kreosus
 */

defined( 'ABSPATH' ) || exit;

/**
 * Gated content has an audience in the Kreosus post model (Kreosus_Audience):
 * public, active supporters, all supporters, or a custom schedule of up to four
 * stages counted from the publish date. People who can edit the post always see
 * it. A signed-out reader sees it only while the audience is public by now.
 * Anyone else sees the teaser and a Support / Sign in box unless Kreosus says
 * yes (Kreosus_Access); an unreachable Kreosus counts as "no".
 *
 * Leak paths of a gated post and where each is closed:
 * - single view and any the_content call: filter_content()
 * - excerpts (auto and manual): filter_excerpt() on get_the_excerpt
 * - REST wp/v2 content, excerpt and text meta (footnotes): filter_rest() on rest_prepare_{post_type}
 * - footnotes without an anchor the reader can see, and gated parts inside a footnote's
 *   text: filter_rest() (meta.footnotes) and hide_footnotes() on pre_render_block (the
 *   footnotes block)
 * - REST wp/v2/blocks raw content of a synced pattern holding a gated part: filter_rest()
 * - RSS/Atom items: filter_feed() on the_content_feed and the_excerpt_rss
 * - search matching on hidden text: filter_search() on posts_search
 * - comments: filter_comment_query() (pre_get_comments), filter_comment_feed()
 *   (comment_feed_where), comments_open / pings_open / get_comments_number, and
 *   every REST comment answer: filter_rest_comment() (rest_prepare_comment)
 * - oEmbed of the post (wp-embed card): filter_excerpt() and the_excerpt_embed
 * - gate block: filter_block() on render_block; [kreosus_gate]: gate_shortcode()
 */
final class Kreosus_Gate {

	const BLOCK = 'kreosus/gate';

	/**
	 * Gated post ids => stored gate, per request.
	 *
	 * @var array<int, string>|null
	 */
	private static $gated = null;

	/**
	 * While the footnotes block renders: the post and its footnotes without the hidden ones.
	 *
	 * @var array{post: int, json: string}|null
	 */
	private static $notes = null;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_shortcode( 'kreosus_gate', array( __CLASS__, 'gate_shortcode' ) );
		add_filter( 'render_block', array( __CLASS__, 'filter_block' ), 10, 2 );

		add_filter( 'the_content', array( __CLASS__, 'filter_content' ), 0 );
		add_filter( 'get_the_excerpt', array( __CLASS__, 'filter_excerpt' ), 999, 2 );
		add_filter( 'the_excerpt_embed', array( __CLASS__, 'filter_embed_excerpt' ), 999 );
		add_filter( 'the_content_feed', array( __CLASS__, 'filter_feed' ), 999 );
		add_filter( 'the_excerpt_rss', array( __CLASS__, 'filter_feed' ), 999 );
		add_action( 'rest_api_init', array( __CLASS__, 'hook_rest' ) );
		add_filter( 'rest_prepare_comment', array( __CLASS__, 'filter_rest_comment' ), 999, 2 );
		add_filter( 'pre_render_block', array( __CLASS__, 'hide_footnotes' ), 10, 2 );
		add_filter( 'render_block_core/footnotes', array( __CLASS__, 'end_footnotes' ), 10, 1 );
		add_filter( 'posts_search', array( __CLASS__, 'filter_search' ), 999 );
		add_action( 'pre_get_comments', array( __CLASS__, 'filter_comment_query' ) );
		add_filter( 'comment_feed_where', array( __CLASS__, 'filter_comment_feed' ), 999 );
		add_filter( 'comments_open', array( __CLASS__, 'filter_open' ), 999, 2 );
		add_filter( 'pings_open', array( __CLASS__, 'filter_open' ), 999, 2 );
		add_filter( 'get_comments_number', array( __CLASS__, 'filter_comments_number' ), 999, 2 );
		add_filter( 'post_class', array( __CLASS__, 'post_class' ), 10, 3 );

		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'save_post', array( __CLASS__, 'save_post' ), 10, 2 );
		add_action( 'updated_post_meta', array( __CLASS__, 'flush' ) );
		add_action( 'added_post_meta', array( __CLASS__, 'flush' ) );
		add_action( 'deleted_post_meta', array( __CLASS__, 'flush' ) );
	}

	/**
	 * Registers the gate block and the protected post meta.
	 */
	public static function register() {
		register_block_type(
			self::BLOCK,
			array(
				'api_version'   => 3,
				'editor_script' => 'kreosus-blocks',
				'attributes'    => array(
					'visibility' => array(
						'type'    => 'string',
						'default' => '',
					),
					'schedule'   => array(
						'type'    => 'array',
						'default' => array(),
					),
					// Plugin 0.1: 'any' or a tier id. Read when visibility is empty.
					'tier'       => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
		foreach ( array( Kreosus_Options::POST_GATE, Kreosus_Options::POST_TEASER, Kreosus_Options::POST_HAS_GATED ) as $key ) {
			register_post_meta(
				'',
				$key,
				array(
					'type'          => 'string',
					'single'        => true,
					'show_in_rest'  => false,
					'auth_callback' => static function ( $allowed, $meta_key, $post_id ) {
						return current_user_can( 'edit_post', $post_id );
					},
				)
			);
		}
	}

	/**
	 * Whether a user may see content with an audience.
	 *
	 * @param mixed    $audience An audience, or a stored gate (Kreosus_Audience::from()).
	 * @param int|null $post_id  The post holding the content; its editors always may, and schedules count from its publish date.
	 * @param int|null $user_id  The user; the current user when null.
	 * @param bool     $ask      Ask Kreosus when no answer is cached. Lists over many posts pass false and treat "unknown" as no.
	 * @return bool
	 */
	public static function can_view( $audience, $post_id = null, $user_id = null, $ask = true ) {
		$audience = Kreosus_Audience::from( $audience );
		if ( 'public' === $audience['visibility'] ) {
			return true;
		}
		$user_id = null === $user_id ? get_current_user_id() : (int) $user_id;
		if ( $user_id > 0 && ( $post_id ? user_can( $user_id, 'edit_post', $post_id ) : user_can( $user_id, 'edit_posts' ) ) ) {
			return true;
		}
		if ( 'invalid' !== $audience['visibility'] && Kreosus_Audience::public_now( $audience, Kreosus_Access::published( $post_id ) ) ) {
			return true;
		}
		$allowed = false;
		if ( $user_id > 0 ) {
			$answer  = $ask ? Kreosus_Access::check( $audience, $user_id, $post_id ) : Kreosus_Access::peek( $audience, $user_id, $post_id );
			$allowed = null !== $answer && 'allowed' === $answer['state'];
		}
		/**
		 * Filters whether a user may see supporters-only content.
		 *
		 * @param bool     $allowed  The plugin's answer.
		 * @param array    $audience The audience: visibility and schedule.
		 * @param int|null $post_id  The post.
		 * @param int      $user_id  The user, 0 when signed out.
		 */
		return (bool) apply_filters( 'kreosus_user_can_view', $allowed, $audience, $post_id, $user_id );
	}

	/**
	 * The audience of a whole post.
	 *
	 * @param int|WP_Post|null $post The post.
	 * @return array{visibility: string, schedule: array}
	 */
	public static function post_audience( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return Kreosus_Audience::from( '' );
		}
		return Kreosus_Audience::from( get_post_meta( $post->ID, Kreosus_Options::POST_GATE, true ) );
	}

	/**
	 * Whether a post has a gate at all, open by now or not.
	 *
	 * @param int|WP_Post|null $post The post.
	 * @return bool
	 */
	public static function is_gated( $post ) {
		return 'public' !== self::post_audience( $post )['visibility'];
	}

	/**
	 * Whether the current user is kept out of a whole post.
	 *
	 * @param int|WP_Post|null $post The post.
	 * @return bool
	 */
	public static function is_locked( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return false;
		}
		$audience = self::post_audience( $post );
		return 'public' !== $audience['visibility'] && ! self::can_view( $audience, $post->ID );
	}

	/**
	 * Filter the_content: the teaser and the box for a locked post.
	 *
	 * @param string $content The content.
	 * @return string
	 */
	public static function filter_content( $content ) {
		$post = get_post();
		if ( ! $post || ! self::is_locked( $post ) ) {
			return $content;
		}
		$teaser = self::teaser( $post );
		return ( '' === $teaser ? '' : wpautop( esc_html( $teaser ) ) ) . self::box( self::post_audience( $post ), $post->ID );
	}

	/**
	 * Filter get_the_excerpt: a locked post's excerpt is its teaser.
	 *
	 * @param string           $excerpt The excerpt.
	 * @param WP_Post|int|null $post    The post.
	 * @return string
	 */
	public static function filter_excerpt( $excerpt, $post = null ) {
		$post = get_post( $post );
		if ( ! $post || ! self::is_locked( $post ) ) {
			return $excerpt;
		}
		return esc_html( self::teaser_or_notice( $post ) );
	}

	/**
	 * Filter the_excerpt_embed: the excerpt in the post's own oEmbed card.
	 *
	 * @param string $excerpt The excerpt HTML.
	 * @return string
	 */
	public static function filter_embed_excerpt( $excerpt ) {
		$post = get_post();
		if ( ! $post || ! self::is_locked( $post ) ) {
			return $excerpt;
		}
		return wpautop( esc_html( self::teaser_or_notice( $post ) ) );
	}

	/**
	 * Filter the_content_feed and the_excerpt_rss: feed readers get the teaser.
	 *
	 * @param string $content The item content.
	 * @return string
	 */
	public static function filter_feed( $content ) {
		$post = get_post();
		if ( ! $post || ! self::is_locked( $post ) ) {
			return $content;
		}
		return esc_html( self::teaser_or_notice( $post ) );
	}

	/**
	 * Adds rest_prepare_{post_type} for every REST post type.
	 */
	public static function hook_rest() {
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $type ) {
			add_filter( 'rest_prepare_' . $type, array( __CLASS__, 'filter_rest' ), 999, 2 );
		}
	}

	/**
	 * REST: a locked post answers with the teaser and the box, never the content or
	 * the meta that carries its text. A synced pattern (wp_block) answers with its raw
	 * content in every context: people who cannot edit it get it without the gated
	 * parts they may not see.
	 *
	 * @param WP_REST_Response $response The response.
	 * @param WP_Post          $post     The post.
	 * @return WP_REST_Response
	 */
	public static function filter_rest( $response, $post ) {
		if ( ! $response instanceof WP_REST_Response || ! $post instanceof WP_Post ) {
			return $response;
		}
		if ( 'wp_block' === $post->post_type && ! current_user_can( 'edit_post', $post->ID ) ) {
			$data = $response->get_data();
			if ( isset( $data['content']['raw'] ) && is_string( $data['content']['raw'] ) ) {
				$data['content']['raw'] = self::redact_gated_parts( $data['content']['raw'], $post->ID );
				$response->set_data( $data );
			}
		}
		if ( ! self::is_locked( $post ) ) {
			$data = $response->get_data();
			if ( isset( $data['meta']['footnotes'] ) && is_string( $data['meta']['footnotes'] ) && '' !== $data['meta']['footnotes'] ) {
				$data['meta']['footnotes'] = self::filter_footnotes( $data['meta']['footnotes'], $post );
				$response->set_data( $data );
			}
			return $response;
		}
		$data   = $response->get_data();
		$teaser = self::teaser( $post );
		if ( isset( $data['content'] ) && is_array( $data['content'] ) ) {
			$data['content']['rendered'] = ( '' === $teaser ? '' : wpautop( esc_html( $teaser ) ) ) . self::box( self::post_audience( $post ), $post->ID );
			unset( $data['content']['raw'], $data['content']['block_version'] );
		}
		if ( isset( $data['excerpt'] ) && is_array( $data['excerpt'] ) ) {
			$data['excerpt']['rendered'] = wpautop( esc_html( self::teaser_or_notice( $post ) ) );
			unset( $data['excerpt']['raw'] );
		}
		if ( isset( $data['meta'] ) && is_array( $data['meta'] ) ) {
			/**
			 * Filters the registered post meta keys that carry the text of a post, emptied in
			 * the REST answer of a locked post.
			 *
			 * @param string[] $keys The meta keys; core footnotes by default.
			 * @param WP_Post  $post The post.
			 */
			foreach ( (array) apply_filters( 'kreosus_locked_rest_meta_keys', array( 'footnotes' ), $post ) as $key ) {
				if ( array_key_exists( $key, $data['meta'] ) ) {
					$data['meta'][ $key ] = is_string( $data['meta'][ $key ] ) ? '' : null;
				}
			}
		}
		$data['kreosus_locked'] = true;
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Filter rest_prepare_comment: wp/v2/comments/<id> loads its comment with
	 * get_comment(), outside pre_get_comments. Checking the comment core loaded, not
	 * the route, holds for every spelling of the route and of its id parameter.
	 *
	 * @param WP_REST_Response|WP_Error|mixed $response The answer.
	 * @param WP_Comment|mixed                $comment  The comment.
	 * @return WP_REST_Response|WP_Error|mixed
	 */
	public static function filter_rest_comment( $response, $comment ) {
		if ( ! $comment instanceof WP_Comment || current_user_can( 'moderate_comments' ) || ! self::is_locked( (int) $comment->comment_post_ID ) ) {
			return $response;
		}
		return new WP_Error( 'rest_cannot_read', __( 'This content is for supporters.', 'kreosus' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Filter pre_render_block: the footnotes block lists the footnotes of the whole
	 * post, so while it renders, its post meta reads as filter_footnotes() leaves it.
	 * end_footnotes() stops it.
	 *
	 * @param string|null $pre   The short-circuit output.
	 * @param array       $block The parsed block.
	 * @return string|null
	 */
	public static function hide_footnotes( $pre, $block ) {
		if ( null !== $pre || ! isset( $block['blockName'] ) || 'core/footnotes' !== $block['blockName'] ) {
			return $pre;
		}
		$post = get_post();
		if ( ! $post ) {
			return $pre;
		}
		$stored = (string) get_post_meta( $post->ID, 'footnotes', true );
		$json   = '' === $stored ? '' : self::filter_footnotes( $stored, $post );
		if ( $json !== $stored ) {
			self::$notes = array(
				'post' => (int) $post->ID,
				'json' => $json,
			);
			add_filter( 'get_post_metadata', array( __CLASS__, 'filter_footnotes_meta' ), 999, 4 );
		}
		return $pre;
	}

	/**
	 * Filter render_block_core/footnotes: the footnotes block is done, its post meta reads as stored again.
	 *
	 * @param string $html The rendered block.
	 * @return string
	 */
	public static function end_footnotes( $html ) {
		self::$notes = null;
		remove_filter( 'get_post_metadata', array( __CLASS__, 'filter_footnotes_meta' ), 999 );
		return $html;
	}

	/**
	 * Filter get_post_metadata, only while the footnotes block renders (hide_footnotes()).
	 *
	 * @param mixed  $value     The short-circuit value.
	 * @param int    $object_id The post.
	 * @param string $meta_key  The key.
	 * @param bool   $single    Whether one value is asked for.
	 * @return mixed
	 */
	public static function filter_footnotes_meta( $value, $object_id, $meta_key, $single ) {
		if ( null === self::$notes || 'footnotes' !== $meta_key || (int) $object_id !== self::$notes['post'] ) {
			return $value;
		}
		return $single ? self::$notes['json'] : array( self::$notes['json'] );
	}

	/**
	 * Footnote ids the current user can see an anchor of, or null when nothing of the
	 * post is hidden from them (no gated part, or they may see every one).
	 *
	 * An anchor is any tag with a data-fn attribute, parsed as a browser would
	 * (WP_HTML_Tag_Processor): quotes, spaces around "=", case and attribute order do
	 * not matter. Core's footnotes block lists every stored footnote whether or not an
	 * anchor points at it, so the gate keeps only the footnotes with an anchor in the
	 * redacted content: markup it cannot read hides a footnote, never shows one.
	 *
	 * @param WP_Post $post The post.
	 * @return array<string, true>|null
	 */
	private static function visible_footnote_ids( WP_Post $post ) {
		$content = (string) $post->post_content;
		if ( ! has_block( self::BLOCK, $content ) && false === strpos( $content, '[kreosus_gate' ) ) {
			return null;
		}
		if ( current_user_can( 'edit_post', $post->ID ) ) {
			return null;
		}
		$visible = self::redact_gated_parts( $content, $post->ID );
		if ( $visible === $content ) {
			return null;
		}
		$ids = array();
		if ( false === stripos( $visible, 'data-fn' ) ) {
			return $ids;
		}
		$tags = new WP_HTML_Tag_Processor( $visible );
		while ( $tags->next_tag() ) {
			$id = $tags->get_attribute( 'data-fn' );
			if ( is_string( $id ) && '' !== $id ) {
				$ids[ $id ] = true;
			}
		}
		return $ids;
	}

	/**
	 * Footnotes JSON (core's footnotes meta) as the current user may read it: only
	 * the footnotes with an anchor in sight (visible_footnote_ids()), and in each
	 * the gated parts the user may not see redacted as in the post content. Returns
	 * the stored JSON unchanged when nothing is left out.
	 *
	 * @param string  $json The footnotes meta.
	 * @param WP_Post $post The post holding it.
	 * @return string
	 */
	private static function filter_footnotes( $json, WP_Post $post ) {
		$visible = self::visible_footnote_ids( $post );
		$notes   = json_decode( $json, true );
		if ( ! is_array( $notes ) ) {
			// Core renders nothing from unreadable footnotes; REST would show the raw text.
			return null === $visible && false === strpos( $json, 'kreosus' ) ? $json : '';
		}
		$kept    = array();
		$changed = false;
		foreach ( $notes as $note ) {
			if ( null !== $visible && ( ! is_array( $note ) || ! isset( $note['id'] ) || ! is_scalar( $note['id'] ) || ! isset( $visible[ (string) $note['id'] ] ) ) ) {
				$changed = true;
				continue;
			}
			if ( is_array( $note ) && isset( $note['content'] ) && is_string( $note['content'] ) ) {
				$redacted = self::redact_gated_parts( $note['content'], $post->ID );
				if ( $redacted !== $note['content'] ) {
					$note['content'] = $redacted;
					$changed         = true;
				}
			}
			$kept[] = $note;
		}
		return $changed ? (string) wp_json_encode( $kept ) : $json;
	}

	/**
	 * Filter posts_search: the body of a gated post (or of a post with a gated part) does
	 * not match a search, so a search cannot probe hidden words. Titles and manual
	 * excerpts still match: they are public.
	 *
	 * @param string $search The search SQL.
	 * @return string
	 */
	public static function filter_search( $search ) {
		global $wpdb;
		if ( '' === $search || current_user_can( 'edit_others_posts' ) ) {
			return $search;
		}
		$hidden = "SELECT kreosus_pm.post_id FROM {$wpdb->postmeta} kreosus_pm WHERE kreosus_pm.meta_key IN ('" . Kreosus_Options::POST_GATE . "', '" . Kreosus_Options::POST_HAS_GATED . "') AND kreosus_pm.meta_value <> ''";
		$column = preg_quote( $wpdb->posts . '.post_content', '/' );
		return (string) preg_replace_callback(
			'/\(' . $column . ' (NOT LIKE|LIKE) (\'(?:[^\'\\\\]|\\\\.)*\')\)/',
			static function ( $found ) use ( $wpdb, $hidden ) {
				if ( 'LIKE' === $found[1] ) {
					return "({$wpdb->posts}.post_content LIKE {$found[2]} AND {$wpdb->posts}.ID NOT IN ({$hidden}))";
				}
				return "({$wpdb->posts}.post_content NOT LIKE {$found[2]} OR {$wpdb->posts}.ID IN ({$hidden}))";
			},
			$search
		);
	}

	/**
	 * Filter pre_get_comments: comments of posts the user cannot see are left out of every
	 * comment query (comment lists, widgets, REST wp/v2/comments). A query for one
	 * post asks Kreosus about that post. A query over many posts asks nothing and
	 * leaves out every gated post without a cached yes.
	 *
	 * @param WP_Comment_Query $query The query.
	 */
	public static function filter_comment_query( $query ) {
		if ( current_user_can( 'moderate_comments' ) ) {
			return;
		}
		$target = isset( $query->query_vars['post_id'] ) ? (int) $query->query_vars['post_id'] : 0;
		$hidden = $target > 0 ? ( self::is_gated( $target ) && self::is_locked( $target ) ? array( $target ) : array() ) : self::locked_post_ids();
		if ( array() === $hidden ) {
			return;
		}
		$not_in = isset( $query->query_vars['post__not_in'] ) ? (array) $query->query_vars['post__not_in'] : array();
		// Only the locked gated posts are left out, a short list; WP_Comment_Query has no cheaper filter for this.
		// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
		$query->query_vars['post__not_in'] = array_values( array_unique( array_merge( array_map( 'intval', $not_in ), $hidden ) ) );
	}

	/**
	 * Filter comment_feed_where: comment feeds use their own SQL, not WP_Comment_Query.
	 *
	 * @param string $where The WHERE clause.
	 * @return string
	 */
	public static function filter_comment_feed( $where ) {
		global $wpdb;
		if ( current_user_can( 'moderate_comments' ) ) {
			return $where;
		}
		$hidden = self::locked_post_ids();
		if ( array() === $hidden ) {
			return $where;
		}
		return $where . " AND {$wpdb->comments}.comment_post_ID NOT IN (" . implode( ',', array_map( 'intval', $hidden ) ) . ')';
	}

	/**
	 * Filter comments_open / pings_open: closed for people kept out of the post.
	 *
	 * @param bool $open    Whether open.
	 * @param int  $post_id The post.
	 * @return bool
	 */
	public static function filter_open( $open, $post_id ) {
		return $open && ! self::is_locked( $post_id );
	}

	/**
	 * Filter get_comments_number: 0 for people kept out of the post.
	 *
	 * @param int|string $count   The count.
	 * @param int        $post_id The post.
	 * @return int|string
	 */
	public static function filter_comments_number( $count, $post_id ) {
		return self::is_locked( $post_id ) ? 0 : $count;
	}

	/**
	 * Filter post_class: kreosus-gated on gated posts.
	 *
	 * @param string[] $classes The classes.
	 * @param string[] $css     Added classes.
	 * @param int      $post_id The post.
	 * @return string[]
	 */
	public static function post_class( $classes, $css, $post_id ) {
		if ( self::is_gated( $post_id ) ) {
			$classes[] = 'kreosus-gated';
		}
		return $classes;
	}

	/**
	 * Filter render_block: the gate block's inner blocks only for those allowed.
	 *
	 * @param string $html  The rendered block.
	 * @param array  $block The parsed block.
	 * @return string
	 */
	public static function filter_block( $html, $block ) {
		if ( ! isset( $block['blockName'] ) || self::BLOCK !== $block['blockName'] ) {
			return $html;
		}
		$audience = self::block_audience( isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array() );
		$post_id  = get_the_ID();
		return self::can_view( $audience, $post_id ? $post_id : null ) ? $html : self::box( $audience, $post_id ? $post_id : null );
	}

	/**
	 * The audience of a gate block: visibility and schedule, else the 0.1 tier
	 * attribute ('any' or a tier id), else active supporters.
	 *
	 * @param array $attrs The block attributes.
	 * @return array{visibility: string, schedule: array}
	 */
	public static function block_audience( array $attrs ) {
		if ( ! empty( $attrs['visibility'] ) ) {
			return Kreosus_Audience::from(
				array(
					'visibility' => $attrs['visibility'],
					'schedule'   => isset( $attrs['schedule'] ) ? $attrs['schedule'] : array(),
				)
			);
		}
		$tier = isset( $attrs['tier'] ) ? trim( (string) $attrs['tier'] ) : '';
		return Kreosus_Audience::from( '' === $tier ? 'any' : $tier );
	}

	/**
	 * [kreosus_gate visibility="active_supporters|all_supporters" tier="tier id|tier title"]supporters only[/kreosus_gate]
	 *
	 * Without attributes the content is for active supporters. tier means that tier
	 * or a higher one. An unknown tier title keeps the content closed.
	 *
	 * @param array|string $atts    Attributes.
	 * @param string|null  $content The enclosed content.
	 * @return string
	 */
	public static function gate_shortcode( $atts, $content = null ) {
		$atts     = shortcode_atts(
			array(
				'tier'       => '',
				'visibility' => '',
			),
			$atts,
			'kreosus_gate'
		);
		$audience = self::shortcode_audience( $atts );
		$post_id  = get_the_ID();
		if ( ! self::can_view( $audience, $post_id ? $post_id : null ) ) {
			return self::box( $audience, $post_id ? $post_id : null );
		}
		return wp_kses( do_shortcode( (string) $content ), self::allowed_html() );
	}

	/**
	 * The HTML a [kreosus_gate] may return: what a post may hold, and the frames of embeds.
	 *
	 * @return array
	 */
	private static function allowed_html() {
		$html           = wp_kses_allowed_html( 'post' );
		$html['iframe'] = array(
			'src'             => true,
			'title'           => true,
			'width'           => true,
			'height'          => true,
			'frameborder'     => true,
			'allow'           => true,
			'allowfullscreen' => true,
			'loading'         => true,
			'referrerpolicy'  => true,
			'sandbox'         => true,
			'class'           => true,
			'style'           => true,
		);
		return $html;
	}

	/**
	 * The audience of [kreosus_gate] attributes.
	 *
	 * @param array $atts The attributes (tier, visibility).
	 * @return array{visibility: string, schedule: array}
	 */
	private static function shortcode_audience( array $atts ) {
		$tier       = isset( $atts['tier'] ) ? trim( (string) $atts['tier'] ) : '';
		$visibility = isset( $atts['visibility'] ) ? trim( (string) $atts['visibility'] ) : '';
		if ( in_array( $visibility, array( 'active_supporters', 'all_supporters' ), true ) && '' === $tier ) {
			return Kreosus_Audience::from( $visibility );
		}
		if ( '' === $tier || 'any' === strtolower( $tier ) ) {
			return Kreosus_Audience::from( 'any' );
		}
		if ( ctype_digit( $tier ) ) {
			return Kreosus_Audience::from( $tier );
		}
		$found = Kreosus_Membership::find_tier( $tier );
		return null === $found ? Kreosus_Audience::invalid() : Kreosus_Audience::from( (string) $found['id'] );
	}

	/**
	 * Raw block content without the gated parts the current user may not see: gate
	 * blocks keep their attributes and lose their inner blocks, [kreosus_gate] keeps
	 * its attributes and loses its text.
	 *
	 * @param string $content The raw content.
	 * @param int    $post_id The post holding it.
	 * @return string
	 */
	private static function redact_gated_parts( $content, $post_id ) {
		if ( has_block( self::BLOCK, $content ) ) {
			$content = serialize_blocks( self::redact_blocks( parse_blocks( $content ), $post_id ) );
		}
		if ( false === strpos( $content, '[kreosus_gate' ) ) {
			return $content;
		}
		return (string) preg_replace_callback(
			'/' . get_shortcode_regex( array( 'kreosus_gate' ) ) . '/',
			static function ( $found ) use ( $post_id ) {
				if ( '[' === $found[1] && ']' === $found[6] ) {
					return $found[0];
				}
				$atts = shortcode_parse_atts( $found[3] );
				return self::can_view( self::shortcode_audience( is_array( $atts ) ? $atts : array() ), $post_id ) ? $found[0] : '[kreosus_gate' . $found[3] . '][/kreosus_gate]';
			},
			$content
		);
	}

	/**
	 * Parsed blocks with the inner blocks of every gate block the current user may not see removed.
	 *
	 * @param array[] $blocks  Parsed blocks.
	 * @param int     $post_id The post holding them.
	 * @return array[]
	 */
	private static function redact_blocks( array $blocks, $post_id ) {
		foreach ( $blocks as $i => $block ) {
			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			if ( self::BLOCK === $block['blockName'] && ! self::can_view( self::block_audience( $attrs ), $post_id ) ) {
				$blocks[ $i ]['innerBlocks']  = array();
				$blocks[ $i ]['innerHTML']    = '';
				$blocks[ $i ]['innerContent'] = array();
			} elseif ( ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $i ]['innerBlocks'] = self::redact_blocks( $block['innerBlocks'], $post_id );
			}
		}
		return $blocks;
	}

	/**
	 * The box shown instead of hidden content: why, when it opens, and the Support and Sign in links.
	 *
	 * @param array    $audience An audience.
	 * @param int|null $post_id  The post, for the return address and the schedule.
	 * @return string
	 */
	public static function box( $audience, $post_id = null ) {
		wp_enqueue_style( 'kreosus' );
		$audience  = Kreosus_Audience::from( $audience );
		$user_id   = get_current_user_id();
		$answer    = $user_id > 0 ? Kreosus_Access::check( $audience, $user_id, $post_id ) : array(
			'state'      => 'signed_out',
			'unlocks_at' => null,
		);
		$published = Kreosus_Access::published( $post_id );
		$opens     = null;

		if ( 'error' === $answer['state'] ) {
			$message = __( 'We could not check your Kreosus support right now. Try again in a minute.', 'kreosus' );
		} elseif ( 'expired' === $answer['state'] ) {
			$message = __( 'Sign in with Kreosus again to see this content.', 'kreosus' );
		} elseif ( 'denied' === $answer['state'] || 'allowed' === $answer['state'] ) {
			$message = __( 'Your current Kreosus support does not include this content.', 'kreosus' );
			$opens   = null !== $answer['unlocks_at'] ? strtotime( $answer['unlocks_at'] ) : false;
		} else {
			$message = self::audience_message( Kreosus_Audience::current_stage( $audience, $published ) );
		}
		if ( null === $opens || false === $opens ) {
			$opens = Kreosus_Audience::public_at( $audience, $published );
		}
		if ( is_int( $opens ) && $opens > time() ) {
			/* translators: %s: a date. */
			$message .= ' ' . sprintf( __( 'You can read it from %s.', 'kreosus' ), wp_date( (string) get_option( 'date_format' ), $opens ) );
		}

		$links = array();
		$slug  = Kreosus_Options::creator_slug();
		if ( '' !== $slug ) {
			$links[] = '<a class="kreosus-button" href="' . esc_url( Kreosus_Embeds::creator_url( $slug ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Support on Kreosus', 'kreosus' ) . '</a>';
		}
		if ( Kreosus_Auth::available() ) {
			$back = $post_id ? (string) get_permalink( $post_id ) : Kreosus_Auth::current_url();
			if ( $user_id <= 0 ) {
				$links[] = Kreosus_Auth::button_html( Kreosus_Auth::start_url( $back ), __( 'Sign in with Kreosus', 'kreosus' ) );
			} elseif ( 'unlinked' === $answer['state'] ) {
				$links[] = Kreosus_Auth::button_html( Kreosus_Auth::start_url( $back, true ), __( 'Link your Kreosus account', 'kreosus' ) );
			} elseif ( 'expired' === $answer['state'] ) {
				$links[] = Kreosus_Auth::button_html( Kreosus_Auth::start_url( $back, true ), __( 'Sign in with Kreosus', 'kreosus' ) );
			}
		}
		return '<div class="kreosus-gate"><p class="kreosus-gate-message">' . esc_html( $message ) . '</p>'
			. ( array() === $links ? '' : '<p class="kreosus-gate-actions">' . implode( ' ', $links ) . '</p>' ) . '</div>';
	}

	/**
	 * Who the content is for now, for a reader without an answer from Kreosus.
	 *
	 * @param array $stage The stage in force.
	 * @return string
	 */
	private static function audience_message( array $stage ) {
		if ( 'tier' === $stage['audience'] && isset( $stage['tier_id'] ) ) {
			$tier = Kreosus_Membership::find_tier( (string) $stage['tier_id'] );
			if ( null !== $tier ) {
				/* translators: %s: a tier name. */
				return sprintf( __( 'This content is for supporters at the %s tier or higher.', 'kreosus' ), $tier['title'] );
			}
		}
		if ( 'all_supporters' === $stage['audience'] ) {
			return __( 'This content is for current and past supporters.', 'kreosus' );
		}
		return __( 'This content is for supporters.', 'kreosus' );
	}

	/**
	 * The public teaser of a post: the teaser field, else the manual excerpt. Never the content.
	 *
	 * @param WP_Post $post The post.
	 * @return string
	 */
	public static function teaser( $post ) {
		$teaser = trim( (string) get_post_meta( $post->ID, Kreosus_Options::POST_TEASER, true ) );
		if ( '' === $teaser ) {
			$teaser = trim( wp_strip_all_tags( (string) $post->post_excerpt ) );
		}
		return $teaser;
	}

	/**
	 * The teaser, else a one-line notice.
	 *
	 * @param WP_Post $post The post.
	 * @return string
	 */
	private static function teaser_or_notice( $post ) {
		$teaser = self::teaser( $post );
		return '' !== $teaser ? $teaser : __( 'This content is for supporters.', 'kreosus' );
	}

	/**
	 * Ids of the gated posts the current user cannot see, without asking Kreosus:
	 * a post counts as visible only when it is public by now or a cached answer says yes.
	 *
	 * @return int[]
	 */
	private static function locked_post_ids() {
		$locked = array();
		$gated  = self::gated_posts();
		// can_view() reads each post: load them all in one query, not one per post.
		_prime_post_caches( array_keys( $gated ), false, false );
		foreach ( $gated as $post_id => $gate ) {
			if ( ! self::can_view( $gate, $post_id, null, false ) ) {
				$locked[] = $post_id;
			}
		}
		return $locked;
	}

	/**
	 * Every gated post and its stored gate.
	 *
	 * @return array<int, string>
	 */
	private static function gated_posts() {
		global $wpdb;
		if ( null === self::$gated ) {
			self::$gated = array();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cached per request; flushed when gate meta changes.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> ''", Kreosus_Options::POST_GATE ) );
			foreach ( $rows as $row ) {
				self::$gated[ (int) $row->post_id ] = (string) $row->meta_value;
			}
		}
		return self::$gated;
	}

	/**
	 * Drops the per-request list of gated posts.
	 */
	public static function flush() {
		self::$gated = null;
	}

	/**
	 * The "Kreosus supporters" box on the post editor.
	 *
	 * @param string $post_type The post type.
	 */
	public static function add_meta_box( $post_type ) {
		$type = get_post_type_object( $post_type );
		if ( ! $type || ! $type->public || 'attachment' === $post_type ) {
			return;
		}
		add_meta_box( 'kreosus-gate', __( 'Kreosus supporters', 'kreosus' ), array( __CLASS__, 'render_meta_box' ), $post_type, 'side' );
	}

	/**
	 * Renders the meta box: who can read, the custom schedule, the teaser and,
	 * while post sharing is on, the Kreosus sharing state.
	 *
	 * @param WP_Post $post The post.
	 */
	public static function render_meta_box( $post ) {
		$audience = self::post_audience( $post );
		$teaser   = (string) get_post_meta( $post->ID, Kreosus_Options::POST_TEASER, true );
		$tiers    = Kreosus_Membership::tiers();
		$stages   = 'custom' === $audience['visibility'] ? $audience['schedule'] : array();
		$error    = get_transient( self::error_key( $post->ID ) );
		delete_transient( self::error_key( $post->ID ) );
		$options       = array(
			'public'            => __( 'Everyone', 'kreosus' ),
			'active_supporters' => __( 'Active supporters', 'kreosus' ),
			'all_supporters'    => __( 'All supporters, past ones included', 'kreosus' ),
			'custom'            => __( 'A schedule', 'kreosus' ),
		);
		$stage_options = array(
			''                  => __( 'Not used', 'kreosus' ),
			'tier'              => __( 'A tier or higher', 'kreosus' ),
			'active_supporters' => __( 'Active supporters', 'kreosus' ),
			'all_supporters'    => __( 'All supporters', 'kreosus' ),
			'public'            => __( 'Everyone', 'kreosus' ),
		);
		wp_nonce_field( 'kreosus_gate_' . $post->ID, 'kreosus_gate_nonce' );
		?>
		<?php if ( is_string( $error ) && '' !== $error ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $error ); ?></p></div>
		<?php endif; ?>
		<?php if ( 'invalid' === $audience['visibility'] ) : ?>
			<div class="notice notice-warning inline"><p><?php echo esc_html( Kreosus_Audience::label( $audience ) ); ?></p></div>
		<?php endif; ?>
		<p>
			<label for="kreosus-gate-visibility"><?php esc_html_e( 'Who can read this post', 'kreosus' ); ?></label>
			<select id="kreosus-gate-visibility" name="kreosus_visibility" class="widefat" style="box-sizing:border-box;max-width:100%" onchange="document.getElementById('kreosus-gate-schedule').hidden=this.value!=='custom'">
				<?php foreach ( $options as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $audience['visibility'], $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<fieldset id="kreosus-gate-schedule"<?php echo 'custom' === $audience['visibility'] ? '' : ' hidden'; ?>>
			<legend><?php esc_html_e( 'Schedule', 'kreosus' ); ?></legend>
			<p class="description"><?php esc_html_e( 'Each stage lasts its days, counted from the publish date. The last stage has no end. Each stage opens the post to more people than the one before.', 'kreosus' ); ?></p>
			<?php for ( $i = 0; $i < Kreosus_Audience::MAX_STAGES; $i++ ) : ?>
				<?php $stage = isset( $stages[ $i ] ) ? $stages[ $i ] : array( 'audience' => '' ); ?>
				<p class="kreosus-gate-stage">
					<?php /* translators: %d: the stage number, from 1. */ ?>
					<strong><?php echo esc_html( sprintf( __( 'Stage %d', 'kreosus' ), $i + 1 ) ); ?></strong><br>
					<label class="screen-reader-text" for="kreosus-stage-<?php echo (int) $i; ?>-audience"><?php esc_html_e( 'Who can read', 'kreosus' ); ?></label>
					<select id="kreosus-stage-<?php echo (int) $i; ?>-audience" name="kreosus_stage[<?php echo (int) $i; ?>][audience]" style="box-sizing:border-box;max-width:100%">
						<?php foreach ( $stage_options as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $stage['audience'], $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<label class="screen-reader-text" for="kreosus-stage-<?php echo (int) $i; ?>-tier"><?php esc_html_e( 'Tier', 'kreosus' ); ?></label>
					<select id="kreosus-stage-<?php echo (int) $i; ?>-tier" name="kreosus_stage[<?php echo (int) $i; ?>][tier_id]" style="box-sizing:border-box;max-width:100%">
						<option value=""><?php esc_html_e( 'Tier', 'kreosus' ); ?></option>
						<?php foreach ( $tiers as $tier ) : ?>
							<option value="<?php echo esc_attr( (string) $tier['id'] ); ?>" <?php selected( isset( $stage['tier_id'] ) ? (string) $stage['tier_id'] : '', (string) $tier['id'] ); ?>><?php echo esc_html( Kreosus_Embeds::tier_label( $tier ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<label for="kreosus-stage-<?php echo (int) $i; ?>-days">
						<input type="number" id="kreosus-stage-<?php echo (int) $i; ?>-days" name="kreosus_stage[<?php echo (int) $i; ?>][days]" min="1" max="<?php echo (int) Kreosus_Audience::MAX_DAYS; ?>" style="width:5em" value="<?php echo isset( $stage['days'] ) ? (int) $stage['days'] : ''; ?>">
						<?php esc_html_e( 'days', 'kreosus' ); ?>
					</label>
				</p>
			<?php endfor; ?>
		</fieldset>
		<p>
			<label for="kreosus-gate-teaser"><?php esc_html_e( 'Teaser for everyone else', 'kreosus' ); ?></label>
			<textarea id="kreosus-gate-teaser" name="kreosus_teaser" class="widefat" rows="4"><?php echo esc_textarea( $teaser ); ?></textarea>
		</p>
		<p class="description"><?php esc_html_e( 'Without a teaser, the manual excerpt is shown. Titles, teasers and manual excerpts stay public.', 'kreosus' ); ?></p>
		<?php
		Kreosus_Sync::render_meta_box_part( $post );
	}

	/**
	 * The audience the meta box sent, or a WP_Error.
	 *
	 * @param array $input The unslashed POST fields.
	 * @return array|WP_Error
	 */
	public static function audience_from_form( array $input ) {
		$visibility = isset( $input['kreosus_visibility'] ) ? sanitize_key( (string) $input['kreosus_visibility'] ) : 'public';
		$schedule   = array();
		if ( 'custom' === $visibility && isset( $input['kreosus_stage'] ) && is_array( $input['kreosus_stage'] ) ) {
			foreach ( $input['kreosus_stage'] as $row ) {
				if ( ! is_array( $row ) || empty( $row['audience'] ) ) {
					continue;
				}
				$stage = array( 'audience' => sanitize_key( (string) $row['audience'] ) );
				if ( 'tier' === $stage['audience'] ) {
					$stage['tier_id'] = isset( $row['tier_id'] ) ? sanitize_text_field( (string) $row['tier_id'] ) : '';
				}
				if ( isset( $row['days'] ) && '' !== trim( (string) $row['days'] ) ) {
					$stage['days'] = sanitize_text_field( (string) $row['days'] );
				}
				$schedule[] = $stage;
			}
			// Days of the last stage do not count: it has no end.
			if ( array() !== $schedule ) {
				unset( $schedule[ count( $schedule ) - 1 ]['days'] );
			}
		}
		return Kreosus_Audience::check( $visibility, $schedule, true );
	}

	/**
	 * Saves the meta box and marks posts that hold a gated part (for search). An
	 * invalid schedule leaves the saved one as it was and shows why in the box.
	 *
	 * @param int     $post_id The post.
	 * @param WP_Post $post    The post.
	 */
	public static function save_post( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}
		$content = (string) $post->post_content;
		if ( has_block( self::BLOCK, $content ) || has_shortcode( $content, 'kreosus_gate' ) ) {
			update_post_meta( $post_id, Kreosus_Options::POST_HAS_GATED, '1' );
		} else {
			delete_post_meta( $post_id, Kreosus_Options::POST_HAS_GATED );
		}

		if ( ! isset( $_POST['kreosus_gate_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kreosus_gate_nonce'] ) ), 'kreosus_gate_' . $post_id ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$input    = array(
			'kreosus_visibility' => isset( $_POST['kreosus_visibility'] ) ? sanitize_key( wp_unslash( $_POST['kreosus_visibility'] ) ) : 'public',
			'kreosus_stage'      => isset( $_POST['kreosus_stage'] ) && is_array( $_POST['kreosus_stage'] ) ? map_deep( wp_unslash( $_POST['kreosus_stage'] ), 'sanitize_text_field' ) : array(),
		);
		$audience = self::audience_from_form( $input );
		if ( is_wp_error( $audience ) ) {
			/* translators: %s: why the schedule was refused. */
			set_transient( self::error_key( $post_id ), sprintf( __( 'Who can read was not changed: %s', 'kreosus' ), $audience->get_error_message() ), 300 );
		} elseif ( 'public' === $audience['visibility'] ) {
			delete_post_meta( $post_id, Kreosus_Options::POST_GATE );
		} else {
			update_post_meta( $post_id, Kreosus_Options::POST_GATE, wp_slash( Kreosus_Audience::encode( $audience ) ) );
		}
		$teaser = isset( $_POST['kreosus_teaser'] ) ? sanitize_textarea_field( wp_unslash( $_POST['kreosus_teaser'] ) ) : '';
		if ( '' === $teaser ) {
			delete_post_meta( $post_id, Kreosus_Options::POST_TEASER );
		} else {
			update_post_meta( $post_id, Kreosus_Options::POST_TEASER, $teaser );
		}
	}

	/**
	 * The transient of a refused schedule, per user and post.
	 *
	 * @param int $post_id The post.
	 * @return string
	 */
	private static function error_key( $post_id ) {
		return 'kreosus_gate_error_' . get_current_user_id() . '_' . (int) $post_id;
	}
}
