<?php
/**
 * AIOSEO per-plugin abilities (Wave 5 Slice B): aioseo-get-post, aioseo-update-post,
 * aioseo-get-head.
 *
 * AIOSEO is not installed on the test site, so the fixture forces the aioseo predicate active and
 * defines the minimal host signal (the aioseo() marker function + a stateful
 * AIOSEO\Plugin\Common\Models\Post model backed by AioseoStubStore + the rendered-head filter) via
 * stub_aioseo(). AIOSEO keeps post SEO in a custom table, reached through the Post model - never
 * post meta - so the read/write go through getPost()->set->save(), and the tests prove the write
 * targets the model store, never the _aioseo_* shadow meta, and never raw SQL.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Abilities;

use AAFM\Tests\TestCase;
use AAFM\Tests\IntegrationStubs;
use WP_Error;

final class AioseoTest extends TestCase {

	use IntegrationStubs;

	public function set_up(): void {
		parent::set_up();
		$this->force_integration( 'aioseo' );
		$this->stub_aioseo();
		aafm_flush_registry_cache();
		$this->register_aioseo();
	}

	public function tear_down(): void {
		$this->reset_integration_stubs();
		parent::tear_down();
	}

	/**
	 * Enable + register the AIOSEO set so the abilities can be invoked.
	 */
	private function register_aioseo(): void {
		$this->in_action( 'wp_abilities_api_categories_init', 'aafm_register_categories' );
		update_option(
			'aafm_enabled_abilities',
			array( 'aafm/aioseo-get-post', 'aafm/aioseo-update-post', 'aafm/aioseo-get-head' )
		);
		$this->in_action( 'wp_abilities_api_init', 'aafm_register_enabled_abilities' );
	}

	public function test_aioseo_update_then_get_round_trips_through_the_model(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		$payload = array(
			'post_id'             => $post_id,
			'title'               => 'AIO Title',
			'description'         => 'AIO description.',
			'canonical'           => 'https://example.com/aio-canonical',
			'og_title'            => 'AIO OG Title',
			'og_description'      => 'AIO OG description.',
			'og_image'            => 'https://example.com/aio-og.jpg',
			'twitter_title'       => 'AIO TW Title',
			'twitter_description' => 'AIO TW description.',
			'twitter_image'       => 'https://example.com/aio-tw.jpg',
			'robots_noindex'      => true,
			'robots_nofollow'     => true,
		);
		$res     = wp_get_ability( 'aafm/aioseo-update-post' )->execute( $payload );
		$this->assertNotInstanceOf( WP_Error::class, $res, 'A full AIOSEO write must succeed through the model.' );

		$read = wp_get_ability( 'aafm/aioseo-get-post' )->execute( array( 'post_id' => $post_id ) );
		$this->assertSame( 'aioseo', $read['plugin'] );
		$this->assertSame( 'AIO Title', $read['title'] );
		$this->assertSame( 'AIO description.', $read['description'] );
		$this->assertSame( 'https://example.com/aio-canonical', $read['canonical'] );
		$this->assertSame( 'AIO OG Title', $read['og_title'] );
		$this->assertSame( 'https://example.com/aio-og.jpg', $read['og_image'] );
		$this->assertTrue( $read['robots_noindex'] );
		$this->assertTrue( $read['robots_nofollow'] );
	}

	/**
	 * AIOSEO stores a title or description equal to the post type's default format as NULL (its
	 * checkForDefaultFormat), which reads back as empty. That is the write landing, not a miss: the
	 * call answers success, not the generic error.
	 */
	public function test_a_default_format_title_or_description_is_a_confirmed_write(): void {
		$admin_id                                     = $this->acting_as( 'administrator' );
		$post_id                                      = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );
		\AAFM\Tests\AioseoStubStore::$default_formats = array(
			'title'       => '#post_title #separator_sa #site_title',
			'description' => '#post_excerpt',
		);

		$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id'     => $post_id,
				'title'       => '#post_title #separator_sa #site_title',
				'description' => '#post_excerpt',
			)
		);

		$this->assertNotInstanceOf( WP_Error::class, $res, 'The write landed, so the call must not report a failure.' );
		$this->assertNull( \AAFM\Tests\AioseoStubStore::get( $post_id )['title'] ?? null, 'AIOSEO stored the default format as NULL.' );
		$this->assertNull( \AAFM\Tests\AioseoStubStore::get( $post_id )['description'] ?? null );

		// A value that is not the default format and does not persist is still a failure.
		\AAFM\Tests\AioseoStubStore::$save_should_fail = true;
		$miss = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id' => $post_id,
				'title'   => 'Custom title',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $miss );
	}

	/**
	 * A default-format write reads back empty, so the success answer says which fields took that path
	 * and why, or an agent reads the empty title as a failed write and retries (G-1). A normal write
	 * carries neither key.
	 */
	public function test_a_default_format_write_says_which_fields_use_the_default(): void {
		$admin_id                                     = $this->acting_as( 'administrator' );
		$title_format                                 = '#post_title #separator_sa #site_title';
		$description_format                           = '#post_excerpt';
		\AAFM\Tests\AioseoStubStore::$default_formats = array(
			'title'       => $title_format,
			'description' => $description_format,
		);
		$update                                       = wp_get_ability( 'aafm/aioseo-update-post' );
		$cases                                        = array(
			array(
				array( 'title' => $title_format ),
				array( 'title' ),
			),
			array(
				array( 'description' => $description_format ),
				array( 'description' ),
			),
			array(
				array(
					'title'       => $title_format,
					'description' => $description_format,
				),
				array( 'title', 'description' ),
			),
		);
		foreach ( $cases as list( $fields, $expected ) ) {
			$post_id = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );
			$res     = $update->execute( array( 'post_id' => $post_id ) + $fields );
			$this->assertIsArray( $res );
			$this->assertSame( $expected, $res['stored_as_default'] ?? null );
			$this->assertIsString( $res['note'] ?? null );
			$this->assertNotSame( '', $res['note'] );
		}

		// A normal write, and a mixed one where only the description is literal, name only what applies.
		$post_id = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );
		$normal  = $update->execute(
			array(
				'post_id'     => $post_id,
				'title'       => 'A custom title',
				'description' => 'A custom description.',
			)
		);
		$this->assertIsArray( $normal );
		$this->assertArrayNotHasKey( 'stored_as_default', $normal );
		$this->assertArrayNotHasKey( 'note', $normal );

		$mixed = $update->execute(
			array(
				'post_id'     => $post_id,
				'title'       => $title_format,
				'description' => 'Another description.',
			)
		);
		$this->assertSame( array( 'title' ), $mixed['stored_as_default'] ?? null );

		// Both keys are declared on the update tool's output schema.
		$props = $update->get_output_schema()['properties'];
		$this->assertSame( 'array', $props['stored_as_default']['type'] ?? null );
		$this->assertSame( 'string', $props['note']['type'] ?? null );
	}

	/**
	 * The default-format confirmation needs AIOSEO's own default state: a row for the post that holds
	 * NULL. A save that failed, or a post with no row, leaves an empty read-back that is not that state.
	 */
	public function test_a_default_format_write_that_did_not_land_is_still_an_error(): void {
		$admin_id                                     = $this->acting_as( 'administrator' );
		$format                                       = '#post_title #separator_sa #site_title';
		\AAFM\Tests\AioseoStubStore::$default_formats = array( 'title' => $format );

		// A save AIOSEO refused with a database error.
		$refused = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );
		\AAFM\Tests\AioseoStubStore::save( $refused, array( 'title' => '' ) );
		\AAFM\Tests\AioseoStubStore::$save_post_error = 'Database error';
		$this->assertInstanceOf(
			WP_Error::class,
			wp_get_ability( 'aafm/aioseo-update-post' )->execute(
				array(
					'post_id' => $refused,
					'title'   => $format,
				)
			)
		);
		\AAFM\Tests\AioseoStubStore::$save_post_error = '';

		// A post with no AIOSEO row, whose save stored nothing.
		$no_row                                        = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );
		\AAFM\Tests\AioseoStubStore::$save_should_fail = true;
		$this->assertInstanceOf(
			WP_Error::class,
			wp_get_ability( 'aafm/aioseo-update-post' )->execute(
				array(
					'post_id' => $no_row,
					'title'   => $format,
				)
			)
		);
	}

	/**
	 * Setting a robots flag must also flip the model's robots_default column to false. AIOSEO honors the
	 * per-post robots_noindex/robots_nofollow ONLY when robots_default is falsy (its Robots meta reads
	 * the custom flags behind `! $metaData->robots_default`, and its sitemap treats robots_default = 1 as
	 * "use site default, ignore noindex"). A fresh row defaults robots_default to true, so without this
	 * flip the noindex write is a silent no-op on the real plugin. Asserted against the backing store so
	 * the regression cannot reopen.
	 */
	public function test_aioseo_update_robots_clears_robots_default(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id'        => $post_id,
				'robots_noindex' => true,
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $res );

		$row = \AAFM\Tests\AioseoStubStore::get( $post_id );
		$this->assertTrue( (bool) $row['robots_noindex'], 'The noindex flag must persist.' );
		$this->assertFalse( (bool) $row['robots_default'], 'Writing a robots flag must clear robots_default so AIOSEO honors it.' );
	}

	/**
	 * A write that touches no robots flag must leave robots_default untouched (still the row default), so
	 * a title-only edit does not silently change the post's indexing behavior.
	 */
	public function test_aioseo_update_without_robots_leaves_robots_default(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id' => $post_id,
				'title'   => 'Just a title',
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $res );

		$row = \AAFM\Tests\AioseoStubStore::get( $post_id );
		$this->assertTrue( (bool) $row['robots_default'], 'A non-robots write must not flip robots_default.' );
	}

	/**
	 * T2-2: when the model's save() reports failure (nothing persisted in the custom table), the
	 * write returns the generic error rather than a successful stale read.
	 */
	public function test_aioseo_update_save_failure_returns_error(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		\AAFM\Tests\AioseoStubStore::$save_should_fail = true;
		$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id' => $post_id,
				'title'   => 'Will not persist',
			)
		);
		\AAFM\Tests\AioseoStubStore::$save_should_fail = false;

		$this->assertInstanceOf( WP_Error::class, $res, 'A custom-table save failure must surface as an error, not a stale read.' );
	}

	/**
	 * L11 read-back tolerance: AIOSEO can reformat a URL on save (a trailing-slash change, re-encoding).
	 * A write that genuinely persisted must not be reported as a failure just because it reads back in
	 * that normalized form. Here the store strips the trailing slash the caller sent; the tolerant
	 * read-back still counts the write as a success and returns the stored (normalized) value.
	 */
	public function test_aioseo_update_tolerates_url_normalization_on_save(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		\AAFM\Tests\AioseoStubStore::$normalize_urls = true;
		$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id'   => $post_id,
				'canonical' => 'https://example.com/aio-canonical/',
			)
		);
		\AAFM\Tests\AioseoStubStore::$normalize_urls = false;

		$this->assertNotInstanceOf( WP_Error::class, $res, 'A write reformatted on save (trailing slash dropped) still persisted and must report success.' );
		$this->assertSame( 'https://example.com/aio-canonical', $res['canonical'], 'The response reflects the normalized stored value.' );
	}

	public function test_aioseo_write_does_not_touch_the_shadow_meta(): void {
		// The _aioseo_* post meta keys are WPML-compat shadow copies, not AIOSEO's source of truth.
		// The write must go through the model store, NOT update the shadow meta.
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id' => $post_id,
				'title'   => 'Model Title',
			)
		);
		$this->assertSame( '', get_post_meta( $post_id, '_aioseo_title', true ), 'The write must not target the shadow meta key.' );

		// The model store DID change (the read reflects it).
		$read = wp_get_ability( 'aafm/aioseo-get-post' )->execute( array( 'post_id' => $post_id ) );
		$this->assertSame( 'Model Title', $read['title'], 'The model store must hold the written value.' );
	}

	public function test_aioseo_source_uses_no_raw_sql(): void {
		// AIOSEO custom-table writes must go through the model ->save(), never raw $wpdb. A source
		// grep of the ability file must be clean of $wpdb.
		$source = (string) file_get_contents( AAFM_PLUGIN_DIR . 'includes/abilities/aioseo.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local test fixture, not a remote URL.
		$this->assertStringNotContainsString( '$wpdb', $source, 'aioseo.php must never use raw $wpdb.' );
	}

	/**
	 * The write must go through
	 * AIOSEO's own Post::savePost($id, $data) - the same method AIOSEO's own REST controller and
	 * every other real caller in its codebase use - not a bare property-set-then-save(). Asserts
	 * BOTH that the vendor save path was actually called AND that the robots fields were translated
	 * to savePost()'s own patch-data keys ('noindex'/'nofollow'/'default'), not the model column
	 * names ('robots_noindex'/'robots_nofollow'/'robots_default') a naive rename would produce -
	 * sending the wrong key is a silent no-op under savePost()'s patch semantics.
	 */
	public function test_aioseo_update_post_calls_the_vendor_save_post_with_correct_patch_keys(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id'        => $post_id,
				'title'          => 'Vendor Path Title',
				'robots_noindex' => true,
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $res );

		$calls = \AAFM\Tests\AioseoStubStore::$save_post_calls;
		$this->assertCount( 1, $calls, 'The write must call savePost() exactly once.' );
		$this->assertSame( $post_id, $calls[0]['post_id'] );
		$this->assertSame( 'Vendor Path Title', $calls[0]['data']['title'] ?? null, 'The title patch key matches its column name.' );
		$this->assertArrayHasKey( 'noindex', $calls[0]['data'], 'The robots patch key must be the bare savePost() key, not the column name.' );
		$this->assertTrue( $calls[0]['data']['noindex'] );
		$this->assertArrayNotHasKey( 'robots_noindex', $calls[0]['data'], 'The model COLUMN name must never be sent as a savePost() data key.' );
		$this->assertArrayHasKey( 'default', $calls[0]['data'], 'The robots_default flip must use its bare savePost() key too.' );
		$this->assertFalse( $calls[0]['data']['default'] );
	}

	/**
	 * Companion to the vendor-save-path test above: fields this ability refuses (anything outside
	 * its allowlisted input schema) must stay refused after the delegation rewrite. Schema-level
	 * rejection happens before the executor runs, so this is unaffected by the save-path change,
	 * but the fix round dispatch asks for it to be pinned explicitly rather than assumed.
	 */
	public function test_aioseo_update_post_still_rejects_an_unallowlisted_field_after_the_savepost_rewrite(): void {
		$this->acting_as( 'administrator' );
		$post_id = (int) self::factory()->post->create();
		$res     = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id' => $post_id,
				'schema'  => array( '@type' => 'Article' ),
			)
		);
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertCount( 0, \AAFM\Tests\AioseoStubStore::$save_post_calls, 'A refused call must never reach savePost().' );
	}

	public function test_aioseo_refuses_an_invalid_url(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		foreach ( array( 'canonical', 'og_image', 'twitter_image' ) as $field ) {
			foreach ( array( 'javascript:alert(1)', 'not a url at all' ) as $bad ) {
				$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
					array(
						'post_id' => $post_id,
						$field    => $bad,
					)
				);
				$this->assertInstanceOf( WP_Error::class, $res, "$field: $bad" );
				$this->assertSame( 'aafm_invalid_url', $res->get_error_code() );
			}
		}
	}

	/**
	 * Faithful mirror of AIOSEO's rendered-image resolution for a stored row, so the image tests
	 * assert what actually lands in og:image / twitter:image, not just that a URL persisted. From the
	 * real source: Social\Facebook::getImage():42 and Social\Twitter::getImage():117 read the image
	 * SOURCE from the *_image_type column but treat empty/'default' as "use the site default source",
	 * ignoring the custom URL; Social\Image::getImage():98-106 returns the *_image_custom_url ONLY for
	 * the 'custom_image' source (and Image::getImage():113 falls back to the site default when that
	 * custom URL is empty). Returns the URL AIOSEO would render.
	 *
	 * @param array<string,mixed> $row      The stored wp_aioseo_posts row.
	 * @param string              $platform 'facebook' or 'twitter'.
	 * @return string
	 */
	private function aioseo_rendered_image( array $row, string $platform ): string {
		$site_default = 'https://site.example/aioseo-site-default.png';
		$type_col     = 'facebook' === $platform ? 'og_image_type' : 'twitter_image_type';
		$custom_col   = 'facebook' === $platform ? 'og_image_custom_url' : 'twitter_image_custom_url';

		$type   = (string) ( $row[ $type_col ] ?? '' );
		$source = ( '' !== $type && 'default' !== $type ) ? $type : 'site_default_source';
		if ( 'custom_image' !== $source ) {
			return $site_default;
		}
		$custom = (string) ( $row[ $custom_col ] ?? '' );
		return '' !== $custom ? $custom : $site_default;
	}

	/**
	 * H4: writing an og/twitter image must also set the *_image_type column to 'custom_image', or
	 * AIOSEO never renders the URL - it stays on the site default source and the read-back is a false
	 * confirmation. Asserted through the faithful render resolver, so the test fails on the pre-fix
	 * write (type left at 'default' -> resolver returns the site default, not the written URL) and
	 * passes once the type flip ships.
	 */
	public function test_aioseo_image_write_sets_custom_image_type_so_it_renders(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		$og_url = 'https://example.com/aio-og.jpg';
		$tw_url = 'https://example.com/aio-tw.jpg';

		$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id'       => $post_id,
				'og_image'      => $og_url,
				'twitter_image' => $tw_url,
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $res );

		$row = \AAFM\Tests\AioseoStubStore::get( $post_id );

		// The render path: AIOSEO must resolve the written URL as the actual og:image / twitter:image.
		$this->assertSame( $og_url, $this->aioseo_rendered_image( $row, 'facebook' ), 'AIOSEO must render the written og image, not the site default.' );
		$this->assertSame( $tw_url, $this->aioseo_rendered_image( $row, 'twitter' ), 'AIOSEO must render the written twitter image, not the site default.' );

		// And the gating flag reads AIOSEO's exact custom-image value.
		$this->assertSame( 'custom_image', $row['og_image_type'], 'og_image_type must be custom_image for the URL to render.' );
		$this->assertSame( 'custom_image', $row['twitter_image_type'], 'twitter_image_type must be custom_image for the URL to render.' );
	}

	/**
	 * Clearing an image URL must reset its *_image_type back to 'default', so a cleared image falls
	 * cleanly back to the site default source instead of pointing at an empty custom URL.
	 */
	public function test_aioseo_clearing_image_resets_type_to_default(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id'  => $post_id,
				'og_image' => 'https://example.com/aio-og.jpg',
			)
		);
		$this->assertSame( 'custom_image', \AAFM\Tests\AioseoStubStore::get( $post_id )['og_image_type'] );

		wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id'  => $post_id,
				'og_image' => '',
			)
		);
		$row = \AAFM\Tests\AioseoStubStore::get( $post_id );
		$this->assertSame( '', $row['og_image_custom_url'], 'Clearing the URL must empty the custom column.' );
		$this->assertSame( 'default', $row['og_image_type'], 'Clearing the image must reset the type to default.' );
	}

	/**
	 * Clearing an image URL must NOT flip a non-custom image source (featured/attach/content/author/
	 * auto) to 'default'. AIOSEO reads the live og:image/twitter:image from whichever source the
	 * *_image_type column names (see Image::getImage()); only 'custom_image' pulls from the custom URL.
	 * So an agent sending og_image='' to clear a custom URL it never set must leave a post that renders
	 * its featured image on 'featured' - resetting to 'default' would silently swap the live tag to the
	 * site default. Only 'custom_image' (which points at the now-empty URL) may fall back to 'default'.
	 */
	public function test_aioseo_clearing_image_leaves_a_non_custom_type_untouched(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		// Seed a post whose social images render from non-custom sources (the AIOSEO editor default
		// for a post with a featured image / attachments), with no custom URL set.
		\AAFM\Tests\AioseoStubStore::save(
			$post_id,
			array(
				'og_image_type'      => 'featured',
				'twitter_image_type' => 'attach',
			)
		);

		wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id'       => $post_id,
				'og_image'      => '',
				'twitter_image' => '',
			)
		);

		$row = \AAFM\Tests\AioseoStubStore::get( $post_id );
		$this->assertSame( 'featured', $row['og_image_type'], 'Clearing an unset custom URL must not flip a featured source to default.' );
		$this->assertSame( 'attach', $row['twitter_image_type'], 'Clearing an unset custom URL must not flip an attach source to default.' );
	}

	/**
	 * A write that touches no image field must leave the *_image_type columns untouched, so a
	 * title-only edit never forces an image source the caller did not ask for.
	 */
	public function test_aioseo_non_image_write_leaves_image_type_untouched(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id' => $post_id,
				'title'   => 'No image here',
			)
		);
		$row = \AAFM\Tests\AioseoStubStore::get( $post_id );
		$this->assertSame( 'default', $row['og_image_type'], 'A non-image write must not force og_image_type.' );
		$this->assertSame( 'default', $row['twitter_image_type'], 'A non-image write must not force twitter_image_type.' );
	}

	/**
	 * Writing a twitter_image must turn off AIOSEO's twitter_use_og fallback, or the Twitter card
	 * silently shows the Facebook/OG image instead of the written one. AIOSEO\Plugin\Common\Social\
	 * Twitter::getImage() returns aioseo()->social->facebook->getImage() whenever twitter_use_og is
	 * truthy - BEFORE it ever reads twitter_image_type - and that flag defaults truthy (useOgData).
	 * So the H4 twitter_image_type='custom_image' flip alone is inert. This exercises the short-circuit
	 * through the faithful resolver: pre-fix the row keeps twitter_use_og=true, so the resolver returns
	 * the OG image (the RED), not the written twitter image; once the flip ships it returns the twitter
	 * URL (the GREEN). A distinct og_image proves it resolves to THAT twitter image, not the OG one.
	 */
	public function test_aioseo_twitter_image_write_disables_use_og_so_it_renders(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		$og_url = 'https://example.com/aio-og.jpg';
		$tw_url = 'https://example.com/aio-tw.jpg';

		$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id'       => $post_id,
				'og_image'      => $og_url,
				'twitter_image' => $tw_url,
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $res );

		// The Twitter card must render the written twitter image, not the Facebook/OG image the
		// twitter_use_og short-circuit would otherwise substitute.
		$this->assertSame(
			$tw_url,
			\AAFM\Tests\AioseoStubStore::resolve_twitter_image( $post_id ),
			'AIOSEO must render the written twitter image; twitter_use_og must be off or it shows the OG image.'
		);
		$this->assertFalse(
			(bool) \AAFM\Tests\AioseoStubStore::get( $post_id )['twitter_use_og'],
			'Writing a twitter image must clear twitter_use_og so the twitter image renders.'
		);
	}

	/**
	 * Setting a twitter_title (a Twitter-specific text field) must likewise turn off twitter_use_og so
	 * the written title renders instead of the OG title - the same M2 inertness the image write hits.
	 */
	public function test_aioseo_twitter_title_write_disables_use_og(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id'       => $post_id,
				'og_title'      => 'OG Title',
				'twitter_title' => 'TW Title',
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $res );

		$this->assertFalse(
			(bool) \AAFM\Tests\AioseoStubStore::get( $post_id )['twitter_use_og'],
			'Writing a twitter title must clear twitter_use_og so the twitter title renders.'
		);
		$this->assertSame(
			'TW Title',
			\AAFM\Tests\AioseoStubStore::resolve_twitter_title( $post_id ),
			'The written twitter title must render, not the OG title.'
		);
	}

	/**
	 * An og-only write (no twitter field) must NOT flip twitter_use_og - the fallback stays at its
	 * default so a post that renders OG values on Twitter keeps doing so. Guards the flip from being
	 * over-broad and firing on writes that never touched a Twitter field.
	 */
	public function test_aioseo_og_only_write_leaves_twitter_use_og(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id'       => $post_id,
				'og_title'      => 'OG only',
				'og_image'      => 'https://example.com/aio-og.jpg',
				'twitter_image' => '', // Cleared, not set: an empty twitter field must not flip the flag.
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $res );

		$this->assertTrue(
			(bool) \AAFM\Tests\AioseoStubStore::get( $post_id )['twitter_use_og'],
			'An og-only write (or a cleared twitter field) must not flip twitter_use_og.'
		);
	}

	/**
	 * Regression guard for the fix itself: turning twitter_use_og off (because a twitter_image was
	 * written) must NOT blank a Twitter title/description that was rendering from the OG value. AIOSEO's
	 * getTitle/getDescription fall back to the Facebook/OG value when twitter_use_og is false AND the
	 * twitter field is empty, so a card that showed the OG title before the flip still shows it after.
	 */
	public function test_aioseo_flipping_twitter_use_og_keeps_empty_twitter_title_rendering(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		// Set an OG title and a twitter image, but leave twitter_title empty. The write flips
		// twitter_use_og off (for the image); the empty twitter_title must still fall back to OG.
		$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id'       => $post_id,
				'og_title'      => 'OG Title',
				'twitter_image' => 'https://example.com/aio-tw.jpg',
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $res );

		$this->assertFalse(
			(bool) \AAFM\Tests\AioseoStubStore::get( $post_id )['twitter_use_og'],
			'The twitter image write must have flipped twitter_use_og off.'
		);
		$this->assertSame(
			'OG Title',
			\AAFM\Tests\AioseoStubStore::resolve_twitter_title( $post_id ),
			'An empty twitter title must still fall back to the OG title after twitter_use_og is turned off.'
		);
	}

	public function test_aioseo_no_schema_ability_registers(): void {
		$registry = aafm_get_abilities_registry();
		$this->assertArrayNotHasKey( 'aafm/aioseo-get-schema', $registry );
		$this->assertArrayNotHasKey( 'aafm/aioseo-update-schema', $registry );
	}

	public function test_aioseo_update_post_denies_an_author_on_anothers_post(): void {
		$author_a = $this->acting_as( 'author' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $author_a ) );
		$this->acting_as( 'author' );
		$this->assertNotTrue(
			wp_get_ability( 'aafm/aioseo-update-post' )->check_permissions( array( 'post_id' => $post_id ) )
		);
	}

	public function test_aioseo_get_post_denies_a_subscriber(): void {
		$post_id = (int) self::factory()->post->create();
		$this->acting_as( 'subscriber' );
		$this->assertNotTrue(
			wp_get_ability( 'aafm/aioseo-get-post' )->check_permissions( array( 'post_id' => $post_id ) )
		);
	}

	public function test_aioseo_update_post_rejects_a_smuggled_field(): void {
		$this->acting_as( 'administrator' );
		$post_id = (int) self::factory()->post->create();
		$res     = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id'   => $post_id,
				'post_type' => 'attachment',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $res );
	}

	public function test_aioseo_get_head_returns_a_head_string(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		$res = wp_get_ability( 'aafm/aioseo-get-head' )->execute( array( 'post_id' => $post_id ) );
		$this->assertNotInstanceOf( WP_Error::class, $res );
		$this->assertSame( 'aioseo', $res['plugin'] );
		$this->assertStringContainsString( 'AIOSEO head', $res['head'] );
	}

	public function test_aioseo_get_head_denies_a_subscriber(): void {
		$post_id = (int) self::factory()->post->create();
		$this->acting_as( 'subscriber' );
		$this->assertNotTrue(
			wp_get_ability( 'aafm/aioseo-get-head' )->check_permissions( array( 'post_id' => $post_id ) )
		);
	}

	public function test_aioseo_get_post_unknown_id_is_rejected(): void {
		// An unknown post_id fails the per-object aafm_perm_seo_post_object gate (get_post() is not a
		// WP_Post), so the Abilities API short-circuits with ability_invalid_permissions before the
		// executor's defence-in-depth aafm_generic_error() can run. Either way the read is refused.
		$this->acting_as( 'administrator' );
		$res = wp_get_ability( 'aafm/aioseo-get-post' )->execute( array( 'post_id' => PHP_INT_MAX ) );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 'ability_invalid_permissions', $res->get_error_code() );
	}

	public function test_aioseo_empty_patch_leaves_seeded_fields_unchanged(): void {
		// An update carrying only post_id must be a no-op: the array_key_exists skip per field must
		// NOT blank every key in the model store.
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );
		wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id' => $post_id,
				'title'   => 'Seeded Title',
			)
		);

		$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute( array( 'post_id' => $post_id ) );
		$this->assertNotInstanceOf( WP_Error::class, $res, 'An empty PATCH must not error.' );
		$this->assertSame( 'Seeded Title', $res['title'], 'An empty PATCH must leave the seeded title untouched.' );
	}

	public function test_aioseo_abilities_absent_when_host_inactive(): void {
		$this->reset_integration_stubs();
		remove_all_filters( 'aafm_integration_active_aioseo' );
		add_filter( 'aafm_aioseo_active', '__return_false', 99 );
		$this->assertFalse( aafm_integration_active( 'aioseo' ) );
		aafm_flush_registry_cache();
		$registry = aafm_get_abilities_registry();
		$this->assertArrayNotHasKey( 'aafm/aioseo-get-post', $registry );
	}

	/**
	 * Assertion-count reconciliation: pins the exact contract two GENERIC,
	 * registry-wide scanner tests elsewhere in the suite (AbilitiesSaveTest::
	 * test_every_registry_entry_declares_a_subject, AnnotationCorrectnessTest::
	 * test_scan_reports_what_it_skipped_and_why) silently depend on without asserting it
	 * themselves: that the stubbed AIOSEO represents a SUPPORTED install by real, UNFORCED
	 * detection, not merely a present one. Deliberately does NOT call force_integration('aioseo')
	 * (the outer aafm_integration_active_aioseo override every other test in this file uses,
	 * which is immune to the version floor and would mask a regression here) - it asserts
	 * aafm_aioseo_active() itself, the exact function the version floor lives in. Before the
	 * version floor's own test-fixture fix, this failed silently everywhere except here: those two
	 * scanners just iterated over fewer registry entries and stayed green, rather than naming what
	 * broke.
	 */
	public function test_stub_represents_a_version_floor_supported_aioseo_by_default(): void {
		$this->assertTrue(
			aafm_aioseo_active(),
			'The AIOSEO test stub must represent a version at or above AAFM_AIOSEO_MIN_VERSION by ' .
			'default, so tests relying on real (unforced) detection see a supported host, not an ' .
			'unversioned one the fail-closed floor correctly excludes.'
		);
	}

	/**
	 * The write_outcome rows' decoded detail, in insert order.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function outcome_details(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT detail FROM %i WHERE event_type = %s ORDER BY id', aafm_activity_log_table(), 'write_outcome' ) );
		return array_map(
			static function ( $detail ): array {
				return (array) json_decode( (string) $detail, true );
			},
			$rows
		);
	}

	public function test_the_aioseo_writer_exists(): void {
		$this->assertTrue( function_exists( 'aafm_aioseo_write' ) );
	}

	public function test_an_aioseo_save_goes_through_the_writer_and_logs_one_accepted_row(): void {
		add_action( 'aafm_write_completed', 'aafm_activity_log_write_outcome', PHP_INT_MIN, 2 );
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id' => $post_id,
				'title'   => 'Logged title',
			)
		);

		$this->assertNotInstanceOf( WP_Error::class, $res );
		$this->assertSame(
			array(
				array(
					'kind'             => 'aioseo',
					'entity'           => null,
					'object_id'        => (string) $post_id,
					'key'              => null,
					'status'           => 'accepted',
					'rows'             => null,
					'modified_by_site' => false,
					'key_omitted'      => false,
				),
			),
			$this->outcome_details()
		);
	}

	public function test_an_aioseo_save_that_returns_a_database_error_logs_refused_and_returns_the_error(): void {
		add_action( 'aafm_write_completed', 'aafm_activity_log_write_outcome', PHP_INT_MIN, 2 );
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		\AAFM\Tests\AioseoStubStore::$save_post_error = 'Table is read only';
		$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id' => $post_id,
				'title'   => 'Will not persist',
			)
		);
		\AAFM\Tests\AioseoStubStore::$save_post_error = '';

		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 'aafm_error', $res->get_error_code() );
		$details = $this->outcome_details();
		$this->assertCount( 1, $details );
		$this->assertSame( 'refused', $details[0]['status'] );
	}

	public function test_the_aioseo_writer_refuses_a_patch_key_outside_the_list_and_calls_nothing(): void {
		add_action( 'aafm_write_completed', 'aafm_activity_log_write_outcome', PHP_INT_MIN, 2 );
		$post_id                                      = (int) self::factory()->post->create();
		\AAFM\Tests\AioseoStubStore::$save_post_calls = array();

		$result = aafm_aioseo_write(
			$post_id,
			array(
				'title'    => 'T',
				'keywords' => 'smuggled',
			)
		);

		$this->assertSame( array( 'status' => 'refused' ), $result );
		$this->assertSame( array(), \AAFM\Tests\AioseoStubStore::$save_post_calls );
		$details = $this->outcome_details();
		$this->assertCount( 1, $details );
		$this->assertSame( array( 'kind', 'entity', 'object_id', 'key', 'status', 'rows', 'modified_by_site', 'key_omitted' ), array_keys( $details[0] ) );
		$this->assertSame( 'refused', $details[0]['status'] );
		$this->assertNull( $details[0]['key'] );
	}

	public function test_get_head_reports_empty_with_a_note(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );
		remove_all_filters( 'aafm_seo_rendered_head' );

		$res = wp_get_ability( 'aafm/aioseo-get-head' )->execute( array( 'post_id' => $post_id ) );

		$this->assertNotInstanceOf( WP_Error::class, $res );
		$this->assertSame( '', $res['head'] );
		$this->assertSame( 'empty', $res['head_status'] );
		$this->assertStringContainsString( "doesn't mean the page has no SEO tags", $res['note'] );
		$props = aafm_args_aioseo_get_head()['output_schema']['properties'];
		$this->assertArrayHasKey( 'head_status', $props );
		$this->assertArrayHasKey( 'note', $props );
	}

	public function test_get_head_reports_ok_when_a_head_exists(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		$res = wp_get_ability( 'aafm/aioseo-get-head' )->execute( array( 'post_id' => $post_id ) );

		$this->assertSame( 'ok', $res['head_status'] );
		$this->assertArrayNotHasKey( 'note', $res );
	}

	/**
	 * AIOSEO writes through its own model, not post meta, so the meta-write refresh never heard
	 * it. A confirmed save must clear the published post's cache like any other meta write.
	 */
	public function test_an_aioseo_save_refreshes_a_published_post(): void {
		$admin_id  = $this->acting_as( 'administrator' );
		$post_id   = (int) self::factory()->post->create(
			array(
				'post_author' => $admin_id,
				'post_status' => 'publish',
			)
		);
		$refreshed = 0;
		add_action(
			'aafm_agent_meta_written',
			static function ( $kind, $id ) use ( $post_id, &$refreshed ): void {
				if ( 'post' === $kind && $post_id === (int) $id ) {
					++$refreshed;
				}
			},
			10,
			2
		);

		$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id' => $post_id,
				'title'   => 'Refreshed title',
			)
		);

		$this->assertNotInstanceOf( WP_Error::class, $res );
		$this->assertSame( 1, $refreshed );
	}

	/**
	 * AIOSEO cleans the text a second time with sanitize_text_field(), which cuts percent codes. The
	 * value this plugin already cleaned must survive that, and nothing else may skip AIOSEO's cleaning.
	 */
	public function test_percent_codes_survive_aioseos_own_cleaning(): void {
		$admin_id = $this->acting_as( 'administrator' );
		$post_id  = (int) self::factory()->post->create( array( 'post_author' => $admin_id ) );

		$res = wp_get_ability( 'aafm/aioseo-update-post' )->execute(
			array(
				'post_id'     => $post_id,
				'title'       => 'Sale 25%ca #site_title',
				'description' => '10%20%30%',
			)
		);

		$this->assertNotInstanceOf( WP_Error::class, $res );
		$this->assertSame( 'Sale 25%ca #site_title', \AAFM\Tests\AioseoStubStore::get( $post_id )['title'] );
		$this->assertSame( '10%20%30%', \AAFM\Tests\AioseoStubStore::get( $post_id )['description'] );
		$this->assertSame( 'a', sanitize_text_field( 'a%ca' ), 'WordPress cleans as usual after the save.' );

		aafm_aioseo_write( $post_id, array( 'title' => '<b>x</b> 25%ca' ) );
		$this->assertSame( 'x 25', \AAFM\Tests\AioseoStubStore::get( $post_id )['title'], 'Text we did not clean still gets AIOSEO\'s cleaning.' );
	}
}
