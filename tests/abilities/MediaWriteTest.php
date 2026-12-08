<?php
/**
 * Media writes: featured image by existing attachment id only; upload-media is
 * base64-hardened (no URL fetch, byte-sniffed mime allowlist, SVG rejected,
 * size-capped, filename sanitized, WordPress owns the path).
 *
 * This is the single most dangerous ability in the catalog - file upload is
 * exactly where competitors shipped SSRF, arbitrary-file-write, and RCE CVEs.
 * Every §6.2 control carries an explicit regression test here.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Abilities;

use AAFM\Tests\Support\QueryFaultInjector;
use AAFM\Tests\Support\SuspendedPostCache;
use AAFM\Tests\TestCase;
use WP_Error;
use WP_Post;

final class MediaWriteTest extends TestCase {

	// 1x1 transparent PNG.
	private const PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	/**
	 * Absolute paths written by upload tests, cleaned up in tear_down().
	 *
	 * @var array<int,string>
	 */
	private array $written_files = array();

	public function set_up(): void {
		parent::set_up();

		// Register categories + enabled abilities inside their gated init actions,
		// simulated by pushing the action name onto $wp_current_filter - the idiom WP
		// core's own ability test trait uses. do_action() on the core hook trips the
		// WPCS non-prefixed-hookname sniff (Phase 1 carried issue).
		$this->in_action( 'wp_abilities_api_categories_init', 'aafm_register_categories' );
		update_option( 'aafm_enabled_abilities', array( 'aafm/set-featured-image', 'aafm/upload-media', 'aafm/update-media', 'aafm/delete-media' ) );
		$this->in_action( 'wp_abilities_api_init', 'aafm_register_enabled_abilities' );

		// Record every file core's upload handler writes, before any attachment row exists. A test
		// whose attachment row is deleted, or never gets its file path, would otherwise leave the
		// file behind, because track_attachment_files() reads the path from the row.
		add_filter(
			'wp_handle_upload',
			function ( $upload ) {
				if ( is_array( $upload ) && isset( $upload['file'] ) && is_string( $upload['file'] ) && '' !== $upload['file'] ) {
					$this->written_files[] = $upload['file'];
				}
				return $upload;
			},
			PHP_INT_MAX
		);
	}

	public function tear_down(): void {
		// Remove any uploaded fixture bytes that leaked into the uploads dir.
		foreach ( $this->written_files as $file ) {
			if ( '' !== $file && file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
		$this->written_files = array();
		parent::tear_down();
	}

	/**
	 * Track an attachment's file (and its generated sub-sizes) for cleanup.
	 *
	 * @param int $attachment_id Attachment post id.
	 */
	private function track_attachment_files( int $attachment_id ): void {
		$file = get_attached_file( $attachment_id );
		if ( is_string( $file ) && '' !== $file ) {
			$this->written_files[] = $file;
		}
	}


	public function test_both_writes_are_in_registry_as_writes(): void {
		$registry = aafm_get_abilities_registry();

		$this->assertArrayHasKey( 'aafm/set-featured-image', $registry );
		$this->assertSame( 'writes', $registry['aafm/set-featured-image']['group'] );
		$this->assertSame( 'write', $registry['aafm/set-featured-image']['risk'] );

		$this->assertArrayHasKey( 'aafm/upload-media', $registry );
		$this->assertSame( 'writes', $registry['aafm/upload-media']['group'] );
		$this->assertSame( 'write', $registry['aafm/upload-media']['risk'] );

		// Both are additive writes (not destructive), annotated honestly.
		$featured = aafm_args_set_featured_image();
		$this->assertFalse( $featured['meta']['annotations']['readonly'] );
		$this->assertFalse( $featured['meta']['annotations']['destructive'] );

		$upload = aafm_args_upload_media();
		$this->assertFalse( $upload['meta']['annotations']['readonly'] );
		$this->assertFalse( $upload['meta']['annotations']['destructive'] );

		// Closed input schemas (the first anti-escalation layer).
		$this->assertFalse( $featured['input_schema']['additionalProperties'] );
		$this->assertFalse( $upload['input_schema']['additionalProperties'] );
	}


	/**
	 * (e) A caller who cannot edit the TARGET post cannot set its thumbnail.
	 */
	public function test_set_featured_image_requires_per_object_edit_and_audits_denial(): void {
		$owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$post  = self::factory()->post->create( array( 'post_author' => $owner ) );

		$this->acting_as( 'author' ); // a different author - cannot edit someone else's post.
		$this->assertFalse(
			wp_get_ability( 'aafm/set-featured-image' )->check_permissions(
				array(
					'post_id'       => $post,
					'attachment_id' => 1,
				)
			)
		);

		$denied    = aafm_query_activity( array( 'status' => 'denied' ) );
		$abilities = wp_list_pluck( $denied, 'ability' );
		$this->assertContains( 'aafm/set-featured-image', $abilities );
	}

	/**
	 * (e) A non-image / non-attachment id is rejected with a WP_Error and the
	 * thumbnail is never set.
	 */
	public function test_set_featured_image_rejects_non_image_attachment_id(): void {
		$this->acting_as( 'editor' );
		$post = self::factory()->post->create();

		// A plain post id (not an attachment) must be rejected.
		$plain = self::factory()->post->create();
		$out   = wp_get_ability( 'aafm/set-featured-image' )->execute(
			array(
				'post_id'       => $post,
				'attachment_id' => $plain,
			)
		);
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertFalse( has_post_thumbnail( $post ) );

		// A non-image attachment (e.g. a PDF) must also be rejected.
		$pdf  = self::factory()->attachment->create_object(
			array(
				'file'           => 'doc.pdf',
				'post_mime_type' => 'application/pdf',
				'post_status'    => 'inherit',
			)
		);
		$out2 = wp_get_ability( 'aafm/set-featured-image' )->execute(
			array(
				'post_id'       => $post,
				'attachment_id' => $pdf,
			)
		);
		$this->assertInstanceOf( WP_Error::class, $out2 );
		$this->assertFalse( has_post_thumbnail( $post ) );
	}

	/**
	 * A veto-true update_post_metadata filter makes set_post_thumbnail() return true while nothing
	 * is written; the row decides, so the ability returns the generic error.
	 */
	public function test_set_featured_image_vetoed_true_returns_the_generic_error(): void {
		$this->acting_as( 'editor' );
		$post  = self::factory()->post->create();
		$image = $this->image_attachment( null );
		$veto  = static fn( $check, $object_id, $meta_key ) => '_thumbnail_id' === $meta_key ? true : $check;
		add_filter( 'update_post_metadata', $veto, 10, 3 );
		$out   = wp_get_ability( 'aafm/set-featured-image' )->execute(
			array(
				'post_id'       => $post,
				'attachment_id' => $image,
			)
		);
		remove_filter( 'update_post_metadata', $veto, 10 );

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'aafm_error', $out->get_error_code() );
		$this->assertFalse( has_post_thumbnail( $post ) );
	}

	/**
	 * A row read after the call that fails returns the generic error. The counting run uses a twin
	 * post and image in the same starting state.
	 */
	public function test_set_featured_image_with_a_failed_read_after_the_call_returns_the_generic_error(): void {
		global $wpdb;
		$this->acting_as( 'editor' );
		$twin       = self::factory()->post->create();
		$twin_image = $this->image_attachment( null );
		$post       = self::factory()->post->create();
		$image      = $this->image_attachment( null );

		$reads = 0;
		$count = static function ( $query ) use ( $twin, &$reads ) {
			if ( false !== strpos( (string) $query, 'SELECT' ) && false !== strpos( (string) $query, "meta_key = '_thumbnail_id'" ) && false !== strpos( (string) $query, "post_id = {$twin}" ) ) {
				++$reads;
			}
			return $query;
		};
		add_filter( 'query', $count );
		$healthy = aafm_exec_set_featured_image(
			array(
				'post_id'       => $twin,
				'attachment_id' => $twin_image,
			)
		);
		remove_filter( 'query', $count );
		$this->assertSame( array( 'set' => true ), $healthy );
		$this->assertSame( 2, $reads, 'core existence check, then the row read after the call.' );

		QueryFaultInjector::reset_fired_count();
		$out = QueryFaultInjector::break_query_with_real_error(
			array( $wpdb->postmeta, 'SELECT', "meta_key = '_thumbnail_id'", "post_id = {$post}" ),
			static fn() => aafm_exec_set_featured_image(
				array(
					'post_id'       => $post,
					'attachment_id' => $image,
				)
			),
			$reads
		);

		$this->assertSame( 1, QueryFaultInjector::fired_count() );
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'aafm_error', $out->get_error_code() );
	}

	public function test_set_featured_image_sets_an_image_attachment(): void {
		$this->acting_as( 'editor' );
		$post  = self::factory()->post->create();
		$image = self::factory()->attachment->create_object(
			array(
				'file'           => 'photo.png',
				'post_mime_type' => 'image/png',
				'post_status'    => 'inherit',
			)
		);

		$out = wp_get_ability( 'aafm/set-featured-image' )->execute(
			array(
				'post_id'       => $post,
				'attachment_id' => $image,
			)
		);

		$this->assertTrue( $out['set'] );
		$this->assertSame( $image, (int) get_post_thumbnail_id( $post ) );
	}

	public function test_an_upload_with_no_alt_leaves_the_alt_text_empty(): void {
		$this->acting_as( 'administrator' );
		$bytes = (string) file_get_contents( DIR_TESTDATA . '/images/canola.jpg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local test fixture.

		$res = aafm_finish_media_upload( $bytes, 'zzb-local.jpg', null );

		$this->assertIsArray( $res );
		$this->assertSame( '', get_post_meta( (int) $res['attachment_id'], '_wp_attachment_image_alt', true ), 'A filename is not alt text, so none is invented.' );
		$this->assertArrayNotHasKey( 'alt_status', $res );
	}

	/**
	 * (a) A caller without upload_files is denied, and the denial is audited.
	 */
	public function test_upload_media_requires_upload_files_and_audits_denial(): void {
		$this->acting_as( 'subscriber' );
		$this->assertFalse(
			wp_get_ability( 'aafm/upload-media' )->check_permissions(
				array(
					'filename'    => 'pixel.png',
					'data_base64' => self::PNG_B64,
				)
			)
		);

		$denied    = aafm_query_activity( array( 'status' => 'denied' ) );
		$abilities = wp_list_pluck( $denied, 'ability' );
		$this->assertContains( 'aafm/upload-media', $abilities );
	}

	public function test_upload_media_author_is_allowed(): void {
		$this->acting_as( 'author' );
		$this->assertTrue(
			wp_get_ability( 'aafm/upload-media' )->check_permissions(
				array(
					'filename'    => 'pixel.png',
					'data_base64' => self::PNG_B64,
				)
			)
		);
	}


	/**
	 * (c) A valid small PNG is accepted and returns a redacted attachment with NO
	 * absolute server path.
	 */
	public function test_upload_media_accepts_valid_png_and_returns_redacted_attachment(): void {
		$this->acting_as( 'author' );
		$out = wp_get_ability( 'aafm/upload-media' )->execute(
			array(
				'filename'    => 'pixel.png',
				'data_base64' => self::PNG_B64,
				'alt'         => 'a single pixel',
			)
		);

		$this->assertIsArray( $out );
		$this->assertArrayHasKey( 'attachment_id', $out );
		$attachment_id = (int) $out['attachment_id'];
		$this->track_attachment_files( $attachment_id );

		$this->assertSame( 'image/png', get_post_mime_type( $attachment_id ) );
		$this->assertSame( 'a single pixel', get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );

		// The output is the redacted media shape - public URL only, never an
		// absolute server path or the raw _wp_attached_file value.
		$this->assertArrayHasKey( 'media', $out );
		$this->assertArrayHasKey( 'url', $out['media'] );
		$this->assertSame( $attachment_id, $out['media']['id'] );

		$json     = wp_json_encode( $out );
		$basedir  = wp_upload_dir()['basedir'];
		$relative = get_post_meta( $attachment_id, '_wp_attached_file', true );

		$this->assertStringNotContainsString( $basedir, (string) $json );
		$this->assertStringNotContainsString( ABSPATH, (string) $json );
		$this->assertArrayNotHasKey( 'file', $out['media'] );
		$this->assertArrayNotHasKey( 'path', $out['media'] );
		if ( is_string( $relative ) && '' !== $relative ) {
			$this->assertStringNotContainsString( $relative, (string) $json );
		}
	}


	/**
	 * A host without the PHP fileinfo extension must get a clean error, not a
	 * fatal "Class finfo not found". aafm_fileinfo_available() is filterable so
	 * this can be exercised without actually removing the extension.
	 */
	public function test_upload_media_errors_cleanly_when_fileinfo_is_unavailable(): void {
		$this->acting_as( 'author' );
		$before = $this->count_uploaded_files();

		$unavailable = static function () {
			return false;
		};
		add_filter( 'aafm_fileinfo_available', $unavailable );
		$out = wp_get_ability( 'aafm/upload-media' )->execute(
			array(
				'filename'    => 'pixel.png',
				'data_base64' => self::PNG_B64,
			)
		);
		remove_filter( 'aafm_fileinfo_available', $unavailable );

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( $before, $this->count_uploaded_files(), 'no file must be written when the type cannot be verified.' );
	}

	/**
	 * (b) SVG is rejected (XSS/script-capable) and NO file is written.
	 */
	public function test_upload_media_rejects_svg_and_writes_nothing(): void {
		$this->acting_as( 'author' );
		$before = $this->count_uploaded_files();

		// Building an SVG fixture to prove the upload rejects script-capable XML.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$svg = base64_encode( '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' );
		$out = wp_get_ability( 'aafm/upload-media' )->execute(
			array(
				'filename'    => 'x.svg',
				'data_base64' => $svg,
			)
		);

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( $before, $this->count_uploaded_files(), 'A rejected upload must not leave a file behind.' );
	}

	/**
	 * (b) A .php payload is rejected on its real (non-image) bytes and NO file is
	 * written - even though the caller named it shell.php with image intent.
	 */
	public function test_upload_media_rejects_php_payload_and_writes_nothing(): void {
		$this->acting_as( 'author' );
		$before = $this->count_uploaded_files();

		// Building a PHP-payload fixture to prove non-image bytes are rejected.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$php = base64_encode( "<?php echo 'pwned'; ?>" );
		$out = wp_get_ability( 'aafm/upload-media' )->execute(
			array(
				'filename'    => 'shell.php',
				'data_base64' => $php,
			)
		);

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( $before, $this->count_uploaded_files() );
	}

	/**
	 * Bad base64 is rejected before any write.
	 */
	public function test_upload_media_rejects_invalid_base64(): void {
		$this->acting_as( 'author' );
		$out = wp_get_ability( 'aafm/upload-media' )->execute(
			array(
				'filename'    => 'pixel.png',
				'data_base64' => 'not really base64 @@@@',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $out );
	}


	/**
	 * The supplied .jpg name is NOT trusted - PNG bytes are stored as the real
	 * type (png), proving the declared extension/mime can't drive the write.
	 */
	public function test_upload_media_normalizes_to_the_real_type_not_the_name(): void {
		$this->acting_as( 'author' );
		$out = wp_get_ability( 'aafm/upload-media' )->execute(
			array(
				'filename'    => 'liar.jpg',
				'data_base64' => self::PNG_B64,
			)
		);

		$this->assertIsArray( $out );
		$attachment_id = (int) $out['attachment_id'];
		$this->track_attachment_files( $attachment_id );

		$this->assertSame( 'image/png', get_post_mime_type( $attachment_id ) );
		// The stored filename carries the canonical .png extension, never .jpg.
		$file = get_attached_file( $attachment_id );
		$this->assertStringEndsWith( '.png', (string) $file );
	}

	/**
	 * (d) A path-traversal filename is neutralized - the file lands inside the
	 * uploads dir under a sanitized name, never outside it.
	 */
	public function test_upload_media_neutralizes_path_traversal_filename(): void {
		$this->acting_as( 'author' );
		$out = wp_get_ability( 'aafm/upload-media' )->execute(
			array(
				'filename'    => '../../../../evil.png',
				'data_base64' => self::PNG_B64,
			)
		);

		$this->assertIsArray( $out );
		$attachment_id = (int) $out['attachment_id'];
		$this->track_attachment_files( $attachment_id );

		$file    = (string) get_attached_file( $attachment_id );
		$basedir = wp_upload_dir()['basedir'];

		// The realpath stays confined to the uploads basedir (no traversal escape).
		$this->assertStringStartsWith( $basedir, $file );
		$this->assertStringNotContainsString( '..', $file );
		// The basename was sanitized - no traversal segments survive.
		$this->assertSame( basename( $file ), wp_basename( $file ) );
		$this->assertStringContainsString( 'evil', basename( $file ) );
		$instance = get_post( $attachment_id );
		$this->assertInstanceOf( WP_Post::class, $instance );
	}

	/**
	 * THE POINT OF THIS DELEGATION: a site owner's own wp_handle_sideload_prefilter hook must fire
	 * for an MCP upload, exactly as it would for wp-admin's own media uploader. Before this task,
	 * the upload path used wp_upload_bits() directly and referenced no upload filter at all, so a
	 * site owner who raises or lowers upload limits through this hook (the operator's own
	 * documented use case) was silently bypassed.
	 */
	public function test_upload_media_fires_the_sideload_prefilter_hook(): void {
		$this->acting_as( 'administrator' );

		$fired = false;
		add_filter(
			'wp_handle_sideload_prefilter',
			static function ( array $file ) use ( &$fired ): array {
				$fired = true;
				return $file;
			}
		);

		$out = wp_get_ability( 'aafm/upload-media' )->execute(
			array(
				'filename'    => 'test.png',
				'data_base64' => self::PNG_B64,
			)
		);

		$this->assertNotInstanceOf( WP_Error::class, $out );
		$this->track_attachment_files( (int) $out['attachment_id'] );
		$this->assertTrue( $fired, 'wp_handle_sideload_prefilter must fire for an MCP upload, the same as it would for wp-admin\'s own uploader.' );
	}

	/**
	 * A site owner narrowing the allowed types through wp_handle_sideload_overrides (the same
	 * mechanism WordPress core itself uses) must be respected - proving mechanics were genuinely
	 * delegated, not merely that a filter fires inertly.
	 *
	 * The override deliberately does NOT pass an empty array: WordPress's own wp_check_filetype()
	 * treats empty($mimes) as "no override" (empty(array()) is true in PHP) and silently falls back
	 * to the full default allow-list, which would make the override a no-op and the test pass for
	 * the wrong reason. A non-empty list that excludes png is what actually exercises the override.
	 */
	public function test_upload_media_respects_a_site_owners_sideload_mime_override(): void {
		$this->acting_as( 'administrator' );

		add_filter(
			'wp_handle_sideload_overrides',
			static function ( $overrides, array $file ): array {
				unset( $file );
				// A site owner locking uploads down to a type this plugin's own PNG upload is not.
				$overrides['mimes'] = array( 'txt' => 'text/plain' );
				return $overrides;
			},
			10,
			2
		);

		$out = wp_get_ability( 'aafm/upload-media' )->execute(
			array(
				'filename'    => 'test.png',
				'data_base64' => self::PNG_B64,
			)
		);

		$this->assertInstanceOf( WP_Error::class, $out, 'A site owner\'s own sideload override must be able to refuse an upload this plugin\'s own allow-list would otherwise accept.' );
	}

	/**
	 * Security regression.
	 *
	 * The finding as filed: media_handle_sideload() writes an IPTC/EXIF-derived caption straight
	 * into the attachment's post_content, and core's wp_read_image_metadata() applies only trim(),
	 * no HTML/JS stripping. Reproducing it directly (a real JPEG with an IPTC 2#120 caption of
	 * "<script>alert(1)</script>", driven through this exact ability) does NOT go red on the WP
	 * core installed in this environment (7.1): wp_read_image_metadata() itself unconditionally runs
	 * the whole metadata array through wp_kses_post_deep() (wp-admin/includes/image.php:1061) before
	 * ever returning it, regardless of the acting user's unfiltered_html capability, so the caption
	 * already comes back as "alert(1)" before media_handle_sideload() or this ability's own code
	 * ever sees it. A test driving the reported payload through the real path on this core version
	 * would pass with or without this fix and would prove nothing - a can-go-red check exists to
	 * catch exactly that, and it did.
	 *
	 * That upstream behavior is WP core's own implementation detail inside a private-in-spirit
	 * helper, not a documented contract this plugin can rely on, and this plugin's stated floor is
	 * WP 6.9 (not verifiable in this session - no 6.9 core checkout was available). The fix is
	 * applied anyway, matching aafm-update-media's own explicit policy at media.php:914, so this
	 * ability's guarantee does not depend on an upstream detail nobody promised. This test proves
	 * the fix on the case it is actually responsible for: content reaching post_content AFTER
	 * core's own sanitization pass, the shape a less careful third-party wp_read_image_metadata
	 * filter callback (or a future core change) could produce. It hooks the real, documented
	 * wp_read_image_metadata filter at a later priority than core's own processing to simulate that,
	 * rather than trying to defeat wp_kses_post_deep() through the real IPTC path, which cannot be
	 * done from this plugin's own execution context.
	 */
	public function test_upload_media_sanitizes_metadata_reintroduced_after_cores_own_pass(): void {
		$this->acting_as( 'administrator' );

		add_filter(
			'wp_read_image_metadata',
			static function ( $meta ) {
				$meta['caption'] = '<script>alert(1)</script>';
				return $meta;
			},
			PHP_INT_MAX
		);

		$out = wp_get_ability( 'aafm/upload-media' )->execute(
			array(
				'filename'    => 'test.png',
				'data_base64' => self::PNG_B64,
			)
		);

		$this->assertNotInstanceOf( WP_Error::class, $out );
		$attachment_id = (int) $out['attachment_id'];
		$this->track_attachment_files( $attachment_id );

		$stored_content = get_post_field( 'post_content', $attachment_id, 'raw' );
		$this->assertStringNotContainsString( '<script', $stored_content, 'content reintroduced after core\'s own sanitization pass must still be stripped by this plugin\'s own policy.' );
		$this->assertSame( wp_kses_post( '<script>alert(1)</script>' ), $stored_content, 'the stored content must be exactly what wp_kses_post() produces, matching the aafm-update-media sibling policy (media.php:914).' );
	}

	/**
	 * The caption resave after core's own sanitization pass was only
	 * checked via is_wp_error(), so a wp_insert_attachment_data filter reverting that resave
	 * would leave the un-renormalized, potentially unsafe caption in storage while this ability
	 * still reported success. This is the exact security gap the resave exists to close.
	 *
	 * Attachment writes never fire wp_insert_post_data - wp_insert_post() branches on post
	 * type and applies wp_insert_attachment_data instead (wp-includes/post.php), so the veto
	 * has to hook that filter or it never runs at all.
	 */
	public function test_upload_media_returns_an_error_when_the_caption_resave_is_vetoed(): void {
		$this->acting_as( 'administrator' );

		$unsafe = '<script>alert(1)</script>';
		add_filter(
			'wp_read_image_metadata',
			static function ( $meta ) use ( $unsafe ) {
				$meta['caption'] = $unsafe;
				return $meta;
			},
			PHP_INT_MAX
		);
		$veto = static function ( $data ) use ( $unsafe ) {
			$data['post_content'] = $unsafe;
			return $data;
		};
		add_filter( 'wp_insert_attachment_data', $veto, 20 );

		$out = wp_get_ability( 'aafm/upload-media' )->execute(
			array(
				'filename'    => 'test.png',
				'data_base64' => self::PNG_B64,
			)
		);

		remove_filter( 'wp_insert_attachment_data', $veto, 20 );

		$this->assertInstanceOf(
			WP_Error::class,
			$out,
			'A vetoed caption resave must return an error, not a success leaving the unsafe caption in storage.'
		);
	}

	/**
	 * Note: update_post_meta()'s return value for the caller's alt text was
	 * discarded outright, so a metadata filter vetoing that write must surface as a structured
	 * error, not a success response for an attachment whose alt text never actually landed.
	 */
	public function test_upload_media_returns_an_error_when_the_alt_write_is_vetoed(): void {
		$this->acting_as( 'administrator' );

		$veto = static fn() => true;
		add_filter( 'update_post_metadata', $veto, 10, 0 );
		$out  = wp_get_ability( 'aafm/upload-media' )->execute(
			array(
				'filename'    => 'test.png',
				'data_base64' => self::PNG_B64,
				'alt'         => 'a fox',
			)
		);
		remove_filter( 'update_post_metadata', $veto, 10 );

		$this->assertInstanceOf(
			WP_Error::class,
			$out,
			'A vetoed alt-text write must return an error, not a success claiming the alt text was saved.'
		);
	}

	public function test_update_media_is_in_registry_as_write(): void {
		$registry = aafm_get_abilities_registry();
		$this->assertArrayHasKey( 'aafm/update-media', $registry );
		$this->assertSame( 'writes', $registry['aafm/update-media']['group'] );
		$this->assertSame( 'write', $registry['aafm/update-media']['risk'] );
	}

	public function test_update_media_writes_fields(): void {
		$this->acting_as( 'administrator' );
		$att = self::factory()->attachment->create_object(
			'edit-me.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
			)
		);

		$out = wp_get_ability( 'aafm/update-media' )->execute(
			array(
				'attachment_id' => $att,
				'title'         => 'New Title',
				'alt'           => 'New Alt',
				'caption'       => 'New Caption',
				'description'   => 'New Description',
			)
		);

		$this->assertInstanceOf( WP_Post::class, get_post( $att ) );
		$this->assertSame( 'New Title', get_the_title( $att ) );
		$this->assertSame( 'New Alt', get_post_meta( $att, '_wp_attachment_image_alt', true ) );
		$this->assertSame( 'New Caption', get_post( $att )->post_excerpt );
		$this->assertSame( 'New Description', get_post( $att )->post_content );
		$this->assertSame( $att, $out['media']['id'] );
		$this->assertSame( 'New Title', $out['media']['title'] );
	}

	public function test_update_media_preserves_backslashes(): void {
		$this->acting_as( 'administrator' );
		$att = self::factory()->attachment->create_object(
			'slashes.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
			)
		);

		$value = 'A\\B path C:\\Users';

		$out = wp_get_ability( 'aafm/update-media' )->execute(
			array(
				'attachment_id' => $att,
				'title'         => $value,
				'description'   => $value,
			)
		);

		$this->assertIsArray( $out );
		// wp_update_post() unslashes its input, so without wp_slash() the literal
		// backslashes would be stripped on save. Assert they survive the round-trip.
		$fresh = get_post( $att );
		$this->assertSame( $value, $fresh->post_title );
		$this->assertSame( $value, $fresh->post_content );
	}

	public function test_update_media_requires_at_least_one_field(): void {
		$this->acting_as( 'administrator' );
		$att = self::factory()->attachment->create_object(
			'noop.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
			)
		);
		$out = wp_get_ability( 'aafm/update-media' )->execute( array( 'attachment_id' => $att ) );
		$this->assertInstanceOf( WP_Error::class, $out );
	}

	public function test_update_media_denied_for_non_editor(): void {
		// Author cannot edit_post() an attachment owned by someone else.
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$att   = self::factory()->attachment->create_object(
			'owned.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_author'    => $admin,
			)
		);
		$this->acting_as( 'author' );
		$this->assertFalse(
			wp_get_ability( 'aafm/update-media' )->check_permissions( array( 'attachment_id' => $att ) )
		);
	}

	public function test_update_media_rejects_non_attachment_id(): void {
		$this->acting_as( 'administrator' );
		$post = self::factory()->post->create();
		$this->assertFalse(
			wp_get_ability( 'aafm/update-media' )->check_permissions( array( 'attachment_id' => $post ) )
		);
	}

	/**
	 * The post-field write was only checked via is_wp_error(), so a
	 * wp_insert_attachment_data filter reverting the title must surface as a structured error,
	 * not a success response claiming the new title was saved.
	 *
	 * Attachment writes never fire wp_insert_post_data - wp_insert_post() branches on post
	 * type and applies wp_insert_attachment_data instead (wp-includes/post.php), so the veto
	 * has to hook that filter or it never runs at all.
	 */
	public function test_update_media_returns_an_error_when_a_post_field_write_is_vetoed(): void {
		$this->acting_as( 'administrator' );
		$att = self::factory()->attachment->create_object(
			'vetoed-title.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_title'     => 'Old Title',
			)
		);

		$veto = static function ( $data ) {
			$data['post_title'] = 'Old Title';
			return $data;
		};
		add_filter( 'wp_insert_attachment_data', $veto );
		$out = wp_get_ability( 'aafm/update-media' )->execute(
			array(
				'attachment_id' => $att,
				'title'         => 'New Title',
			)
		);
		remove_filter( 'wp_insert_attachment_data', $veto );

		$this->assertInstanceOf(
			WP_Error::class,
			$out,
			'A vetoed title write must return an error, not a success claiming the new title was saved.'
		);
	}

	/**
	 * Note: update_post_meta()'s return value for the alt text write was
	 * discarded outright, so a metadata filter vetoing that write must surface as a structured
	 * error, not a success response reporting the old alt text as though it were replaced.
	 */
	public function test_update_media_returns_an_error_when_the_alt_write_is_vetoed(): void {
		$this->acting_as( 'administrator' );
		$att = self::factory()->attachment->create_object(
			'vetoed-alt.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
			)
		);
		update_post_meta( $att, '_wp_attachment_image_alt', 'Old Alt' );

		$veto = static fn() => true;
		add_filter( 'update_post_metadata', $veto, 10, 0 );
		$out  = wp_get_ability( 'aafm/update-media' )->execute(
			array(
				'attachment_id' => $att,
				'alt'           => 'New Alt',
			)
		);
		remove_filter( 'update_post_metadata', $veto, 10 );

		$this->assertInstanceOf(
			WP_Error::class,
			$out,
			'A vetoed alt-text write must return an error, not a success claiming the new alt text was saved.'
		);
	}

	public function test_delete_media_is_in_registry_as_destructive_write(): void {
		$registry = aafm_get_abilities_registry();
		$this->assertArrayHasKey( 'aafm/delete-media', $registry );
		$this->assertSame( 'writes', $registry['aafm/delete-media']['group'] );
		$this->assertSame( 'destructive', $registry['aafm/delete-media']['risk'] );
	}

	public function test_delete_media_permanently_removes_attachment(): void {
		$this->acting_as( 'administrator' );
		$att = self::factory()->attachment->create_object(
			'gone.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
			)
		);

		$out = wp_get_ability( 'aafm/delete-media' )->execute( array( 'attachment_id' => $att ) );

		$this->assertTrue( $out['deleted'] );
		$this->assertSame( $att, $out['attachment_id'] );
		$this->assertNull( get_post( $att ) );
	}

	public function test_delete_media_denied_for_non_owner(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$att   = self::factory()->attachment->create_object(
			'protected.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_author'    => $admin,
			)
		);
		$this->acting_as( 'author' );
		$this->assertFalse(
			wp_get_ability( 'aafm/delete-media' )->check_permissions( array( 'attachment_id' => $att ) )
		);
	}

	public function test_delete_media_rejects_non_attachment_id(): void {
		$this->acting_as( 'administrator' );
		$post = self::factory()->post->create();
		$this->assertFalse(
			wp_get_ability( 'aafm/delete-media' )->check_permissions( array( 'attachment_id' => $post ) )
		);
	}

	public function test_media_writes_never_leak_path_and_sanitize_html(): void {
		$this->acting_as( 'administrator' );
		$att = self::factory()->attachment->create_object(
			'adv.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
			)
		);
		update_post_meta( $att, '_wp_attached_file', '2026/06/adv.jpg' );

		$out  = wp_get_ability( 'aafm/update-media' )->execute(
			array(
				'attachment_id' => $att,
				'description'   => 'safe <script>alert(1)</script> text',
			)
		);
		$json = (string) wp_json_encode( $out );

		// Description is wp_kses_post-sanitized: the script tag is stripped.
		$this->assertStringNotContainsString( '<script>', $json );

		// No server path / PII leaks in the rich write payload.
		$uploads = wp_get_upload_dir();
		$this->assertStringNotContainsString( $uploads['basedir'], $json );
		$this->assertStringNotContainsString( ABSPATH, $json );
		$this->assertStringNotContainsString( '_wp_attached_file', $json );
		$this->assertArrayNotHasKey( 'author_email', $out['media'] );
		$this->assertArrayNotHasKey( 'path', $out['media'] );
	}

	/**
	 * Count files currently under the uploads dir so a rejected upload can be
	 * proven to write nothing.
	 *
	 * @return int
	 */
	private function count_uploaded_files(): int {
		$basedir = wp_upload_dir()['basedir'];
		if ( ! is_dir( $basedir ) ) {
			return 0;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $basedir, \FilesystemIterator::SKIP_DOTS )
		);
		$count    = 0;
		foreach ( $iterator as $file ) {
			if ( $file->isFile() ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * An image attachment with image metadata, and optionally an alt row.
	 *
	 * @param string|null $alt Alt text to store, or null for no alt row.
	 * @return int Attachment id.
	 */
	private function image_attachment( ?string $alt ): int {
		$id = self::factory()->attachment->create_object(
			'fixture.png',
			0,
			array(
				'post_mime_type' => 'image/png',
				'post_type'      => 'attachment',
				'post_title'     => 'Fixture',
			)
		);
		wp_update_attachment_metadata(
			$id,
			array(
				'width'  => 10,
				'height' => 20,
				'file'   => 'fixture.png',
			)
		);
		if ( null !== $alt ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		}
		return $id;
	}

	/**
	 * Run $run with every post meta load query failed once $armed is true, in the given shape.
	 *
	 * @param string   $shape 'no-flush' or 'real-error'.
	 * @param bool     $armed By reference: the switch a hook flips.
	 * @param callable $run   Code to run.
	 * @param int      $fired By reference: how many queries were failed.
	 * @return mixed
	 */
	private function with_meta_load_fault( string $shape, bool &$armed, callable $run, int &$fired ) {
		global $wpdb;
		$fault      = static function ( string $query ) use ( $shape, &$armed, &$fired, $wpdb ): string {
			if ( ! $armed || false === strpos( $query, 'meta_key, meta_value FROM' ) || false === strpos( $query, $wpdb->postmeta ) ) {
				return $query;
			}
			++$fired;
			return 'no-flush' === $shape ? '' : str_replace( $wpdb->postmeta, $wpdb->postmeta . '_aafm_missing', $query );
		};
		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $fault );
		ob_start();
		try {
			return $run();
		} finally {
			ob_end_clean();
			remove_filter( 'query', $fault );
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * Both fault shapes, with and without an alt row, with and without cache addition suspended.
	 *
	 * @return iterable<string,array{0:string,1:?string,2:bool}>
	 */
	public function data_update_media_load_faults(): iterable {
		foreach ( array( 'no-flush', 'real-error' ) as $shape ) {
			yield "$shape, alt row" => array( $shape, 'kept', false );
			yield "$shape, no alt row" => array( $shape, null, false );
			yield "$shape, no alt row, cache addition suspended" => array( $shape, null, true );
		}
	}

	/**
	 * An update that omits alt, whose attachment metadata load fails while the response is built,
	 * returns the error instead of a payload with null or empty fields.
	 *
	 * @dataProvider data_update_media_load_faults
	 * @param string      $shape    Fault shape.
	 * @param string|null $alt      Stored alt, or null for none.
	 * @param bool        $suspend  Whether wp_suspend_cache_addition( true ) is set.
	 */
	public function test_update_media_with_its_metadata_load_faulted_returns_the_unconfirmed_error( string $shape, ?string $alt, bool $suspend ): void {
		$this->acting_as( 'editor' );
		$id    = $this->image_attachment( $alt );
		$armed = false;
		$fired = 0;
		$arm   = static function ( int $post_id ) use ( &$armed, $id ): void {
			if ( $post_id === $id ) {
				wp_cache_delete( $id, 'post_meta' );
				$armed = true;
			}
		};
		add_action( 'attachment_updated', $arm, PHP_INT_MAX );
		if ( $suspend ) {
			wp_suspend_cache_addition( true );
		}
		$result = $this->with_meta_load_fault(
			$shape,
			$armed,
			static function () use ( $id ) {
				return aafm_exec_update_media(
					array(
						'attachment_id' => $id,
						'title'         => 'Renamed',
					)
				);
			},
			$fired
		);
		if ( $suspend ) {
			wp_suspend_cache_addition( false );
		}
		remove_action( 'attachment_updated', $arm, PHP_INT_MAX );

		$this->assertGreaterThan( 0, $fired );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'aafm_media_write_unconfirmed', $result->get_error_code() );
	}

	public function test_update_media_alt_reports_alt_status(): void {
		$this->acting_as( 'editor' );
		$id = $this->image_attachment( 'old' );

		$with_alt = aafm_exec_update_media(
			array(
				'attachment_id' => $id,
				'alt'           => 'new',
			)
		);
		$this->assertIsArray( $with_alt );
		$this->assertArrayHasKey( 'alt_status', $with_alt );
		$this->assertSame( 'written', $with_alt['alt_status'] );
		$this->assertSame( 'new', $with_alt['media']['alt'] );

		$again = aafm_exec_update_media(
			array(
				'attachment_id' => $id,
				'alt'           => 'new',
			)
		);
		$this->assertSame( 'unchanged', $again['alt_status'] );

		$no_alt = aafm_exec_update_media(
			array(
				'attachment_id' => $id,
				'title'         => 'Other',
			)
		);
		$this->assertArrayNotHasKey( 'alt_status', $no_alt );
	}

	public function test_update_media_with_a_vetoed_alt_write_returns_the_unconfirmed_error(): void {
		$this->acting_as( 'editor' );
		$id   = $this->image_attachment( 'old' );
		$veto = static function ( $check, $object_id, $meta_key ) {
			return '_wp_attachment_image_alt' === $meta_key ? false : $check;
		};
		add_filter( 'update_post_metadata', $veto, 10, 3 );
		$result = aafm_exec_update_media(
			array(
				'attachment_id' => $id,
				'alt'           => 'new',
			)
		);
		remove_filter( 'update_post_metadata', $veto, 10 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'aafm_media_write_unconfirmed', $result->get_error_code() );
		$this->assertSame( 'The site refused or failed the write; read the key to see its current state.', $result->get_error_message() );
		$this->assertSame( 'old', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
	}

	/**
	 * An upload whose response read fails removes the attachment it created: the attachment
	 * count is the same before and after.
	 */
	public function test_an_upload_whose_response_read_fails_deletes_the_attachment_it_created(): void {
		global $wpdb;
		$this->acting_as( 'author' );
		$count   = static function () use ( $wpdb ): int {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type = %s', $wpdb->posts, 'attachment' ) );
		};
		$before  = $count();
		$armed   = false;
		$fired   = 0;
		$created = 0;
		$arm     = static function ( int $post_id ) use ( &$armed, &$created ): void {
			$created = $post_id;
			wp_cache_delete( $post_id, 'post_meta' );
			$armed = true;
		};
		// The last write of the upload tail is the alt; arm once its outcome is decided, so only
		// the response read fails.
		$on_outcome = static function ( $outcome, $target ) use ( $arm ): void {
			if ( '_wp_attachment_image_alt' === ( $target['key'] ?? '' ) ) {
				$arm( (int) $target['object_id'] );
			}
		};
		add_action( 'aafm_write_completed', $on_outcome, 10, 2 );
		$result = $this->with_meta_load_fault(
			'real-error',
			$armed,
			static function () {
				return wp_get_ability( 'aafm/upload-media' )->execute(
					array(
						'filename'    => 'pixel.png',
						'data_base64' => self::PNG_B64,
						'alt'         => 'a pixel',
					)
				);
			},
			$fired
		);
		remove_action( 'aafm_write_completed', $on_outcome, 10 );

		$this->assertGreaterThan( 0, $created, 'the upload created an attachment' );
		$this->assertGreaterThan( 0, $fired, 'the response read was faulted' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $before, $count(), 'the attachment the upload created is gone' );
	}

	public function test_an_upload_with_alt_reports_alt_status(): void {
		$this->acting_as( 'author' );
		$out = wp_get_ability( 'aafm/upload-media' )->execute(
			array(
				'filename'    => 'pixel.png',
				'data_base64' => self::PNG_B64,
				'alt'         => 'a pixel',
			)
		);

		$this->assertIsArray( $out );
		$this->track_attachment_files( (int) $out['attachment_id'] );
		$this->assertArrayHasKey( 'alt_status', $out );
		$this->assertSame( 'written', $out['alt_status'] );
	}

	/**
	 * Count attachments by a direct query.
	 *
	 * @return int
	 */
	private function attachment_count(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type = %s', $wpdb->posts, 'attachment' ) );
	}

	/**
	 * Record the id of the next attachment media_handle_sideload() creates.
	 *
	 * @param int $created By reference: the created attachment id.
	 * @return callable The listener, to remove afterwards.
	 */
	private function capture_created_attachment( int &$created ): callable {
		$listener = static function ( int $post_id ) use ( &$created ): void {
			$created = $post_id;
		};
		add_action( 'add_attachment', $listener );
		return $listener;
	}

	/**
	 * An upload whose response read fails deletes exactly the attachment it created, and returns
	 * the media error.
	 */
	public function test_a_failed_upload_deletes_only_the_attachment_it_created(): void {
		$this->acting_as( 'author' );
		$bystander = $this->image_attachment( 'bystander' );
		$before    = $this->attachment_count();
		$created   = 0;
		$capture   = $this->capture_created_attachment( $created );
		$armed     = false;
		$fired     = 0;
		$arm       = static function ( $outcome, $target ) use ( &$armed ): void {
			if ( '_wp_attachment_image_alt' === ( $target['key'] ?? '' ) ) {
				wp_cache_delete( (int) $target['object_id'], 'post_meta' );
				$armed = true;
			}
		};
		add_action( 'aafm_write_completed', $arm, 10, 2 );
		$result = $this->with_meta_load_fault(
			'real-error',
			$armed,
			static function () {
				return aafm_exec_upload_media(
					array(
						'filename'    => 'pixel.png',
						'data_base64' => self::PNG_B64,
						'alt'         => 'a pixel',
					)
				);
			},
			$fired
		);
		remove_action( 'aafm_write_completed', $arm, 10 );
		remove_action( 'add_attachment', $capture );

		$this->assertGreaterThan( 0, $created );
		$this->assertGreaterThan( 0, $fired );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'aafm_media_write_unconfirmed', $result->get_error_code() );
		$this->assertNull( get_post( $created ) );
		$this->assertInstanceOf( \WP_Post::class, get_post( $bystander ) );
		$this->assertSame( $before, $this->attachment_count() );
	}

	/**
	 * A throw after the attachment exists deletes it and reaches the caller unchanged.
	 */
	public function test_a_throw_after_the_sideload_deletes_the_attachment_and_is_rethrown(): void {
		$this->acting_as( 'author' );
		$bystander = $this->image_attachment( 'bystander' );
		$before    = $this->attachment_count();
		$created   = 0;
		$capture   = $this->capture_created_attachment( $created );
		$throw     = static function () {
			throw new \RuntimeException( 'sanitizer exploded' );
		};
		add_filter( 'sanitize_post_meta__wp_attachment_image_alt', $throw );

		$thrown = null;
		try {
			aafm_exec_upload_media(
				array(
					'filename'    => 'pixel.png',
					'data_base64' => self::PNG_B64,
					'alt'         => 'a pixel',
				)
			);
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		} finally {
			remove_filter( 'sanitize_post_meta__wp_attachment_image_alt', $throw );
			remove_action( 'add_attachment', $capture );
		}

		$this->assertInstanceOf( \RuntimeException::class, $thrown );
		$this->assertSame( 'sanitizer exploded', $thrown->getMessage() );
		$this->assertGreaterThan( 0, $created );
		$this->assertNull( get_post( $created ) );
		$this->assertInstanceOf( \WP_Post::class, get_post( $bystander ) );
		$this->assertSame( $before, $this->attachment_count() );
	}

	/**
	 * An alt value the site's sanitizer turns into an array fails validation in the helper. Each
	 * ability keeps the code it returned for that case before: upload-media aafm_error with its
	 * attachment deleted, update-media aafm_media_write_unconfirmed.
	 */
	public function test_an_alt_the_site_turns_into_an_array_keeps_each_abilitys_error_code(): void {
		$this->acting_as( 'editor' );
		$to_array = static function ( $value ) {
			return array( $value );
		};
		add_filter( 'sanitize_post_meta__wp_attachment_image_alt', $to_array );

		$id     = $this->image_attachment( 'old' );
		$update = aafm_exec_update_media(
			array(
				'attachment_id' => $id,
				'alt'           => 'new',
			)
		);

		$before  = $this->attachment_count();
		$created = 0;
		$capture = $this->capture_created_attachment( $created );
		$upload  = aafm_exec_upload_media(
			array(
				'filename'    => 'pixel.png',
				'data_base64' => self::PNG_B64,
				'alt'         => 'a pixel',
			)
		);
		remove_action( 'add_attachment', $capture );
		remove_filter( 'sanitize_post_meta__wp_attachment_image_alt', $to_array );

		$this->assertInstanceOf( \WP_Error::class, $update );
		$this->assertSame( 'aafm_media_write_unconfirmed', $update->get_error_code() );
		$this->assertInstanceOf( \WP_Error::class, $upload );
		$this->assertSame( 'aafm_error', $upload->get_error_code() );
		$this->assertNull( get_post( $created ) );
		$this->assertSame( $before, $this->attachment_count() );
	}

	/**
	 * An upload whose alt write the site refuses returns exactly the generic error, with no
	 * status in its data, and deletes the attachment it created.
	 */
	public function test_an_upload_whose_alt_write_is_refused_returns_the_generic_error(): void {
		$this->acting_as( 'author' );
		$bystander = $this->image_attachment( 'bystander' );
		$before    = $this->attachment_count();
		$created   = 0;
		$capture   = $this->capture_created_attachment( $created );
		$veto      = static function ( $check, $object_id, $meta_key ) {
			return '_wp_attachment_image_alt' === $meta_key ? false : $check;
		};
		add_filter( 'update_post_metadata', $veto, 10, 3 );
		$result = aafm_exec_upload_media(
			array(
				'filename'    => 'pixel.png',
				'data_base64' => self::PNG_B64,
				'alt'         => 'a pixel',
			)
		);
		remove_filter( 'update_post_metadata', $veto, 10 );
		remove_action( 'add_attachment', $capture );

		$generic = aafm_generic_error();
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $generic->get_error_code(), $result->get_error_code() );
		$this->assertSame( $generic->get_error_message(), $result->get_error_message() );
		$this->assertSame( $generic->get_error_data(), $result->get_error_data() );
		$this->assertGreaterThan( 0, $created );
		$this->assertNull( get_post( $created ) );
		$this->assertInstanceOf( \WP_Post::class, get_post( $bystander ) );
		$this->assertSame( $before, $this->attachment_count() );
	}

	/**
	 * When the cleanup itself throws, the caller still gets the original throw, the same instance.
	 */
	public function test_a_throw_from_the_cleanup_does_not_replace_the_original_throw(): void {
		$this->acting_as( 'author' );
		$bystander = $this->image_attachment( 'bystander' );
		$created   = 0;
		$capture   = $this->capture_created_attachment( $created );
		$original  = new \RuntimeException( 'sanitizer exploded' );
		$throw     = static function () use ( $original ) {
			throw $original;
		};
		$cleanup   = static function ( int $post_id ) use ( &$created ): void {
			if ( $post_id === $created ) {
				throw new \LogicException( 'cleanup exploded' );
			}
		};
		add_filter( 'sanitize_post_meta__wp_attachment_image_alt', $throw );
		add_action( 'delete_attachment', $cleanup );

		$thrown = null;
		try {
			aafm_exec_upload_media(
				array(
					'filename'    => 'pixel.png',
					'data_base64' => self::PNG_B64,
					'alt'         => 'a pixel',
				)
			);
		} catch ( \Throwable $e ) {
			$thrown = $e;
		} finally {
			remove_filter( 'sanitize_post_meta__wp_attachment_image_alt', $throw );
			remove_action( 'delete_attachment', $cleanup );
			remove_action( 'add_attachment', $capture );
		}

		$this->assertGreaterThan( 0, $created );
		$this->assertSame( $original, $thrown );
		$this->assertInstanceOf( \WP_Post::class, get_post( $bystander ) );
	}

	/**
	 * When the upload's first load of its own attachment reads another row, the upload returns
	 * the generic error, writes nothing to the attachment, and deletes the attachment row and
	 * its file.
	 */
	public function test_an_upload_whose_attachment_load_reads_another_row_deletes_the_attachment(): void {
		global $wpdb;
		$this->acting_as( 'author' );
		$bystander = $this->image_attachment( 'bystander' );
		$before    = $this->attachment_count();
		$created   = 0;
		$file      = '';
		$updates   = 0;
		$stage     = array();
		$armed     = null;
		$suspended = null;
		QueryFaultInjector::reset_fired_count();
		// Arm once core writes the new attachment's metadata. Cache additions are suspended from
		// there, so every load is a query, and the first load of the attachment after the sideload
		// has returned (the upload's own) reads the bystander's row.
		$arm = static function ( $data, $attachment_id ) use ( $wpdb, $bystander, &$created, &$file, &$updates, &$stage, &$armed, &$suspended ) {
			if ( null !== $armed || (int) $attachment_id === $bystander ) {
				return $data;
			}
			$created   = (int) $attachment_id;
			$file      = (string) get_attached_file( $created );
			$updates   = did_action( 'pre_post_update' );
			$suspended = wp_suspend_cache_addition();
			wp_suspend_cache_addition( true );
			SuspendedPostCache::wrap();
			wp_cache_delete( $created, 'posts' );
			$needle = sprintf( 'SELECT * FROM %1$s WHERE ID = %2$d LIMIT 1', $wpdb->posts, $created );
			$inner  = QueryFaultInjector::leak_row_filter(
				$needle,
				sprintf( 'SELECT * FROM %1$s WHERE ID = %2$d LIMIT 1', $wpdb->posts, $bystander ),
				1,
				true
			);
			$armed  = static function ( string $query ) use ( $needle, $inner, &$stage ): string {
				if ( $needle !== $query ) {
					return $query;
				}
				$trace = array_column( ( new \Exception() )->getTrace(), 'function' );
				if ( in_array( 'media_handle_sideload', $trace, true ) ) {
					return $query;
				}
				$fired = QueryFaultInjector::fired_count();
				$out   = $inner( $query );
				if ( QueryFaultInjector::fired_count() > $fired ) {
					$stage = $trace;
				}
				return $out;
			};
			add_filter( 'query', $armed );
			return $data;
		};
		add_filter( 'wp_update_attachment_metadata', $arm, 10, 2 );
		ob_start();
		try {
			$result = aafm_exec_upload_media(
				array(
					'filename'    => 'pixel.png',
					'data_base64' => self::PNG_B64,
				)
			);
		} finally {
			ob_end_clean();
			remove_filter( 'wp_update_attachment_metadata', $arm, 10 );
			if ( null !== $armed ) {
				remove_filter( 'query', $armed );
			}
			if ( null !== $suspended ) {
				wp_suspend_cache_addition( $suspended );
			}
			SuspendedPostCache::unwrap();
		}

		$this->assertGreaterThan( 0, $created, 'the upload created an attachment' );
		$this->assertSame( 1, QueryFaultInjector::fired_count(), 'the first load of the attachment was faulted once' );
		$this->assertContains( 'aafm_exact_object', $stage, 'the faulted load ran inside aafm_exact_object()' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'aafm_error', $result->get_error_code() );
		$this->assertSame( $updates, did_action( 'pre_post_update' ), 'no sanitize write reached the attachment' );
		wp_cache_delete( $created, 'posts' );
		$this->assertNull( get_post( $created ), 'the attachment row is gone' );
		$this->assertNotSame( '', $file );
		$this->assertFalse( file_exists( $file ), 'the attachment file is gone' );
		$this->assertSame( $before, $this->attachment_count() );
		$this->assertInstanceOf( WP_Post::class, get_post( $bystander ) );
	}

	/**
	 * Stored values against the id asked for, each with its literal answer (pm-plan item 2).
	 *
	 * @return array<string, array{0: mixed, 1: int, 2: bool}>
	 */
	public function stored_id_cases(): array {
		return array(
			'int 3'         => array( 3, 3, true ),
			"'3'"           => array( '3', 3, true ),
			"'03'"          => array( '03', 3, false ),
			"'3.0'"         => array( '3.0', 3, false ),
			"' 3'"          => array( ' 3', 3, false ),
			"'3 '"          => array( '3 ', 3, false ),
			'trailing "\n"' => array( "3\n", 3, false ),
			"'+3'"          => array( '+3', 3, false ),
			'float 3.0'     => array( 3.0, 3, false ),
			'NAN'           => array( NAN, 3, false ),
			'true for 1'    => array( true, 1, false ),
			"'' for 0"      => array( '', 0, false ),
			'null for 0'    => array( null, 0, false ),
			'array( 3 )'    => array( array( 3 ), 3, false ),
			"'012' for 12"  => array( '012', 12, false ),
		);
	}

	/**
	 * The shared id comparator accepts only the int itself or its decimal string.
	 *
	 * @dataProvider stored_id_cases
	 *
	 * @param mixed $stored   Stored value.
	 * @param int   $id       Id asked for.
	 * @param bool  $expected Literal answer.
	 */
	public function test_the_stored_id_comparator_accepts_only_the_exact_id( $stored, int $id, bool $expected ): void {
		$this->assertSame( $expected, aafm_stored_id_matches( $stored, $id ) );
	}

	/**
	 * Old _thumbnail_id rows that only a lossy cast reads as the requested image. '%d' is the
	 * image's id; 'id_one' asks the image to be created as id 1 for the serialized true row.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function lossy_thumbnail_rows(): array {
		return array(
			"'12.9'"  => array( '%d.9', false ),
			"'12abc'" => array( '%dabc', false ),
			"' 12'"   => array( ' %d', false ),
			"'012'"   => array( '0%d', false ),
			'true'    => array( 'b:1;', true ),
		);
	}

	/**
	 * UG-T4 (ledger s14w1-code-3): under a filter that vetoes the write, an old row that a lossy
	 * cast would read as the requested image does not confirm it; the read-back returns the
	 * generic error.
	 *
	 * @dataProvider lossy_thumbnail_rows
	 *
	 * @param string $raw    Raw meta_value planted for the old row.
	 * @param bool   $id_one Whether the image must be attachment 1.
	 */
	public function test_a_vetoed_featured_image_over_a_lossy_old_row_returns_the_generic_error( string $raw, bool $id_one ): void {
		global $wpdb;
		$this->acting_as( 'editor' );
		$post = self::factory()->post->create();
		if ( $id_one ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$this->assertNull( $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE ID = 1" ), 'Guard: post id 1 is free.' );
			$image = self::factory()->attachment->create_object(
				'fixture.png',
				0,
				array(
					'post_mime_type' => 'image/png',
					'post_type'      => 'attachment',
					'post_title'     => 'Fixture',
					'import_id'      => 1,
				)
			);
			wp_update_attachment_metadata(
				$image,
				array(
					'width'  => 10,
					'height' => 20,
					'file'   => 'fixture.png',
				)
			);
			$this->assertSame( 1, $image, 'Guard: the image is attachment 1.' );
		} else {
			$image = $this->image_attachment( null );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- planting the raw old row under test.
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $post,
				'meta_key'   => '_thumbnail_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => sprintf( $raw, $image ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		wp_cache_delete( $post, 'post_meta' );

		$veto = static fn( $check, $object_id, $meta_key ) => '_thumbnail_id' === $meta_key ? true : $check;
		add_filter( 'update_post_metadata', $veto, 10, 3 );
		$out  = wp_get_ability( 'aafm/set-featured-image' )->execute(
			array(
				'post_id'       => $post,
				'attachment_id' => $image,
			)
		);
		remove_filter( 'update_post_metadata', $veto, 10 );

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'aafm_error', $out->get_error_code() );
	}
}
