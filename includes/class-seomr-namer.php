<?php
/**
 * Builds file names from the naming pattern and cleans them up.
 *
 * @package SEO_Media_Rename
 */

defined( 'ABSPATH' ) || exit;

class SEOMR_Namer {

	/**
	 * Available pattern tokens, for the settings screen.
	 */
	public static function tokens() {
		return array(
			'{filename}'    => __( 'Original file name, without extension', 'seo-media-rename' ),
			'{post_title}'  => __( 'Title of the post the file is attached to', 'seo-media-rename' ),
			'{post_slug}'   => __( 'Slug of that post', 'seo-media-rename' ),
			'{post_id}'     => __( 'ID of that post', 'seo-media-rename' ),
			'{post_type}'   => __( 'Post type of that post (post, page, product…)', 'seo-media-rename' ),
			'{category}'    => __( 'First category (or product category) of that post', 'seo-media-rename' ),
			'{sku}'         => __( 'WooCommerce product SKU', 'seo-media-rename' ),
			'{meta:KEY}'    => __( 'A custom field of that post, e.g. {meta:brand}', 'seo-media-rename' ),
			'{site_name}'   => __( 'Site title', 'seo-media-rename' ),
			'{site_url}'    => __( 'Site domain, e.g. example-com', 'seo-media-rename' ),
			'{date}'        => __( 'Upload date in the date format below', 'seo-media-rename' ),
			'{date:FORMAT}' => __( 'Upload date in any PHP date format, e.g. {date:Y-m}', 'seo-media-rename' ),
			'{datetime}'    => __( 'Upload date and time (Y-m-d-H-i-s)', 'seo-media-rename' ),
			'{today}'       => __( 'Today\'s date (when renaming existing files)', 'seo-media-rename' ),
			'{user_id}'     => __( 'ID of the uploading user', 'seo-media-rename' ),
			'{username}'    => __( 'Public username (nicename) of the uploading user', 'seo-media-rename' ),
			'{user_role}'   => __( 'Role of the uploading user', 'seo-media-rename' ),
			'{custom}'      => __( 'The custom text below', 'seo-media-rename' ),
		);
	}

	/**
	 * Generate a new file name.
	 *
	 * @param string       $stem      Original file name without extension.
	 * @param string       $ext       Extension, without dot ('' for none).
	 * @param WP_Post|null $post      Post the file is (being) attached to.
	 * @param WP_User|null $user      Uploading user.
	 * @param int|null     $timestamp Upload time.
	 * @return array|null array( 'base' => ..., 'ext' => ... ), or null when the file is excluded by the filters.
	 */
	public static function generate( $stem, $ext, $post = null, $user = null, $timestamp = null ) {
		$stem = (string) $stem;
		$ext  = (string) $ext;

		if ( self::is_ignored( $stem, $ext ) ) {
			return null;
		}

		$ctx = array(
			'stem'      => $stem,
			'ext'       => $ext,
			'post'      => $post instanceof WP_Post ? $post : null,
			'user'      => $user instanceof WP_User ? $user : null,
			'timestamp' => $timestamp ? (int) $timestamp : time(),
		);

		$pattern = (string) SEOMR_Settings::get( 'pattern' );
		if ( '' === trim( $pattern ) ) {
			$pattern = '{filename}';
		}

		$raw = preg_replace_callback(
			'/\{([a-z_]+)(?::([^}]*))?\}/i',
			static function ( $m ) use ( $ctx ) {
				return self::token( strtolower( $m[1] ), isset( $m[2] ) ? $m[2] : '', $ctx );
			},
			$pattern
		);

		$base = self::slugify( $raw );
		if ( '' === $base ) {
			$base = self::slugify( $stem );
		}
		if ( '' === $base ) {
			$base = 'file';
		}
		$base = self::truncate( $base );

		/**
		 * Filter the generated file name (without extension).
		 *
		 * @param string $base New file name.
		 * @param array  $ctx  Context: stem, ext, post, user, timestamp.
		 */
		$base = (string) apply_filters( 'seomr_generated_filename', $base, $ctx );

		return array(
			'base' => $base,
			'ext'  => self::normalize_ext( $ext ),
		);
	}

	/**
	 * Resolve one token.
	 */
	private static function token( $token, $arg, array $ctx ) {
		$post  = $ctx['post'];
		$user  = $ctx['user'];
		$draft = $post && 'auto-draft' === $post->post_status; // Unsaved posts carry a placeholder title.
		$value = '';

		switch ( $token ) {
			case 'filename':
				$value = $ctx['stem'];
				break;
			case 'post_title':
				$value = ( $post && ! $draft ) ? $post->post_title : '';
				break;
			case 'post_slug':
				$value = ( $post && ! $draft ) ? $post->post_name : '';
				break;
			case 'post_id':
				$value = $post ? (string) $post->ID : '';
				break;
			case 'post_type':
				$value = $post ? $post->post_type : '';
				break;
			case 'category':
				$value = self::first_term( $post );
				break;
			case 'sku':
				$value = self::sku( $post );
				break;
			case 'meta':
				if ( $post && '' !== $arg ) {
					$meta  = get_post_meta( $post->ID, $arg, true );
					$value = is_scalar( $meta ) ? (string) $meta : '';
				}
				break;
			case 'site_name':
				$value = get_bloginfo( 'name' );
				break;
			case 'site_url':
				$parts = wp_parse_url( home_url() );
				$value = ( isset( $parts['host'] ) ? preg_replace( '/^www\./i', '', $parts['host'] ) : '' )
					. ( isset( $parts['path'] ) ? $parts['path'] : '' );
				break;
			case 'date':
				$value = wp_date( '' !== $arg ? $arg : SEOMR_Settings::get( 'date_format' ), $ctx['timestamp'] );
				break;
			case 'datetime':
				$value = wp_date( 'Y-m-d-H-i-s', $ctx['timestamp'] );
				break;
			case 'today':
				$value = wp_date( '' !== $arg ? $arg : SEOMR_Settings::get( 'date_format' ) );
				break;
			case 'user_id':
				$value = $user ? (string) $user->ID : '';
				break;
			case 'username':
				// Nicename is already public (author URLs); the login name is not.
				$value = $user ? $user->user_nicename : '';
				break;
			case 'user_role':
				$value = ( $user && ! empty( $user->roles ) ) ? (string) reset( $user->roles ) : '';
				break;
			case 'custom':
				$value = (string) SEOMR_Settings::get( 'custom_text' );
				break;
		}

		/**
		 * Filter a token's value; also lets you add your own tokens.
		 *
		 * @param string $value Token value.
		 * @param string $token Token name, e.g. 'post_title'.
		 * @param string $arg   Text after the colon, e.g. 'Y-m' in {date:Y-m}.
		 * @param array  $ctx   Context: stem, ext, post, user, timestamp.
		 */
		return (string) apply_filters( 'seomr_token_value', (string) $value, $token, $arg, $ctx );
	}

	private static function first_term( $post ) {
		if ( ! $post ) {
			return '';
		}
		$taxonomy = 'product' === $post->post_type ? 'product_cat' : 'category';
		if ( ! is_object_in_taxonomy( $post->post_type, $taxonomy ) ) {
			return '';
		}
		$terms = get_the_terms( $post, $taxonomy );
		return ( is_array( $terms ) && $terms ) ? $terms[0]->name : '';
	}

	private static function sku( $post ) {
		if ( ! $post ) {
			return '';
		}
		if ( function_exists( 'wc_get_product' ) && in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			$product = wc_get_product( $post->ID );
			return $product ? (string) $product->get_sku() : '';
		}
		$sku = get_post_meta( $post->ID, '_sku', true );
		return is_scalar( $sku ) ? (string) $sku : '';
	}

	/**
	 * Turn any text into a clean file name part, following the clean-up settings.
	 */
	public static function slugify( $text ) {
		$s   = SEOMR_Settings::all();
		$sep = $s['separator'];

		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );

		if ( $s['remove_accents'] ) {
			$text = remove_accents( $text );
		}
		if ( $s['lowercase'] ) {
			$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		}

		if ( $s['remove_special'] ) {
			// Keep letters and digits only (any alphabet); everything else becomes the separator.
			$text = preg_replace( '/[^\p{L}\p{N}]+/u', $sep, $text );
		} else {
			// Only replace whitespace and characters that are unsafe in file names / URLs.
			$text = preg_replace( '/[\s.\/\\\\?%*:|"<>\'#&+=\[\]{}!@$^`~;,()]+/u', $sep, $text );
		}

		$text = preg_replace( '/(' . preg_quote( $sep, '/' ) . ')+/', $sep, (string) $text );
		return trim( (string) $text, "-_ \t\n\r\0\x0B" );
	}

	/**
	 * Cut a name to the maximum length, preferably at a separator.
	 */
	public static function truncate( $name ) {
		$max = (int) SEOMR_Settings::get( 'max_length' );
		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $name, 'UTF-8' ) : strlen( $name );
		if ( $max <= 0 || $len <= $max ) {
			return $name;
		}
		$cut = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, $max, 'UTF-8' ) : substr( $name, 0, $max );
		$pos = strrpos( $cut, SEOMR_Settings::get( 'separator' ) );
		if ( false !== $pos && $pos > strlen( $cut ) / 2 ) {
			$cut = substr( $cut, 0, $pos );
		}
		return trim( $cut, '-_' );
	}

	/**
	 * Apply lowercase / JPEG→JPG rules to an extension.
	 */
	public static function normalize_ext( $ext ) {
		$ext = (string) $ext;
		if ( SEOMR_Settings::get( 'lowercase' ) ) {
			$ext = strtolower( $ext );
		}
		if ( SEOMR_Settings::get( 'jpeg_to_jpg' ) && 'jpeg' === strtolower( $ext ) ) {
			$ext = 'JPEG' === $ext ? 'JPG' : 'jpg';
		}
		return $ext;
	}

	/**
	 * Whether the filter settings exclude this file.
	 */
	public static function is_ignored( $stem, $ext ) {
		if ( '' === $ext && SEOMR_Settings::get( 'ignore_no_ext' ) ) {
			return true;
		}
		if ( '' !== $ext && in_array( strtolower( $ext ), SEOMR_Settings::list_to_array( SEOMR_Settings::get( 'ignore_extensions' ) ), true ) ) {
			return true;
		}
		$full = '' === $ext ? $stem : $stem . '.' . $ext;
		foreach ( SEOMR_Settings::list_to_array( SEOMR_Settings::get( 'ignore_contains' ) ) as $needle ) {
			if ( false !== stripos( $full, $needle ) ) {
				return true;
			}
		}
		return (bool) apply_filters( 'seomr_ignore_file', false, $stem, $ext );
	}

	/**
	 * Split "name.ext" into array( name, ext ). Multibyte safe.
	 */
	public static function split_filename( $filename ) {
		$filename = (string) $filename;
		$pos      = strrpos( $filename, '.' );
		if ( false === $pos || 0 === $pos ) {
			return array( $filename, '' );
		}
		$ext = substr( $filename, $pos + 1 );
		if ( ! preg_match( '/^[A-Za-z0-9]{1,10}$/', $ext ) ) {
			return array( $filename, '' );
		}
		return array( substr( $filename, 0, $pos ), $ext );
	}

	/**
	 * Turn a file name into human readable text for titles / ALT.
	 */
	public static function humanize( $stem ) {
		$text = trim( preg_replace( '/[\s_-]+/', ' ', (string) $stem ) );
		if ( SEOMR_Settings::get( 'title_case' ) ) {
			$text = function_exists( 'mb_convert_case' ) ? mb_convert_case( $text, MB_CASE_TITLE, 'UTF-8' ) : ucwords( $text );
		}
		return sanitize_text_field( $text );
	}
}
