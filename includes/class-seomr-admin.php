<?php
/**
 * Admin screens, manual rename field, bulk actions and post-update renaming.
 *
 * @package SEO_Media_Rename
 */

defined( 'ABSPATH' ) || exit;

class SEOMR_Admin {

	const PAGE = 'seo-media-rename';

	public static function init() {
		// Needed outside wp-admin too (REST saves, media modal AJAX).
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'add_filename_field' ), 10, 2 );
		add_filter( 'attachment_fields_to_save', array( __CLASS__, 'save_filename_field' ), 10, 2 );
		add_action( 'post_updated', array( __CLASS__, 'on_post_updated' ), 10, 3 );

		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_seomr_bulk', array( __CLASS__, 'ajax_bulk' ) );
		add_filter( 'bulk_actions-upload', array( __CLASS__, 'register_bulk_action' ) );
		add_filter( 'handle_bulk_actions-upload', array( __CLASS__, 'handle_bulk_action' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'bulk_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SEOMR_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/* ---------------------------------------------------------------------
	 * Manual rename field (media modal + Edit Media screen)
	 * ------------------------------------------------------------------- */

	private static function can_rename( $id ) {
		return SEOMR_Settings::get( 'manual_rename' ) && current_user_can( 'edit_post', $id ) && SEOMR_Settings::user_allowed();
	}

	public static function add_filename_field( $fields, $post ) {
		if ( ! self::can_rename( $post->ID ) ) {
			return $fields;
		}
		$file = get_attached_file( $post->ID, true );
		if ( ! $file ) {
			return $fields;
		}
		list( $stem, $ext ) = SEOMR_Namer::split_filename( wp_basename( $file ) );

		$fields['seomr_filename'] = array(
			'label' => __( 'File name', 'seo-media-rename' ),
			'input' => 'html',
			'html'  => sprintf(
				'<span style="display:flex;align-items:center;gap:6px;"><input type="text" class="text" style="flex:1 1 auto;min-width:0;width:auto;" id="attachments-%1$d-seomr_filename" name="attachments[%1$d][seomr_filename]" value="%2$s" />%3$s</span>',
				$post->ID,
				esc_attr( $stem ),
				'' !== $ext ? '<code style="flex:none;">.' . esc_html( SEOMR_Namer::normalize_ext( $ext ) ) . '</code>' : ''
			),
			'helps' => __( 'Change this to rename the file and all its sizes on the server.', 'seo-media-rename' ),
		);
		return $fields;
	}

	public static function save_filename_field( $post, $attachment ) {
		if ( ! isset( $attachment['seomr_filename'] ) ) {
			return $post;
		}
		$id = (int) $post['ID'];
		if ( ! self::can_rename( $id ) ) {
			return $post;
		}
		$file = get_attached_file( $id, true );
		if ( ! $file ) {
			return $post;
		}
		list( $stem, $ext ) = SEOMR_Namer::split_filename( wp_basename( $file ) );
		$requested          = trim( wp_unslash( (string) $attachment['seomr_filename'] ) );
		if ( '' === $requested || $requested === $stem ) {
			return $post;
		}

		$base = SEOMR_Namer::truncate( SEOMR_Namer::slugify( $requested ) );
		if ( '' === $base ) {
			$post['errors']['seomr_filename']['errors'][] = __( 'That file name is not valid.', 'seo-media-rename' );
			return $post;
		}

		if ( '' === (string) get_post_meta( $id, SEOMR_File_Renamer::ORIGINAL_META, true ) ) {
			$meta = wp_get_attachment_metadata( $id );
			$old  = SEOMR_File_Renamer::base_name( is_array( $meta ) ? $meta : array(), $file );
			update_post_meta( $id, SEOMR_File_Renamer::ORIGINAL_META, $old . ( '' !== $ext ? '.' . $ext : '' ) );
		}

		$result = SEOMR_File_Renamer::rename( $id, $base, SEOMR_Namer::normalize_ext( $ext ) );
		if ( is_wp_error( $result ) ) {
			$post['errors']['seomr_filename']['errors'][] = $result->get_error_message();
		} elseif ( ! empty( $result['post_name'] ) ) {
			// The caller saves $post afterwards; keep it from restoring the old slug.
			$post['post_name'] = $result['post_name'];
		}
		return $post;
	}

	/* ---------------------------------------------------------------------
	 * Rename attached media when the parent post's title / slug changes
	 * ------------------------------------------------------------------- */

	public static function on_post_updated( $post_id, $after, $before ) {
		if ( ! SEOMR_Settings::get( 'rename_on_post_update' ) ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( in_array( $after->post_type, array( 'attachment', 'revision', 'nav_menu_item' ), true ) ) {
			return;
		}
		if ( in_array( $after->post_status, array( 'auto-draft', 'trash' ), true ) ) {
			return;
		}
		if ( $after->post_title === $before->post_title && $after->post_name === $before->post_name ) {
			return;
		}
		if ( ! SEOMR_Settings::post_type_allowed( $after ) || ! SEOMR_Settings::user_allowed() ) {
			return;
		}

		$children = get_children(
			array(
				'post_parent' => $post_id,
				'post_type'   => 'attachment',
				'numberposts' => 100,
				'fields'      => 'ids',
			)
		);
		foreach ( (array) $children as $child_id ) {
			SEOMR_File_Renamer::rename_by_rules( (int) $child_id );
		}
	}

	/* ---------------------------------------------------------------------
	 * Media Library (list view) bulk action
	 * ------------------------------------------------------------------- */

	public static function register_bulk_action( $actions ) {
		if ( SEOMR_Settings::user_allowed() ) {
			$actions['seomr_apply_rules'] = __( 'Rename using SEO rules', 'seo-media-rename' );
		}
		return $actions;
	}

	public static function handle_bulk_action( $redirect, $action, $ids ) {
		if ( 'seomr_apply_rules' !== $action || ! SEOMR_Settings::user_allowed() ) {
			return $redirect;
		}
		$renamed = 0;
		$failed  = 0;
		foreach ( (array) $ids as $id ) {
			if ( ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$result = SEOMR_File_Renamer::rename_by_rules( (int) $id );
			if ( is_wp_error( $result ) ) {
				++$failed;
			} elseif ( 'renamed' === $result['status'] ) {
				++$renamed;
			}
		}
		return add_query_arg(
			array(
				'seomr_renamed' => $renamed,
				'seomr_failed'  => $failed,
			),
			remove_query_arg( array( 'seomr_renamed', 'seomr_failed' ), $redirect )
		);
	}

	public static function bulk_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['seomr_renamed'] ) ) {
			return;
		}
		$renamed = absint( $_GET['seomr_renamed'] );
		$failed  = isset( $_GET['seomr_failed'] ) ? absint( $_GET['seomr_failed'] ) : 0;
		// phpcs:enable
		/* translators: %d: number of files */
		$msg = sprintf( _n( '%d file renamed.', '%d files renamed.', $renamed, 'seo-media-rename' ), $renamed );
		if ( $failed ) {
			/* translators: %d: number of files */
			$msg .= ' ' . sprintf( _n( '%d file could not be renamed.', '%d files could not be renamed.', $failed, 'seo-media-rename' ), $failed );
		}
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', $failed ? 'warning' : 'success', esc_html( $msg ) );
	}

	/* ---------------------------------------------------------------------
	 * Bulk rename of the whole library (AJAX, in batches)
	 * ------------------------------------------------------------------- */

	public static function ajax_bulk() {
		check_ajax_referer( 'seomr_bulk', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seo-media-rename' ) ), 403 );
		}

		$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		$dry    = ! empty( $_POST['dry_run'] );
		$batch  = (int) apply_filters( 'seomr_bulk_batch_size', 10 );

		$query = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'posts_per_page' => $batch,
				'offset'         => $offset,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
			)
		);

		$rows = array();
		foreach ( $query->posts as $id ) {
			$result = SEOMR_File_Renamer::rename_by_rules( (int) $id, $dry );
			if ( is_wp_error( $result ) ) {
				$file   = get_attached_file( $id, true );
				$result = array(
					'status'  => 'error',
					'old'     => $file ? wp_basename( $file ) : '',
					'new'     => '',
					'message' => $result->get_error_message(),
				);
			}
			$rows[] = array(
				'id'      => (int) $id,
				'edit'    => get_edit_post_link( $id, 'raw' ),
				'status'  => $result['status'],
				'old'     => $result['old'],
				'new'     => $result['new'],
				'message' => isset( $result['message'] ) ? $result['message'] : '',
			);
		}

		$next = $offset + count( $query->posts );
		wp_send_json_success(
			array(
				'rows'  => $rows,
				'next'  => $next,
				'total' => (int) $query->found_posts,
				'done'  => empty( $query->posts ) || $next >= (int) $query->found_posts,
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Settings page
	 * ------------------------------------------------------------------- */

	public static function menu() {
		add_media_page(
			__( 'SEO Media Rename', 'seo-media-rename' ),
			__( 'SEO Rename', 'seo-media-rename' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function action_links( $links ) {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'upload.php?page=' . self::PAGE ) ), esc_html__( 'Settings', 'seo-media-rename' ) )
		);
		return $links;
	}

	public static function assets( $hook ) {
		if ( 'media_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'seomr-admin', SEOMR_URL . 'assets/admin.css', array(), SEOMR_VERSION );
		wp_enqueue_script( 'seomr-admin', SEOMR_URL . 'assets/admin.js', array( 'jquery' ), SEOMR_VERSION, true );
		wp_localize_script(
			'seomr-admin',
			'SEOMR_BULK',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'seomr_bulk' ),
				'i18n'    => array(
					'confirm'  => __( 'This renames files on your server and updates links in your content. Make sure you have a backup. Continue?', 'seo-media-rename' ),
					/* translators: 1: number of files processed so far, 2: total number of files */
					'progress' => __( 'Processed %1$d of %2$d', 'seo-media-rename' ),
					'done'     => __( 'Finished.', 'seo-media-rename' ),
					'stopped'  => __( 'Stopped.', 'seo-media-rename' ),
					'error'    => __( 'The request failed. Try again, or lower the batch size.', 'seo-media-rename' ),
					'statuses' => array(
						'renamed'   => __( 'Renamed', 'seo-media-rename' ),
						'preview'   => __( 'Will rename', 'seo-media-rename' ),
						'unchanged' => __( 'Already OK', 'seo-media-rename' ),
						'skipped'   => __( 'Skipped', 'seo-media-rename' ),
						'error'     => __( 'Error', 'seo-media-rename' ),
					),
				),
			)
		);
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab = ( isset( $_GET['tab'] ) && 'bulk' === $_GET['tab'] ) ? 'bulk' : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$url = admin_url( 'upload.php?page=' . self::PAGE );
		?>
		<div class="wrap seomr-wrap">
			<h1><?php esc_html_e( 'SEO Media Rename', 'seo-media-rename' ); ?></h1>
			<nav class="nav-tab-wrapper">
				<a href="<?php echo esc_url( $url ); ?>" class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Settings', 'seo-media-rename' ); ?></a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'bulk', $url ) ); ?>" class="nav-tab <?php echo 'bulk' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Rename existing media', 'seo-media-rename' ); ?></a>
			</nav>
			<?php 'bulk' === $tab ? self::render_bulk() : self::render_settings(); ?>
		</div>
		<?php
	}

	private static function render_settings() {
		$s = SEOMR_Settings::all();
		?>
		<form method="post" action="options.php">
			<?php settings_fields( SEOMR_Settings::GROUP ); ?>

			<h2><?php esc_html_e( 'File naming', 'seo-media-rename' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				self::checkbox( 'enabled', __( 'Rename on upload', 'seo-media-rename' ), __( 'Apply the naming pattern and clean-up rules to every new upload.', 'seo-media-rename' ) );
				?>
				<tr>
					<th scope="row"><label for="seomr-pattern"><?php esc_html_e( 'Naming pattern', 'seo-media-rename' ); ?></label></th>
					<td>
						<input type="text" id="seomr-pattern" class="large-text code" name="<?php echo esc_attr( SEOMR_Settings::OPTION ); ?>[pattern]" value="<?php echo esc_attr( $s['pattern'] ); ?>" />
						<p class="description">
							<?php esc_html_e( 'Combine tokens and your own text. Empty tokens are dropped. Examples:', 'seo-media-rename' ); ?>
							<code>{post_title}-{filename}</code>, <code>{site_url}-{post_title}-{filename}-{date}</code>, <code>{sku}-{post_slug}</code>
						</p>
						<p class="description seomr-preview">
							<?php
							/* translators: 1: example original name, 2: example post title */
							printf( esc_html__( 'Preview: uploading %1$s to a post titled %2$s gives', 'seo-media-rename' ), '<code>Café Photo.JPEG</code>', '<code>Hello World: My First Post</code>' );
							echo ' <strong><code>' . esc_html( self::preview() ) . '</code></strong>';
							?>
						</p>
						<details class="seomr-tokens">
							<summary><?php esc_html_e( 'Available tokens', 'seo-media-rename' ); ?></summary>
							<table class="widefat striped">
								<?php foreach ( SEOMR_Namer::tokens() as $token => $desc ) : ?>
									<tr><td><code><?php echo esc_html( $token ); ?></code></td><td><?php echo esc_html( $desc ); ?></td></tr>
								<?php endforeach; ?>
							</table>
						</details>
					</td>
				</tr>
				<?php
				self::text( 'custom_text', __( 'Custom text', 'seo-media-rename' ), __( 'Used by the {custom} token.', 'seo-media-rename' ) );
				self::text( 'date_format', __( 'Date format', 'seo-media-rename' ), __( 'PHP date format used by {date} and {today}, e.g. Y-m-d or Y-m.', 'seo-media-rename' ), 'regular-text code' );
				self::select(
					'separator',
					__( 'Word separator', 'seo-media-rename' ),
					array(
						'-' => __( 'Hyphen (recommended by Google): my-photo.jpg', 'seo-media-rename' ),
						'_' => __( 'Underscore: my_photo.jpg', 'seo-media-rename' ),
					)
				);
				self::number( 'max_length', __( 'Maximum length', 'seo-media-rename' ), __( 'Characters, without extension. 0 = no limit.', 'seo-media-rename' ) );
				?>
			</table>

			<h2><?php esc_html_e( 'Clean-up', 'seo-media-rename' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				self::checkbox( 'remove_accents', __( 'Remove accents', 'seo-media-rename' ), __( 'café.jpg → cafe.jpg, résumé.pdf → resume.pdf', 'seo-media-rename' ) );
				self::checkbox( 'remove_special', __( 'Remove special characters', 'seo-media-rename' ), __( 'Keep only letters and numbers; spaces and symbols become the separator.', 'seo-media-rename' ) );
				self::checkbox( 'lowercase', __( 'Lowercase', 'seo-media-rename' ), __( 'My-Photo.JPG → my-photo.jpg', 'seo-media-rename' ) );
				self::checkbox( 'jpeg_to_jpg', __( 'Convert .jpeg to .jpg', 'seo-media-rename' ), __( 'Use the standard .jpg extension for JPEG images.', 'seo-media-rename' ) );
				?>
			</table>

			<h2><?php esc_html_e( 'When a file is renamed', 'seo-media-rename' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				self::checkbox( 'update_slug', __( 'Update permalink', 'seo-media-rename' ), __( 'Set the attachment page slug to match the new file name.', 'seo-media-rename' ) );
				self::checkbox( 'update_references', __( 'Update links in content', 'seo-media-rename' ), __( 'When an existing file is renamed, replace its old URLs (all sizes) in posts, pages and custom fields.', 'seo-media-rename' ) );
				self::checkbox( 'manual_rename', __( 'Manual rename field', 'seo-media-rename' ), __( 'Show an editable "File name" field in the media modal and on the Edit Media screen.', 'seo-media-rename' ) );
				self::checkbox( 'rename_on_post_update', __( 'Rename on post update', 'seo-media-rename' ), __( 'When a post\'s title or slug changes, re-apply the pattern to the media attached to it.', 'seo-media-rename' ) );
				?>
			</table>

			<h2><?php esc_html_e( 'Image SEO: title & ALT text', 'seo-media-rename' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				self::select( 'title_source', __( 'Media title on upload', 'seo-media-rename' ), SEOMR_Settings::meta_sources( true ) );
				self::select( 'alt_source', __( 'ALT text on upload', 'seo-media-rename' ), SEOMR_Settings::meta_sources( false ) );
				self::checkbox( 'title_case', __( 'Capitalise words', 'seo-media-rename' ), __( 'sunset-over-sea.jpg → "Sunset Over Sea"', 'seo-media-rename' ) );
				?>
			</table>

			<h2><?php esc_html_e( 'Filters', 'seo-media-rename' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				self::checkbox( 'ignore_no_ext', __( 'Skip files without extension', 'seo-media-rename' ), '' );
				self::text( 'ignore_extensions', __( 'Skip these extensions', 'seo-media-rename' ), __( 'Comma separated, e.g. svg, zip, pdf', 'seo-media-rename' ) );
				self::text( 'ignore_contains', __( 'Skip names containing', 'seo-media-rename' ), __( 'Comma separated, e.g. logo, favicon, do-not-rename', 'seo-media-rename' ) );
				?>
			</table>

			<h2><?php esc_html_e( 'Restrictions', 'seo-media-rename' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				self::checklist( 'allowed_roles', __( 'Only for these roles', 'seo-media-rename' ), array_map( 'translate_user_role', wp_roles()->get_names() ), __( 'Leave all unticked to allow every role.', 'seo-media-rename' ) );
				self::checklist( 'allowed_post_types', __( 'Only for media uploaded to', 'seo-media-rename' ), SEOMR_Settings::selectable_post_types(), __( 'Leave all unticked to allow every post type.', 'seo-media-rename' ) );
				self::checkbox( 'include_unattached', __( 'Unattached uploads', 'seo-media-rename' ), __( 'Also rename files uploaded directly to the Media Library (not to a post).', 'seo-media-rename' ) );
				?>
			</table>

			<?php submit_button(); ?>
		</form>
		<?php
	}

	private static function render_bulk() {
		$counts = wp_count_attachments();
		$count  = (int) array_sum( (array) $counts ) - (int) ( isset( $counts->trash ) ? $counts->trash : 0 );
		?>
		<div class="notice notice-warning inline"><p>
			<strong><?php esc_html_e( 'Back up your database and uploads folder first.', 'seo-media-rename' ); ?></strong>
			<?php esc_html_e( 'This applies your current naming pattern to existing files, renames them on the server and (if enabled) updates links to them in your content. Run a preview first.', 'seo-media-rename' ); ?>
		</p></div>
		<p>
			<?php
			/* translators: %d: number of media items */
			printf( esc_html__( 'Your library has %d media items.', 'seo-media-rename' ), (int) $count );
			?>
			<?php esc_html_e( 'To rename only some files, use the "Rename using SEO rules" bulk action in Media → Library (list view).', 'seo-media-rename' ); ?>
		</p>
		<p>
			<label><input type="checkbox" id="seomr-dry" checked /> <?php esc_html_e( 'Preview only (don\'t rename anything)', 'seo-media-rename' ); ?></label>
			&nbsp; <label><input type="checkbox" id="seomr-hide-ok" checked /> <?php esc_html_e( 'Hide files that need no change', 'seo-media-rename' ); ?></label>
		</p>
		<p>
			<button type="button" class="button button-primary" id="seomr-start"><?php esc_html_e( 'Start', 'seo-media-rename' ); ?></button>
			<button type="button" class="button" id="seomr-stop" disabled><?php esc_html_e( 'Stop', 'seo-media-rename' ); ?></button>
			<span id="seomr-progress" class="seomr-progress" aria-live="polite"></span>
		</p>
		<table class="widefat striped seomr-results" id="seomr-results">
			<thead><tr>
				<th><?php esc_html_e( 'ID', 'seo-media-rename' ); ?></th>
				<th><?php esc_html_e( 'Current name', 'seo-media-rename' ); ?></th>
				<th><?php esc_html_e( 'New name', 'seo-media-rename' ); ?></th>
				<th><?php esc_html_e( 'Status', 'seo-media-rename' ); ?></th>
			</tr></thead>
			<tbody></tbody>
		</table>
		<?php
	}

	private static function preview() {
		$post = new WP_Post(
			(object) array(
				'ID'          => 0,
				'post_title'  => 'Hello World: My First Post',
				'post_name'   => 'hello-world-my-first-post',
				'post_type'   => 'post',
				'post_status' => 'publish',
			)
		);
		$user = wp_get_current_user();
		$gen  = SEOMR_Namer::generate( 'Café Photo', 'JPEG', $post, $user->exists() ? $user : null, time() );
		if ( null === $gen ) {
			return __( '(skipped by your filters)', 'seo-media-rename' );
		}
		return $gen['base'] . ( '' !== $gen['ext'] ? '.' . $gen['ext'] : '' );
	}

	/* ---------------------------------------------------------------------
	 * Field helpers
	 * ------------------------------------------------------------------- */

	private static function name( $key ) {
		return SEOMR_Settings::OPTION . '[' . $key . ']';
	}

	private static function checkbox( $key, $label, $desc ) {
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $label ); ?></th>
			<td><label>
				<input type="checkbox" name="<?php echo esc_attr( self::name( $key ) ); ?>" value="1" <?php checked( (bool) SEOMR_Settings::get( $key ) ); ?> />
				<?php echo esc_html( $desc ); ?>
			</label></td>
		</tr>
		<?php
	}

	private static function text( $key, $label, $desc, $class = 'regular-text' ) {
		?>
		<tr>
			<th scope="row"><label for="seomr-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<input type="text" id="seomr-<?php echo esc_attr( $key ); ?>" class="<?php echo esc_attr( $class ); ?>" name="<?php echo esc_attr( self::name( $key ) ); ?>" value="<?php echo esc_attr( SEOMR_Settings::get( $key ) ); ?>" />
				<?php if ( $desc ) : ?><p class="description"><?php echo esc_html( $desc ); ?></p><?php endif; ?>
			</td>
		</tr>
		<?php
	}

	private static function number( $key, $label, $desc ) {
		?>
		<tr>
			<th scope="row"><label for="seomr-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<input type="number" min="0" max="200" id="seomr-<?php echo esc_attr( $key ); ?>" class="small-text" name="<?php echo esc_attr( self::name( $key ) ); ?>" value="<?php echo esc_attr( SEOMR_Settings::get( $key ) ); ?>" />
				<p class="description"><?php echo esc_html( $desc ); ?></p>
			</td>
		</tr>
		<?php
	}

	private static function select( $key, $label, array $options ) {
		$current = SEOMR_Settings::get( $key );
		?>
		<tr>
			<th scope="row"><label for="seomr-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td><select id="seomr-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( self::name( $key ) ); ?>">
				<?php foreach ( $options as $value => $text ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( (string) $current, (string) $value ); ?>><?php echo esc_html( $text ); ?></option>
				<?php endforeach; ?>
			</select></td>
		</tr>
		<?php
	}

	private static function checklist( $key, $label, array $options, $desc ) {
		$current = (array) SEOMR_Settings::get( $key );
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $label ); ?></th>
			<td>
				<fieldset class="seomr-checklist">
					<?php foreach ( $options as $value => $text ) : ?>
						<label><input type="checkbox" name="<?php echo esc_attr( self::name( $key ) ); ?>[]" value="<?php echo esc_attr( $value ); ?>" <?php checked( in_array( $value, $current, true ) ); ?> /> <?php echo esc_html( $text ); ?></label>
					<?php endforeach; ?>
				</fieldset>
				<p class="description"><?php echo esc_html( $desc ); ?></p>
			</td>
		</tr>
		<?php
	}
}
