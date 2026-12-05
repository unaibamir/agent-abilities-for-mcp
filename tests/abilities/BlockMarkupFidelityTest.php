<?php
/**
 * Block markup fidelity: what an agent writes inside block attributes is what gets stored.
 *
 * Covers the shared sanitizer aafm_kses_block_markup(). For a user who may post unfiltered HTML,
 * plain attribute text (no HTML tag in it) is stored exactly as sent, the way the block editor
 * stores it for that user. Attribute values that can open a tag, innerHTML, and every write by a
 * user without unfiltered_html keep exactly the wp_kses_post() result. <style> and <script>
 * elements are removed with their contents, and invalid delimiter JSON is reported.
 *
 * Assertions read parse_blocks() attrs, never the raw stored bytes: on the restore path
 * serialize_block_attributes() JSON-escapes &, <, > and -- as unicode escapes.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Abilities;

use AAFM\Tests\TestCase;

final class BlockMarkupFidelityTest extends TestCase {

	private function admin(): void {
		$this->acting_as( 'administrator' );
		$this->assertTrue( current_user_can( 'unfiltered_html' ), 'Fixture: an administrator posts unfiltered HTML.' );
	}

	private function author(): void {
		$this->acting_as( 'author' );
		$this->assertFalse( current_user_can( 'unfiltered_html' ), 'Fixture: an author does not post unfiltered HTML.' );
	}

	/**
	 * Create a published post through the create-post executor and return the response.
	 *
	 * @param string $content Block markup.
	 * @return array<string,mixed>
	 */
	private function create( string $content ): array {
		$res = aafm_exec_create_post(
			array(
				'title'   => 'Fidelity',
				'content' => $content,
				'status'  => 'publish',
			)
		);
		$this->assertIsArray( $res, is_wp_error( $res ) ? $res->get_error_message() : 'not an array' );
		return $res;
	}

	private function stored( array $res ): string {
		return (string) get_post( (int) $res['post']['id'] )->post_content;
	}

	/**
	 * The parsed blocks of what a create stored.
	 *
	 * @param array<string,mixed> $res Create response.
	 * @return array<int,array<string,mixed>>
	 */
	private function stored_blocks( array $res ): array {
		return parse_blocks( $this->stored( $res ) );
	}

	/**
	 * The attributes of the first block once its normalized markup has been through wp_kses_post().
	 *
	 * @param string $raw Block markup.
	 * @return array<string,mixed>
	 */
	private function kses_attrs( string $raw ): array {
		return (array) parse_blocks( $this->legacy_kses_post( serialize_blocks( parse_blocks( $raw ) ) ) )[0]['attrs'];
	}

	/**
	 * Runs wp_kses_post() on core's legacy parser, which is the pass the sanitizer runs for a user
	 * who may post unfiltered HTML. Core's own filter is used here, not the plugin's helper, so these
	 * comparisons fail if the sanitizer stops forcing the parser. Below WordPress 7.2 nothing reads
	 * the filter and this is plain wp_kses_post().
	 *
	 * @param string $html Markup.
	 * @return string
	 */
	private function legacy_kses_post( string $html ): string {
		$legacy = static fn(): bool => true;
		add_filter( 'wp_kses_force_legacy_parser', $legacy, PHP_INT_MAX );
		try {
			return wp_kses_post( $html );
		} finally {
			remove_filter( 'wp_kses_force_legacy_parser', $legacy, PHP_INT_MAX );
		}
	}

	/**
	 * Turn WordPress 7.2's HTML API kses on for the rest of the test, whatever a later core default
	 * is. The sanitizer still has to pick the legacy parser for an administrator.
	 */
	private function force_html_api_kses(): void {
		if ( ! function_exists( 'wp_sanitize_html_kses' ) ) {
			$this->markTestSkipped( 'The HTML API kses ships with WordPress 7.2.' );
		}
		add_filter( 'wp_kses_force_legacy_parser', '__return_false', PHP_INT_MAX );
	}

	/**
	 * Core's Code block stores "[" as &#91; so a shortcode shown as an example is not run. WordPress
	 * 7.2's kses decodes it, which would turn the example into a live shortcode. Core does not filter
	 * an administrator's content, so the plugin's own pass must not either.
	 */
	public function test_an_escaped_shortcode_in_a_code_block_stays_escaped_for_an_admin_on_the_html_api_kses(): void {
		$this->force_html_api_kses();
		$this->admin();
		$raw = '<!-- wp:code --><pre class="wp-block-code"><code>&#91;contact-form-7 id="12" title="Contact"]</code></pre><!-- /wp:code -->';
		$this->assertStringContainsString( '<code>[contact-form-7', wp_kses_post( $raw ), 'Fixture: the HTML API kses decodes the bracket.' );

		$stored = $this->stored( $this->create( $raw ) );

		$this->assertSame( '<!-- wp:code --><pre class="wp-block-code"><code>&#091;contact-form-7 id="12" title="Contact"]</code></pre><!-- /wp:code -->', $stored );
	}

	public function test_a_quote_entity_in_a_shortcode_attribute_survives_for_an_admin_on_the_html_api_kses(): void {
		$this->force_html_api_kses();
		$this->admin();
		$raw = '<!-- wp:shortcode -->[su_button url="#" desc="Say &quot;hi&quot;"]Go[/su_button]<!-- /wp:shortcode -->';
		$this->assertStringContainsString( 'desc="Say "hi""', wp_kses_post( $raw ), 'Fixture: the HTML API kses ends the attribute early.' );

		$this->assertSame( $raw, $this->stored( $this->create( $raw ) ) );
	}

	/**
	 * Core's own save filter runs the same parser for a user without unfiltered_html, in wp-admin
	 * too, so the plugin stores what core would store.
	 */
	public function test_a_user_without_unfiltered_html_keeps_the_default_parser_on_the_html_api_kses(): void {
		$this->force_html_api_kses();
		$this->author();
		$raw = '<!-- wp:code --><pre class="wp-block-code"><code>&#91;contact-form-7 id="12"]</code></pre><!-- /wp:code -->';

		$this->assertSame( wp_kses_post( $raw ), aafm_kses_block_markup( $raw )['content'] );
		$this->assertStringContainsString( '<code>[contact-form-7', aafm_kses_block_markup( $raw )['content'] );
	}

	public function test_the_legacy_parser_is_forced_for_the_one_call_only(): void {
		$this->force_html_api_kses();
		$this->admin();

		$this->assertSame( '&#091;x]', aafm_kses_post( '&#91;x]' ) );
		$this->assertSame( '[x]', wp_kses_post( '&#91;x]' ), 'The parser choice does not outlive the call.' );
		$this->assertNotFalse( has_filter( 'wp_kses_force_legacy_parser', '__return_false' ), 'A callback the site added is still on the hook.' );
	}

	public function test_replace_in_post_keeps_an_escaped_bracket_for_an_admin_on_the_html_api_kses(): void {
		$this->force_html_api_kses();
		$this->admin();
		$id = (int) self::factory()->post->create( array( 'post_content' => '<p>Paste MARK here.</p>' ) );

		$out = aafm_exec_replace_in_post(
			array(
				'post_id' => $id,
				'search'  => 'MARK',
				'replace' => '&#91;gallery&#93;',
			)
		);

		$this->assertIsArray( $out, is_wp_error( $out ) ? $out->get_error_message() : 'not an array' );
		$this->assertSame( '<p>Paste &#091;gallery&#093; here.</p>', (string) get_post( $id )->post_content );
	}

	public function test_ampersand_in_block_data_round_trips_for_an_admin(): void {
		$this->admin();
		$res = $this->create( '<!-- wp:rosh/contact-card {"name":"rosh/contact-card","data":{"lead":"Saturday & Sunday: closed"},"mode":"preview"} /-->' );

		$this->assertSame( 'Saturday & Sunday: closed', $this->stored_blocks( $res )[0]['attrs']['data']['lead'] ?? null );
	}

	public function test_angle_brackets_in_block_data_round_trip_for_an_admin(): void {
		$this->admin();
		$res   = $this->create( '<!-- wp:rosh/contact-card {"data":{"lead":"a > b and c < d","q":"say \"hi\""}} /-->' );
		$attrs = $this->stored_blocks( $res )[0]['attrs'] ?? array();

		$this->assertSame( 'a > b and c < d', $attrs['data']['lead'] ?? null );
		$this->assertSame( 'say "hi"', $attrs['data']['q'] ?? null );
	}

	public function test_ampersand_in_embed_url_round_trips_for_an_admin(): void {
		$this->admin();
		$res = $this->create( '<!-- wp:embed {"url":"https://www.youtube.com/watch?v=abc&t=10","type":"video","providerNameSlug":"youtube"} --><figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube"><div class="wp-block-embed__wrapper">https://www.youtube.com/watch?v=abc&amp;t=10</div></figure><!-- /wp:embed -->' );

		$this->assertSame( 'https://www.youtube.com/watch?v=abc&t=10', $this->stored_blocks( $res )[0]['attrs']['url'] ?? null );
	}

	/**
	 * Core's own content_save_pre kses runs for a user without unfiltered_html, whatever the plugin
	 * sends, so their & still becomes &amp; exactly as in their own block editor (plan 302 D3).
	 */
	public function test_core_kses_still_applies_to_a_user_without_unfiltered_html(): void {
		$this->author();
		$res = $this->create( '<!-- wp:rosh/contact-card {"data":{"lead":"Saturday & Sunday: closed"}} /-->' );

		$this->assertSame( 'Saturday &amp; Sunday: closed', $this->stored_blocks( $res )[0]['attrs']['data']['lead'] ?? null );
	}

	/**
	 * Core re-sanitizes this user's content on save; the write confirmation replays that and still
	 * certifies the write.
	 */
	public function test_a_user_without_unfiltered_html_still_gets_a_confirmed_write(): void {
		$this->author();
		$res = $this->create( '<!-- wp:rosh/x {"t":"a & b < c"} /--><!-- wp:html --><style>.a{}</style><p>x</p><!-- /wp:html -->' );

		$this->assertArrayHasKey( 'post', $res );
		$this->assertStringNotContainsString( '.a{}', $this->stored( $res ) );
	}

	public function test_style_element_leaves_no_css_text(): void {
		$this->admin();
		$res     = $this->create( '<!-- wp:html --><style>.mcp-t td{padding:12px}</style><table class="mcp-t"><tr><td>x</td></tr></table><!-- /wp:html -->' );
		$content = $this->stored( $res );

		$this->assertStringNotContainsString( 'padding:12px', $content );
		$this->assertStringContainsString( '<table class="mcp-t">', $content );
		$this->assertContains( 'removed_element', wp_list_pluck( $res['content_warnings'] ?? array(), 'code' ) );
	}

	public function test_invalid_delimiter_json_is_reported(): void {
		$this->admin();
		$res = $this->create( '<!-- wp:heading {"level":2,} --><h2 class="wp-block-heading">Hi</h2><!-- /wp:heading -->' );

		$rows = array_values(
			array_filter(
				$res['content_warnings'] ?? array(),
				static fn( array $row ): bool => 'invalid_block_attributes' === $row['code']
			)
		);
		$this->assertCount( 1, $rows );
		$this->assertSame( 'core/heading', $rows[0]['block'] );
	}

	public function test_plain_values_survive_and_html_values_are_still_cleaned(): void {
		$this->admin();
		$res = $this->create( '<!-- wp:group --><div class="wp-block-group"><!-- wp:rosh/x {"data":{"a":"S & S","b":"a > b < c","c":"<script>alert(1)</script>ok","d":"var(--wp--x)","e":"javascript:alert(1)"}} /--></div><!-- /wp:group -->' );

		$out  = $this->stored( $res );
		$data = $this->stored_blocks( $res )[0]['innerBlocks'][0]['attrs']['data'] ?? array();
		$this->assertSame( 'S & S', $data['a'] ?? null );
		$this->assertSame( 'a > b < c', $data['b'] ?? null );
		$this->assertSame( 'javascript:alert(1)', $data['e'] ?? null );
		// The kses value, whichever parser ran: the legacy one keeps the script text, 7.2's drops it.
		$this->assertSame( $this->kses_attrs( '<!-- wp:rosh/x {"c":"<script>alert(1)</script>ok"} /-->' )['c'], $data['c'] ?? null );
		$this->assertStringNotContainsString( '<', (string) ( $data['c'] ?? '' ) );
		$this->assertSame( 'var(--wp--x)', $data['d'] ?? null );
		$this->assertStringNotContainsString( '<script', $out );
		$this->assertSame( 1, substr_count( $out, '<!-- wp:rosh/x' ) );
	}

	public function test_markup_without_blocks_is_byte_identical_to_today(): void {
		$this->admin();
		$raw = '<p>Hi & bye</p>';
		$res = $this->create( $raw );

		$this->assertSame( $this->legacy_kses_post( $raw ), $this->stored( $res ) );
	}

	public function test_block_markup_with_nothing_to_restore_is_byte_identical_to_today(): void {
		$this->admin();
		$raw = '<!-- wp:paragraph {"style":{"color":{"text":"#fff"}}} --><p class="has-text-color" style="color:#fff">A &amp; B</p><!-- /wp:paragraph -->';
		$res = $this->create( $raw );

		$this->assertSame( $this->legacy_kses_post( $raw ), $this->stored( $res ) );
	}

	/**
	 * A raw "<" inside the comment JSON used to be rewritten before the block parser ran, which
	 * merged key b into key c. Both keys survive; b is restored, c keeps the cleaned value.
	 */
	public function test_a_raw_less_than_in_comment_json_keeps_every_key(): void {
		$this->admin();
		$res   = $this->create( '<!-- wp:rosh/x {"b":"a > b < c","c":"<script>alert(1)</script>ok"} /-->' );
		$attrs = $this->stored_blocks( $res )[0]['attrs'] ?? array();

		$this->assertSame( array( 'b', 'c' ), array_keys( $attrs ) );
		$this->assertSame( 'a > b < c', $attrs['b'] );
		$this->assertSame( $this->kses_attrs( '<!-- wp:rosh/x {"c":"<script>alert(1)</script>ok"} /-->' )['c'], $attrs['c'] );
		$this->assertStringNotContainsString( '<', $attrs['c'] );
	}

	/**
	 * Values kses reads as a tag inside a block comment. kses of the raw markup would break the
	 * opener into visible text, so the stored content is the kses-of-normalized tree instead.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function data_raw_less_than_kses_reads_as_a_tag(): array {
		return array(
			'comparison' => array( 'a < b and c > d' ),
			'age range'  => array( 'Kids < 12 > free' ),
		);
	}

	/**
	 * The admin's write stores one valid paragraph block, not a broken opener shown as text.
	 *
	 * @dataProvider data_raw_less_than_kses_reads_as_a_tag
	 *
	 * @param string $name Block metadata name.
	 */
	public function test_a_raw_less_than_kses_reads_as_a_tag_keeps_the_block_valid( string $name ): void {
		$this->admin();
		$res    = $this->create( '<!-- wp:paragraph {"metadata":{"name":"' . $name . '"}} --><p>Body</p><!-- /wp:paragraph -->' );
		$stored = $this->stored( $res );
		$blocks = parse_blocks( $stored );

		$this->assertStringNotContainsString( '&lt;!--', $stored );
		$this->assertCount( 1, $blocks, 'One block, no stray text or orphan closer.' );
		$this->assertSame( 'core/paragraph', $blocks[0]['blockName'] );
		$this->assertSame( '<p>Body</p>', $blocks[0]['innerHTML'] );
	}

	/**
	 * Two keys kses would merge if it read the raw comment JSON.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function data_raw_less_than_key_merge(): array {
		return array(
			'b restored'       => array( '{"a":"x < y","b":"z > w"}' ),
			'nothing restored' => array( '{"a":"x < y and z > w","b":"v"}' ),
		);
	}

	/**
	 * Both keys stay in the one block, whether or not a sibling value is restored.
	 *
	 * @dataProvider data_raw_less_than_key_merge
	 *
	 * @param string $json Delimiter JSON.
	 */
	public function test_a_raw_less_than_keeps_both_keys_in_one_block( string $json ): void {
		$this->admin();
		$res    = $this->create( '<!-- wp:paragraph ' . $json . ' --><p>Body</p><!-- /wp:paragraph -->' );
		$blocks = $this->stored_blocks( $res );

		$this->assertCount( 1, $blocks );
		$this->assertSame( 'core/paragraph', $blocks[0]['blockName'] );
		$this->assertSame( array( 'a', 'b' ), array_keys( (array) $blocks[0]['attrs'] ) );
	}

	/**
	 * Non-canonical but harmless markup (extra spaces inside the delimiters, no "<" in the JSON)
	 * with nothing to restore is still wp_kses_post() of it, byte for byte.
	 */
	public function test_non_canonical_harmless_markup_is_byte_identical_to_wp_kses_post(): void {
		$this->admin();
		$raw = '<!--   wp:paragraph   {"align":"center"}   --><p class="has-text-align-center">Wide</p><!--   /wp:paragraph   -->';

		$this->assertSame( 'core/paragraph', parse_blocks( $raw )[0]['blockName'], 'Fixture: the parser reads the spaced delimiter.' );
		$this->assertNotSame( serialize_blocks( parse_blocks( $raw ) ), $raw, 'Fixture: the markup is not canonical.' );
		$this->assertSame( $this->legacy_kses_post( $raw ), aafm_kses_block_markup( $raw )['content'] );
	}

	public function test_a_value_that_can_open_a_tag_is_still_cleaned(): void {
		$this->admin();
		// The comment value is JSON-escaped, as serialize_blocks() writes it: a raw "-->" ends the block comment for
		// the block parser of WordPress 7.2, as it does for a browser.
		$raw    = '<!-- wp:rosh/x {"plain":"A & B","img":"<img src=x onerror=alert(1)>hi","comment":"\u003c!\u002d\u002d x \u002d\u002d\u003ey","closer":"</p>z"} /-->';
		$result = aafm_kses_block_markup( $raw );
		$attrs  = parse_blocks( $result['content'] )[0]['attrs'] ?? array();
		$kses   = parse_blocks( $this->legacy_kses_post( serialize_blocks( parse_blocks( $raw ) ) ) )[0]['attrs'];

		$this->assertSame( 'A & B', $attrs['plain'] ?? null, 'A plain value is restored.' );
		foreach ( array( 'img', 'comment', 'closer' ) as $key ) {
			$this->assertSame( $kses[ $key ], $attrs[ $key ] ?? null, "$key keeps the kses value." );
		}
		$this->assertStringNotContainsString( 'onerror', (string) $attrs['img'] );
	}

	/**
	 * Core's kses empties a template-part tagName that is not an allowed post element. That value
	 * has no "<", but kses rewrote it rather than entity-encoding it, so it keeps the kses side.
	 */
	public function test_a_template_part_tag_name_that_kses_empties_stays_empty_for_an_admin(): void {
		$this->admin();
		$raw    = '<!-- wp:template-part {"slug":"header","tagName":"script","area":"A & B"} /-->';
		$result = aafm_kses_block_markup( $raw );
		$attrs  = parse_blocks( $result['content'] )[0]['attrs'] ?? array();

		$this->assertSame( '', $attrs['tagName'] ?? null, 'The tagName kses emptied is not restored.' );
		$this->assertSame( 'A & B', $attrs['area'] ?? null, 'An entity-encoded value beside it is still restored.' );
	}

	public function test_a_restored_value_cannot_close_the_block_comment(): void {
		$this->admin();
		// JSON-escaped, as serialize_blocks() writes it: a raw "-->" ends the block comment for the block parser of
		// WordPress 7.2. The restored value is the decoded "a --> b".
		$raw    = '<!-- wp:rosh/x {"t":"a \u002d\u002d\u003e b"} /--><!-- wp:paragraph --><p>after</p><!-- /wp:paragraph -->';
		$result = aafm_kses_block_markup( $raw );
		$blocks = array_values(
			array_filter(
				parse_blocks( $result['content'] ),
				static fn( array $b ): bool => null !== $b['blockName']
			)
		);

		$this->assertCount( 2, $blocks, 'The restored value did not close the comment early.' );
		$this->assertSame( 'a --> b', $blocks[0]['attrs']['t'] ?? null );
		$this->assertSame( 'core/paragraph', $blocks[1]['blockName'] );
	}

	/**
	 * What the block editor stores for an administrator: the attribute text exactly as sent.
	 */
	public function test_a_restored_value_is_stored_exactly_as_sent(): void {
		$this->admin();
		$res   = $this->create( '<!-- wp:rosh/x {"u":"java&#9script:","t":"a & b"} /-->' );
		$attrs = $this->stored_blocks( $res )[0]['attrs'] ?? array();

		$this->assertSame( 'java&#9script:', $attrs['u'] ?? null );
		$this->assertSame( 'a & b', $attrs['t'] ?? null );
	}

	public function test_a_user_without_unfiltered_html_gets_exactly_wp_kses_post(): void {
		$this->author();
		$raw    = '<!-- wp:rosh/x {"u":"java&#9script:","t":"a & b","b":"a > b < c"} /--><!-- wp:paragraph --><p>A & B</p><!-- /wp:paragraph -->';
		$result = aafm_kses_block_markup( $raw );

		$this->assertSame( wp_kses_post( $raw ), $result['content'] );
		$this->assertSame( array(), $result['warnings'] );
	}

	/**
	 * Markup the sanitizer finds nothing to restore in comes back byte for byte as wp_kses_post().
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public function data_nothing_to_restore(): array {
		return array(
			'core blocks with inline styles' => array( 'administrator', '<!-- wp:group {"style":{"color":{"background":"#000000"}}} --><div class="wp-block-group has-background" style="background-color:#000000"><!-- wp:paragraph {"style":{"color":{"text":"#ffffff"}}} --><p class="has-text-color" style="color:#ffffff">Hi</p><!-- /wp:paragraph --></div><!-- /wp:group -->' ),
			'spaced delimiter JSON'          => array( 'administrator', '<!-- wp:heading { "level" : 3 } --><h3 class="wp-block-heading">Spaced</h3><!-- /wp:heading -->' ),
			'tab-indented delimiter JSON'    => array( 'administrator', "<!-- wp:heading {\n\t\"level\": 3\n} --><h3 class=\"wp-block-heading\">Tabbed</h3><!-- /wp:heading -->" ),
			'two spaces after the opener'    => array( 'administrator', '<!--  wp:paragraph --><p>Two spaces</p><!-- /wp:paragraph -->' ),
			'freeform HTML between blocks'   => array( 'administrator', "<p>Free & loose</p>\n<!-- wp:paragraph --><p>Block</p><!-- /wp:paragraph -->\n<div>tail</div>" ),
			'kses changes innerHTML only'    => array( 'administrator', '<!-- wp:paragraph {"align":"center"} --><p class="has-text-align-center" onclick="x()">A & B</p><!-- /wp:paragraph -->' ),
			'empty string'                   => array( 'administrator', '' ),
			'no blocks'                      => array( 'administrator', '<p>Just <strong>HTML</strong> & text</p>' ),
			'limited user with & in attrs'   => array( 'author', '<!-- wp:rosh/x {"data":{"lead":"S & S"}} /--><!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' ),
		);
	}

	/**
	 * The as-sent markup comes back as wp_kses_post() of it, byte for byte.
	 *
	 * @dataProvider data_nothing_to_restore
	 *
	 * @param string $role Role to act as.
	 * @param string $raw  Markup.
	 */
	public function test_markup_with_nothing_to_restore_is_byte_identical_to_wp_kses_post( string $role, string $raw ): void {
		$this->acting_as( $role );
		$this->assertSame( 'administrator' === $role ? $this->legacy_kses_post( $raw ) : wp_kses_post( $raw ), aafm_kses_block_markup( $raw )['content'] );
	}

	/**
	 * When kses changes the block tree's shape, nothing is restored and the kses output is returned
	 * as is, never a mix of the two trees. kses collapses "--" inside an HTML comment, so a block
	 * name with a double dash (valid for the block parser) comes back renamed.
	 */
	public function test_a_tree_mismatch_falls_back_to_kses_output(): void {
		$this->use_legacy_kses(); // The legacy parser renames the block; the HTML API kses of WordPress 7.2 keeps its name.
		$this->admin();
		$raw = '<!-- wp:rosh/x {"t":"S & S"} /--><!-- wp:acme--x/y --><p>x</p><!-- /wp:acme--x/y -->';

		$this->assertSame(
			array( 'rosh/x', 'acme-x/y' ),
			wp_list_pluck( parse_blocks( wp_kses_post( $raw ) ), 'blockName' ),
			'Fixture: kses must rename the second block.'
		);
		$this->assertSame( wp_kses_post( $raw ), aafm_kses_block_markup( $raw )['content'] );
	}

	public function test_inner_html_is_never_restored(): void {
		$this->admin();
		$raw    = '<!-- wp:paragraph {"t":"S & S"} --><p onclick="alert(1)">A &amp; B</p><!-- /wp:paragraph -->';
		$result = aafm_kses_block_markup( $raw );
		$block  = parse_blocks( $result['content'] )[0];
		$kses   = parse_blocks( $this->legacy_kses_post( $raw ) )[0];

		$this->assertSame( 'S & S', $block['attrs']['t'] ?? null, 'The attribute is restored.' );
		$this->assertSame( $kses['innerHTML'], $block['innerHTML'] );
		$this->assertSame( $kses['innerContent'], $block['innerContent'] );
		$this->assertStringNotContainsString( 'onclick', $result['content'] );
	}

	public function test_style_and_script_elements_are_removed_with_their_contents(): void {
		$this->admin();
		$result = aafm_kses_block_markup( '<!-- wp:html --><style>.a{color:red}</style><script>alert(1)</script><p>keep</p><!-- /wp:html -->' );

		$this->assertStringNotContainsString( 'color:red', $result['content'] );
		$this->assertStringNotContainsString( 'alert(1)', $result['content'] );
		$this->assertStringContainsString( '<p>keep</p>', $result['content'] );
		$this->assertSame( array( 'removed_element', 'removed_element' ), wp_list_pluck( $result['warnings'], 'code' ) );
		$this->assertSame( array( '', '' ), wp_list_pluck( $result['warnings'], 'block' ) );
	}

	public function test_a_style_closer_with_a_space_still_closes_the_element(): void {
		$this->admin();
		$result = aafm_kses_block_markup( '<!-- wp:html --><style>.a{color:red}</style ><p>keep</p><!-- /wp:html -->' );

		$this->assertStringNotContainsString( 'color:red', $result['content'] );
		$this->assertStringContainsString( '<p>keep</p>', $result['content'] );
		$this->assertSame( array( 'removed_element' ), wp_list_pluck( $result['warnings'], 'code' ) );
	}

	public function test_a_style_tag_inside_a_quoted_attribute_is_not_an_element(): void {
		$this->admin();
		$raw    = '<!-- wp:html --><p title="<style>x</style>">t</p><!-- /wp:html -->';
		$result = aafm_kses_block_markup( $raw );

		$this->assertSame( $this->legacy_kses_post( $raw ), $result['content'] );
		$this->assertSame( array(), $result['warnings'] );
	}

	public function test_a_script_tag_inside_delimiter_json_is_left_to_the_attribute_rules(): void {
		$this->admin();
		$raw    = '<!-- wp:rosh/x {"c":"<script>alert(1)</script>ok"} /-->';
		$result = aafm_kses_block_markup( $raw );

		// Not an element, so nothing is removed; the value can open a tag, so nothing is restored.
		// kses of the raw markup breaks the comment, so the normalized kses tree is stored.
		$this->assertSame( array(), $result['warnings'] );
		$this->assertSame( parse_blocks( $this->legacy_kses_post( serialize_blocks( parse_blocks( $raw ) ) ) ), parse_blocks( $result['content'] ) );
		$this->assertStringEndsWith( 'ok', (string) ( parse_blocks( $result['content'] )[0]['attrs']['c'] ?? '' ) );
		$this->assertStringNotContainsString( '&lt;!--', $result['content'] );
		$this->assertStringNotContainsString( '<script', $result['content'] );
	}

	public function test_an_unclosed_style_element_is_left_for_kses(): void {
		$this->admin();
		$raw    = '<p>keep</p><style>.a{color:red}';
		$result = aafm_kses_block_markup( $raw );

		$this->assertSame( $this->legacy_kses_post( $raw ), $result['content'] );
		$this->assertSame( array(), $result['warnings'] );
	}
}
