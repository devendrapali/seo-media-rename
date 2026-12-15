<?php
/**
 * Settings storage, defaults, sanitizing and permission helpers.
 *
 * @package SEO_Media_Rename
 */

defined( 'ABSPATH' ) || exit;

class SEOMR_Settings {

	const OPTION = 'seomr_settings';
	const GROUP  = 'seomr_settings_group';

	/**
	 * Cached merged settings.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'flush' ) );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'flush' ) );
	}

	public static function register() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	public static function defaults() {
		return array(
			// Naming.
			'enabled'               => 1,
			'pattern'               => '{filename}',
			'custom_text'           => '',
			'date_format'           => 'Y-m-d',
			'separator'             => '-',
			'max_length'            => 120,
			// Clean-up.
			'lowercase'             => 1,
			'remove_accents'        => 1,
			'remove_special'        => 1,
			'jpeg_to_jpg'           => 0,
			// After rename.
			'update_slug'           => 1,
			'update_references'     => 1,
			'rename_on_post_update' => 0,
			'manual_rename'         => 1,
			// SEO metadata on upload.
			'title_source'          => 'default',
			'alt_source'            => 'none',
			'title_case'            => 1,
			// Filters.
			'ignore_no_ext'         => 1,
			'ignore_extensions'     => '',
			'ignore_contains'       => '',
			// Restrictions.
			'allowed_roles'         => array(),
			'allowed_post_types'    => array(),
			'include_unattached'    => 1,
		);
	}

	/**
	 * Sources available for the title / ALT text.
	 */
	public static function meta_sources( $for_title = true ) {
		return array(
			( $for_title ? 'default' : 'none' ) => $for_title
				? __( 'WordPress default (original file name)', 'seo-media-rename' )
				: __( 'Leave empty', 'seo-media-rename' ),
			'new_filename'      => __( 'New (renamed) file name', 'seo-media-rename' ),
			'original_filename' => __( 'Original file name', 'seo-media-rename' ),
			'post_title'        => __( 'Title of the post it was uploaded to', 'seo-media-rename' ),
		);
	}

	public static function all() {
		if ( null === self::$cache ) {
			$saved       = get_option( self::OPTION, array() );
			self::$cache = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		}
		return self::$cache;
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function flush() {
		self::$cache = null;
	}

	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$d     = self::defaults();
		$out   = array();

		$checkboxes = array(
			'enabled', 'lowercase', 'remove_accents', 'remove_special', 'jpeg_to_jpg',
			'update_slug', 'update_references', 'rename_on_post_update', 'manual_rename',
			'title_case', 'ignore_no_ext', 'include_unattached',
		);
		foreach ( $checkboxes as $key ) {
			$out[ $key ] = empty( $input[ $key ] ) ? 0 : 1;
		}

		$pattern        = isset( $input['pattern'] ) ? trim( sanitize_text_field( $input['pattern'] ) ) : '';
		$out['pattern'] = '' === $pattern ? $d['pattern'] : $pattern;

		$out['custom_text'] = isset( $input['custom_text'] ) ? sanitize_text_field( $input['custom_text'] ) : '';

		$date_format        = isset( $input['date_format'] ) ? trim( sanitize_text_field( $input['date_format'] ) ) : '';
		$out['date_format'] = '' === $date_format ? $d['date_format'] : $date_format;

		$out['separator']  = ( isset( $input['separator'] ) && '_' === $input['separator'] ) ? '_' : '-';
		$out['max_length'] = isset( $input['max_length'] ) ? min( 200, absint( $input['max_length'] ) ) : $d['max_length'];

		$title_sources       = array_keys( self::meta_sources( true ) );
		$alt_sources         = array_keys( self::meta_sources( false ) );
		$out['title_source'] = ( isset( $input['title_source'] ) && in_array( $input['title_source'], $title_sources, true ) ) ? $input['title_source'] : 'default';
		$out['alt_source']   = ( isset( $input['alt_source'] ) && in_array( $input['alt_source'], $alt_sources, true ) ) ? $input['alt_source'] : 'none';

		$exts = self::list_to_array( isset( $input['ignore_extensions'] ) ? $input['ignore_extensions'] : '' );
		$exts = array_map(
			static function ( $ext ) {
				return preg_replace( '/[^a-z0-9]/', '', $ext );
			},
			$exts
		);
		$out['ignore_extensions'] = implode( ', ', array_unique( array_filter( $exts ) ) );
		$out['ignore_contains']   = implode( ', ', self::list_to_array( isset( $input['ignore_contains'] ) ? sanitize_text_field( $input['ignore_contains'] ) : '' ) );

		$roles                = array_keys( wp_roles()->get_names() );
		$out['allowed_roles'] = array_values( array_intersect( isset( $input['allowed_roles'] ) ? (array) $input['allowed_roles'] : array(), $roles ) );

		$types                     = array_keys( self::selectable_post_types() );
		$out['allowed_post_types'] = array_values( array_intersect( isset( $input['allowed_post_types'] ) ? (array) $input['allowed_post_types'] : array(), $types ) );

		return $out;
	}

	/**
	 * Post types that media can be uploaded to.
	 *
	 * @return array slug => label
	 */
	public static function selectable_post_types() {
		$types = get_post_types( array( 'show_ui' => true ), 'objects' );
		unset( $types['attachment'], $types['wp_block'], $types['wp_navigation'], $types['wp_template'], $types['wp_template_part'] );
		$out = array();
		foreach ( $types as $slug => $obj ) {
			$out[ $slug ] = $obj->labels->singular_name;
		}
		return $out;
	}

	/**
	 * Comma separated string to a trimmed, lowercased array.
	 */
	public static function list_to_array( $value ) {
		$parts = array_map( 'trim', explode( ',', strtolower( (string) $value ) ) );
		return array_values( array_filter( $parts, 'strlen' ) );
	}

	/**
	 * Whether the given (or current) user may use the renaming features.
	 */
	public static function user_allowed( $user = null ) {
		$roles = (array) self::get( 'allowed_roles' );
		if ( empty( $roles ) ) {
			return true;
		}
		$user = $user ? $user : wp_get_current_user();
		if ( ! $user || ! $user->exists() ) {
			return false;
		}
		return (bool) array_intersect( $roles, (array) $user->roles );
	}

	/**
	 * Whether media attached to this post (null = unattached) may be renamed.
	 *
	 * @param WP_Post|null $post Parent post.
	 */
	public static function post_type_allowed( $post ) {
		if ( ! $post ) {
			return (bool) self::get( 'include_unattached' );
		}
		$types = (array) self::get( 'allowed_post_types' );
		return empty( $types ) || in_array( $post->post_type, $types, true );
	}
}
