<?php
/**
 * Renames files while they are uploaded, then sets slug, title and ALT text.
 *
 * @package SEO_Media_Rename
 */

defined( 'ABSPATH' ) || exit;

class SEOMR_Upload {

	/**
	 * Original names of files renamed in this request, waiting for the upload to finish.
	 *
	 * @var string[]
	 */
	private static $pending = array();

	/**
	 * Final file path => original file name.
	 *
	 * @var array
	 */
	private static $originals = array();

	public static function init() {
		add_filter( 'wp_handle_upload_prefilter', array( __CLASS__, 'prefilter' ), 20 );
		add_filter( 'wp_handle_sideload_prefilter', array( __CLASS__, 'prefilter' ), 20 );
		add_filter( 'wp_handle_upload', array( __CLASS__, 'after_upload' ), 10, 1 );
		add_action( 'add_attachment', array( __CLASS__, 'on_add_attachment' ) );
	}

	/**
	 * Change $file['name'] before WordPress moves the file into uploads.
	 */
	public static function prefilter( $file ) {
		if ( ! empty( $file['error'] ) || empty( $file['name'] ) ) {
			return $file;
		}
		if ( ! SEOMR_Settings::get( 'enabled' ) || self::is_non_media_upload() || ! SEOMR_Settings::user_allowed() ) {
			return $file;
		}

		$post = self::context_post();
		if ( ! SEOMR_Settings::post_type_allowed( $post ) ) {
			return $file;
		}

		list( $stem, $ext ) = SEOMR_Namer::split_filename( $file['name'] );
		$user               = wp_get_current_user();
		$gen                = SEOMR_Namer::generate( $stem, $ext, $post, $user->exists() ? $user : null, time() );
		if ( null === $gen ) {
			return $file;
		}

		self::$pending[] = $file['name'];
		$file['name']    = $gen['base'] . ( '' !== $gen['ext'] ? '.' . $gen['ext'] : '' );
		return $file;
	}

	/**
	 * Remember which final file came from which original name.
	 */
	public static function after_upload( $upload ) {
		if ( self::$pending ) {
			$original = array_shift( self::$pending );
			if ( empty( $upload['error'] ) && ! empty( $upload['file'] ) ) {
				self::$originals[ wp_normalize_path( $upload['file'] ) ] = $original;
			}
		}
		return $upload;
	}

	/**
	 * Update slug, title and ALT text of an attachment we just renamed.
	 */
	public static function on_add_attachment( $id ) {
		$file = get_attached_file( $id, true );
		$key  = $file ? wp_normalize_path( $file ) : '';
		if ( ! isset( self::$originals[ $key ] ) ) {
			return;
		}
		$original = self::$originals[ $key ];
		unset( self::$originals[ $key ] );

		update_post_meta( $id, SEOMR_File_Renamer::ORIGINAL_META, wp_slash( sanitize_text_field( $original ) ) );

		$attachment = get_post( $id );
		$parent     = $attachment->post_parent ? get_post( $attachment->post_parent ) : null;
		$new_stem   = SEOMR_Namer::split_filename( wp_basename( $file ) )[0];
		$orig_stem  = SEOMR_Namer::split_filename( $original )[0];
		$update     = array();

		if ( SEOMR_Settings::get( 'update_slug' ) ) {
			$update['post_name'] = sanitize_title( $new_stem );
		}

		$title = self::text_for( SEOMR_Settings::get( 'title_source' ), $new_stem, $orig_stem, $parent );
		if ( '' !== $title ) {
			$update['post_title'] = $title;
		}

		if ( $update ) {
			$update['ID'] = $id;
			wp_update_post( wp_slash( $update ) );
		}

		if ( wp_attachment_is_image( $id ) ) {
			$alt = self::text_for( SEOMR_Settings::get( 'alt_source' ), $new_stem, $orig_stem, $parent );
			if ( '' !== $alt ) {
				update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $alt ) );
			}
		}
	}

	private static function text_for( $source, $new_stem, $orig_stem, $parent ) {
		switch ( $source ) {
			case 'new_filename':
				return SEOMR_Namer::humanize( $new_stem );
			case 'original_filename':
				return SEOMR_Namer::humanize( $orig_stem );
			case 'post_title':
				if ( $parent && 'auto-draft' !== $parent->post_status && '' !== $parent->post_title ) {
					return sanitize_text_field( $parent->post_title );
				}
				return SEOMR_Namer::humanize( $new_stem );
		}
		return '';
	}

	/**
	 * The post the file is being uploaded to (classic uploader, block editor / REST).
	 *
	 * @return WP_Post|null
	 */
	private static function context_post() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- WordPress verifies the upload request itself.
		foreach ( array( 'post_id', 'post' ) as $key ) {
			if ( isset( $_REQUEST[ $key ] ) && is_numeric( $_REQUEST[ $key ] ) ) {
				$post = get_post( absint( $_REQUEST[ $key ] ) );
				return ( $post && 'attachment' !== $post->post_type ) ? $post : null;
			}
		}
		// phpcs:enable
		return null;
	}

	/**
	 * Plugin / theme / importer uploads also use wp_handle_upload(); leave those alone.
	 */
	private static function is_non_media_upload() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		return isset( $_FILES['pluginzip'] ) || isset( $_FILES['themezip'] ) || isset( $_FILES['import'] );
	}
}
