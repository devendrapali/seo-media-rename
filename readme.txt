=== SEO Media Rename ===
Contributors: devendrapali
Tags: rename, media, image seo, alt text, seo
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Give every uploaded file a clean, SEO-friendly name automatically, auto-fill ALT text and titles, and rename existing media without breaking links.

== Description ==

SEO Media Rename turns names like `IMG_4021.JPEG` or `Café Photo (1).png` into names like `exploring-the-great-outdoors.jpg`, based on rules you set once.

= Rename on upload =

Build file names from a pattern of tokens and your own text:

* `{filename}` – the original file name
* `{post_title}`, `{post_slug}`, `{post_id}`, `{post_type}`, `{category}` – the post the file is uploaded to
* `{sku}` – WooCommerce product SKU
* `{meta:KEY}` – any custom field of that post
* `{site_name}`, `{site_url}` – your site
* `{date}`, `{date:FORMAT}`, `{datetime}`, `{today}` – dates
* `{user_id}`, `{username}`, `{user_role}` – the uploader
* `{custom}` – a fixed text you choose

Example: pattern `{site_url}-{post_title}-{filename}-{date}` turns `dog.jpg`, uploaded to "Nice Dogs" on dogsforlife.com on 28 May 2024, into `dogsforlife-com-nice-dogs-dog-2024-05-28.jpg`.

If two files get the same name, WordPress adds `-1`, `-2`…

= Clean-up =

* Remove accents (`café.jpg` → `cafe.jpg`)
* Remove special characters
* Lowercase names
* Convert `.jpeg` to `.jpg`
* Hyphen or underscore separator, maximum length

= Image SEO =

* Set the attachment permalink to match the file name
* Auto-fill the media title and ALT text from the new name, the original name or the post title

= Existing media =

* Editable "File name" field in the media modal and on the Edit Media screen
* "Rename using SEO rules" bulk action in Media → Library (list view)
* Rename the whole library in batches, with a preview first (Media → SEO Rename → Rename existing media)
* Every size of an image is renamed, and old URLs are replaced in post content, excerpts and custom fields (serialized data and page-builder JSON stay valid)
* Optionally rename attached media again when a post's title or slug changes

= Control =

* Skip files without an extension, with certain extensions, or with names containing certain text
* Limit renaming to some user roles and to media uploaded to some post types

== Installation ==

1. Upload the `seo-media-rename` folder to `/wp-content/plugins/`.
2. Activate the plugin.
3. Go to Media → SEO Rename and set your naming pattern.

== Frequently Asked Questions ==

= Why does {post_title} come out empty in the block editor? =

A new post has no saved title yet. Save a draft before uploading, or turn on "Rename on post update" so the files are renamed when the post is saved with its title.

= Are links in widgets, theme options or cached page-builder CSS updated? =

Post content, excerpts and post custom fields are updated. Options and widgets are not, and page builders such as Elementor may need their CSS regenerated after a bulk rename.

= Does it work with files offloaded to S3/CDN? =

Only files that exist on the server can be renamed. Files that are offloaded are reported as errors and left unchanged.

= Can I undo a rename? =

The first file name is stored in the `_seomr_original_filename` custom field. Back up before running a bulk rename.

== Screenshots ==

1. Settings: build file names from a pattern, with a live preview of the result.
2. Clean-up, title & ALT text, filter and restriction options.
3. Rename existing media in bulk, with a preview before anything changes.
4. Editable "File name" field in the media modal.

== Developer hooks ==

* `seomr_token_value` ( $value, $token, $arg, $ctx ) – change a token's value or add your own tokens
* `seomr_generated_filename` ( $base, $ctx ) – change the final name
* `seomr_ignore_file` ( $ignore, $stem, $ext ) – skip a file
* `seomr_attachment_renamed` ( $id, $changed, $result ) – action after an existing file was renamed
* `seomr_bulk_batch_size` ( 10 ) – files per bulk request

== Changelog ==

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.0 =
First release.
