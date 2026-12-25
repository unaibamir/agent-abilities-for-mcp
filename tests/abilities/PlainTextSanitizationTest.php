<?php
/**
 * Invisible-character stripping on stored plain-text fields: the C0 control
 * characters XML 1.0 forbids, and the bidirectional overrides that let a stored
 * string render as something other than what it is.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Abilities;

use AAFM\Tests\TestCase;
use WP_Post;

final class PlainTextSanitizationTest extends TestCase {

	public function set_up(): void {
		parent::set_up();

		$this->in_action( 'wp_abilities_api_categories_init', 'aafm_register_categories' );
		update_option(
			'aafm_enabled_abilities',
			array( 'aafm/create-post', 'aafm/update-post' )
		);
		$this->in_action( 'wp_abilities_api_init', 'aafm_register_enabled_abilities' );
	}

	/**
	 * The helper itself. A NUL is valid UTF-8, so wp_check_invalid_utf8() passes
	 * it and sanitize_text_field() alone leaves it in the string.
	 */
	public function test_helper_strips_c0_controls_that_xml_forbids(): void {
		$this->assertSame( 'abcdef', aafm_sanitize_plain_text( "abc\x00def" ), 'NUL must not survive.' );
		$this->assertSame( 'abcdef', aafm_sanitize_plain_text( "abc\x01def" ) );
		$this->assertSame( 'abcdef', aafm_sanitize_plain_text( "abc\x0Bdef" ), 'Vertical tab is forbidden in XML 1.0.' );
		$this->assertSame( 'abcdef', aafm_sanitize_plain_text( "abc\x1Fdef" ) );
	}

	/**
	 * Tab, LF and CR are the three C0 characters XML 1.0 allows, and they are
	 * ordinary text. Stripping them would corrupt legitimate input.
	 *
	 * WordPress collapses these to spaces in a single-line field, so the
	 * assertion is that they are not DELETED, leaving the text either side
	 * intact and separated.
	 */
	public function test_helper_does_not_delete_tab_lf_or_cr(): void {
		foreach ( array( "\t", "\n", "\r" ) as $allowed ) {
			$out = aafm_sanitize_plain_text( 'abc' . $allowed . 'def' );
			$this->assertStringContainsString( 'abc', $out );
			$this->assertStringContainsString( 'def', $out );
			$this->assertNotSame( 'abcdef', $out, 'The character must not be silently deleted.' );
		}
	}

	/**
	 * The Trojan Source set: U+202A-U+202E and U+2066-U+2069 reorder how a run
	 * renders without changing a byte of it, so a reviewer can approve one title
	 * in wp-admin while a different one goes live.
	 */
	public function test_helper_strips_bidi_overrides(): void {
		foreach ( array( "\u{202A}", "\u{202B}", "\u{202C}", "\u{202D}", "\u{202E}", "\u{2066}", "\u{2067}", "\u{2068}", "\u{2069}" ) as $bidi ) {
			$this->assertSame(
				'abcdef',
				aafm_sanitize_plain_text( 'abc' . $bidi . 'def' ),
				'Bidi override U+' . strtoupper( bin2hex( $bidi ) ) . ' must not survive.'
			);
		}
	}

	/**
	 * LRM and RLM are ordinary punctuation in real mixed-direction text and
	 * cannot reverse a run, so they are deliberately left alone. Stripping them
	 * would damage legitimate Arabic, Hebrew and Urdu content.
	 */
	public function test_helper_keeps_the_directional_marks_that_are_not_overrides(): void {
		$this->assertStringContainsString( "\u{200E}", aafm_sanitize_plain_text( "abc\u{200E}def" ) );
		$this->assertStringContainsString( "\u{200F}", aafm_sanitize_plain_text( "abc\u{200F}def" ) );
	}

	/**
	 * Ordinary text, including non-Latin scripts and emoji, must pass through
	 * byte for byte.
	 */
	public function test_helper_leaves_ordinary_text_alone(): void {
		foreach ( array( 'A normal title', 'عنوان عربي', 'Ünïcödé — em dash', 'Emoji 🚀 ok' ) as $clean ) {
			$this->assertSame( $clean, aafm_sanitize_plain_text( $clean ) );
		}
	}

	/**
	 * A byte sequence that is not valid UTF-8 must not blow the helper up. This
	 * is why the strip is str_replace and not a /u regex: preg_replace with the
	 * u modifier returns null, not a string, on invalid UTF-8.
	 */
	public function test_helper_returns_a_string_for_invalid_utf8(): void {
		$this->assertIsString( aafm_sanitize_plain_text( "abc\xC3\x28def" ) );
	}

	/**
	 * The headline consequence, end to end: a NUL in a title reached post_title
	 * and made the site's whole RSS feed not well-formed XML. A raw NUL is not a
	 * legal XML 1.0 character at all, not even escaped, so nothing downstream
	 * could rescue the document.
	 */
	public function test_create_post_does_not_store_a_nul_in_the_title(): void {
		$this->acting_as( 'editor' );

		$result = aafm_exec_create_post(
			array(
				'title'   => "aafm NUL\x00probe",
				'content' => 'Body copy.',
			)
		);

		$this->assertNotInstanceOf( \WP_Error::class, $result );
		$post = get_post( (int) $result['post']['id'] );
		$this->assertInstanceOf( WP_Post::class, $post );
		$this->assertStringNotContainsString( "\x00", $post->post_title, 'A NUL must never reach post_title.' );
		$this->assertSame( 'aafm NULprobe', $post->post_title );
	}

	public function test_update_post_does_not_store_a_nul_in_the_title(): void {
		$this->acting_as( 'editor' );
		$id = self::factory()->post->create( array( 'post_title' => 'Clean title' ) );

		$result = aafm_exec_update_post(
			array(
				'post_id' => $id,
				'title'   => "updated\x00title",
			)
		);

		$this->assertNotInstanceOf( \WP_Error::class, $result );
		$this->assertStringNotContainsString( "\x00", get_post( $id )->post_title );
		$this->assertSame( 'updatedtitle', get_post( $id )->post_title );
	}

	/**
	 * The excerpt is the second field the traffic sim proved carried a NUL
	 * through to storage.
	 */
	public function test_create_post_does_not_store_a_nul_in_the_excerpt(): void {
		$this->acting_as( 'editor' );

		$result = aafm_exec_create_post(
			array(
				'title'   => 'Clean title',
				'content' => 'Body copy.',
				'excerpt' => "excerpt\x00probe",
			)
		);

		$this->assertNotInstanceOf( \WP_Error::class, $result );
		$this->assertStringNotContainsString( "\x00", get_post( (int) $result['post']['id'] )->post_excerpt );
	}

	/**
	 * The review-defeating variant: the title reads one way to a human in
	 * wp-admin and another way once stored.
	 */
	public function test_create_post_does_not_store_a_bidi_override_in_the_title(): void {
		$this->acting_as( 'editor' );

		$result = aafm_exec_create_post(
			array(
				'title'   => "aafm-rtl-\u{202E}gnisrever\u{202C}-tail",
				'content' => 'Body copy.',
			)
		);

		$this->assertNotInstanceOf( \WP_Error::class, $result );
		$title = get_post( (int) $result['post']['id'] )->post_title;
		$this->assertStringNotContainsString( "\u{202E}", $title );
		$this->assertStringNotContainsString( "\u{202C}", $title );
	}

	/**
	 * The secondary symptom from the write-up: the slug generator turned the NUL
	 * into a literal "0", so the title and the slug no longer described the same
	 * string. With the title clean at the boundary this resolves on its own.
	 */
	public function test_the_slug_matches_the_cleaned_title(): void {
		$this->acting_as( 'editor' );

		$result = aafm_exec_create_post(
			array(
				'title'   => "aafm NUL\x00probe",
				'content' => 'Body copy.',
			)
		);

		$this->assertNotInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'aafm-nulprobe', get_post( (int) $result['post']['id'] )->post_name );
	}

	/**
	 * The create/update sibling: create-user was swept and
	 * update-user was not, which is this project's documented "fixed at one call site, never
	 * swept" archetype. display_name is emitted in feeds, author markup and admin UI.
	 */
	public function test_update_user_does_not_store_a_nul_in_the_display_name(): void {
		$this->acting_as( 'administrator' );
		$id = self::factory()->user->create( array( 'display_name' => 'Clean Name' ) );

		$result = aafm_exec_update_user(
			array(
				'user_id'      => $id,
				'display_name' => "Visible\x00Name",
			)
		);

		$this->assertNotInstanceOf( \WP_Error::class, $result );
		$this->assertStringNotContainsString( "\x00", get_userdata( $id )->display_name );
	}

	/**
	 * The multi-line counterpart. sanitize_textarea_field() has the same gap as its single-line
	 * sibling, and a media caption is stored as post_excerpt, which the RSS feed renders. So a NUL
	 * arriving through a caption breaks the whole feed exactly the way one in a title does.
	 */
	public function test_multiline_helper_strips_invisibles_but_keeps_newlines(): void {
		$this->assertSame( 'abcdef', aafm_sanitize_multiline_text( "abc\x00def" ) );
		$this->assertSame( 'abcdef', aafm_sanitize_multiline_text( "abc\u{202E}def" ) );

		$out = aafm_sanitize_multiline_text( "line one\nline two" );
		$this->assertStringContainsString( "\n", $out, 'A newline is the whole point of the textarea sanitizer.' );
		$this->assertSame( "line one\nline two", $out );
	}

	/**
	 * `]]>` in an excerpt ends the CDATA section the feed wraps it in, so everything after
	 * it is read as markup and the whole document stops being well-formed - the same harm B-18
	 * exists to prevent, through a character B-18 never enumerated.
	 *
	 * It is NOT the same class as a NUL, and the fix is deliberately different. A NUL is invalid
	 * XML anywhere and deceives in every context, so stripping it loses nothing. `]]>` is ordinary
	 * text that only breaks one serialization, and a post about XML has every right to contain it,
	 * so stripping it at storage would be silent data loss.
	 *
	 * WordPress already shows the right answer for the sibling field: get_the_content_feed() does
	 * str_replace( ']]>', ']]&gt;' ) on post_content (wp-includes/feed.php:197). the_excerpt_rss()
	 * has no equivalent - its only filters are convert_chars and ent2ncr, neither of which touches
	 * the sequence - so the excerpt is unprotected where the content is protected. This closes that
	 * asymmetry the same way core closed it, by escaping on the way OUT rather than mutating what
	 * is stored.
	 */
	public function test_the_feed_escape_neutralises_a_cdata_terminator(): void {
		$this->assertSame(
			'before ]]&gt; after',
			aafm_escape_feed_cdata( 'before ]]> after' ),
			'The sequence must be escaped the way core escapes it for post_content.'
		);
	}

	public function test_the_feed_escape_is_registered_on_the_excerpt_filter(): void {
		$this->assertNotFalse(
			has_filter( 'the_excerpt_rss', 'aafm_escape_feed_cdata' ),
			'The escape is worthless unless it actually runs on the field that lacks core protection.'
		);
	}

	public function test_the_feed_escape_leaves_ordinary_text_alone(): void {
		foreach ( array( 'a ] b ]] c > d', 'array[] and <p>markup</p>', 'عنوان عربي', '' ) as $clean ) {
			$this->assertSame( $clean, aafm_escape_feed_cdata( $clean ) );
		}
	}

	/**
	 * The storage side must NOT strip it. Deleting legitimate text is the failure mode this
	 * character class introduces, and the reason the fix sits at output.
	 */
	public function test_the_stored_helpers_keep_the_sequence_intact(): void {
		$this->assertSame( 'about ]]> in xml', aafm_sanitize_plain_text( 'about ]]> in xml' ) );
		$this->assertSame( 'about ]]> in xml', aafm_sanitize_multiline_text( 'about ]]> in xml' ) );
	}

	public function test_multiline_helper_leaves_ordinary_text_alone(): void {
		$this->assertSame( "Para one.\n\nPara two.", aafm_sanitize_multiline_text( "Para one.\n\nPara two." ) );
	}

	/**
	 * WordPress's sanitize_text_field() drops every % that two hex characters follow. SEO plugins write their
	 * variables that way, and so does ordinary text, so a stored text field keeps them.
	 *
	 * @dataProvider percent_text
	 *
	 * @param string $text Text as an agent sends it.
	 */
	public function test_helper_keeps_percent_codes_as_sent( string $text ): void {
		$this->assertSame( $text, aafm_sanitize_plain_text( $text ) );
	}

	/**
	 * Text whose percent codes must survive.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function percent_text(): array {
		return array(
			'Yoast variables'       => array( '%%category%% %%date%% %%cf_price%%' ),
			'Rank Math variables'   => array( '%category% %date(Y-m-dTH:i:sP)%' ),
			'percent before a word' => array( '25%ca' ),
			'several percentages'   => array( '10%20%30%' ),
			'encoded letters'       => array( 'wiki/%C3%8Dsland' ),
			'plain percent'         => array( '100% cotton' ),
		);
	}

	/**
	 * Keeping percent codes must not open a way around the tag stripping: whatever is stored, decoding
	 * it any number of times gives no tag.
	 *
	 * @dataProvider percent_tag_tricks
	 *
	 * @param string $text Text that hides a tag.
	 */
	public function test_helper_keeps_no_percent_code_that_decodes_to_a_tag( string $text ): void {
		$out     = aafm_sanitize_plain_text( $text );
		$decoded = $out;
		for ( $i = 0; $i < 20; $i++ ) {
			$decoded = rawurldecode( $decoded );
			$this->assertStringNotContainsString( '<', $decoded, "Stored as {$out}" );
		}
		$this->assertSame( $out, aafm_sanitize_plain_text( $out ), 'Sanitizing twice changes nothing.' );
	}

	/**
	 * Ways to hide a tag in percent codes.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function percent_tag_tricks(): array {
		return array(
			'encoded tag'          => array( '%3Cscript%3Ealert(1)%3C/script%3E' ),
			'encoded twice'        => array( '%253Cscript%253E' ),
			'encoded eight times'  => array( '%' . str_repeat( '25', 8 ) . '3Cscript>' ),
			'code inside a code'   => array( '%%3C3Cscript>' ),
			'hex digit encoded'    => array( '%3%63script>' ),
			'code split by a tag'  => array( '%<b>3Cscript>' ),
			'code split by a C0'   => array( "%\x013Cscript>" ),
			'code split by a bidi' => array( "%\u{202E}3Cscript>" ),
			'real tag with a code' => array( '<img%20src=x>alert(1)25%ca' ),
			'tag name with a code' => array( '<%73cript>alert(1)' ),
			'variables and a tag'  => array( '%%category%% %3Cb%3E' ),
		);
	}

	public function test_helper_with_a_percent_code_still_does_the_rest_of_the_cleaning(): void {
		$this->assertSame( 'a 25%ca b', aafm_sanitize_plain_text( "  <b>a</b>\n25%ca\x00\t\u{202E}b " ) );
		$this->assertSame( '', aafm_sanitize_plain_text( "25%ca\xC3\x28" ), 'Invalid UTF-8 is refused as before.' );
	}

	/** A key, slug or other identifier keeps the WordPress rule: no percent codes. */
	public function test_identifier_helper_drops_percent_codes(): void {
		$this->assertSame( 'wp_tegory', aafm_sanitize_identifier( "wp_%ca\x00tegory" ) );
		$this->assertSame( 'gallery', aafm_wpbakery_plain_text( '%5Bgallery%5D' ), 'An encoded shortcode bracket must not reach a WPBakery setting.' );
		$this->assertSame( array( 'dateline' => '%date(Y)%' ), aafm_sanitize_schema_array( array( 'date%calin%dae' => '%date(Y)%' ) ) );
	}

	public function test_post_title_and_excerpt_keep_percent_codes_through_create_update_and_undo(): void {
		$this->acting_as( 'administrator' );
		$made = aafm_exec_create_post(
			array(
				'title'   => 'Sale 25%ca',
				'content' => 'Body.',
				'excerpt' => 'Now 10%bb',
			)
		);
		$id   = (int) $made['post']['id'];
		$this->assertSame( 'Sale 25%ca', get_post( $id )->post_title );
		$this->assertSame( 'Now 10%bb', get_post( $id )->post_excerpt );

		$out = aafm_exec_update_post(
			array(
				'post_id' => $id,
				'title'   => 'Sale 30%da',
			)
		);
		$this->assertNotInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'Sale 30%da', get_post( $id )->post_title );
		$this->assertTrue( aafm_undo_value_passes_forward_rules( 'post:post_title', 'Sale 25%ca', array( 'ability' => 'aafm/update-post' ), array() ) );
	}

	/**
	 * WordPress keeps a percent code in the slug it makes from a title, and then does not find the post
	 * under that address.
	 */
	public function test_a_title_with_a_percent_code_gets_a_link_that_finds_the_post(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$this->acting_as( 'administrator' );
		$input = array(
			'title'   => "Hosting 50%faster \\ it's",
			'content' => 'Body.',
			'status'  => 'publish',
		);
		$first = (int) aafm_exec_create_post( $input )['post']['id'];
		$twin  = (int) aafm_exec_create_post( $input )['post']['id'];

		$this->assertSame( $input['title'], get_post( $first )->post_title );
		$this->assertSame( 'hosting-50ster-its', get_post( $first )->post_name );
		$this->assertSame( 'hosting-50ster-its-2', get_post( $twin )->post_name );
		$this->go_to( get_permalink( $first ) );
		$this->assertSame( $first, get_queried_object_id() );
	}

	public function test_a_draft_with_a_percent_code_gets_its_clean_slug_when_it_is_published(): void {
		$this->acting_as( 'administrator' );
		$id = (int) aafm_exec_create_post(
			array(
				'title'   => 'Sale 25%ca now',
				'content' => 'Body.',
				'status'  => 'draft',
			)
		)['post']['id'];
		$this->assertSame( '', get_post( $id )->post_name, 'A draft has no slug yet, as in WordPress.' );
		aafm_exec_update_post(
			array(
				'post_id' => $id,
				'status'  => 'publish',
			)
		);
		$this->assertSame( 'sale-25-now', get_post( $id )->post_name );

		$other = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Sale 30%da now',
			)
		);
		wp_update_post(
			array(
				'ID'          => $other,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( 'sale-30-now', get_post( $other )->post_name );
	}

	public function test_a_sent_a_stored_and_a_non_latin_slug_stay_as_they_are(): void {
		$this->acting_as( 'administrator' );
		$sent = (int) aafm_exec_create_post(
			array(
				'title'   => 'Sale 25%ca',
				'content' => 'Body.',
				'status'  => 'publish',
				'slug'    => 'my-sale',
			)
		)['post']['id'];
		$this->assertSame( 'my-sale', get_post( $sent )->post_name );
		aafm_exec_update_post(
			array(
				'post_id' => $sent,
				'title'   => 'Sale 60%ff',
			)
		);
		$this->assertSame( 'my-sale', get_post( $sent )->post_name );

		// wp_insert_post() with an ID and no post_name keeps the stored slug.
		wp_insert_post(
			array(
				'ID'          => $sent,
				'post_title'  => 'Sale 70%ff',
				'post_status' => 'publish',
			)
		);
		$this->assertSame( 'my-sale', get_post( $sent )->post_name );

		$arabic = self::factory()->post->create( array( 'post_title' => 'عنوان 100%' ) );
		$this->assertSame( sanitize_title( 'عنوان 100%' ), get_post( $arabic )->post_name );
		$only = self::factory()->post->create( array( 'post_title' => '%ca' ) );
		$this->assertStringNotContainsString( '%', get_post( $only )->post_name );
		$this->assertNotSame( '', get_post( $only )->post_name );
	}

	public function test_a_clean_slug_another_plugin_has_set_stays(): void {
		add_filter(
			'wp_insert_post_data',
			static function ( $data ) {
				$data['post_name'] = 'their-slug';
				return $data;
			},
			5
		);
		$id = self::factory()->post->create( array( 'post_title' => 'Hosting 50%faster' ) );

		$this->assertSame( 'their-slug', get_post( $id )->post_name );
	}
}
