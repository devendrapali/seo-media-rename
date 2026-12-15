<?php
/**
 * Renames an existing attachment: the file, all its sizes, its metadata,
 * its permalink and (optionally) every reference in post content.
 *
 * @package SEO_Media_Rename
 */

defined( 'ABSPATH' ) || exit;

class SEOMR_File_Renamer {

	const ORIGINAL_META = '_seomr_original_filename';

	/**
	 * Rename an attachment by applying the naming rules from the settings.
	 *
	 * @param int  $id      Attachment ID.
	 * @param bool $dry_run Only report what would happen.
	 * @return array|WP_Error
	 */
	public static function rename_by_rules( $id, $dry_run = false ) {
		$attachment = get_post( $id );
		$file       = $attachment ? get_attached_file( $id, true ) : false;
		if ( ! $file ) {
			return new WP_Error( 'seomr_no_file', __( 'This attachment has no file.', 'seo-media-rename' ) );
		}

		$current = wp_basename( $file );
		$meta    = wp_get_attachment_metadata( $id );
		$meta    = is_array( $meta ) ? $meta : array();

		list( , $cur_ext ) = SEOMR_Namer::split_filename( $current );
		$old_base          = self::base_name( $meta, $file );

		// Always build from the very first name, so running the rules twice does not stack them.
		$original  = (string) get_post_meta( $id, self::ORIGINAL_META, true );
		$orig_stem = '' !== $original ? SEOMR_Namer::split_filename( $original )[0] : $old_base;

		$parent_id = (int) $attachment->post_parent;
		$parent    = $parent_id ? get_post( $parent_id ) : null;

		if ( ! SEOMR_Settings::post_type_allowed( $parent ) ) {
			return self::result( 'skipped', $current, $current, __( 'Post type excluded in settings.', 'seo-media-rename' ) );
		}

		$author = get_userdata( (int) $attachment->post_author );
		$gen    = SEOMR_Namer::generate( $orig_stem, $cur_ext, $parent, $author ? $author : null, (int) get_post_time( 'U', true, $attachment ) );
		if ( null === $gen ) {
			return self::result( 'skipped', $current, $current, __( 'Excluded by the filter rules.', 'seo-media-rename' ) );
		}

		if ( ! $dry_run && '' === $original ) {
			update_post_meta( $id, self::ORIGINAL_META, $old_base . ( '' !== $cur_ext ? '.' . $cur_ext : '' ) );
		}

		return self::rename( $id, $gen['base'], $gen['ext'], $dry_run );
	}

	/**
	 * Rename an attachment to the given base name.
	 *
	 * @param int         $id       Attachment ID.
	 * @param string      $new_base New file name without extension (already cleaned).
	 * @param string|null $new_ext  New extension, null to keep.
	 * @param bool        $dry_run  Only report the planned name.
	 * @return array|WP_Error
	 */
	public static function rename( $id, $new_base, $new_ext = null, $dry_run = false ) {
		$file = get_attached_file( $id, true );
		if ( ! $file || ! file_exists( $file ) ) {
			return new WP_Error( 'seomr_missing', __( 'The file was not found on the server (is it offloaded to external storage?).', 'seo-media-rename' ) );
		}

		$new_base = trim( (string) $new_base );
		if ( '' === $new_base ) {
			return new WP_Error( 'seomr_empty', __( 'The new file name is empty.', 'seo-media-rename' ) );
		}

		$dir     = dirname( $file );
		$current = wp_basename( $file );

		list( , $old_ext ) = SEOMR_Namer::split_filename( $current );
		$new_ext           = null === $new_ext ? $old_ext : (string) $new_ext;

		$meta     = wp_get_attachment_metadata( $id );
		$meta     = is_array( $meta ) ? $meta : array();
		$old_base = self::base_name( $meta, $file );
		$names    = self::collect_files( $meta, $current );
		$sep      = SEOMR_Settings::get( 'separator' );

		// Find a base name for which none of the target files exist yet.
		$map       = null;
		$candidate = $new_base;
		for ( $i = 1; $i <= 500; $i++ ) {
			$try = self::build_map( $names, $old_base, $candidate, $old_ext, $new_ext );
			if ( ! self::has_conflict( $dir, $try ) ) {
				$map = $try;
				break;
			}
			$candidate = $new_base . $sep . $i;
		}
		if ( null === $map ) {
			return new WP_Error( 'seomr_no_free_name', __( 'Could not find a free file name.', 'seo-media-rename' ) );
		}

		$changed = array();
		foreach ( $map as $from => $to ) {
			if ( $from !== $to ) {
				$changed[ (string) $from ] = $to;
			}
		}
		$new_main = $map[ $current ];

		if ( ! $changed ) {
			return self::result( 'unchanged', $current, $current );
		}
		if ( $dry_run ) {
			return self::result( 'preview', $current, $new_main );
		}
		if ( ! wp_is_writable( $dir ) ) {
			return new WP_Error( 'seomr_not_writable', __( 'The upload folder is not writable.', 'seo-media-rename' ) );
		}

		// Move the files, rolling back on any failure.
		$done = array();
		foreach ( $changed as $from => $to ) {
			if ( ! file_exists( $dir . '/' . $from ) ) {
				continue; // A missing thumbnail should not block the rename.
			}
			if ( ! @rename( $dir . '/' . $from, $dir . '/' . $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.rename_rename
				foreach ( array_reverse( $done, true ) as $f => $t ) {
					@rename( $dir . '/' . $t, $dir . '/' . $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.rename_rename
				}
				/* translators: %s: file name */
				return new WP_Error( 'seomr_rename_failed', sprintf( __( 'Could not rename %s.', 'seo-media-rename' ), $from ) );
			}
			$done[ $from ] = $to;
		}

		// Attachment file + metadata.
		update_attached_file( $id, $dir . '/' . $new_main );
		if ( $meta ) {
			wp_update_attachment_metadata( $id, self::apply_map_to_meta( $meta, $map ) );
		}

		// GUID (WordPress uses it as the file URL for attachments).
		global $wpdb;
		$location = self::upload_location( $dir );
		if ( $location ) {
			$wpdb->update( $wpdb->posts, array( 'guid' => $location['url'] . $new_main ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		clean_post_cache( $id );

		// Permalink.
		if ( SEOMR_Settings::get( 'update_slug' ) ) {
			wp_update_post(
				array(
					'ID'        => $id,
					'post_name' => sanitize_title( $candidate ),
				)
			);
		}

		$result = self::result( 'renamed', $current, $new_main );

		// Links inside post content / custom fields.
		if ( $location && SEOMR_Settings::get( 'update_references' ) ) {
			$pairs = array();
			foreach ( $changed as $from => $to ) {
				$pairs[ $location['path'] . $from ] = $location['path'] . $to;
			}
			$result['references'] = self::replace_references( $pairs, $location['path'] . $old_base );
		}

		$result['post_name'] = get_post_field( 'post_name', $id );

		/**
		 * Fires after an attachment's files were renamed.
		 *
		 * @param int   $id      Attachment ID.
		 * @param array $changed Old file name => new file name, for every file moved.
		 * @param array $result  Result data.
		 */
		do_action( 'seomr_attachment_renamed', $id, $changed, $result );

		return $result;
	}

	private static function result( $status, $old, $new, $message = '' ) {
		return array(
			'status'  => $status,
			'old'     => $old,
			'new'     => $new,
			'message' => $message,
		);
	}

	/**
	 * The common base of all files of an attachment, e.g. "photo" for
	 * photo-scaled.jpg / photo-300x200.jpg / photo-e1700000000000.jpg.
	 */
	public static function base_name( array $meta, $file ) {
		if ( ! empty( $meta['original_image'] ) ) {
			return SEOMR_Namer::split_filename( wp_basename( $meta['original_image'] ) )[0];
		}
		$stem = SEOMR_Namer::split_filename( wp_basename( $file ) )[0];
		$base = preg_replace( '/(?:-(?:scaled|rotated)|-e\d{13})+$/', '', $stem );
		return '' === $base ? $stem : $base;
	}

	/**
	 * Every physical file that belongs to the attachment (basenames).
	 */
	private static function collect_files( array $meta, $current ) {
		$names = array( $current );
		if ( ! empty( $meta['original_image'] ) ) {
			$names[] = wp_basename( $meta['original_image'] );
		}
		$add_sources = static function ( $item ) use ( &$names ) {
			if ( ! empty( $item['sources'] ) && is_array( $item['sources'] ) ) {
				foreach ( $item['sources'] as $source ) {
					if ( ! empty( $source['file'] ) ) {
						$names[] = wp_basename( $source['file'] );
					}
				}
			}
		};
		$add_sources( $meta );
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$names[] = wp_basename( $size['file'] );
				}
				$add_sources( $size );
			}
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * Old basename => new basename. The size suffix ("-300x200") is kept.
	 */
	private static function build_map( array $names, $old_base, $new_base, $old_ext, $new_ext ) {
		$map = array();
		foreach ( $names as $name ) {
			list( $stem, $ext ) = SEOMR_Namer::split_filename( $name );
			if ( '' === $old_base || 0 !== strpos( $stem, $old_base ) ) {
				$map[ $name ] = $name; // Unrecognised file: leave it alone.
				continue;
			}
			$suffix       = substr( $stem, strlen( $old_base ) );
			$target_ext   = strtolower( $ext ) === strtolower( $old_ext ) ? $new_ext : $ext;
			$map[ $name ] = $new_base . $suffix . ( '' !== $target_ext ? '.' . $target_ext : '' );
		}
		return $map;
	}

	private static function has_conflict( $dir, array $map ) {
		$targets = array();
		foreach ( $map as $from => $to ) {
			$from = (string) $from;
			if ( isset( $targets[ strtolower( $to ) ] ) ) {
				return true;
			}
			$targets[ strtolower( $to ) ] = true;
			// A case-only change points at the same file on case-insensitive file systems.
			if ( $from !== $to && strtolower( $from ) !== strtolower( $to ) && file_exists( $dir . '/' . $to ) ) {
				return true;
			}
		}
		return false;
	}

	private static function apply_map_to_meta( array $meta, array $map ) {
		$swap = static function ( $path ) use ( $map ) {
			$base = wp_basename( $path );
			if ( ! isset( $map[ $base ] ) ) {
				return $path;
			}
			$dir = dirname( $path );
			return ( '.' === $dir || '' === $dir ) ? $map[ $base ] : $dir . '/' . $map[ $base ];
		};
		$fix_sources = static function ( array $item ) use ( $swap ) {
			if ( ! empty( $item['sources'] ) && is_array( $item['sources'] ) ) {
				foreach ( $item['sources'] as $mime => $source ) {
					if ( ! empty( $source['file'] ) ) {
						$item['sources'][ $mime ]['file'] = $swap( $source['file'] );
					}
				}
			}
			return $item;
		};

		if ( ! empty( $meta['file'] ) ) {
			$meta['file'] = $swap( $meta['file'] );
		}
		if ( ! empty( $meta['original_image'] ) ) {
			$meta['original_image'] = $swap( $meta['original_image'] );
		}
		$meta = $fix_sources( $meta );
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $key => $size ) {
				if ( ! empty( $size['file'] ) ) {
					$size['file'] = $swap( $size['file'] );
				}
				$meta['sizes'][ $key ] = $fix_sources( $size );
			}
		}
		return $meta;
	}

	/**
	 * URL and URL-path ("/wp-content/uploads/2024/05/") of a folder in uploads.
	 *
	 * @return array|null
	 */
	private static function upload_location( $dir ) {
		$uploads = wp_get_upload_dir();
		$basedir = untrailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$ndir    = untrailingslashit( wp_normalize_path( $dir ) );
		if ( 0 !== strpos( $ndir . '/', $basedir . '/' ) ) {
			return null;
		}
		$rel      = ltrim( substr( $ndir, strlen( $basedir ) ), '/' );
		$rel      = '' === $rel ? '' : $rel . '/';
		$url_path = (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );
		return array(
			'url'  => trailingslashit( $uploads['baseurl'] ) . $rel,
			'path' => untrailingslashit( $url_path ) . '/' . $rel,
		);
	}

	/**
	 * Replace old file paths with new ones in posts and post meta.
	 *
	 * @param array  $pairs  Old URL path => new URL path.
	 * @param string $needle Common prefix of all old paths, used to find candidates quickly.
	 * @return int Number of posts / meta values updated.
	 */
	public static function replace_references( array $pairs, $needle ) {
		global $wpdb;

		// Also match JSON-escaped URLs (block attributes, page builders).
		$map = $pairs;
		foreach ( $pairs as $old => $new ) {
			$map[ str_replace( '/', '\/', $old ) ] = str_replace( '/', '\/', $new );
		}

		$like       = '%' . $wpdb->esc_like( $needle ) . '%';
		$like_json  = '%' . $wpdb->esc_like( str_replace( '/', '\/', $needle ) ) . '%';
		$updated    = 0;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content, post_excerpt FROM {$wpdb->posts}
				WHERE post_type NOT IN ('revision', 'attachment')
				AND ( post_content LIKE %s OR post_content LIKE %s OR post_excerpt LIKE %s )",
				$like,
				$like_json,
				$like
			)
		);
		foreach ( (array) $posts as $row ) {
			$content = strtr( $row->post_content, $map );
			$excerpt = strtr( $row->post_excerpt, $map );
			if ( $content !== $row->post_content || $excerpt !== $row->post_excerpt ) {
				$wpdb->update(
					$wpdb->posts,
					array(
						'post_content' => $content,
						'post_excerpt' => $excerpt,
					),
					array( 'ID' => $row->ID )
				);
				clean_post_cache( (int) $row->ID );
				++$updated;
			}
		}

		$metas = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta}
				WHERE meta_key NOT IN ( %s, %s, %s, %s )
				AND ( meta_value LIKE %s OR meta_value LIKE %s )",
				'_wp_attached_file',
				'_wp_attachment_metadata',
				'_wp_attachment_backup_sizes',
				self::ORIGINAL_META,
				$like,
				$like_json
			)
		);
		foreach ( (array) $metas as $row ) {
			$value = self::replace_in_value( $row->meta_value, $map );
			if ( null !== $value && $value !== $row->meta_value ) {
				$wpdb->update( $wpdb->postmeta, array( 'meta_value' => $value ), array( 'meta_id' => $row->meta_id ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
				wp_cache_delete( (int) $row->post_id, 'post_meta' );
				++$updated;
			}
		}
		// phpcs:enable

		return $updated;
	}

	/**
	 * Replace inside a raw meta value, keeping serialized data valid.
	 *
	 * @return string|null New raw value, or null if it can't be changed safely.
	 */
	private static function replace_in_value( $raw, array $map ) {
		if ( ! is_serialized( $raw ) ) {
			return strtr( $raw, $map );
		}
		$data = @unserialize( trim( $raw ), array( 'allowed_classes' => array( 'stdClass' ) ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.PHP.DiscouragedPHPFunctions
		if ( false === $data && 'b:0;' !== trim( $raw ) ) {
			return null;
		}
		$safe = true;
		$data = self::deep_replace( $data, $map, $safe );
		return $safe ? serialize( $data ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	private static function deep_replace( $data, array $map, &$safe ) {
		if ( is_string( $data ) ) {
			return strtr( $data, $map );
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $key => $value ) {
				$data[ $key ] = self::deep_replace( $value, $map, $safe );
			}
			return $data;
		}
		if ( $data instanceof stdClass ) {
			foreach ( get_object_vars( $data ) as $key => $value ) {
				$data->$key = self::deep_replace( $value, $map, $safe );
			}
			return $data;
		}
		if ( is_object( $data ) ) {
			$safe = false; // Unknown class: don't risk corrupting it.
		}
		return $data;
	}
}
