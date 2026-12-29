<?php
/**
 * Support button, badge and creator card: shortcodes, blocks and the oEmbed provider.
 *
 * @package Kreosus
 */

defined( 'ABSPATH' ) || exit;

/**
 * The button and the card come from Kreosus' /embed.js, enqueued once and drawn
 * into placeholders that hold a plain link for visitors without JavaScript. The
 * badge is an image from /badge/{slug}.svg. The card on a post also works as a
 * plain kreosus.com link, through the oEmbed provider.
 */
final class Kreosus_Embeds {

	const SLUG_PATTERN = '/^[A-Za-z0-9_-]{1,100}$/';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_shortcode( 'kreosus_button', array( __CLASS__, 'button_shortcode' ) );
		add_shortcode( 'kreosus_badge', array( __CLASS__, 'badge_shortcode' ) );
		add_shortcode( 'kreosus_card', array( __CLASS__, 'card_shortcode' ) );
		add_action( 'init', array( __CLASS__, 'register_oembed_provider' ) );
		add_action( 'init', array( __CLASS__, 'register_blocks' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'editor_assets' ) );
	}

	/**
	 * Lets WordPress embed kreosus.com creator and post links (oEmbed 1.0, /oembed).
	 */
	public static function register_oembed_provider() {
		$base = Kreosus_Options::base_url();
		$host = (string) wp_parse_url( $base, PHP_URL_HOST );
		if ( '' === $host ) {
			return;
		}
		$pattern = '#^https?://(www\.)?' . preg_quote( $host, '#' ) . '/[A-Za-z0-9_-]+(/(about|posts(/[0-9]{1,18})?))?/?(\?.*)?$#i';
		wp_oembed_add_provider( $pattern, $base . '/oembed', true );
	}

	/**
	 * Registers the front-end assets.
	 */
	public static function register_assets() {
		wp_register_script( 'kreosus-embed', Kreosus_Options::base_url() . '/embed.js', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Kreosus versions /embed.js itself.
		wp_register_style( 'kreosus', plugins_url( 'assets/css/kreosus.css', KREOSUS_FILE ), array(), KREOSUS_VERSION );
	}

	/**
	 * Registers the button, badge and card blocks. The gate block lives in Kreosus_Gate.
	 */
	public static function register_blocks() {
		wp_register_script(
			'kreosus-blocks',
			plugins_url( 'assets/js/blocks.js', KREOSUS_FILE ),
			array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n', 'wp-server-side-render' ),
			KREOSUS_VERSION,
			true
		);
		wp_set_script_translations( 'kreosus-blocks', 'kreosus', KREOSUS_DIR . 'languages' );

		$creator = array(
			'type'    => 'string',
			'default' => '',
		);
		register_block_type(
			'kreosus/support-button',
			array(
				'api_version'     => 3,
				'editor_script'   => 'kreosus-blocks',
				'attributes'      => array(
					'creator' => $creator,
					'lang'    => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'render_callback' => array( __CLASS__, 'render_button_block' ),
			)
		);
		register_block_type(
			'kreosus/badge',
			array(
				'api_version'     => 3,
				'editor_script'   => 'kreosus-blocks',
				'attributes'      => array(
					'creator' => $creator,
					'type'    => array(
						'type'    => 'string',
						'default' => 'support',
					),
					'lang'    => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'render_callback' => array( __CLASS__, 'render_badge_block' ),
			)
		);
		register_block_type(
			'kreosus/creator-card',
			array(
				'api_version'     => 3,
				'editor_script'   => 'kreosus-blocks',
				'attributes'      => array(
					'creator' => $creator,
					'post'    => array(
						'type'    => 'string',
						'default' => '',
					),
					'lang'    => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'render_callback' => array( __CLASS__, 'render_card_block' ),
			)
		);
	}

	/**
	 * Gives the editor script the connected creator and the tiers for the gate block.
	 */
	public static function editor_assets() {
		$tiers = array();
		foreach ( Kreosus_Membership::tiers() as $tier ) {
			$tiers[] = array(
				'id'    => (string) $tier['id'],
				'label' => self::tier_label( $tier ),
			);
		}
		wp_add_inline_script(
			'kreosus-blocks',
			'window.kreosusEditor = ' . wp_json_encode(
				array(
					'creator' => Kreosus_Options::creator_slug(),
					'tiers'   => $tiers,
				)
			) . ';',
			'before'
		);
	}

	/**
	 * "Gold (50 TRY)" style label for a tier.
	 *
	 * @param array $tier A tier from Kreosus_Membership::tiers().
	 * @return string
	 */
	public static function tier_label( array $tier ) {
		return sprintf( '%1$s (%2$s %3$s)', $tier['title'], number_format_i18n( $tier['amount'], floor( $tier['amount'] ) == $tier['amount'] ? 0 : 2 ), $tier['currency'] ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
	}

	/**
	 * [kreosus_button creator="slug" lang="tr|en"]
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public static function button_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'creator' => '',
				'lang'    => '',
			),
			$atts,
			'kreosus_button'
		);
		return self::button( $atts['creator'], $atts['lang'] );
	}

	/**
	 * [kreosus_badge creator="slug" type="support|supporters|goal" lang="tr|en"]
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public static function badge_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'creator' => '',
				'type'    => 'support',
				'lang'    => '',
			),
			$atts,
			'kreosus_badge'
		);
		return self::badge( $atts['creator'], $atts['type'], $atts['lang'] );
	}

	/**
	 * [kreosus_card creator="slug" post="123" lang="tr|en"]
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public static function card_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'creator' => '',
				'post'    => '',
				'lang'    => '',
			),
			$atts,
			'kreosus_card'
		);
		return self::card( $atts['creator'], $atts['post'], $atts['lang'] );
	}

	/**
	 * Block render callback.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render_button_block( $attributes ) {
		return self::block_wrapper( self::button( isset( $attributes['creator'] ) ? $attributes['creator'] : '', isset( $attributes['lang'] ) ? $attributes['lang'] : '' ) );
	}

	/**
	 * Block render callback.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render_badge_block( $attributes ) {
		return self::block_wrapper( self::badge( isset( $attributes['creator'] ) ? $attributes['creator'] : '', isset( $attributes['type'] ) ? $attributes['type'] : 'support', isset( $attributes['lang'] ) ? $attributes['lang'] : '' ) );
	}

	/**
	 * Block render callback.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render_card_block( $attributes ) {
		return self::block_wrapper( self::card( isset( $attributes['creator'] ) ? $attributes['creator'] : '', isset( $attributes['post'] ) ? $attributes['post'] : '', isset( $attributes['lang'] ) ? $attributes['lang'] : '' ) );
	}

	/**
	 * A block's markup inside the wrapper the theme lays out, so it keeps the content column.
	 *
	 * @param string $html The markup, or ''.
	 * @return string
	 */
	private static function block_wrapper( $html ) {
		return '' === $html ? '' : '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>';
	}

	/**
	 * The data-lang attribute; none for '', so /embed.js reads the page's language.
	 *
	 * @param string $lang tr, en or ''.
	 * @return string
	 */
	private static function lang_attribute( $lang ) {
		return in_array( $lang, array( 'tr', 'en' ), true ) ? ' data-lang="' . $lang . '"' : '';
	}

	/**
	 * The support button: a placeholder link that /embed.js turns into the button.
	 *
	 * @param string $creator The creator's URL name; the connected creator when empty.
	 * @param string $lang    tr, en or '' for the page language.
	 * @return string
	 */
	public static function button( $creator, $lang = '' ) {
		$creator = self::creator( $creator );
		if ( '' === $creator ) {
			return '';
		}
		self::enqueue_embed_script();
		return sprintf(
			'<span class="kreosus-embed-slot" data-kreosus-type="button" data-creator="%1$s"%2$s><a class="kreosus-support-link" href="%3$s" target="_blank" rel="noopener">%4$s</a></span>',
			esc_attr( $creator ),
			self::lang_attribute( $lang ),
			esc_url( self::creator_url( $creator ) ),
			esc_html__( 'Support on Kreosus', 'kreosus' )
		);
	}

	/**
	 * The badge image, linked to the creator page.
	 *
	 * @param string $creator The creator's URL name; the connected creator when empty.
	 * @param string $type    support, supporters or goal.
	 * @param string $lang    tr, en or '' for the site's language.
	 * @return string
	 */
	public static function badge( $creator, $type = 'support', $lang = '' ) {
		$creator = self::creator( $creator );
		if ( '' === $creator ) {
			return '';
		}
		$type = in_array( $type, array( 'support', 'supporters', 'goal' ), true ) ? $type : 'support';
		if ( ! in_array( $lang, array( 'tr', 'en' ), true ) ) {
			$lang = 0 === strpos( get_locale(), 'tr' ) ? 'tr' : 'en';
		}
		$src = add_query_arg( 'hl', $lang, Kreosus_Options::base_url() . '/badge/' . rawurlencode( $creator ) . '.svg' );
		if ( 'support' !== $type ) {
			$src = add_query_arg( 'type', $type, $src );
		}
		return sprintf(
			'<a class="kreosus-badge" href="%1$s" target="_blank" rel="noopener"><img src="%2$s" alt="%3$s" loading="lazy" decoding="async" height="20"></a>',
			esc_url( self::creator_url( $creator ) ),
			esc_url( $src ),
			/* translators: %s: the creator's Kreosus URL name. */
			esc_attr( sprintf( __( 'Support %s on Kreosus', 'kreosus' ), $creator ) )
		);
	}

	/**
	 * The creator card: a placeholder link that /embed.js turns into the card frame.
	 *
	 * @param string $creator The creator's URL name; the connected creator when empty.
	 * @param string $post    A public post id, or ''.
	 * @param string $lang    tr, en or '' for the page language.
	 * @return string
	 */
	public static function card( $creator, $post = '', $lang = '' ) {
		$creator = self::creator( $creator );
		if ( '' === $creator ) {
			return '';
		}
		$post = preg_match( '/^[0-9]{1,18}$/', (string) $post ) ? (string) $post : '';
		self::enqueue_embed_script();
		$url = self::creator_url( $creator ) . ( '' === $post ? '' : '/posts/' . $post );
		return sprintf(
			'<div class="kreosus-embed-slot kreosus-card-slot" data-kreosus-type="card" data-creator="%1$s"%2$s%5$s><a href="%3$s" target="_blank" rel="noopener">%4$s</a></div>',
			esc_attr( $creator ),
			'' === $post ? '' : ' data-post="' . esc_attr( $post ) . '"',
			esc_url( $url ),
			/* translators: %s: the creator's Kreosus URL name. */
			esc_html( sprintf( __( '%s on Kreosus', 'kreosus' ), $creator ) ),
			self::lang_attribute( $lang )
		);
	}

	/**
	 * The creator's page on Kreosus.
	 *
	 * @param string $creator The creator's URL name.
	 * @return string
	 */
	public static function creator_url( $creator ) {
		return Kreosus_Options::base_url() . '/' . rawurlencode( $creator );
	}

	/**
	 * A valid creator URL name: the one given, else the connected creator's, else ''.
	 *
	 * @param string $creator The given name.
	 * @return string
	 */
	private static function creator( $creator ) {
		$creator = trim( (string) $creator );
		if ( '' === $creator ) {
			$creator = Kreosus_Options::creator_slug();
		}
		return preg_match( self::SLUG_PATTERN, $creator ) ? $creator : '';
	}

	/**
	 * Loads /embed.js once and draws every placeholder after it loads.
	 */
	private static function enqueue_embed_script() {
		if ( ! wp_script_is( 'kreosus-embed', 'registered' ) ) {
			self::register_assets();
		}
		if ( wp_script_is( 'kreosus-embed', 'enqueued' ) ) {
			return;
		}
		wp_enqueue_script( 'kreosus-embed' );
		wp_add_inline_script(
			'kreosus-embed',
			'(function(){if(!window.Kreosus||!window.Kreosus.render)return;var s=document.querySelectorAll(".kreosus-embed-slot[data-creator]");for(var i=0;i<s.length;i++){var e=s[i];if(e.getAttribute("data-kreosus-done"))continue;e.setAttribute("data-kreosus-done","1");var h=document.createElement("span");if(window.Kreosus.render(h,{creator:e.getAttribute("data-creator"),type:e.getAttribute("data-kreosus-type"),post:e.getAttribute("data-post"),lang:e.getAttribute("data-lang")})){e.textContent="";e.appendChild(h);}}})();'
		);
	}
}
