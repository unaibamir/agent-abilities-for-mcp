<?php
/**
 * Shared host-API stub helpers for the Wave 4 integration tests.
 *
 * The DDEV site ships none of the five host plugins (Yoast / Rank Math / AIOSEO /
 * ACF / WooCommerce) and must stay that way, so every integration slice forces its
 * integration active through the per-slug filter and defines just the slice of the
 * host API its abilities call. This trait centralises that: force_integration()
 * flips the filter (and remembers it so tear-down removes it), and the per-host
 * helpers below define the minimal stubs a slice needs. Every class/function stub is
 * guarded so a second include in the same process never fatals.
 *
 * This file lives under tests/ and never ships; the source-scan security rails only
 * walk includes/, so nothing here is in their scope.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests;

require_once __DIR__ . '/WcOrderItemTaxStub.php';

/**
 * Host-API stub helpers, mixed into an integration slice's test case.
 */
trait IntegrationStubs {

	/**
	 * Slugs forced active during the current test, removed on tear-down.
	 *
	 * @var array<int,string>
	 */
	private array $aafm_forced_integrations = array();

	/**
	 * Force an integration active for the current test via its per-slug filter.
	 *
	 * @param string $slug One of 'yoast' | 'rankmath' | 'aioseo' | 'acf' | 'woocommerce'.
	 * @return void
	 */
	protected function force_integration( string $slug ): void {
		add_filter( 'aafm_integration_active_' . $slug, '__return_true' );
		$this->aafm_forced_integrations[] = $slug;
	}

	/**
	 * Lift the high-risk floor for the current test.
	 *
	 * The enabled-abilities reader subtracts the locked high-risk set, so while the floor is up the
	 * eight money-and-authority WooCommerce abilities never register and every suite that exercises
	 * their behaviour gets a null ability back. Those suites are testing what the ability does once
	 * the operator has reached it, which is the state after the master switch is on, so they opt
	 * into that state here rather than each poking the option by hand.
	 *
	 * Call this only where an unlocked category is genuinely the state under test, never to make an
	 * unrelated failure go away: the floor being up is the default a test has to justify leaving.
	 *
	 * @return void
	 */
	protected function unlock_high_risk_abilities(): void {
		update_option( 'aafm_high_risk_abilities_unlocked', true );
	}

	/**
	 * Define the minimal Yoast host surface: the WPSEO_VERSION constant so detection reports Yoast
	 * active, plus a rendered-head filter so the yoast-get-head ability returns a non-empty string.
	 *
	 * @return void
	 */
	protected function stub_yoast(): void {
		if ( ! defined( 'WPSEO_VERSION' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- mimicking Yoast's own constant so detection sees it; a test stub, never shipped.
			define( 'WPSEO_VERSION', 'stub-test' );
		}
		add_filter(
			'aafm_seo_rendered_head',
			static fn( string $head, int $id, string $plugin ): string => 'yoast' === $plugin ? '<title>Yoast head ' . $id . '</title>' : $head,
			10,
			3
		);
	}

	/**
	 * Define the minimal Rank Math host surface: the RankMath marker class so detection reports Rank
	 * Math active, plus a rendered-head filter so the rankmath-get-head ability returns a non-empty
	 * string. The rank_math_* post meta (incl. the serialized robots array and the dynamic schema
	 * keys) is read/written with core get_post_meta/update_post_meta, so no extra store is needed.
	 *
	 * Also defines a stub \RankMath\Sitemap\Cache_Watcher:
	 * the real class's invalidate_post() is a public static that records nothing, so a stub that
	 * only records its calls is enough to prove which write paths call it and which do not, without
	 * modelling the real sitemap cache itself.
	 *
	 * @return void
	 */
	protected function stub_rankmath(): void {
		if ( ! class_exists( 'RankMath' ) ) {
			eval( 'class RankMath {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class-only marker stub for tests; never shipped.
		}
		if ( ! class_exists( 'RankMath\\Sitemap\\Cache_Watcher' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a call-recording stub for tests; never shipped.
			eval(
				'namespace RankMath\\Sitemap; class Cache_Watcher {'
				. 'public static array $invalidated_post_ids = array();'
				. 'public static function invalidate_post( $post_id ) { self::$invalidated_post_ids[] = (int) $post_id; }'
				. '}'
			);
		}
		\RankMath\Sitemap\Cache_Watcher::$invalidated_post_ids = array();
		add_filter(
			'aafm_seo_rendered_head',
			static fn( string $head, int $id, string $plugin ): string => 'rankmath' === $plugin ? '<title>Rank Math head ' . $id . '</title>' : $head,
			10,
			3
		);
	}

	/**
	 * Define the minimal AIOSEO host surface: the aioseo() marker function so detection reports AIOSEO
	 * active, a stateful AIOSEO\Plugin\Common\Models\Post model backed by AioseoStubStore (so a write
	 * through getPost->set->save round-trips on a following getPost - the real-model code path), and a
	 * rendered-head filter so the aioseo-get-head ability returns a non-empty string.
	 *
	 * @return void
	 */
	protected function stub_aioseo(): void {
		AioseoStubStore::reset();
		if ( ! function_exists( 'aioseo' ) ) {
			eval( 'function aioseo() { return \AAFM\Tests\AioseoStubStore::app(); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a function-only marker stub for tests; never shipped.
		}
		if ( ! class_exists( 'AIOSEO\\Plugin\\Common\\Models\\Post' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
			eval( $this->aafm_aioseo_post_model_source() );
		}
		// The stubbed AIOSEO must look like a
		// SUPPORTED one, since that is what it is standing in for. aafm_aioseo_version() has no
		// real AIOSEO_VERSION constant to read in this environment (only the marker function
		// above is defined), so without this the version floor fails closed
		// for every test that relies on real (unforced) detection rather than the outer
		// aafm_integration_active_aioseo filter.
		//
		// A real, defined constant here, NOT a filter - measured, not assumed. A filter added
		// inside a test method does not survive to the NEXT test method: WP's own test base class
		// snapshots $wp_filter once before the very first test runs and restores that exact
		// snapshot in every test's tear_down() (_backup_hooks()/_restore_hooks() in
		// wordpress-tests-lib/includes/abstract-testcase.php), which silently erases any filter a
		// test adds, whether or not it is ever explicitly removed. Confirmed directly: an earlier
		// attempt at this fix used add_filter() here and a later test in the same run still saw
		// has_filter('aafm_aioseo_version') === false. A defined constant is a language-level fact,
		// not a hook, so it survives that restore exactly the way the aioseo() marker function and
		// the model class above already do - the established, working pattern in this same method.
		// This does NOT reopen AioseoVersionFloorTest's below-floor/undetectable cases: aafm_aioseo_
		// version() applies apply_filters() AFTER reading the constant, and that test's own filter
		// callback ignores the value it receives and returns its own fixed one, so it fully
		// overrides this constant for the one test method where it runs - constants and filters
		// compose here, they do not conflict.
		if ( ! defined( 'AIOSEO_VERSION' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- mimicking AIOSEO's own constant so the version floor sees a supported install; a test stub, never shipped.
			define( 'AIOSEO_VERSION', '5.0.0.1' );
		}
		add_filter(
			'aafm_seo_rendered_head',
			static fn( string $head, int $id, string $plugin ): string => 'aioseo' === $plugin ? '<title>AIOSEO head ' . $id . '</title>' : $head,
			10,
			3
		);
	}

	/**
	 * Source of the stub AIOSEO\Plugin\Common\Models\Post model. Kept as a string so the eval is
	 * guarded by class_exists and the trait file holds exactly one object structure (the trait).
	 *
	 * The static getPost($id) returns a model populated from AioseoStubStore (a blank-defaults
	 * instance when no row exists, mirroring real AIOSEO). Public props mirror the wp_aioseo_posts
	 * columns the ability touches. save() writes the props back to the store. A test-only stub.
	 *
	 * @return string
	 */
	private function aafm_aioseo_post_model_source(): string {
		return <<<'PHP'
namespace AIOSEO\Plugin\Common\Models;
class Post {
	public $post_id = 0;
	public $title = '';
	public $description = '';
	public $canonical_url = '';
	public $og_title = '';
	public $og_description = '';
	public $og_image_custom_url = '';
	public $og_image_type = 'default';
	public $twitter_title = '';
	public $twitter_description = '';
	public $twitter_image_custom_url = '';
	public $twitter_image_type = 'default';
	public $twitter_use_og = true;
	public $robots_noindex = false;
	public $robots_nofollow = false;
	public $robots_default = true;
	public static function getPost( $post_id ) {
		$row = \AAFM\Tests\AioseoStubStore::get( (int) $post_id );
		$model = new self();
		foreach ( $row as $k => $v ) {
			if ( property_exists( $model, $k ) ) {
				$model->$k = $v;
			}
		}
		$model->post_id = (int) $post_id;
		return $model;
	}
	public function exists() {
		// Real AIOSEO: true once the post has its row in aioseo_posts.
		return \AAFM\Tests\AioseoStubStore::has( (int) $this->post_id );
	}
	public static function savePost( $postId, $data ) {
		// Fix round 1, delegation audit sweep: mirrors the SHAPE of the real AIOSEO
		// Post::savePost($postId, $data) - a patch-keyed $data array applied onto the CURRENT
		// model, then saved - without replicating the real vendor's own internal filters/hooks/
		// default-format-tracking, which are the real vendor's job, not this plugin's. What this
		// stub exists to verify is the PATCH KEY MAPPING: the real vendor's robots patch keys are
		// the bare 'noindex'/'nofollow'/'default', NOT the model column names
		// 'robots_noindex'/'robots_nofollow'/'robots_default'. Records every call so a test can
		// assert the vendor save path (not a bare property-set-then-save()) was actually taken.
		\AAFM\Tests\AioseoStubStore::$save_post_calls[] = array( 'post_id' => (int) $postId, 'data' => $data );
		if ( empty( $data ) ) {
			return false;
		}
		if ( '' !== \AAFM\Tests\AioseoStubStore::$save_post_error ) {
			return \AAFM\Tests\AioseoStubStore::$save_post_error;
		}
		$robots_columns = array(
			'noindex'  => 'robots_noindex',
			'nofollow' => 'robots_nofollow',
			'default'  => 'robots_default',
		);
		// Models\Post::checkForDefaultFormat() (AIOSEO 5.0.5): title and description are trimmed as
		// strings, so a NULL becomes '', and a value equal to its default format is stored as NULL.
		foreach ( array( 'title', 'description' ) as $format_key ) {
			if ( array_key_exists( $format_key, $data ) ) {
				$trimmed             = trim( (string) $data[ $format_key ] );
				$default             = \AAFM\Tests\AioseoStubStore::$default_formats[ $format_key ] ?? null;
				$data[ $format_key ] = '' !== $trimmed && $trimmed === $default ? null : $trimmed;
			}
		}
		if ( \AAFM\Tests\AioseoStubStore::$mirror_meta ) {
			// updatePostMeta() writes each text key as the save leaves it: og and twitter keys untrimmed,
			// so a NULL there is stored as a NULL row.
			foreach ( array( 'title', 'description', 'og_title', 'og_description', 'twitter_title', 'twitter_description' ) as $text_key ) {
				if ( array_key_exists( $text_key, $data ) ) {
					update_post_meta( (int) $postId, '_aioseo_' . $text_key, $data[ $text_key ] );
				}
			}
		}
		$model = self::getPost( $postId );
		foreach ( $data as $key => $value ) {
			$column = $robots_columns[ $key ] ?? $key;
			if ( property_exists( $model, $column ) ) {
				// Post::applyPatchFields() (AIOSEO 5.0.7) runs each text field through sanitize_text_field().
				if ( is_string( $value ) && '' !== $value && 1 !== preg_match( '/url/', $column ) ) {
					$value = sanitize_text_field( $value );
				}
				$model->$column = $value;
			}
		}
		$model->save();
	}
	public function save() {
		// Real AIOSEO's Model::save() returns void, never a bool (L11) - a "failure" here means the
		// write silently does not persist, exercisable only through the read-back verification the
		// executor now does, not through a fabricated return value.
		if ( \AAFM\Tests\AioseoStubStore::$save_should_fail ) {
			return;
		}
		\AAFM\Tests\AioseoStubStore::save( (int) $this->post_id, get_object_vars( $this ) );
	}
}
PHP;
	}

	/**
	 * Define the minimal ACF host surface so detection reports ACF active and the ACF abilities
	 * can read field-group structure + hydrated values and record writes.
	 *
	 * ACF's functions are global and defined once per process, so the actual field/value state
	 * lives in a process-wide store (AcfStubStore) that this helper RESETS and seeds on every
	 * call. The guarded function definitions below read+write that store, so within a test a
	 * value written through update_field() is visible to a following get_field()/get_fields().
	 *
	 * Config shape (per the A1 plan):
	 *   array(
	 *     'groups' => array( array( 'key' => 'group_1', 'title' => 'Hero',
	 *                  'fields' => array( array( 'key' => 'field_1', 'label' => 'Headline', 'type' => 'text' ) ) ) ),
	 *     'values' => array( 'field_1' => 'Hello' ),  // seeds the current object's hydrated values.
	 *     'block_types' => array( 'acf/hero' ),  // names acf_has_block_type() reports as ACF blocks.
	 *   )
	 *
	 * Defining get_field() does not make real ACF detection true (that needs class ACF), so the
	 * slice forces the integration filter explicitly, and the host-inactive test drives the
	 * aafm_acf_active seam to false.
	 *
	 * @param array<string,mixed> $config Group + value seed.
	 * @return void
	 */
	protected function stub_acf( array $config ): void {
		AcfStubStore::reset();
		AcfStubStore::$groups = isset( $config['groups'] ) && is_array( $config['groups'] ) ? $config['groups'] : array();
		$values               = isset( $config['values'] ) && is_array( $config['values'] ) ? $config['values'] : array();
		// Seed the seeded values under every object selector the test might read, plus the
		// "current object" bucket (selector '' / 0) ACF uses when no explicit id is given.
		AcfStubStore::$seed_values = $values;
		AcfStubStore::$block_types = isset( $config['block_types'] ) && is_array( $config['block_types'] ) ? $config['block_types'] : array();

		// Build the field-definition index (key => {key,label,type}) from the group fields so
		// acf_get_field() can resolve a field's type for type-aware sanitize.
		foreach ( AcfStubStore::$groups as $group ) {
			$fields = isset( $group['fields'] ) && is_array( $group['fields'] ) ? $group['fields'] : array();
			foreach ( $fields as $field ) {
				if ( isset( $field['key'] ) ) {
					AcfStubStore::$field_defs[ (string) $field['key'] ] = $field;
				}
			}
		}

		if ( ! function_exists( 'acf_get_field_groups' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only marker stub for tests; never shipped.
			eval( 'function acf_get_field_groups( $args = array() ) { return \AAFM\Tests\AcfStubStore::groups_without_fields(); }' );
		}
		if ( ! function_exists( 'acf_get_fields' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only marker stub for tests; never shipped.
			eval( 'function acf_get_fields( $group ) { return \AAFM\Tests\AcfStubStore::fields_for_group( $group ); }' );
		}
		if ( ! function_exists( 'acf_has_block_type' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only marker stub for tests; never shipped.
			eval( 'function acf_has_block_type( $name ) { return in_array( $name, \AAFM\Tests\AcfStubStore::$block_types, true ); }' );
		}
		if ( ! function_exists( 'acf_get_field' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only marker stub for tests; never shipped.
			eval( 'function acf_get_field( $key ) { return \AAFM\Tests\AcfStubStore::field_def( $key ); }' );
		}
		if ( ! function_exists( 'get_fields' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only marker stub for tests; never shipped.
			eval( 'function get_fields( $selector = false ) { return \AAFM\Tests\AcfStubStore::all_values( $selector ); }' );
		}
		if ( ! function_exists( 'get_field' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only marker stub for tests; never shipped.
			eval( 'function get_field( $selector, $post_id = false, $format = true ) { return $format ? \AAFM\Tests\AcfStubStore::value_formatted( $selector, $post_id ) : \AAFM\Tests\AcfStubStore::value( $selector, $post_id ); }' );
		}
		if ( ! function_exists( 'update_field' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only marker stub for tests; never shipped.
			eval( 'function update_field( $selector, $value, $post_id = false ) { return \AAFM\Tests\AcfStubStore::record( $selector, $value, $post_id ); }' );
		}
	}

	/**
	 * Seed the WcAttributeStubStore with the two default global attributes used across WC1c tests.
	 *
	 * Call this after stub_woocommerce(), which resets the attribute store at the top of its own
	 * body (via WcAttributeStubStore::reset()), to ensure the attributes are seeded for each test
	 * that needs them.
	 *
	 * Seeded: id 1 = Color (pa_color, select), id 2 = Size (pa_size, select).
	 *
	 * @return void
	 */
	protected function seed_wc_attributes(): void {
		$color                    = new \stdClass();
		$color->attribute_id      = 1;
		$color->attribute_label   = 'Color';
		$color->attribute_name    = 'color';
		$color->attribute_type    = 'select';
		$color->attribute_orderby = 'menu_order';
		$color->attribute_public  = false;
		WcAttributeStubStore::seed( 1, $color );

		$size                    = new \stdClass();
		$size->attribute_id      = 2;
		$size->attribute_label   = 'Size';
		$size->attribute_name    = 'size';
		$size->attribute_type    = 'select';
		$size->attribute_orderby = 'menu_order';
		$size->attribute_public  = false;
		WcAttributeStubStore::seed( 2, $size );
	}

	/**
	 * Define wc_get_order_statuses() alone, without the rest of the WooCommerce surface.
	 *
	 * Split out of stub_woocommerce() so a pure unit test that only needs the status vocabulary
	 * (the detail map's enum resolver) does not have to drag in the WC_Product/WC_Order class
	 * stubs and their backing stores.
	 *
	 * @return void
	 */
	protected function stub_wc_order_statuses(): void {
		if ( ! function_exists( 'wc_get_order_statuses' ) ) {
			// Serves WcOrderStubStore::$order_statuses (the default seven; a test can add custom
			// statuses the way real WC's wc_order_statuses filter lets plugins do).
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_get_order_statuses() { return \AAFM\Tests\WcOrderStubStore::$order_statuses; }' );
		}
	}

	/**
	 * Define the minimal WooCommerce host surface so detection reports WooCommerce active and the
	 * product abilities can list/read/create/update/delete through the WC CRUD layer.
	 *
	 * WooCommerce's wc_get_product/wc_get_products are global and the WC_Product class is declared
	 * once per process, so the actual product state lives in a process-wide store (WcStubStore) that
	 * this helper RESETS and seeds on every call. The guarded definitions below read+write that
	 * store, so within a test a product created/updated through ->save() is visible to a following
	 * wc_get_product()/wc_get_products(), and ->delete(true) removes it.
	 *
	 * Defining the WooCommerce marker class makes real WC detection true; the slice still forces the
	 * integration filter explicitly, and the host-inactive test drives the aafm_woocommerce_active
	 * seam to false.
	 *
	 * @param array<int,array<string,mixed>> $products Seed products (each an id => data array, or a
	 *                                                 data array carrying its own 'id'). Defaults to
	 *                                                 one simple product id 101.
	 * @return void
	 */
	protected function stub_woocommerce( array $products = array() ): void {
		WcStubStore::reset();
		WcAttributeStubStore::reset();

		// WooCommerce grants administrators (and shop managers) the manage_woocommerce capability on
		// activation; the stock WP administrator role does not carry it. Mirror that here so an admin
		// can exercise the product abilities while an editor still genuinely lacks the cap. The role
		// option write is rolled back by the transaction-isolated fixture, so live state is untouched.
		$admin = get_role( 'administrator' );
		if ( null !== $admin && ! $admin->has_cap( 'manage_woocommerce' ) ) {
			$admin->add_cap( 'manage_woocommerce' );
		}

		// WooCommerce creates the 'customer' role on activation (WC_Install::create_roles():
		// add_role( 'customer', 'Customer', array( 'read' => true ) )). Stock WP has no such role.
		// aafm_exec_wc_list_customers() queries that role through WP_User_Query, so the role has to
		// exist here for the list ability to be exercised against real WP user queries rather than
		// against a fabricated WooCommerce API. Rolled back by the transaction-isolated fixture.
		if ( null === get_role( 'customer' ) ) {
			add_role( 'customer', 'Customer', array( 'read' => true ) );
		}

		if ( array() === $products ) {
			$products = array(
				array(
					'id'           => 101,
					'name'         => 'Test Widget',
					'sku'          => 'WIDGET-101',
					'price'        => '19.99',
					'status'       => 'publish',
					'stock_status' => 'instock',
				),
			);
		}
		foreach ( $products as $product ) {
			$product = (array) $product;
			WcStubStore::seed( (int) ( $product['id'] ?? WcStubStore::$next_id ), $product );
		}

		if ( ! class_exists( 'WooCommerce' ) ) {
			eval( 'class WooCommerce {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class-only marker stub for tests; never shipped.
		}
		if ( ! class_exists( 'WC_Product_Attribute' ) ) {
			// A minimal WC_Product_Attribute mirroring the real data shape (id/name/options/position/
			// visible/variation). The product abilities build these to write attributes, and the stub
			// WC_Product::set_attributes() keeps only instances of this class - exactly as real
			// WooCommerce does. Defined before WC_Product so set_attributes() can reference it.
			eval( $this->aafm_wc_product_attribute_class_source() ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
		}
		if ( ! class_exists( 'WC_Data_Exception' ) ) {
			// Real WooCommerce throws this from WC_Product::set_sku() (and other WC_Data setters) on
			// an invalid/duplicated value - see WooCommerceContractTest::
			// test_create_product_with_a_duplicate_sku_is_a_clean_error() for the vendor-verified
			// contract. Defined before WC_Product/WC_Product_Variation so their set_sku() can throw it.
			eval( 'class WC_Data_Exception extends \Exception { protected $error_code = ""; public function __construct( $code = "", $message = "", $http_status_code = 400, $data = array() ) { $this->error_code = (string) $code; parent::__construct( (string) $message ); } public function getErrorCode() { return $this->error_code; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class-only marker stub for tests; never shipped.
		}
		if ( ! class_exists( 'WC_Product' ) ) {
			// A minimal WC_Product backed by WcStubStore: getters read the stored data, setters stage
			// changes on the instance, save() persists, delete() removes. Only the methods the product
			// abilities call are implemented. A test-only stub, never shipped.
			eval( $this->aafm_wc_product_class_source() ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
		}
		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			// 208 FIX-2 item 4: real WooCommerce's own create path instantiates WC_Product_Simple, not
			// the bare WC_Product base class. Empty body is enough here - the only real difference,
			// pushing 'ajax_add_to_cart' onto $supports in the constructor, is a front-end template
			// flag this MCP ability never reads (it builds its response from accessors, never a
			// template), and the object is superseded by a fresh wc_get_product() factory read
			// before any response is built either way.
			eval( 'class WC_Product_Simple extends WC_Product {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
		}
		if ( ! class_exists( 'WC_Product_Variation' ) ) {
			// A minimal WC_Product_Variation backed by the same WcStubStore (a variation is a product
			// row carrying type='variation' and a parent_id). Its get_attributes() returns the flat
			// name=>value map a real variation exposes (NOT the WC_Product_Attribute objects a variable
			// parent returns). Defined after WC_Product so the parent class exists. A test-only stub.
			eval( $this->aafm_wc_variation_class_source() ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
		}
		if ( ! function_exists( 'wc_get_product' ) ) {
			// Fix Code MED-1: return a WC_Product_Variation when the stored row is a variation
			// (type=variation), else a base WC_Product - mirroring real WooCommerce, so
			// aafm_wc_get_variation()'s instanceof WC_Product_Variation branch is the exercised path.
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_get_product( $id = false ) { $id = (int) $id; if ( ! \AAFM\Tests\WcStubStore::exists( $id ) ) { return false; } $row = \AAFM\Tests\WcStubStore::get( $id ); return ( "variation" === ( $row["type"] ?? "" ) ) ? new \WC_Product_Variation( $id ) : new \WC_Product( $id ); }' );
		}
		if ( ! function_exists( 'wc_get_products' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_get_products( $args = array() ) { return \AAFM\Tests\WcStubStore::query( $args ); }' );
		}
		if ( ! function_exists( 'wc_get_product_terms' ) ) {
			// Mirrors real WooCommerce's wc_get_product_terms() (wc-term-functions.php:178-184)
			// without its caching wrapper (caching is transparent to the outcome under test): reads
			// REAL WordPress object-term relationships via the real wp_get_post_terms(), so a product
			// id genuinely has to carry a real term assignment (wp_set_object_terms()) for this to
			// return anything - exactly the coupling the production delegation now relies on.
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_get_product_terms( $product_id, $taxonomy, $args = array() ) { if ( ! taxonomy_exists( $taxonomy ) ) { return array(); } return apply_filters( "woocommerce_get_product_terms", wp_get_post_terms( $product_id, $taxonomy, $args ), $product_id, $taxonomy, $args ); }' );
		}

		// Global product attribute (taxonomy) stubs (W4-WC1c). Each mirrors the real WC function's
		// signature and delegates to WcAttributeStubStore, which holds a stdClass row per attribute
		// using the real WC field names (attribute_id / attribute_name / attribute_label / etc.).
		if ( ! function_exists( 'wc_get_attribute_taxonomies' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_get_attribute_taxonomies() { return \AAFM\Tests\WcAttributeStubStore::all(); }' );
		}
		if ( ! function_exists( 'wc_get_attribute' ) ) {
			// Mirrors real WooCommerce's wc_get_attribute() (wc-attribute-functions.php:472-488)
			// field-for-field: looks the id up in the same store wc_get_attribute_taxonomies() reads,
			// then renames to the API shape, including wc_attribute_taxonomy_name() for slug.
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_get_attribute( $id ) { $row = \AAFM\Tests\WcAttributeStubStore::$attributes[ (int) $id ] ?? null; if ( null === $row ) { return null; } $attribute = new \stdClass(); $attribute->id = (int) $row->attribute_id; $attribute->name = $row->attribute_label; $attribute->slug = wc_attribute_taxonomy_name( $row->attribute_name ); $attribute->type = $row->attribute_type; $attribute->order_by = $row->attribute_orderby; $attribute->has_archives = (bool) $row->attribute_public; return $attribute; }' );
		}
		if ( ! function_exists( 'wc_create_attribute' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_create_attribute( $args ) { $id = \AAFM\Tests\WcAttributeStubStore::create( (array) $args ); return ( $id > 0 ) ? $id : new \WP_Error( "wc_attribute_create_failed", "Create failed." ); }' );
		}
		if ( ! function_exists( 'wc_update_attribute' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_update_attribute( $id, $args ) { $ok = \AAFM\Tests\WcAttributeStubStore::update( (int) $id, (array) $args ); return $ok ? (int) $id : new \WP_Error( "wc_attribute_update_failed", "Update failed." ); }' );
		}
		if ( ! function_exists( 'wc_delete_attribute' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_delete_attribute( $id ) { return \AAFM\Tests\WcAttributeStubStore::delete( (int) $id ); }' );
		}
		if ( ! function_exists( 'wc_attribute_taxonomy_name' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_attribute_taxonomy_name( $name ) { return "pa_" . $name; }' );
		}
		if ( ! function_exists( 'wc_sanitize_taxonomy_name' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_sanitize_taxonomy_name( $name ) { return sanitize_title( $name ); }' );
		}

		// Order stubs (W4-WC2). wc_get_orders() and wc_get_order() (the order variant, different from
		// the product variant of the same function name) delegate to WcOrderStubStore. The WC_Order
		// class is defined via eval so the class_exists guard prevents double-define across tests.
		if ( ! class_exists( 'WC_Order' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
			eval( $this->aafm_wc_order_class_source() );
		}
		if ( ! function_exists( 'wc_get_orders' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_get_orders( $args = array() ) { return \AAFM\Tests\WcOrderStubStore::query( $args ); }' );
		}
		if ( ! function_exists( 'wc_orders_count' ) ) {
			// 208 FIX-3 item 3: mirrors what the production count executor asked wc_get_orders() for
			// directly before this fix, now behind the real vendor function's own signature -
			// reusing WcOrderStubStore::query() keeps the type/status filtering identical to every
			// other order-reading stub in this trait.
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_orders_count( $status, $type = "" ) { $args = array( "status" => $status, "limit" => 1, "paginate" => true, "return" => "ids" ); if ( "" !== $type ) { $args["type"] = $type; } $result = \AAFM\Tests\WcOrderStubStore::query( $args ); return ( is_object( $result ) && isset( $result->total ) ) ? (int) $result->total : 0; }' );
		}
		// NOTE: wc_get_order() is also defined above for products (returns WC_Product). WooCommerce
		// uses the same function name for both - in real WC, wc_get_order() returns a WC_Order when
		// the post type is shop_order. Since the stubs are process-wide, if wc_get_product() has
		// already defined wc_get_order for products (it hasn't - wc_get_order is NOT the same as
		// wc_get_product), we define wc_get_order separately here. The product stubs use
		// wc_get_product(); orders use wc_get_order().
		if ( ! function_exists( 'wc_get_order' ) ) {
			// Returns WC_Order_Refund when the id is in the refund map, WC_Order when it is a
			// regular order, or false when the id is unknown. Mirrors real WooCommerce behaviour
			// where shop_order_refund posts return WC_Order_Refund from wc_get_order().
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_get_order( $id = false ) { if ( \AAFM\Tests\WcOrderStubStore::$throw_on_get ) { throw new \RuntimeException( "stub order factory failure" ); } $id = (int) $id; if ( null !== \AAFM\Tests\WcOrderStubStore::get_refund_by_id( $id ) ) { return new \WC_Order_Refund( $id ); } if ( ! \AAFM\Tests\WcOrderStubStore::exists( $id ) ) { return false; } return new \WC_Order( $id ); }' );
		}
		$this->stub_wc_order_statuses();

		// Note and refund stubs (W4-WC2.3). These delegate entirely to WcOrderStubStore so tests
		// can seed notes/refunds per test and assert round-trip reads/creates/deletes without WC.
		if ( ! class_exists( 'WC_Order_Refund' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
			eval( $this->aafm_wc_order_refund_class_source() );
		}
		if ( ! function_exists( 'wc_get_order_notes' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_get_order_notes( $args = array() ) { $order_id = isset( $args["order_id"] ) ? (int) $args["order_id"] : 0; return \AAFM\Tests\WcOrderStubStore::get_notes( $order_id ); }' );
		}
		if ( ! function_exists( 'wc_delete_order_note' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_delete_order_note( $note_id ) { return \AAFM\Tests\WcOrderStubStore::delete_note( (int) $note_id ); }' );
		}
		if ( ! function_exists( 'wc_delete_order_item' ) ) {
			// Mirrors real wc_delete_order_item(): removes one persisted order-item row by item id.
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_delete_order_item( $item_id ) { return \AAFM\Tests\WcOrderStubStore::delete_item( (int) $item_id ); }' );
		}
		if ( ! function_exists( 'wc_create_refund' ) ) {
			// Captures the full $args (including the per-line refund_tax map the executor builds) into
			// WcOrderStubStore::$last_refund_args so a test can assert how a line item's refund_tax was
			// distributed across its tax rates, then persists the refund exactly as before.
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_create_refund( $args = array() ) { \AAFM\Tests\WcOrderStubStore::$last_refund_args = $args; $order_id = isset( $args["order_id"] ) ? (int) $args["order_id"] : 0; $amount = isset( $args["amount"] ) ? (string) $args["amount"] : "0.00"; $reason = isset( $args["reason"] ) ? (string) $args["reason"] : ""; if ( ! \AAFM\Tests\WcOrderStubStore::exists( $order_id ) ) { return new \WP_Error( "wc_create_refund_failed", "Order not found." ); } if ( \AAFM\Tests\WcOrderStubStore::$refund_should_fail ) { return new \WP_Error( "wc_create_refund_failed", "Refund refused." ); } return \AAFM\Tests\WcOrderStubStore::add_refund( $order_id, $amount, $reason ); }' );
		}
		// The base WC_Order_Item carries no get_taxes() - real WooCommerce only defines it on
		// WC_Order_Item_Product (and the other taxed subtypes), never the base class (pinned by
		// WooCommerceContractTest::test_get_taxes_is_not_on_base_order_item()). A coupon/fee-shaped
		// line id resolves to this base class so the executor's method_exists() guard is exercisable.
		if ( ! class_exists( 'WC_Order_Item' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
			eval( 'class WC_Order_Item { protected $data = array(); public function __construct( $data = array() ) { $this->data = (array) $data; } public function get_id() { return (int) ( $this->data["id"] ?? 0 ); } public function get_type() { return (string) ( $this->data["type"] ?? "line_item" ); } }' );
		}
		// A product line item carries the tax map the refund executor reads via
		// $order->get_item()->get_taxes(). get_taxes() returns the real WooCommerce shape:
		// array( 'total' => array( rate_id => amount ) ).
		if ( ! class_exists( 'WC_Order_Item_Product' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
			eval( 'class WC_Order_Item_Product extends WC_Order_Item { public function get_taxes() { return (array) ( $this->data["taxes"] ?? array() ); } }' );
		}
		// Minimal stand-ins for the two WooCommerce price helpers the refund executor calls. wc_format_decimal
		// normalises a money string (rounding to $dp when given); wc_get_price_decimals is the store precision.
		if ( ! function_exists( 'wc_get_price_decimals' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_get_price_decimals() { return 2; }' );
		}
		if ( ! function_exists( 'wc_format_decimal' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_format_decimal( $number, $dp = false, $trim_zeros = false ) { $number = (float) $number; if ( false === $dp ) { return (string) $number; } return number_format( round( $number, (int) $dp ), (int) $dp, ".", "" ); }' );
		}

		// Customer stubs (W4-WC3). WC_Customer is defined via eval so class_exists prevents
		// double-define across tests. The customer abilities hydrate via `new WC_Customer( $id )` and
		// validate with get_id() (mirroring real WooCommerce, which has NO wc_get_customer() helper),
		// so the WC_Customer stub constructor leaves data['id'] = 0 for unknown ids. The delete path
		// is intentionally NOT stubbed here: the wc-delete-customer executor calls wp_delete_user() on
		// a real WP user (same as the delete-user ability), so delete tests create real WP users.
		if ( ! class_exists( 'WC_Customer' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
			eval( $this->aafm_wc_customer_class_source() );
		}
		if ( ! function_exists( 'wc_create_new_customer' ) ) {
			// Mirrors the real WooCommerce wc_create_new_customer(): it wp_insert_user()s a real WP
			// user with role 'customer' and returns that user's id (or a WP_Error). Creating the real
			// user matters - aafm_exec_wc_list_customers() finds customers with WP_User_Query on the
			// customer role, so a stub that only wrote to the store would make create and list
			// disagree and hide exactly the class of bug this stub set once hid.
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_create_new_customer( $email, $username = "", $password = "", $args = array() ) { if ( \AAFM\Tests\WcCustomerStubStore::$create_should_fail ) { return new \WP_Error( "registration-error", "Create failed." ); } $username = "" !== $username ? $username : "user" . wp_rand( 1000, 999999 ); $id = wp_insert_user( array( "user_login" => $username, "user_email" => $email, "user_pass" => "" !== $password ? $password : wp_generate_password(), "role" => "customer" ) ); if ( is_wp_error( $id ) ) { return $id; } \AAFM\Tests\WcCustomerStubStore::seed( (int) $id, array( "email" => $email, "username" => $username ) ); return (int) $id; }' );
		}
	}

	/**
	 * Seed the WcOrderStubStore with default order fixtures for WC2 tests.
	 *
	 * Seeds order id 5001 with a billing email + phone so PII-exposure tests can assert presence.
	 * Call after stub_woocommerce() (which resets the product store but not the order store), and
	 * before registering order abilities.
	 *
	 * @return void
	 */
	protected function seed_wc_orders(): void {
		WcOrderStubStore::reset();
		WcOrderStubStore::seed(
			5001,
			array(
				'number'               => '5001',
				'status'               => 'processing',
				'total'                => '49.99',
				'currency'             => 'USD',
				'date_created'         => '2024-06-01T10:00:00',
				'date_paid'            => '2024-06-01T10:01:00',
				'customer_id'          => 42,
				'customer_note'        => 'Please deliver before noon.',
				'payment_method'       => 'bacs',
				'payment_method_title' => 'Direct bank transfer',
				'items'                => array(
					array(
						'id'         => 1,
						'name'       => 'Test Widget',
						'product_id' => 101,
						'quantity'   => 2,
						'subtotal'   => '39.98',
						'total'      => '39.98',
					),
				),
				'billing'              => array(
					'first_name' => 'Jane',
					'last_name'  => 'Doe',
					'company'    => 'Acme Corp',
					'address_1'  => '123 Main St',
					'address_2'  => '',
					'city'       => 'Springfield',
					'state'      => 'IL',
					'postcode'   => '62701',
					'country'    => 'US',
					'email'      => 'billing@example.com',
					'phone'      => '+1-555-0100',
				),
				'shipping'             => array(
					'first_name' => 'Jane',
					'last_name'  => 'Doe',
					'company'    => '',
					'address_1'  => '123 Main St',
					'address_2'  => '',
					'city'       => 'Springfield',
					'state'      => 'IL',
					'postcode'   => '62701',
					'country'    => 'US',
				),
				'total_tax'            => '4.00',
				'subtotal'             => '39.98',
				'shipping_total'       => '5.99',
			)
		);
	}

	/**
	 * The source of the stub WC_Order class. Kept as a string so the eval definition is guarded
	 * by class_exists and the trait file holds exactly one object structure (the trait).
	 *
	 * The WC_Order stub reads from WcOrderStubStore keyed by id. Its getters mirror the real
	 * WooCommerce WC_Order API the order abilities call: get_id, get_order_number, get_status,
	 * get_total, get_currency, get_date_created, get_date_paid, get_customer_id, get_items,
	 * get_billing_*, get_shipping_*, get_customer_note, get_total_tax, get_subtotal,
	 * get_shipping_total. WC_DateTime is not needed; date fields are stored as strings.
	 *
	 * @return string
	 */
	private function aafm_wc_order_class_source(): string {
		return <<<'PHP'
class WC_Order {
	private $data = array();
	public function __construct( $id = 0 ) {
		$id = (int) $id;
		$stored = \AAFM\Tests\WcOrderStubStore::get( $id );
		$this->data = is_array( $stored ) ? $stored : array( 'id' => 0 );
	}
	// Doc 214, finding 6. get_order_number() mirrors real WC_Order::get_order_number()
	// (class-wc-order.php), which applies the literal 'woocommerce_order_number' filter - NOT the
	// get_prop() 'woocommerce_order_get_*' pattern every other simple prop below uses (object_type
	// = 'order'). get_items() mirrors WC_Abstract_Order::get_items(), filtered
	// 'woocommerce_order_get_items'. get_total_refunded/get_total_tax_refunded/
	// get_total_shipping_refunded are read straight off the data store cache in real WC with NO
	// filter at all (class-wc-order.php), so they deliberately stay unfiltered here too.
	public function get_id() { return (int) ( $this->data['id'] ?? 0 ); }
	public function get_order_number() { return (string) apply_filters( 'woocommerce_order_number', $this->data['number'] ?? (string) $this->get_id(), $this ); }
	public function get_status() { return (string) apply_filters( 'woocommerce_order_get_status', $this->data['status'] ?? 'processing', $this ); }
	// Mirrors WC_Order::is_editable(): pending, on-hold and auto-draft only. That is the line
	// WooCommerce itself draws for editing an order's items, and the order abilities now use it to
	// decide whether recalculating totals may also recompute tax.
	public function is_editable() { return in_array( $this->get_status(), array( 'pending', 'on-hold', 'auto-draft' ), true ); }
	public function get_total() { return (string) apply_filters( 'woocommerce_order_get_total', $this->data['total'] ?? '0.00', $this ); }
	public function get_currency() { return (string) apply_filters( 'woocommerce_order_get_currency', $this->data['currency'] ?? 'USD', $this ); }
	public function get_date_created() { return apply_filters( 'woocommerce_order_get_date_created', $this->data['date_created'] ?? null, $this ); }
	public function get_date_paid() { return apply_filters( 'woocommerce_order_get_date_paid', $this->data['date_paid'] ?? null, $this ); }
	public function get_customer_id() { return (int) apply_filters( 'woocommerce_order_get_customer_id', $this->data['customer_id'] ?? 0, $this ); }
	public function get_customer_note() { return (string) apply_filters( 'woocommerce_order_get_customer_note', $this->data['customer_note'] ?? '', $this ); }
	public function get_payment_method() { return (string) apply_filters( 'woocommerce_order_get_payment_method', $this->data['payment_method'] ?? '', $this ); }
	public function get_payment_method_title() { return (string) apply_filters( 'woocommerce_order_get_payment_method_title', $this->data['payment_method_title'] ?? '', $this ); }
	public function get_items( $types = 'line_item' ) { return (array) apply_filters( 'woocommerce_order_get_items', $this->data['items'] ?? array(), $this, $types ); }
	public function get_total_tax() { return (string) apply_filters( 'woocommerce_order_get_total_tax', $this->data['total_tax'] ?? '0.00', $this ); }
	public function get_subtotal() { return (string) apply_filters( 'woocommerce_order_get_subtotal', $this->data['subtotal'] ?? '0.00', $this ); }
	public function get_shipping_total() { return (string) apply_filters( 'woocommerce_order_get_shipping_total', $this->data['shipping_total'] ?? '0.00', $this ); }
	public function get_total_refunded() { return (float) ( $this->data['total_refunded'] ?? 0 ); }
	public function get_total_tax_refunded() { return (float) ( $this->data['total_tax_refunded'] ?? 0 ); }
	public function get_total_shipping_refunded() { return (float) ( $this->data['total_shipping_refunded'] ?? 0 ); }
	public function get_billing_first_name() { return (string) apply_filters( 'woocommerce_order_get_billing_first_name', $this->data['billing']['first_name'] ?? '', $this ); }
	public function get_billing_last_name() { return (string) apply_filters( 'woocommerce_order_get_billing_last_name', $this->data['billing']['last_name'] ?? '', $this ); }
	public function get_billing_company() { return (string) apply_filters( 'woocommerce_order_get_billing_company', $this->data['billing']['company'] ?? '', $this ); }
	public function get_billing_address_1() { return (string) apply_filters( 'woocommerce_order_get_billing_address_1', $this->data['billing']['address_1'] ?? '', $this ); }
	public function get_billing_address_2() { return (string) apply_filters( 'woocommerce_order_get_billing_address_2', $this->data['billing']['address_2'] ?? '', $this ); }
	public function get_billing_city() { return (string) apply_filters( 'woocommerce_order_get_billing_city', $this->data['billing']['city'] ?? '', $this ); }
	public function get_billing_state() { return (string) apply_filters( 'woocommerce_order_get_billing_state', $this->data['billing']['state'] ?? '', $this ); }
	public function get_billing_postcode() { return (string) apply_filters( 'woocommerce_order_get_billing_postcode', $this->data['billing']['postcode'] ?? '', $this ); }
	public function get_billing_country() { return (string) apply_filters( 'woocommerce_order_get_billing_country', $this->data['billing']['country'] ?? '', $this ); }
	public function get_billing_email() { return (string) apply_filters( 'woocommerce_order_get_billing_email', $this->data['billing']['email'] ?? '', $this ); }
	public function get_billing_phone() { return (string) apply_filters( 'woocommerce_order_get_billing_phone', $this->data['billing']['phone'] ?? '', $this ); }
	public function get_shipping_first_name() { return (string) apply_filters( 'woocommerce_order_get_shipping_first_name', $this->data['shipping']['first_name'] ?? '', $this ); }
	public function get_shipping_last_name() { return (string) apply_filters( 'woocommerce_order_get_shipping_last_name', $this->data['shipping']['last_name'] ?? '', $this ); }
	public function get_shipping_company() { return (string) apply_filters( 'woocommerce_order_get_shipping_company', $this->data['shipping']['company'] ?? '', $this ); }
	public function get_shipping_address_1() { return (string) apply_filters( 'woocommerce_order_get_shipping_address_1', $this->data['shipping']['address_1'] ?? '', $this ); }
	public function get_shipping_address_2() { return (string) apply_filters( 'woocommerce_order_get_shipping_address_2', $this->data['shipping']['address_2'] ?? '', $this ); }
	public function get_shipping_city() { return (string) apply_filters( 'woocommerce_order_get_shipping_city', $this->data['shipping']['city'] ?? '', $this ); }
	public function get_shipping_state() { return (string) apply_filters( 'woocommerce_order_get_shipping_state', $this->data['shipping']['state'] ?? '', $this ); }
	public function get_shipping_postcode() { return (string) apply_filters( 'woocommerce_order_get_shipping_postcode', $this->data['shipping']['postcode'] ?? '', $this ); }
	public function get_shipping_country() { return (string) apply_filters( 'woocommerce_order_get_shipping_country', $this->data['shipping']['country'] ?? '', $this ); }
	public function set_status( $v ) { $s = (string) $v; $this->data['status'] = 'wc-' === substr( $s, 0, 3 ) ? substr( $s, 3 ) : $s; }
	public function update_status( $v ) { if ( \AAFM\Tests\WcOrderStubStore::$update_status_should_fail ) { return false; } $s = (string) $v; $this->data['status'] = 'wc-' === substr( $s, 0, 3 ) ? substr( $s, 3 ) : $s; return true; }
	public function set_customer_id( $v ) { $this->data['customer_id'] = (int) $v; }
	public function set_customer_note( $v ) { $this->data['customer_note'] = (string) $v; }
	public function set_billing_first_name( $v ) { $this->data['billing']['first_name'] = (string) $v; }
	public function set_billing_last_name( $v ) { $this->data['billing']['last_name'] = (string) $v; }
	public function set_billing_company( $v ) { $this->data['billing']['company'] = (string) $v; }
	public function set_billing_address_1( $v ) { $this->data['billing']['address_1'] = (string) $v; }
	public function set_billing_address_2( $v ) { $this->data['billing']['address_2'] = (string) $v; }
	public function set_billing_city( $v ) { $this->data['billing']['city'] = (string) $v; }
	public function set_billing_state( $v ) { $this->data['billing']['state'] = (string) $v; }
	public function set_billing_postcode( $v ) { $this->data['billing']['postcode'] = (string) $v; }
	public function set_billing_country( $v ) { $this->data['billing']['country'] = (string) $v; }
	public function set_billing_email( $v ) { $this->data['billing']['email'] = (string) $v; }
	public function set_billing_phone( $v ) { $this->data['billing']['phone'] = (string) $v; }
	public function set_shipping_first_name( $v ) { $this->data['shipping']['first_name'] = (string) $v; }
	public function set_shipping_last_name( $v ) { $this->data['shipping']['last_name'] = (string) $v; }
	public function set_shipping_company( $v ) { $this->data['shipping']['company'] = (string) $v; }
	public function set_shipping_address_1( $v ) { $this->data['shipping']['address_1'] = (string) $v; }
	public function set_shipping_address_2( $v ) { $this->data['shipping']['address_2'] = (string) $v; }
	public function set_shipping_city( $v ) { $this->data['shipping']['city'] = (string) $v; }
	public function set_shipping_state( $v ) { $this->data['shipping']['state'] = (string) $v; }
	public function set_shipping_postcode( $v ) { $this->data['shipping']['postcode'] = (string) $v; }
	public function set_shipping_country( $v ) { $this->data['shipping']['country'] = (string) $v; }
	public function add_product( $product, $qty = 1 ) {
		// Models real WC_Abstract_Order::add_product(): the item row is saved IMMEDIATELY (before,
		// and regardless of, $order->save()), the new item id is returned, and the save path can
		// throw mid-loop (opt-in via WcOrderStubStore::$add_product_throw_on_call).
		++\AAFM\Tests\WcOrderStubStore::$add_product_calls;
		if ( \AAFM\Tests\WcOrderStubStore::$add_product_throw_on_call > 0
			&& \AAFM\Tests\WcOrderStubStore::$add_product_calls === \AAFM\Tests\WcOrderStubStore::$add_product_throw_on_call ) {
			throw new \RuntimeException( 'Simulated add_product failure.' );
		}
		if ( \AAFM\Tests\WcOrderStubStore::$add_product_returns_zero ) {
			return 0;
		}
		$pid = is_object( $product ) && method_exists( $product, 'get_id' ) ? (int) $product->get_id() : (int) $product;
		$qty = (int) $qty;
		$price = is_object( $product ) && method_exists( $product, 'get_price' ) ? (float) $product->get_price() : 0.0;
		$name = is_object( $product ) && method_exists( $product, 'get_name' ) ? (string) $product->get_name() : '';
		$line = number_format( $price * $qty, 2, '.', '' );
		$item = array( 'id' => \AAFM\Tests\WcOrderStubStore::$next_item_id++, 'name' => $name, 'product_id' => $pid, 'quantity' => $qty, 'subtotal' => $line, 'total' => $line );
		$this->data['items'][] = $item;
		\AAFM\Tests\WcOrderStubStore::persist_item( (int) ( $this->data['id'] ?? 0 ), $item );
		return $item['id'];
	}
	public function calculate_totals( $and_taxes = true ) {
		// Recorded so a test can assert WHETHER taxes were recomputed, not just that a total moved.
		\AAFM\Tests\WcOrderStubStore::$last_calculate_totals_and_taxes = (bool) $and_taxes;
		if ( \AAFM\Tests\WcOrderStubStore::$calculate_totals_should_throw ) {
			throw new \RuntimeException( 'Simulated calculate_totals failure.' );
		}
		$subtotal = 0.0;
		foreach ( (array) ( $this->data['items'] ?? array() ) as $item ) {
			$subtotal += (float) ( $item['total'] ?? 0 );
		}
		$this->data['subtotal'] = number_format( $subtotal, 2, '.', '' );
		$this->data['total']    = number_format( $subtotal + (float) ( $this->data['shipping_total'] ?? 0 ) + (float) ( $this->data['total_tax'] ?? 0 ), 2, '.', '' );
		// WooCommerce saves the order at the end (abstract-wc-order.php:2444 on 11.1.2), so a new
		// order gets its id here.
		$this->save();
		return $this->data['total'];
	}
	public function add_order_note( $note, $customer_note = false, $added_by_user = false ) { $note = (string) $note; $customer_note = (bool) $customer_note; $added_by_user = (bool) $added_by_user; $id = (int) ( $this->data['id'] ?? 0 ); return \AAFM\Tests\WcOrderStubStore::add_note( $id, $note, $customer_note, $added_by_user ); }
	public function get_refunds() { $id = (int) ( $this->data['id'] ?? 0 ); return \AAFM\Tests\WcOrderStubStore::get_refunds_for_order( $id ); }
	public function get_item( $item_id, $load_from_db = true ) { foreach ( (array) ( $this->data['items'] ?? array() ) as $item ) { $item = (array) $item; if ( (int) ( $item['id'] ?? 0 ) === (int) $item_id ) { return array_key_exists( 'product_id', $item ) ? new \WC_Order_Item_Product( $item ) : new \WC_Order_Item( $item ); } } return false; }
	// WC_Data::delete() asks woocommerce_pre_delete_order first and returns any non-null answer.
	public function delete( $force = false ) { $check = apply_filters( 'woocommerce_pre_delete_order', null, $this, $force ); if ( null !== $check ) { return $check; } $id = (int) ( $this->data['id'] ?? 0 ); return \AAFM\Tests\WcOrderStubStore::delete_order( $id ); }
	public function save() { $id = (int) ( $this->data['id'] ?? 0 ); $id = \AAFM\Tests\WcOrderStubStore::save( $this->data ); $this->data['id'] = $id; return $id; }
}
PHP;
	}

	/**
	 * The source of the stub WC_Product class. Kept as a string so the eval definition is guarded by
	 * class_exists and the trait file still holds exactly one object structure (the trait).
	 *
	 * @return string
	 */
	private function aafm_wc_product_attribute_class_source(): string {
		return <<<'PHP'
class WC_Product_Attribute {
	private $data = array( 'id' => 0, 'name' => '', 'options' => array(), 'position' => 0, 'visible' => false, 'variation' => false );
	public function get_id() { return (int) $this->data['id']; }
	public function get_name() { return (string) $this->data['name']; }
	public function get_options() { return (array) $this->data['options']; }
	public function get_position() { return (int) $this->data['position']; }
	public function get_visible() { return (bool) $this->data['visible']; }
	public function get_variation() { return (bool) $this->data['variation']; }
	public function set_id( $v ) { $this->data['id'] = (int) $v; }
	public function set_name( $v ) { $this->data['name'] = (string) $v; }
	public function set_options( $v ) { $this->data['options'] = (array) $v; }
	public function set_position( $v ) { $this->data['position'] = (int) $v; }
	public function set_visible( $v ) { $this->data['visible'] = (bool) $v; }
	public function set_variation( $v ) { $this->data['variation'] = (bool) $v; }
}
PHP;
	}

	private function aafm_wc_product_class_source(): string {
		return <<<'PHP'
class WC_Product {
	private $data = array();
	public function __construct( $id = 0 ) {
		$id = (int) $id;
		$stored = \AAFM\Tests\WcStubStore::get( $id );
		$this->data = is_array( $stored ) ? $stored : array( 'id' => 0 );
	}
	public function get_id() { return (int) ( $this->data['id'] ?? 0 ); }
	public function get_name() { return (string) apply_filters( 'woocommerce_product_get_name', $this->data['name'] ?? '', $this ); }
	public function get_type() { return (string) ( $this->data['type'] ?? 'simple' ); }
	public function get_status() { return (string) ( $this->data['status'] ?? 'publish' ); }
	public function get_sku() { return (string) ( $this->data['sku'] ?? '' ); }
	public function get_description() { return (string) ( $this->data['description'] ?? '' ); }
	public function get_short_description() { return (string) ( $this->data['short_description'] ?? '' ); }
	public function get_price() { return (string) ( $this->data['price'] ?? '' ); }
	public function get_regular_price() { return (string) ( $this->data['regular_price'] ?? '' ); }
	public function get_sale_price() { return (string) ( $this->data['sale_price'] ?? '' ); }
	public function get_stock_status() { return (string) ( $this->data['stock_status'] ?? 'instock' ); }
	public function get_stock_quantity() { return $this->data['stock_quantity'] ?? null; }
	public function get_manage_stock() { return (bool) ( $this->data['manage_stock'] ?? false ); }
	public function get_featured() { return (bool) ( $this->data['featured'] ?? false ); }
	public function get_category_ids() { return (array) ( $this->data['category_ids'] ?? array() ); }
	public function get_tag_ids() { return (array) ( $this->data['tag_ids'] ?? array() ); }
	public function get_gallery_image_ids() { return (array) ( $this->data['gallery_image_ids'] ?? array() ); }
	public function get_image_id() { return (int) ( $this->data['image_id'] ?? 0 ); }
	// Context-aware, like the real getter. WC_Product::get_attributes( $context = 'view' ) goes
	// through get_prop(), which runs the woocommerce_product_get_attributes display filter in view
	// context and skips it in edit. A stub that ignored the argument could not tell a validator
	// reading the stored set apart from one reading the presented set, so a test written against it
	// would pass either way. `attributes_view` stands in for what a display filter would present.
	public function get_attributes( $context = 'view' ) {
		if ( 'edit' !== $context && isset( $this->data['attributes_view'] ) ) {
			return (array) $this->data['attributes_view'];
		}
		return (array) ( $this->data['attributes'] ?? array() );
	}
	// Test-only: stand in for what a woocommerce_product_get_attributes filter would present.
	// There is no such setter on the real class; a filter is how a real site does this.
	public function set_attributes_view( $v ) { $this->data['attributes_view'] = (array) $v; }
	// Like WooCommerce's read_children(): published and private variations only, never a draft or pending one.
	public function get_children() { return array_values( array_filter( (array) ( $this->data['children'] ?? array() ), static fn( $id ) => in_array( \AAFM\Tests\WcStubStore::get( (int) $id )['status'] ?? 'publish', array( 'publish', 'private' ), true ) ) ); }
	private function aafm_stub_merge_attributes( $existing, $v ) {
		// Mirror WC_Product::set_attributes(): pre-null every existing key, then keep ONLY
		// WC_Product_Attribute instances (re-keyed by sanitize_title of the name). Plain arrays are
		// discarded, and any existing key not resupplied stays null. The persisted state drops those
		// null holes, so a naive plain-array write both discards the sent attributes and wipes the
		// existing ones - the exact bug under test.
		$attributes = array_fill_keys( array_keys( (array) $existing ), null );
		foreach ( (array) $v as $attribute ) {
			if ( $attribute instanceof \WC_Product_Attribute ) {
				$attributes[ sanitize_title( $attribute->get_name() ) ] = $attribute;
			}
		}
		return array_filter( $attributes, static function ( $a ) { return $a instanceof \WC_Product_Attribute; } );
	}
	public function set_name( $v ) { $this->data['name'] = (string) $v; }
	public function set_status( $v ) { $this->data['status'] = (string) $v; }
	public function set_sku( $v ) { $v = (string) $v; if ( \AAFM\Tests\WcStubStore::sku_taken_by_other( $v, $this->get_id() ) ) { throw new \WC_Data_Exception( 'product_invalid_sku', 'Invalid or duplicated SKU.' ); } $this->data['sku'] = $v; }
	public function set_description( $v ) { $this->data['description'] = (string) $v; }
	public function set_short_description( $v ) { $this->data['short_description'] = (string) $v; }
	public function set_regular_price( $v ) { $this->data['regular_price'] = (string) $v; $this->data['price'] = (string) $v; } // price tracks regular only (sale price never mirrors here).
	public function set_sale_price( $v ) { $this->data['sale_price'] = (string) $v; }
	public function set_price( $v ) { $this->data['price'] = (string) $v; }
	public function set_stock_status( $v ) { $this->data['stock_status'] = (string) $v; }
	public function set_stock_quantity( $v ) { $this->data['stock_quantity'] = ( null === $v ? null : (int) $v ); }
	public function set_manage_stock( $v ) { $this->data['manage_stock'] = (bool) $v; }
	public function set_featured( $v ) { $this->data['featured'] = (bool) $v; }
	public function set_category_ids( $v ) { $this->data['category_ids'] = array_map( 'intval', (array) $v ); }
	public function set_tag_ids( $v ) { $this->data['tag_ids'] = array_map( 'intval', (array) $v ); }
	public function set_gallery_image_ids( $v ) { $this->data['gallery_image_ids'] = array_map( 'intval', (array) $v ); }
	public function set_image_id( $v ) { $this->data['image_id'] = (int) $v; }
	public function set_attributes( $v ) { $this->data['attributes'] = $this->aafm_stub_merge_attributes( $this->data['attributes'] ?? array(), $v ); }
	public function save() { $id = \AAFM\Tests\WcStubStore::save( $this->data ); $this->data['id'] = $id; return $id; }
	// The data store names its class the way WC_Data_Store::get_current_class_name() does. A stub product
	// has no backing post, so it reports a store that is not the post store unless its row sets one.
	public function get_data_store() { return new class( (string) ( $this->data['data_store'] ?? 'WC_Stub_Data_Store' ) ) { private $name; public function __construct( $name ) { $this->name = $name; } public function get_current_class_name() { return $this->name; } }; }
	// WC_Data::delete() asks woocommerce_pre_delete_product first and returns any non-null answer.
	public function delete( $force = false ) { $check = apply_filters( 'woocommerce_pre_delete_product', null, $this, $force ); if ( null !== $check ) { return $check; } return \AAFM\Tests\WcStubStore::delete( (int) ( $this->data['id'] ?? 0 ) ); }
}
PHP;
	}

	/**
	 * The source of the stub WC_Product_Variation class. Kept as a string so the eval definition is
	 * guarded by class_exists and the trait file still holds exactly one object structure (the trait).
	 *
	 * A variation is a product row with type='variation' and a parent_id; its attributes are a flat
	 * name=>value map (the variation's chosen values), unlike a variable parent's attribute objects.
	 *
	 * @return string
	 */
	private function aafm_wc_variation_class_source(): string {
		return <<<'PHP'
class WC_Product_Variation {
	private $data = array();
	public function __construct( $id = 0 ) {
		$id = (int) $id;
		$stored = \AAFM\Tests\WcStubStore::get( $id );
		$this->data = is_array( $stored ) ? $stored : array( 'id' => 0, 'type' => 'variation' );
	}
	public function get_id() { return (int) ( $this->data['id'] ?? 0 ); }
	// Context-aware, like the real getter. WC_Product_Variation::get_parent_id( $context = 'view' )
	// goes through WC_Data::get_prop(), which runs the woocommerce_product_variation_get_parent_id
	// filter in view context (the default) and skips it in edit. A stub that ignored the argument
	// could not tell a caller reading the RAW stored parent apart from one reading whatever a
	// display filter substitutes, so a regression that read the filtered value where it needed the
	// raw one would pass against this stub either way (1.7.2 defect 1).
	public function get_parent_id( $context = 'view' ) {
		$value = (int) ( $this->data['parent_id'] ?? 0 );
		if ( 'view' === $context ) {
			$value = (int) apply_filters( 'woocommerce_product_variation_get_parent_id', $value, $this );
		}
		return $value;
	}
	public function get_type() { return 'variation'; }
	public function get_status() { return (string) ( $this->data['status'] ?? 'publish' ); }
	public function get_sku() { return (string) ( $this->data['sku'] ?? '' ); }
	public function get_description() { return (string) ( $this->data['description'] ?? '' ); }
	public function get_price() { return (string) ( $this->data['price'] ?? '' ); }
	public function get_regular_price() { return (string) ( $this->data['regular_price'] ?? '' ); }
	public function get_sale_price() { return (string) ( $this->data['sale_price'] ?? '' ); }
	public function get_stock_status() { return (string) ( $this->data['stock_status'] ?? 'instock' ); }
	// Mirrors real WC_Product_Variation::get_stock_quantity() (class-wc-product-variation.php:
	// 339-351): when get_manage_stock() reports the string 'parent', the vendor returns the
	// PARENT's stock_quantity, not the variation's own. Reuses get_manage_stock() below so the
	// two getters cannot disagree about whose stock is being reported.
	public function get_stock_quantity() {
		if ( 'parent' === $this->get_manage_stock() ) {
			$parent = \AAFM\Tests\WcStubStore::get( $this->get_parent_id() );
			return is_array( $parent ) ? ( $parent['stock_quantity'] ?? null ) : null;
		}
		return $this->data['stock_quantity'] ?? null;
	}
	// Mirrors real WC_Product_Variation::get_manage_stock() (class-wc-product-variation.php:
	// 323-331): when the variation's OWN manage_stock is false, it inherits and reports the
	// STRING 'parent' if the parent product manages its own stock. Without this the stub could
	// never exercise Task 12's fix, which depends on that string reaching aafm_rich_wc_variation().
	public function get_manage_stock() {
		$value = (bool) ( $this->data['manage_stock'] ?? false );
		if ( false === $value ) {
			$parent = \AAFM\Tests\WcStubStore::get( $this->get_parent_id() );
			if ( is_array( $parent ) && ! empty( $parent['manage_stock'] ) ) {
				return 'parent';
			}
		}
		return $value;
	}
	public function get_image_id() { return (int) ( $this->data['image_id'] ?? 0 ); }
	// Context-aware, like the real getter. WC_Product::get_attributes( $context = 'view' ) goes
	// through get_prop(), which runs the woocommerce_product_get_attributes display filter in view
	// context and skips it in edit. A stub that ignored the argument could not tell a validator
	// reading the stored set apart from one reading the presented set, so a test written against it
	// would pass either way. `attributes_view` stands in for what a display filter would present.
	public function get_attributes( $context = 'view' ) {
		if ( 'edit' !== $context && isset( $this->data['attributes_view'] ) ) {
			return (array) $this->data['attributes_view'];
		}
		return (array) ( $this->data['attributes'] ?? array() );
	}
	// Test-only: stand in for what a woocommerce_product_get_attributes filter would present.
	// There is no such setter on the real class; a filter is how a real site does this.
	public function set_attributes_view( $v ) { $this->data['attributes_view'] = (array) $v; }
	public function set_parent_id( $v ) { $this->data['parent_id'] = (int) $v; }
	public function set_status( $v ) { $this->data['status'] = (string) $v; }
	public function set_sku( $v ) { $v = (string) $v; if ( \AAFM\Tests\WcStubStore::sku_taken_by_other( $v, $this->get_id() ) ) { throw new \WC_Data_Exception( 'product_invalid_sku', 'Invalid or duplicated SKU.' ); } $this->data['sku'] = $v; }
	public function set_description( $v ) { $this->data['description'] = (string) $v; }
	public function set_regular_price( $v ) { $this->data['regular_price'] = (string) $v; $this->data['price'] = (string) $v; } // price tracks regular only.
	public function set_sale_price( $v ) { $this->data['sale_price'] = (string) $v; }
	public function set_price( $v ) { $this->data['price'] = (string) $v; }
	public function set_stock_status( $v ) { $this->data['stock_status'] = (string) $v; }
	public function set_stock_quantity( $v ) { $this->data['stock_quantity'] = ( null === $v ? null : (int) $v ); }
	public function set_manage_stock( $v ) { $this->data['manage_stock'] = (bool) $v; }
	public function set_image_id( $v ) { $this->data['image_id'] = (int) $v; }
	public function set_attributes( $v ) { $this->data['attributes'] = (array) $v; }
	public function save() { $this->data['type'] = 'variation'; $id = \AAFM\Tests\WcStubStore::save( $this->data ); $this->data['id'] = $id; return $id; }
	// Mirrors WC_Product_Data_Store_CPT::delete() (which the variation data store inherits): on the
	// force path it deletes the post and then zeroes the product's OWN id, and it never calls
	// clear_caches(). That missing cache clear is why a wc_get_product() after a variation delete can
	// still hand back an object for a row that is gone, so the zeroed id is the signal that survives.
	// When the store reports outright failure the vendor never reached set_id( 0 ) either.
	public function delete( $force = false ) {
		// WC_Data::delete() asks woocommerce_pre_delete_product first (a variation's object type is
		// product too) and returns any non-null answer before the store runs.
		$check = apply_filters( 'woocommerce_pre_delete_product', null, $this, $force );
		if ( null !== $check ) { return $check; }
		$result = \AAFM\Tests\WcStubStore::delete( (int) ( $this->data['id'] ?? 0 ) );
		if ( $force && false !== $result ) { $this->data['id'] = 0; }
		return $result;
	}
	// The data store names its class the way WC_Data_Store::get_current_class_name() does. A stub variation
	// has no backing post, so it reports a store that is not the post store unless its row sets one.
	public function get_data_store() { return new class( (string) ( $this->data['data_store'] ?? 'WC_Stub_Data_Store' ) ) { private $name; public function __construct( $name ) { $this->name = $name; } public function get_current_class_name() { return $this->name; } }; }
}
PHP;
	}

	/**
	 * The source of the stub WC_Order_Refund class. Kept as a string so the eval definition is
	 * guarded by class_exists and the trait file holds exactly one object structure (the trait).
	 *
	 * WC_Order_Refund reads from WcOrderStubStore::get_refund_by_id(). Its getters mirror the
	 * real WooCommerce WC_Order_Refund API the refund abilities call: get_id, get_amount,
	 * get_reason, get_date_created. delete() delegates to WcOrderStubStore::delete_refund().
	 *
	 * @return string
	 */
	private function aafm_wc_order_refund_class_source(): string {
		return <<<'PHP'
class WC_Order_Refund {
	private $data = array();
	public function __construct( $id = 0 ) {
		$id = (int) $id;
		$stored = \AAFM\Tests\WcOrderStubStore::get_refund_by_id( $id );
		$this->data = is_array( $stored ) ? $stored : array( 'id' => 0, 'amount' => '0.00', 'reason' => '', 'date_created' => '' );
	}
	// Doc 214, finding 6: mirrors real WC_Order_Refund (class-wc-order-refund.php, object_type =
	// 'order_refund'), whose get_prop()-backed getters filter 'woocommerce_order_refund_get_{prop}'.
	public function get_id() { return (int) ( $this->data['id'] ?? 0 ); }
	public function get_amount() { return (string) apply_filters( 'woocommerce_order_refund_get_amount', $this->data['amount'] ?? '0.00', $this ); }
	public function get_reason() { return (string) apply_filters( 'woocommerce_order_refund_get_reason', $this->data['reason'] ?? '', $this ); }
	public function get_date_created() { return apply_filters( 'woocommerce_order_refund_get_date_created', $this->data['date_created'] ?? null, $this ); }
	public function delete( $force = false ) { $id = (int) ( $this->data['id'] ?? 0 ); return \AAFM\Tests\WcOrderStubStore::delete_refund( $id ); }
}
PHP;
	}

	/**
	 * Remove every WP user carrying the 'customer' role, so a test can assert the genuinely-empty
	 * list case. Only touches users the fixture itself created, and the transaction-isolated
	 * fixture rolls the deletes back regardless.
	 *
	 * @return void
	 */
	protected function delete_all_customer_users(): void {
		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		$ids = get_users(
			array(
				'role'   => 'customer',
				'fields' => 'ID',
			)
		);
		foreach ( $ids as $id ) {
			wp_delete_user( (int) $id );
		}
	}

	/**
	 * Create one customer fixture: a real WP user carrying the 'customer' role by default, backed by
	 * stub WC_Customer data in the WcCustomerStubStore under that user's id.
	 *
	 * Call after stub_woocommerce() (which registers the customer role and does not reset the
	 * customer store), and before registering customer abilities.
	 *
	 * @param array<string,mixed> $data Customer data for the WC_Customer stub getters. An optional
	 *                                   'role' key seeds a different WP role (e.g. 'subscriber' for
	 *                                   an M4 fixture) instead of 'customer'.
	 * @return int The created user id.
	 * @throws \RuntimeException When the fixture user cannot be created.
	 */
	protected function seed_wc_customer_user( array $data ): int {
		// Real WooCommerce customers ARE WP users carrying the 'customer' role - wc_create_new_customer()
		// wp_insert_user()s them that way. aafm_exec_wc_list_customers() finds them with WP_User_Query on
		// that role, so the fixture has to create a real user, not just a store row. Only WC_Customer (a
		// real WooCommerce class) stays stubbed; the query under test runs against real WP.
		$user_id = wp_insert_user(
			array(
				'user_login' => (string) ( $data['username'] ?? 'customer' . wp_rand( 1000, 999999 ) ),
				'user_email' => (string) ( $data['email'] ?? 'customer' . wp_rand( 1000, 999999 ) . '@example.com' ),
				'user_pass'  => wp_generate_password(),
				'role'       => (string) ( $data['role'] ?? 'customer' ),
			)
		);
		if ( is_wp_error( $user_id ) ) {
			throw new \RuntimeException( 'Failed to seed a customer user: ' . esc_html( $user_id->get_error_message() ) );
		}
		WcCustomerStubStore::seed( (int) $user_id, $data );
		return (int) $user_id;
	}

	/**
	 * Seed the WcCustomerStubStore with the default customer fixture for WC3 tests.
	 *
	 * Seeds one customer (a real WP user with the customer role) carrying an email + billing phone so
	 * PII-exposure tests can assert presence. The created id is returned so tests can address it; it is
	 * assigned by WP, not hardcoded.
	 *
	 * @return int The seeded customer's user id.
	 */
	protected function seed_wc_customers(): int {
		WcCustomerStubStore::reset();
		return $this->seed_wc_customer_user(
			array(
				'email'        => 'jane@example.com',
				'first_name'   => 'Jane',
				'last_name'    => 'Doe',
				'username'     => 'janedoe',
				'orders_count' => 3,
				'total_spent'  => '149.97',
				'date_created' => '2024-05-01T09:00:00',
				'billing'      => array(
					'first_name' => 'Jane',
					'last_name'  => 'Doe',
					'company'    => 'Acme Corp',
					'address_1'  => '123 Main St',
					'address_2'  => '',
					'city'       => 'Springfield',
					'state'      => 'IL',
					'postcode'   => '62701',
					'country'    => 'US',
					'email'      => 'jane@example.com',
					'phone'      => '+1-555-0200',
				),
				'shipping'     => array(
					'first_name' => 'Jane',
					'last_name'  => 'Doe',
					'company'    => '',
					'address_1'  => '123 Main St',
					'address_2'  => '',
					'city'       => 'Springfield',
					'state'      => 'IL',
					'postcode'   => '62701',
					'country'    => 'US',
				),
			)
		);
	}

	/**
	 * The source of the stub WC_Customer class. Kept as a string so the eval definition is guarded
	 * by class_exists and the trait file holds exactly one object structure (the trait).
	 *
	 * The WC_Customer stub reads from WcCustomerStubStore keyed by id. Its getters mirror the real
	 * WooCommerce WC_Customer API the customer abilities call. save() delegates to the store and
	 * accepts an $is_new flag so the create vs update fail-flags can be exercised independently.
	 *
	 * @return string
	 */
	private function aafm_wc_customer_class_source(): string {
		return <<<'PHP'
class WC_Customer {
	private $data = array();
	private $is_new = true;
	public function __construct( $id = 0 ) {
		$id = (int) $id;
		if ( $id > 0 ) {
			$stored = \AAFM\Tests\WcCustomerStubStore::get( $id );
			$this->data = is_array( $stored ) ? $stored : array( 'id' => 0 );
			$this->is_new = false;
		} else {
			$this->data = array( 'id' => 0 );
		}
	}
	// Doc 214, finding 6. get_email/get_first_name/get_last_name/get_username/get_date_created
	// mirror real WC_Customer's plain WC_Data props, filtered 'woocommerce_customer_get_{prop}'
	// via get_prop() (class-wc-customer.php, object_type = 'customer'). get_order_count and
	// get_total_spent are NOT WC_Data props in real WC - they read a cached user-meta value
	// through the customer data store, but that read is itself wrapped in the SAME-shaped
	// 'woocommerce_customer_get_order_count' / 'woocommerce_customer_get_total_spent' filters
	// (class-wc-customer-data-store.php), so they get the identical treatment here. Every
	// billing_*/shipping_* getter mirrors get_address_prop(), filtered
	// 'woocommerce_customer_get_{billing|shipping}_{prop}'.
	public function get_id() { return (int) ( $this->data['id'] ?? 0 ); }
	public function get_email() { return (string) apply_filters( 'woocommerce_customer_get_email', $this->data['email'] ?? '', $this ); }
	public function get_first_name() { return (string) apply_filters( 'woocommerce_customer_get_first_name', $this->data['first_name'] ?? '', $this ); }
	public function get_last_name() { return (string) apply_filters( 'woocommerce_customer_get_last_name', $this->data['last_name'] ?? '', $this ); }
	public function get_username() { return (string) apply_filters( 'woocommerce_customer_get_username', $this->data['username'] ?? '', $this ); }
	public function get_order_count() { return (int) apply_filters( 'woocommerce_customer_get_order_count', $this->data['orders_count'] ?? 0, $this ); }
	public function get_total_spent() { return (string) apply_filters( 'woocommerce_customer_get_total_spent', $this->data['total_spent'] ?? '0.00', $this ); }
	public function get_date_created() { return apply_filters( 'woocommerce_customer_get_date_created', $this->data['date_created'] ?? null, $this ); }
	public function get_billing_first_name() { return (string) apply_filters( 'woocommerce_customer_get_billing_first_name', $this->data['billing']['first_name'] ?? '', $this ); }
	public function get_billing_last_name() { return (string) apply_filters( 'woocommerce_customer_get_billing_last_name', $this->data['billing']['last_name'] ?? '', $this ); }
	public function get_billing_company() { return (string) apply_filters( 'woocommerce_customer_get_billing_company', $this->data['billing']['company'] ?? '', $this ); }
	public function get_billing_address_1() { return (string) apply_filters( 'woocommerce_customer_get_billing_address_1', $this->data['billing']['address_1'] ?? '', $this ); }
	public function get_billing_address_2() { return (string) apply_filters( 'woocommerce_customer_get_billing_address_2', $this->data['billing']['address_2'] ?? '', $this ); }
	public function get_billing_city() { return (string) apply_filters( 'woocommerce_customer_get_billing_city', $this->data['billing']['city'] ?? '', $this ); }
	public function get_billing_state() { return (string) apply_filters( 'woocommerce_customer_get_billing_state', $this->data['billing']['state'] ?? '', $this ); }
	public function get_billing_postcode() { return (string) apply_filters( 'woocommerce_customer_get_billing_postcode', $this->data['billing']['postcode'] ?? '', $this ); }
	public function get_billing_country() { return (string) apply_filters( 'woocommerce_customer_get_billing_country', $this->data['billing']['country'] ?? '', $this ); }
	public function get_billing_email() { return (string) apply_filters( 'woocommerce_customer_get_billing_email', $this->data['billing']['email'] ?? '', $this ); }
	public function get_billing_phone() { return (string) apply_filters( 'woocommerce_customer_get_billing_phone', $this->data['billing']['phone'] ?? '', $this ); }
	public function get_shipping_first_name() { return (string) apply_filters( 'woocommerce_customer_get_shipping_first_name', $this->data['shipping']['first_name'] ?? '', $this ); }
	public function get_shipping_last_name() { return (string) apply_filters( 'woocommerce_customer_get_shipping_last_name', $this->data['shipping']['last_name'] ?? '', $this ); }
	public function get_shipping_company() { return (string) apply_filters( 'woocommerce_customer_get_shipping_company', $this->data['shipping']['company'] ?? '', $this ); }
	public function get_shipping_address_1() { return (string) apply_filters( 'woocommerce_customer_get_shipping_address_1', $this->data['shipping']['address_1'] ?? '', $this ); }
	public function get_shipping_address_2() { return (string) apply_filters( 'woocommerce_customer_get_shipping_address_2', $this->data['shipping']['address_2'] ?? '', $this ); }
	public function get_shipping_city() { return (string) apply_filters( 'woocommerce_customer_get_shipping_city', $this->data['shipping']['city'] ?? '', $this ); }
	public function get_shipping_state() { return (string) apply_filters( 'woocommerce_customer_get_shipping_state', $this->data['shipping']['state'] ?? '', $this ); }
	public function get_shipping_postcode() { return (string) apply_filters( 'woocommerce_customer_get_shipping_postcode', $this->data['shipping']['postcode'] ?? '', $this ); }
	public function get_shipping_country() { return (string) apply_filters( 'woocommerce_customer_get_shipping_country', $this->data['shipping']['country'] ?? '', $this ); }
	public function set_email( $v ) { $this->data['email'] = (string) $v; }
	public function set_first_name( $v ) { $this->data['first_name'] = (string) $v; }
	public function set_last_name( $v ) { $this->data['last_name'] = (string) $v; }
	public function set_username( $v ) { $this->data['username'] = (string) $v; }
	public function set_billing_first_name( $v ) { $this->data['billing']['first_name'] = (string) $v; }
	public function set_billing_last_name( $v ) { $this->data['billing']['last_name'] = (string) $v; }
	public function set_billing_company( $v ) { $this->data['billing']['company'] = (string) $v; }
	public function set_billing_address_1( $v ) { $this->data['billing']['address_1'] = (string) $v; }
	public function set_billing_address_2( $v ) { $this->data['billing']['address_2'] = (string) $v; }
	public function set_billing_city( $v ) { $this->data['billing']['city'] = (string) $v; }
	public function set_billing_state( $v ) { $this->data['billing']['state'] = (string) $v; }
	public function set_billing_postcode( $v ) { $this->data['billing']['postcode'] = (string) $v; }
	public function set_billing_country( $v ) { $this->data['billing']['country'] = (string) $v; }
	public function set_billing_email( $v ) { $this->data['billing']['email'] = (string) $v; }
	public function set_billing_phone( $v ) { $this->data['billing']['phone'] = (string) $v; }
	public function set_shipping_first_name( $v ) { $this->data['shipping']['first_name'] = (string) $v; }
	public function set_shipping_last_name( $v ) { $this->data['shipping']['last_name'] = (string) $v; }
	public function set_shipping_company( $v ) { $this->data['shipping']['company'] = (string) $v; }
	public function set_shipping_address_1( $v ) { $this->data['shipping']['address_1'] = (string) $v; }
	public function set_shipping_address_2( $v ) { $this->data['shipping']['address_2'] = (string) $v; }
	public function set_shipping_city( $v ) { $this->data['shipping']['city'] = (string) $v; }
	public function set_shipping_state( $v ) { $this->data['shipping']['state'] = (string) $v; }
	public function set_shipping_postcode( $v ) { $this->data['shipping']['postcode'] = (string) $v; }
	public function set_shipping_country( $v ) { $this->data['shipping']['country'] = (string) $v; }
	public function save( $is_new = null ) {
		$new = ( null === $is_new ) ? $this->is_new : (bool) $is_new;
		$id = \AAFM\Tests\WcCustomerStubStore::save( $this->data, $new );
		if ( $id > 0 ) {
			$this->data['id'] = $id;
			$this->is_new = false;
		}
		return $id;
	}
}
PHP;
	}

	/**
	 * Seed the WcCouponStubStore with default coupon fixtures for WC4 tests.
	 *
	 * Seeds coupon ids 5001 and 5002 so shape and pagination tests have two rows to work with.
	 * Call after stub_woocommerce() (which does not reset the coupon store), and before
	 * registering coupon abilities.
	 *
	 * @return void
	 */
	protected function seed_wc_coupons(): void {
		WcCouponStubStore::reset();
		WcCouponStubStore::seed(
			5001,
			array(
				'code'           => 'SAVE10',
				'amount'         => '10.00',
				'discount_type'  => 'fixed_cart',
				'description'    => 'Save $10 on your order.',
				'date_expires'   => '2025-12-31T23:59:59',
				'usage_count'    => 5,
				'usage_limit'    => 100,
				'individual_use' => true,
			)
		);
		WcCouponStubStore::seed(
			5002,
			array(
				'code'               => 'PERCENT20',
				'amount'             => '20.00',
				'discount_type'      => 'percent',
				'description'        => '20% off sitewide.',
				'date_expires'       => null,
				'usage_count'        => 12,
				'usage_limit'        => null,
				'individual_use'     => false,
				'email_restrictions' => array( 'vip@example.com' ),
			)
		);
	}

	/**
	 * Define the minimal WooCommerce coupon surface so the coupon abilities can list/read/create/
	 * update/delete through the WC CRUD layer.
	 *
	 * Real WooCommerce has no wc_get_coupons(): coupons are the 'shop_coupon' post type, listed via
	 * WP_Query and hydrated through WC_Coupon. This helper registers that post type so the list
	 * query can find the seeded posts, defines the WC_Coupon class (global, once per process), and
	 * provides wc_get_coupon_id_by_code() for the code-string constructor path. The field data lives
	 * in WcCouponStubStore. Must be called AFTER stub_woocommerce() (which defines the WooCommerce
	 * marker class and grants the manage_woocommerce capability), because it piggy-backs on that
	 * infrastructure.
	 *
	 * @return void
	 */
	protected function stub_wc_coupons(): void {
		if ( ! post_type_exists( 'shop_coupon' ) ) {
			register_post_type(
				'shop_coupon',
				array(
					'public'  => false,
					'show_ui' => false,
				)
			);
		}
		if ( ! class_exists( 'WC_Coupon' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
			eval( $this->aafm_wc_coupon_class_source() );
		}
		if ( ! function_exists( 'wc_get_coupon_id_by_code' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_get_coupon_id_by_code( $code, $exclude = 0 ) { return \AAFM\Tests\WcCouponStubStore::get_id_by_code( (string) $code, (int) $exclude ); }' );
		}
		if ( ! function_exists( 'wc_format_coupon_code' ) ) {
			// Mirrors real WC's woocommerce_coupon_code filter chain (wc_sanitize_coupon_code +
			// wc_strtolower), collapsed to the observable effect for the stub: trim and lowercase.
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- function-only stub for tests; never shipped.
			eval( 'function wc_format_coupon_code( $value ) { return strtolower( trim( (string) $value ) ); }' );
		}
	}

	/**
	 * The source of the stub WC_Coupon class. Kept as a string so the eval definition is guarded
	 * by class_exists and the trait file holds exactly one object structure (the trait).
	 *
	 * The WC_Coupon stub reads from WcCouponStubStore keyed by id. Its constructor also accepts a
	 * coupon code string (mirroring real WC), resolving it to an id via get_id_by_code(). Getters
	 * mirror the real WooCommerce WC_Coupon API the coupon abilities call. Setters stage changes on
	 * the instance; save() persists to the store; delete() removes. A test-only stub, never shipped.
	 *
	 * set_amount() and set_maximum_amount() are the two setters that model a real WC_Coupon throw
	 * contract rather than just staging a value:
	 * - set_amount() (class-wc-coupon.php:617-632) rejects a negative amount outright, and
	 *   separately rejects an amount over 100 once the coupon is discount_type=percent.
	 * - set_maximum_amount() (class-wc-coupon.php:807-813) rejects a non-zero maximum that is
	 *   below the coupon's current minimum_amount.
	 * Both throw WC_Data_Exception. Without these the stub would always succeed and no test could
	 * ever exercise the crash paths aafm_wc_apply_coupon_input() has to guard (the same gap Task 3
	 * found and fixed for set_sku()).
	 *
	 * @return string
	 */
	private function aafm_wc_coupon_class_source(): string {
		return <<<'PHP'
class WC_Coupon {
	private $data = array();
	public function __construct( $code_or_id = 0 ) {
		$id = 0;
		if ( is_int( $code_or_id ) || ( is_string( $code_or_id ) && ctype_digit( (string) $code_or_id ) ) ) {
			$id = (int) $code_or_id;
		} elseif ( is_string( $code_or_id ) && '' !== $code_or_id ) {
			$id = \AAFM\Tests\WcCouponStubStore::get_id_by_code( $code_or_id );
		}
		if ( $id > 0 ) {
			$stored = \AAFM\Tests\WcCouponStubStore::get( $id );
			$this->data = is_array( $stored ) ? $stored : array( 'id' => 0 );
		} else {
			$this->data = array( 'id' => 0 );
		}
	}
	// Every getter below mirrors real WC_Coupon: each is a WC_Data prop read through get_prop(),
	// which applies a 'woocommerce_coupon_get_{prop}' filter in view context
	// (class-wc-coupon.php, get_hook_prefix() = 'woocommerce_coupon_get_'). Doc 214, finding 6.
	public function get_id() { return (int) ( $this->data['id'] ?? 0 ); }
	public function get_code() { return (string) apply_filters( 'woocommerce_coupon_get_code', $this->data['code'] ?? '', $this ); }
	public function get_amount() { return (string) apply_filters( 'woocommerce_coupon_get_amount', $this->data['amount'] ?? '0.00', $this ); }
	public function get_discount_type() { return (string) apply_filters( 'woocommerce_coupon_get_discount_type', $this->data['discount_type'] ?? 'fixed_cart', $this ); }
	public function get_description() { return (string) apply_filters( 'woocommerce_coupon_get_description', $this->data['description'] ?? '', $this ); }
	public function get_date_expires() { return apply_filters( 'woocommerce_coupon_get_date_expires', $this->data['date_expires'] ?? null, $this ); }
	public function get_usage_count() { return (int) apply_filters( 'woocommerce_coupon_get_usage_count', $this->data['usage_count'] ?? 0, $this ); }
	public function get_usage_limit() { $v = $this->data['usage_limit'] ?? null; return apply_filters( 'woocommerce_coupon_get_usage_limit', ( null === $v ) ? null : (int) $v, $this ); }
	public function get_usage_limit_per_user() { $v = $this->data['usage_limit_per_user'] ?? null; return apply_filters( 'woocommerce_coupon_get_usage_limit_per_user', ( null === $v ) ? null : (int) $v, $this ); }
	public function get_minimum_amount() { return (string) apply_filters( 'woocommerce_coupon_get_minimum_amount', $this->data['minimum_amount'] ?? '', $this ); }
	public function get_maximum_amount() { return (string) apply_filters( 'woocommerce_coupon_get_maximum_amount', $this->data['maximum_amount'] ?? '', $this ); }
	public function get_individual_use() { return (bool) apply_filters( 'woocommerce_coupon_get_individual_use', $this->data['individual_use'] ?? false, $this ); }
	public function get_exclude_sale_items() { return (bool) apply_filters( 'woocommerce_coupon_get_exclude_sale_items', $this->data['exclude_sale_items'] ?? false, $this ); }
	public function get_product_ids() { return (array) apply_filters( 'woocommerce_coupon_get_product_ids', $this->data['product_ids'] ?? array(), $this ); }
	public function get_excluded_product_ids() { return (array) apply_filters( 'woocommerce_coupon_get_excluded_product_ids', $this->data['excluded_product_ids'] ?? array(), $this ); }
	public function get_email_restrictions() { return (array) apply_filters( 'woocommerce_coupon_get_email_restrictions', $this->data['email_restrictions'] ?? array(), $this ); }
	public function set_code( $v ) { $this->data['code'] = strtolower( (string) $v ); }
	public function set_amount( $v ) { $amount = (float) $v; if ( $amount < 0 ) { throw new \WC_Data_Exception( 'coupon_invalid_amount', 'Invalid discount amount' ); } if ( 'percent' === $this->get_discount_type() && $amount > 100 ) { throw new \WC_Data_Exception( 'coupon_invalid_amount', 'Invalid discount amount' ); } $this->data['amount'] = (string) $v; }
	public function set_discount_type( $v ) { $this->data['discount_type'] = (string) $v; }
	public function set_description( $v ) { $this->data['description'] = (string) $v; }
	public function set_date_expires( $v ) { $this->data['date_expires'] = ( null === $v ) ? null : (string) $v; }
	public function set_usage_limit( $v ) { $this->data['usage_limit'] = ( null === $v ) ? null : (int) $v; }
	public function set_usage_limit_per_user( $v ) { $this->data['usage_limit_per_user'] = ( null === $v ) ? null : (int) $v; }
	public function set_minimum_amount( $v ) { $this->data['minimum_amount'] = (string) $v; }
	public function set_maximum_amount( $v ) { $amount = (float) $v; if ( $amount && (float) $this->get_minimum_amount() > $amount ) { throw new \WC_Data_Exception( 'coupon_invalid_maximum_amount', 'Invalid maximum spend value.' ); } $this->data['maximum_amount'] = (string) $v; }
	public function set_individual_use( $v ) { $this->data['individual_use'] = (bool) $v; }
	public function set_exclude_sale_items( $v ) { $this->data['exclude_sale_items'] = (bool) $v; }
	public function set_product_ids( $v ) { $this->data['product_ids'] = array_map( 'intval', (array) $v ); }
	public function set_excluded_product_ids( $v ) { $this->data['excluded_product_ids'] = array_map( 'intval', (array) $v ); }
	public function set_email_restrictions( $v ) { $this->data['email_restrictions'] = array_map( 'strval', (array) $v ); }
	public function save() { do_action( 'woocommerce_before_coupon_object_save', $this ); $id = \AAFM\Tests\WcCouponStubStore::save( $this->data ); $this->data['id'] = $id; return $id; }
	public function delete( $force = false ) { return \AAFM\Tests\WcCouponStubStore::delete( (int) ( $this->data['id'] ?? 0 ) ); }
}
PHP;
	}

	/**
	 * Seed the WcShippingStubStore with default zone and method fixtures for WC5 tests.
	 *
	 * Seeds zone 1 (Europe) and zone 2 (USA) with two methods each. Zone 0 (Rest of World) is
	 * seeded so the get-shipping-zone zone_id=0 path resolves, but - like real WooCommerce, whose
	 * get_zones() selects only rows from the woocommerce_shipping_zones table - it is NOT returned
	 * by WC_Shipping_Zones::get_zones(), so it never appears in the list output. Call after
	 * stub_wc_shipping() (which resets the store), and before registering shipping abilities.
	 *
	 * @return void
	 */
	protected function seed_wc_shipping(): void {
		WcShippingStubStore::reset();
		WcShippingStubStore::seed(
			0,
			array(
				'zone_name'  => 'Rest of World',
				'zone_order' => 0,
			)
		);
		WcShippingStubStore::seed(
			1,
			array(
				'zone_name'      => 'Europe',
				'zone_order'     => 1,
				'zone_locations' => array(
					array(
						'type' => 'continent',
						'code' => 'EU',
					),
				),
			)
		);
		WcShippingStubStore::seed(
			2,
			array(
				'zone_name'      => 'USA',
				'zone_order'     => 2,
				'zone_locations' => array(
					array(
						'type' => 'country',
						'code' => 'US',
					),
				),
			)
		);
		WcShippingStubStore::seed_method(
			1,
			1,
			array(
				'id'           => 'flat_rate',
				'method_title' => 'Flat Rate',
				'enabled'      => 'yes',
			)
		);
		WcShippingStubStore::seed_method(
			1,
			2,
			array(
				'id'           => 'free_shipping',
				'method_title' => 'Free Shipping',
				'enabled'      => 'yes',
			)
		);
		WcShippingStubStore::seed_method(
			2,
			3,
			array(
				'id'           => 'flat_rate',
				'method_title' => 'Flat Rate',
				'enabled'      => 'yes',
			)
		);
		WcShippingStubStore::seed_method(
			2,
			4,
			array(
				'id'           => 'local_pickup',
				'method_title' => 'Local Pickup',
				'enabled'      => 'no',
			)
		);
		WcShippingStubStore::$next_instance_id = 5;

		// Back the is_enabled toggle with a real temp table so the production $wpdb->update()
		// against woocommerce_shipping_zone_methods works unmodified (same pattern as the tax stub).
		WcShippingStubStore::drop_methods_table();
		WcShippingStubStore::create_methods_table();
	}

	/**
	 * Define the minimal WooCommerce shipping surface so the shipping zone and method abilities
	 * can list/read/create/update/delete through the WC API layer.
	 *
	 * WooCommerce's WC_Shipping_Zone class, WC_Shipping_Method class, and WC_Shipping_Zones static
	 * are global and defined once per process, so the actual zone/method state lives in
	 * WcShippingStubStore. This helper must be called AFTER stub_woocommerce() (which defines the
	 * WooCommerce marker class and grants the manage_woocommerce capability).
	 *
	 * @return void
	 */
	protected function stub_wc_shipping(): void {
		if ( ! class_exists( 'WC_Shipping_Zone' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
			eval( $this->aafm_wc_shipping_zone_class_source() );
		}
		if ( ! class_exists( 'WC_Shipping_Method' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
			eval( $this->aafm_wc_shipping_method_class_source() );
		}
		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			// Mirrors real WC_Shipping_Zones::get_zones(): each row is the zone's get_data()
			// (id, zone_name, zone_order, zone_locations) merged with zone_id,
			// formatted_zone_location, and shipping_methods, keyed by zone id. There is NO
			// zone_object key - the earlier stub fabricated one, which is exactly what hid the
			// production bug that read $zone_data['zone_object'].
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
			// get_zone() mirrors real WC_Shipping_Zones::get_zone_by() (208 FIX-3 item 2): instantiate
			// inside try/catch(Exception), false on failure - the exact vendor pattern
			// aafm_wc_get_shipping_zone_object() now delegates to.
			eval( 'class WC_Shipping_Zones { public static function get_zones( $context = "admin" ) { if ( is_array( \AAFM\Tests\WcShippingStubStore::$rows_override ) ) { return \AAFM\Tests\WcShippingStubStore::$rows_override; } $rows = \AAFM\Tests\WcShippingStubStore::all(); $out = array(); foreach ( $rows as $row ) { $zone_id = (int)( $row["zone_id"] ?? 0 ); if ( $zone_id < 1 ) { continue; } $z = new \WC_Shipping_Zone( $zone_id ); $data = $z->get_data(); $data["zone_id"] = $zone_id; $data["formatted_zone_location"] = ""; $data["shipping_methods"] = $z->get_shipping_methods( false ); $out[$zone_id] = $data; } return $out; } public static function get_zone( $zone_id ) { try { return new \WC_Shipping_Zone( (int) $zone_id ); } catch ( \Exception $e ) { return false; } } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
		}
	}

	/**
	 * The source of the stub WC_Shipping_Zone class. Kept as a string so the eval definition is
	 * guarded by class_exists and the trait file holds exactly one object structure (the trait).
	 *
	 * @return string
	 */
	private function aafm_wc_shipping_zone_class_source(): string {
		return <<<'PHP'
class WC_Shipping_Zone {
	private $data = array();
	public function __construct( $zone_id = 0 ) {
		$zone_id = (int) $zone_id;
		$stored = \AAFM\Tests\WcShippingStubStore::get( $zone_id );
		// Mirrors the real vendor: WC_Shipping_Zone_Data_Store::read_multiple() THROWS for any
		// missing non-zero id, inside the constructor (class-wc-shipping-zone-data-store.php:96),
		// while zone 0 (Rest of World) always exists. The earlier stub fabricated a phantom zone
		// carrying the requested id, which is exactly what hid the dead null branch in
		// aafm_wc_get_shipping_zone_object() (B33).
		if ( ! is_array( $stored ) && $zone_id > 0 ) {
			throw new \Exception( 'Invalid data store.' );
		}
		$this->data = is_array( $stored ) ? $stored : array( 'zone_id' => $zone_id, 'zone_name' => '', 'zone_order' => 0, 'zone_locations' => array() );
	}
	public function get_id() { return (int) ( $this->data['zone_id'] ?? 0 ); }
	public function get_data() {
		return array(
			'id'             => (int) ( $this->data['zone_id'] ?? 0 ),
			'zone_name'      => (string) ( $this->data['zone_name'] ?? '' ),
			'zone_order'     => (int) ( $this->data['zone_order'] ?? 0 ),
			'zone_locations' => (array) ( $this->data['zone_locations'] ?? array() ),
		);
	}
	public function get_zone_name() { return (string) ( $this->data['zone_name'] ?? '' ); }
	public function get_zone_order() { return (int) ( $this->data['zone_order'] ?? 0 ); }
	public function set_zone_name( $v ) { $this->data['zone_name'] = sanitize_text_field( (string) $v ); }
	public function set_zone_order( $v ) { $this->data['zone_order'] = (int) $v; }
	public function save() {
		$id = \AAFM\Tests\WcShippingStubStore::save_zone( $this->data );
		if ( $id > 0 ) { $this->data['zone_id'] = $id; }
		return $id;
	}
	public function delete( $force = false ) {
		$id = (int) ( $this->data['zone_id'] ?? 0 );
		return \AAFM\Tests\WcShippingStubStore::delete_zone( $id );
	}
	public function get_shipping_methods( $enabled_only = false ) {
		$zone_id = (int) ( $this->data['zone_id'] ?? 0 );
		$methods_data = \AAFM\Tests\WcShippingStubStore::methods_for_zone( $zone_id );
		$out = array();
		foreach ( $methods_data as $m ) {
			if ( $enabled_only && 'yes' !== ( $m['enabled'] ?? 'yes' ) ) { continue; }
			$instance_id = (int) ( $m['instance_id'] ?? 0 );
			$obj = new \WC_Shipping_Method( $instance_id, $zone_id );
			$out[ $instance_id ] = $obj;
		}
		return $out;
	}
	public function add_shipping_method( $type ) {
		$zone_id = (int) ( $this->data['zone_id'] ?? 0 );
		return \AAFM\Tests\WcShippingStubStore::add_method( $zone_id, (string) $type );
	}
	public function delete_shipping_method( $instance_id ) {
		$zone_id = (int) ( $this->data['zone_id'] ?? 0 );
		return \AAFM\Tests\WcShippingStubStore::delete_method( $zone_id, (int) $instance_id );
	}
}
PHP;
	}

	/**
	 * The source of the stub WC_Shipping_Method class. Kept as a string so the eval definition is
	 * guarded by class_exists and the trait file holds exactly one object structure (the trait).
	 *
	 * @return string
	 */
	private function aafm_wc_shipping_method_class_source(): string {
		return <<<'PHP'
class WC_Shipping_Method {
	public $instance_id = 0;
	public $id = '';
	public $method_title = '';
	public $title = '';
	public $enabled = 'yes';
	public $settings = array();
	public $instance_settings = array();
	private $zone_id = 0;
	public function __construct( $instance_id = 0, $zone_id = 0 ) {
		$this->instance_id = (int) $instance_id;
		$this->zone_id     = (int) $zone_id;
		$stored = \AAFM\Tests\WcShippingStubStore::get_method( $this->zone_id, $this->instance_id );
		if ( is_array( $stored ) ) {
			$this->id           = (string) ( $stored['id'] ?? 'flat_rate' );
			$this->method_title = (string) ( $stored['method_title'] ?? '' );
			// The legacy global bucket stays EXACTLY the seeded value. This constructor used to
			// merge the per-instance option into it for round-tripping convenience, which meant
			// most round-trip tests could not detect a wrong-bucket read of $method->settings -
			// real WC leaves this bucket alone for zone method instances.
			$this->settings = (array) ( $stored['settings'] ?? array() );
			// WC populates $title from the "title" INSTANCE setting; read it from the
			// per-instance option (where production update_shipping_method() writes it), so a
			// write round-trips on the next read without touching the legacy bucket. The seeded
			// legacy title stays a fallback for fixtures that seed only the legacy bucket.
			$option      = get_option( $this->get_instance_option_key() );
			$option      = is_array( $option ) ? $option : array();
			$this->title = (string) ( $option['title'] ?? $this->settings['title'] ?? $this->method_title );
			// is_enabled lives in the woocommerce_shipping_zone_methods table, which the
			// production toggle writes via $wpdb->update(). Read it back from the table when
			// a row exists, falling back to the in-memory store flag.
			$is_enabled = \AAFM\Tests\WcShippingStubStore::read_is_enabled( $this->instance_id );
			if ( null !== $is_enabled ) {
				$this->enabled = ( 1 === $is_enabled ) ? 'yes' : 'no';
			} else {
				$this->enabled = (string) ( $stored['enabled'] ?? 'yes' );
			}
		}
	}
	public function get_instance_id() { return $this->instance_id; }
	// Mirrors WC_Settings_API::init_instance_settings(): instance settings are read from the
	// per-instance option and are INDEPENDENT of $settings. Real WooCommerce leaves $settings
	// (the legacy global bucket) empty for zone method instances; a stub that copies one into
	// the other cannot distinguish the two and will hide a wrong-bucket read.
	//
	// Both vendor branches are modeled (abstract-wc-shipping-method.php:583-591): a stored
	// option wins verbatim, and an ABSENT option falls back to form-field defaults
	// (array_merge( array_fill_keys( array_keys( $form_fields ), '' ), wp_list_pluck( $form_fields, 'default' ) )),
	// never a bare array(). With this stub's zero declared fields the fallback still yields
	// array() - which truthfully models a field-less third-party method, not the
	// never-configured-reads-back-empty state the vendor cannot produce. A fixture that wants
	// the empty shape seeds an explicitly-empty stored option instead.
	public function get_instance_form_fields() { return array(); }
	public function init_instance_settings() {
		$stored = get_option( $this->get_instance_option_key(), null );
		if ( is_array( $stored ) ) {
			$this->instance_settings = $stored;
			return;
		}
		$form_fields = $this->get_instance_form_fields();
		$this->instance_settings = array_merge( array_fill_keys( array_keys( $form_fields ), '' ), wp_list_pluck( $form_fields, 'default' ) );
	}
	public function get_instance_option_key() { return 'woocommerce_' . $this->id . '_' . $this->instance_id . '_settings'; }
	// Mirrors WC_Settings_API::update_option(): persist a single instance setting into the WP
	// option keyed by get_instance_option_key(), the same place the constructor reads back from.
	// Production update_shipping_method() writes the whole array via core update_option() directly;
	// this method exists to match WC's real API surface.
	public function update_option( $key, $value = '' ) {
		$option = get_option( $this->get_instance_option_key() );
		$option = is_array( $option ) ? $option : array();
		$option[ $key ] = $value;
		return update_option( $this->get_instance_option_key(), $option );
	}
}
PHP;
	}

	/**
	 * Remove every filter this trait added. Call from the slice's tear_down().
	 *
	 * @return void
	 */
	protected function reset_integration_stubs(): void {
		foreach ( $this->aafm_forced_integrations as $slug ) {
			remove_filter( 'aafm_integration_active_' . $slug, '__return_true' );
		}
		$this->aafm_forced_integrations = array();
		AcfStubStore::reset();
		AioseoStubStore::reset();
		WcStubStore::reset();
		WcAttributeStubStore::reset();
		WcOrderStubStore::reset();
		WcCustomerStubStore::reset();
		WcCouponStubStore::reset();
		WcShippingStubStore::reset();
		WcTaxStubStore::reset();
		WcGatewayStubStore::reset();
		TecTicketsStubStore::reset();
	}

	/**
	 * Register the three real TEC custom post types (with their real capability_type/
	 * map_meta_cap args) and grant the administrator role every mapped TEC capability, so a
	 * test can exercise real current_user_can()/map_meta_cap() behavior instead of a second,
	 * hand-rolled permission model. Idempotent across the process, mirroring stub_woocommerce()'s
	 * class_exists()-guarded shape.
	 *
	 * @return void
	 */
	protected function stub_tec(): void {
		aafm_tec_stub_define_globals();
		aafm_tec_stub_register_post_types();

		$admin = get_role( 'administrator' );
		if ( null !== $admin ) {
			foreach (
				array(
					'edit_tribe_events',
					'edit_others_tribe_events',
					'edit_published_tribe_events',
					'publish_tribe_events',
					'delete_tribe_events',
					'delete_others_tribe_events',
					'delete_published_tribe_events',
					'edit_tribe_event',
					'delete_tribe_event',
					'read_tribe_event',
					'read_private_tribe_events',
					'edit_tribe_venues',
					'edit_others_tribe_venues',
					'edit_published_tribe_venues',
					'edit_tribe_venue',
					'edit_tribe_organizers',
					'edit_others_tribe_organizers',
					'edit_published_tribe_organizers',
					'edit_tribe_organizer',
				) as $cap
			) {
				if ( ! $admin->has_cap( $cap ) ) {
					$admin->add_cap( $cap );
				}
			}
		}
	}

	/**
	 * Define the Event Tickets global stubs without needing the full TEC post-type/capability
	 * setup - used by tests that only exercise Event Tickets' own detection or ticket/attendee
	 * surface. stub_tec() also calls the same underlying define step, so calling both is a no-op
	 * on the second call.
	 *
	 * @return void
	 */
	protected function stub_event_tickets(): void {
		aafm_tec_stub_define_globals();
	}

	/**
	 * Seed one stub ticket for an event. Call after stub_tec() (the event must already exist).
	 *
	 * @param int    $event_id Parent event id.
	 * @param string $name     Ticket name.
	 * @param float  $price    Ticket price.
	 * @param int    $capacity Ticket capacity.
	 * @return int The stub ticket's id.
	 */
	protected function stub_add_ticket( int $event_id, string $name = 'Test ticket', float $price = 10.0, int $capacity = 100 ): int {
		// Event Tickets finds no ticket whose post is missing (src/Tribe/Tickets.php:671), so each
		// stub ticket gets a real RSVP ticket post and is keyed by that post's id.
		$id                                  = (int) wp_insert_post(
			array(
				'post_type'   => 'tribe_rsvp_tickets',
				'post_title'  => $name,
				'post_status' => 'publish',
			)
		);
		TecTicketsStubStore::$tickets[ $id ] = new \Tribe__Tickets__Ticket_Object( $id, $event_id, $name, $price, $capacity );
		return $id;
	}

	/**
	 * Seed one stub attendee row for an event. Call after stub_tec().
	 *
	 * @param int                 $event_id Parent event id.
	 * @param array<string,mixed> $data     Attendee data (purchaser_name, purchaser_email, product_id, etc).
	 * @return void
	 */
	protected function stub_add_attendee( int $event_id, array $data ): void {
		TecTicketsStubStore::$attendees[ $event_id ][] = $data;
	}

	/**
	 * Seed the WcTaxStubStore with default tax class fixtures for WC6 tests.
	 *
	 * Call after stub_wc_tax() (which resets the class store), and before registering
	 * the tax abilities.
	 *
	 * @return void
	 */
	protected function seed_wc_tax(): void {
		WcTaxStubStore::reset();
		WcTaxStubStore::seed();
	}

	/**
	 * Define the minimal WooCommerce tax surface so the tax rate and class abilities can
	 * list/read/create/delete through the WC_Tax API layer.
	 *
	 * WooCommerce's WC_Tax class is global and defined once per process; class state lives in
	 * WcTaxStubStore. Tax rate CRUD goes through $wpdb against the temp table created by
	 * WcTaxStubStore::create_tax_rates_table(). This helper must be called AFTER
	 * stub_woocommerce() (which defines the WooCommerce marker class and grants the
	 * manage_woocommerce capability).
	 *
	 * @return void
	 */
	protected function stub_wc_tax(): void {
		if ( ! class_exists( 'WC_Tax' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
			eval( $this->aafm_wc_tax_class_source() );
		}
	}

	/**
	 * The source of the stub WC_Tax class. Kept as a string so the eval definition is
	 * guarded by class_exists and the trait file holds exactly one object structure (the trait).
	 *
	 * @return string
	 */
	private function aafm_wc_tax_class_source(): string {
		return <<<'PHP'
class WC_Tax {
	/**
	 * Mirrors real WC_Tax::get_tax_rate_classes(): caches the class list under
	 * ['tax-rate-classes', 'taxes'] for the life of the request, exactly like
	 * class-wc-tax.php:818-833. A caller must wp_cache_delete() that key to force a live
	 * re-read - the same requirement this stub exists to let a test prove or disprove.
	 *
	 * @return array<int,object>
	 */
	private static function get_tax_rate_classes(): array {
		$cached = wp_cache_get( 'tax-rate-classes', 'taxes' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$rows = array();
		foreach ( \AAFM\Tests\WcTaxStubStore::$classes as $slug => $name ) {
			$rows[] = (object) array(
				'name' => $name,
				'slug' => $slug,
			);
		}
		wp_cache_set( 'tax-rate-classes', $rows, 'taxes' );
		return $rows;
	}

	/**
	 * Return all custom tax class NAMES (standard is NOT included, mirroring real WC).
	 *
	 * @return string[]
	 */
	public static function get_tax_classes(): array {
		return wp_list_pluck( self::get_tax_rate_classes(), 'name' );
	}

	/**
	 * Return all custom tax class SLUGS, in the same order as get_tax_classes() names.
	 *
	 * @return string[]
	 */
	public static function get_tax_class_slugs(): array {
		return wp_list_pluck( self::get_tax_rate_classes(), 'slug' );
	}

	/**
	 * Create a tax class.
	 *
	 * @param string $name Class name.
	 * @param string $slug Optional slug; derived from name when empty.
	 * @return array<string,string>|\WP_Error
	 */
	public static function create_tax_class( string $name, string $slug = '' ) {
		if ( \AAFM\Tests\WcTaxStubStore::$force_save_failure ) {
			return new \WP_Error( 'wc_tax', 'Tax class save failed.' );
		}
		$name = sanitize_text_field( $name ); // wc_clean() in the real class.
		$slug = $slug ? $slug : sanitize_title( $name );
		if ( \AAFM\Tests\WcTaxStubStore::$simulate_masked_insert_failure ) {
			// Mirrors WC's real bug: a unique-index collision inside this function's own insert
			// is swallowed because is_wp_error() never matches $wpdb->insert()'s false return, so
			// WC reports success without actually storing $name.
			return array( 'name' => $name, 'slug' => $slug );
		}
		if ( isset( \AAFM\Tests\WcTaxStubStore::$classes[ $slug ] ) ) {
			return new \WP_Error( 'wc_tax', 'Tax class already exists.' );
		}
		\AAFM\Tests\WcTaxStubStore::$classes[ $slug ] = $name;
		wp_cache_delete( 'tax-rate-classes', 'taxes' );
		return array( 'name' => $name, 'slug' => $slug );
	}

	/**
	 * Get an existing tax class by field (mirrors real WC_Tax::get_tax_class_by()).
	 *
	 * @param string $field Field name (only 'slug' is supported by this stub).
	 * @param string $item  Field value to look up.
	 * @return array<string,string>|bool The class as [name, slug], or false when not found.
	 */
	public static function get_tax_class_by( string $field, string $item ) {
		if ( 'slug' !== $field ) {
			return false;
		}
		if ( ! isset( \AAFM\Tests\WcTaxStubStore::$classes[ $item ] ) ) {
			return false;
		}
		return array(
			'name' => \AAFM\Tests\WcTaxStubStore::$classes[ $item ],
			'slug' => $item,
		);
	}

	/**
	 * Delete a tax class by a field/value pair.
	 *
	 * @param string $field Field name (only 'slug' is supported).
	 * @param string $value Field value.
	 * @return bool|\WP_Error
	 */
	public static function delete_tax_class_by( string $field, string $value ) {
		if ( \AAFM\Tests\WcTaxStubStore::$force_delete_failure ) {
			return new \WP_Error( 'wc_tax', 'Tax class delete failed.' );
		}
		if ( 'slug' === $field ) {
			if ( isset( \AAFM\Tests\WcTaxStubStore::$classes[ $value ] ) ) {
				unset( \AAFM\Tests\WcTaxStubStore::$classes[ $value ] );
				return true;
			}
			return new \WP_Error( 'wc_tax', 'Tax class not found.' );
		}
		return false;
	}

	/**
	 * Insert a single tax rate row and return its new id.
	 *
	 * The production tax abilities moved their write off a raw wpdb->insert and onto
	 * WC_Tax::_insert_tax_rate() (the cache-busting fix). To the caller the outcome is
	 * unchanged, so this stub performs the same single-row insert against the temp
	 * woocommerce_tax_rates table the read helpers query, and returns the new id.
	 *
	 * @param array<string,mixed> $tax_rate Tax rate row fields.
	 * @return int
	 */
	public static function _insert_tax_rate( array $tax_rate ): int {
		global $wpdb;
		if ( \AAFM\Tests\WcTaxStubStore::$insert_rate_returns_zero ) {
			return 0;
		}
		$tax_rate = self::aafm_stub_format_rate_class( $tax_rate );
		$table = $wpdb->prefix . 'woocommerce_tax_rates';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert( $table, $tax_rate );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Mirror WC_Tax::format_tax_rate_class() (class-wc-tax.php:1059-1066), which both real write
	 * paths run: an unknown class slug is refiled to '' (Standard), and 'standard' maps to ''.
	 * Without this the stub stored unknown slugs verbatim and could never exercise the
	 * silently-refiled-into-Standard defect (B30).
	 *
	 * @param array<string,mixed> $tax_rate Tax rate row fields.
	 * @return array<string,mixed>
	 */
	private static function aafm_stub_format_rate_class( array $tax_rate ): array {
		if ( ! array_key_exists( 'tax_rate_class', $tax_rate ) ) {
			return $tax_rate;
		}
		$class = sanitize_title( (string) $tax_rate['tax_rate_class'] );
		if ( ! in_array( $class, array_keys( \AAFM\Tests\WcTaxStubStore::$classes ), true ) ) {
			$class = '';
		}
		$tax_rate['tax_rate_class'] = ( 'standard' === $class ) ? '' : $class;
		return $tax_rate;
	}

	/**
	 * Update an existing tax rate row by id.
	 *
	 * Mirrors the prior raw wpdb->update path the update-tax-rate ability used before it
	 * was routed through WC_Tax for cache invalidation; the persisted columns are identical.
	 *
	 * @param int                 $tax_rate_id Tax rate id.
	 * @param array<string,mixed> $tax_rate    Tax rate row fields to change.
	 * @return void
	 */
	public static function _update_tax_rate( int $tax_rate_id, array $tax_rate ): void {
		global $wpdb;
		$tax_rate = self::aafm_stub_format_rate_class( $tax_rate );
		$table = $wpdb->prefix . 'woocommerce_tax_rates';
		if ( empty( $tax_rate ) ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $table, $tax_rate, array( 'tax_rate_id' => $tax_rate_id ) );
	}

	/**
	 * Get tax rate by id, mirroring real WooCommerce's own single-row read
	 * (class-wc-tax.php:1122): a plain SELECT * against the same real temp table
	 * _insert_tax_rate()/_update_tax_rate() write to, returned in the requested output type.
	 *
	 * @param int    $tax_rate_id Tax rate id.
	 * @param string $output_type ARRAY_A or OBJECT.
	 * @return array<string,mixed>|object|null
	 */
	public static function _get_tax_rate( int $tax_rate_id, string $output_type = ARRAY_A ) {
		global $wpdb;
		$table = $wpdb->prefix . 'woocommerce_tax_rates';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE tax_rate_id = %d", $tax_rate_id ), $output_type );
	}
}
PHP;
	}

	/**
	 * Register the WC_Payment_Gateway and WC_Payment_Gateways stub classes (eval-backed).
	 *
	 * @return void
	 */
	protected function stub_wc_gateways(): void {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
			eval( $this->aafm_wc_payment_gateway_class_source() );
		}
		if ( ! class_exists( 'WC_Payment_Gateways' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a class stub for tests; never shipped.
			eval( $this->aafm_wc_payment_gateways_class_source() );
		}
	}

	/**
	 * Seed default gateway fixtures into WcGatewayStubStore.
	 *
	 * @return void
	 */
	protected function seed_wc_gateways(): void {
		\AAFM\Tests\WcGatewayStubStore::seed();
	}

	/**
	 * The source of the stub WC_Payment_Gateway class.
	 *
	 * @return string
	 */
	private function aafm_wc_payment_gateway_class_source(): string {
		return <<<'PHP'
class WC_Payment_Gateway {
	// Deliberately no $order property or save() method - real WooCommerce declares neither
	// (M13; pinned by WooCommerceContractTest::test_payment_gateway_has_no_order_property_or_save_method()).
	/** @var string */
	public $id = '';
	/** @var string */
	public $title = '';
	/** @var string */
	public $description = '';
	/** @var string */
	public $enabled = 'yes';
	/** @var array<string,mixed> */
	public $settings = array();

	/**
	 * @param array<string,mixed> $data Initial gateway data.
	 */
	public function __construct( array $data = array() ) {
		foreach ( $data as $key => $value ) {
			$this->$key = $value;
		}
	}

	/**
	 * Mirrors WC_Settings_API::update_option(): writes the value, then returns WordPress
	 * update_option()'s result, which is false when the value was unchanged (no write needed) -
	 * NOT only on failure. The new value is persisted to in-memory settings either way.
	 *
	 * @param string $key
	 * @param mixed  $value
	 * @return bool
	 */
	public function update_option( $key, $value ) {
		$key = (string) $key;
		// Mirror WC_Settings_API::update_option() exactly: set the in-memory copy BEFORE attempting to
		// persist, and keep it set regardless of whether the DB write succeeds. This is the
		// in-memory-before-persist behaviour that makes a same-instance get_option() read hide a failed
		// persist - the false-success vector pinned by
		// WooCommerceContractTest::test_gateway_update_option_mutates_in_memory_before_persist().
		$this->settings[ $key ] = $value;
		return \AAFM\Tests\WcGatewayStubStore::update_option( $this->id, $key, $value );
	}

	/**
	 * Mirrors WC_Settings_API::get_option_key(): the wp_options row WooCommerce persists this
	 * gateway's settings into. Production verifies a write against this DB-persisted row rather than
	 * the in-memory $this->settings copy, which update_option() mutates before the write lands.
	 *
	 * @return string
	 */
	public function get_option_key() {
		return 'woocommerce_' . $this->id . '_settings';
	}

	/**
	 * Mirrors WC_Settings_API::get_option(): reads from the in-memory settings cache.
	 *
	 * @param string $key
	 * @param mixed  $empty_value
	 * @return mixed
	 */
	public function get_option( $key, $empty_value = null ) {
		$key = (string) $key;
		if ( isset( $this->settings[ $key ] ) ) {
			return $this->settings[ $key ];
		}
		return $empty_value;
	}

	/**
	 * Mirrors real WooCommerce's WC_Payment_Gateway::get_title(): applies the
	 * 'woocommerce_gateway_title' filter, which translation and white-label plugins hook.
	 *
	 * @return string
	 */
	public function get_title() {
		return apply_filters( 'woocommerce_gateway_title', $this->title, $this->id );
	}

	/**
	 * Mirrors real WooCommerce's WC_Payment_Gateway::get_description(): applies the
	 * 'woocommerce_gateway_description' filter.
	 *
	 * @return string
	 */
	public function get_description() {
		return apply_filters( 'woocommerce_gateway_description', $this->description, $this->id );
	}
}
PHP;
	}

	/**
	 * The source of the stub WC_Payment_Gateways class.
	 *
	 * @return string
	 */
	private function aafm_wc_payment_gateways_class_source(): string {
		return <<<'PHP'
class WC_Payment_Gateways {
	/** @return static */
	public static function instance() {
		return new static();
	}

	/**
	 * Sorted the way WC_Payment_Gateways::init() sorts: each gateway is filed under the number the
	 * woocommerce_gateway_order option holds for it (one with no number goes after 999), the list is
	 * ksort()ed, and two gateways holding the same number leave only the later one.
	 *
	 * @return array<string,\WC_Payment_Gateway>
	 */
	public function payment_gateways() {
		$ordering = (array) get_option( 'woocommerce_gateway_order' );
		$end      = 999;
		$keyed    = array();
		foreach ( \AAFM\Tests\WcGatewayStubStore::all() as $id => $data ) {
			$gw           = new \WC_Payment_Gateway( $data );
			$gw->settings = $data['settings'] ?? array();
			if ( isset( $ordering[ $id ] ) && is_numeric( $ordering[ $id ] ) ) {
				$keyed[ (int) $ordering[ $id ] ] = $gw;
			} else {
				$keyed[ $end++ ] = $gw;
			}
		}
		ksort( $keyed );
		$out = array();
		foreach ( $keyed as $gw ) {
			$out[ (string) $gw->id ] = $gw;
		}
		return $out;
	}
}
PHP;
	}
}
