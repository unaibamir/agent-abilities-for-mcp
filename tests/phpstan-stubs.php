<?php
/**
 * PHPStan-only host-symbol stubs for the third-party integrations.
 *
 * The integration abilities are written against host plugins (WooCommerce, …) that are NOT installed
 * in this repo, so PHPStan cannot see their classes/functions. The abilities guard every call with
 * is-active / function_exists / instanceof checks at runtime, but PHPStan still needs the symbol
 * SIGNATURES to type-check the type hints and method calls. These minimal declarations provide them.
 * This file is loaded ONLY by PHPStan (a bootstrapFile) and is excluded from analysis; WordPress
 * never loads it, and at runtime the real host plugin (or the test stub) supplies these symbols.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

// phpcs:disable
if ( ! class_exists( 'WC_Data_Store' ) ) {
	/**
	 * Minimal WooCommerce data-store signature for static analysis only.
	 */
	class WC_Data_Store {
		/** @return WC_Data_Store */
		public static function load( string $object_type ) {}
		public function get_current_class_name(): string {
			return '';
		}
	}
}

if ( ! class_exists( 'WC_Product' ) ) {
	/**
	 * Minimal WooCommerce product signature for static analysis only.
	 */
	class WC_Product {
		public function get_id(): int {
			return 0;
		}
		public function get_name(): string {
			return '';
		}
		public function get_type(): string {
			return '';
		}
		public function get_status(): string {
			return '';
		}
		public function get_sku(): string {
			return '';
		}
		public function get_description(): string {
			return '';
		}
		public function get_short_description(): string {
			return '';
		}
		public function get_price(): string {
			return '';
		}
		public function get_regular_price(): string {
			return '';
		}
		public function get_sale_price(): string {
			return '';
		}
		public function get_stock_status(): string {
			return '';
		}
		/** @return int|null */
		public function get_stock_quantity() {
			return null;
		}
		public function get_manage_stock(): bool {
			return false;
		}
		public function get_data_store(): WC_Data_Store {
			return new WC_Data_Store();
		}
		public function get_featured(): bool {
			return false;
		}
		/** @return int[] */
		public function get_category_ids(): array {
			return array();
		}
		/** @return int[] */
		public function get_tag_ids(): array {
			return array();
		}
		/** @return int[] */
		public function get_gallery_image_ids(): array {
			return array();
		}
		public function get_image_id(): int {
			return 0;
		}
		/**
		 * Real WooCommerce takes $context = 'view' here, and view context runs
		 * woocommerce_product_get_attributes. The write path passes 'edit' deliberately.
		 *
		 * @param string $context
		 * @return array<int|string,mixed>
		 */
		public function get_attributes( $context = 'view' ): array {
			return array();
		}
		/** @return int[] */
		public function get_children(): array {
			return array();
		}
		/** @param mixed $value @return void */
		public function set_name( $value ) {}
		/** @param mixed $value @return void */
		public function set_status( $value ) {}
		/** @param mixed $value @return void */
		public function set_sku( $value ) {}
		/** @param mixed $value @return void */
		public function set_description( $value ) {}
		/** @param mixed $value @return void */
		public function set_short_description( $value ) {}
		/** @param mixed $value @return void */
		public function set_regular_price( $value ) {}
		/** @param mixed $value @return void */
		public function set_sale_price( $value ) {}
		/** @param mixed $value @return void */
		public function set_price( $value ) {}
		/** @param mixed $value @return void */
		public function set_stock_status( $value ) {}
		/** @param mixed $value @return void */
		public function set_stock_quantity( $value ) {}
		/** @param mixed $value @return void */
		public function set_manage_stock( $value ) {}
		/** @param mixed $value @return void */
		public function set_featured( $value ) {}
		/** @param mixed $value @return void */
		public function set_category_ids( $value ) {}
		/** @param mixed $value @return void */
		public function set_tag_ids( $value ) {}
		/** @param mixed $value @return void */
		public function set_gallery_image_ids( $value ) {}
		/** @param mixed $value @return void */
		public function set_image_id( $value ) {}
		/** @param mixed $value @return void */
		public function set_attributes( $value ) {}
		public function save(): int {
			return 0;
		}
		/** @param bool $force_delete @return bool */
		public function delete( $force_delete = false ): bool {
			return true;
		}
	}
}

if ( ! class_exists( 'WC_Product_Simple' ) ) {
	/**
	 * Minimal signature for static analysis only (208 FIX-2 item 4).
	 */
	class WC_Product_Simple extends WC_Product {
	}
}

if ( ! class_exists( 'WC_Data_Exception' ) ) {
	/**
	 * Minimal WC_Data_Exception signature for static analysis only. Thrown by
	 * WC_Product::set_sku() (and other WC_Data setters) on an invalid/duplicate value.
	 */
	class WC_Data_Exception extends Exception {
		/** @param string $code @param string $message @param int $http_status_code @param array<string,mixed> $data */
		public function __construct( $code = '', $message = '', $http_status_code = 400, $data = array() ) {
			parent::__construct( $message );
		}
		/** @return string */
		public function getErrorCode() {
			return '';
		}
	}
}

if ( ! class_exists( 'WC_Product_Variation' ) ) {
	/**
	 * Minimal WooCommerce product-variation signature for static analysis only.
	 */
	class WC_Product_Variation {
		public function __construct( $variation = 0 ) {}
		public function get_id(): int {
			return 0;
		}
		public function get_parent_id( $context = 'view' ): int {
			return 0;
		}
		public function get_type(): string {
			return 'variation';
		}
		public function get_status(): string {
			return '';
		}
		public function get_sku(): string {
			return '';
		}
		public function get_description(): string {
			return '';
		}
		public function get_price(): string {
			return '';
		}
		public function get_regular_price(): string {
			return '';
		}
		public function get_sale_price(): string {
			return '';
		}
		public function get_stock_status(): string {
			return '';
		}
		/** @return int|null */
		public function get_stock_quantity() {
			return null;
		}
		// Unlike WC_Product::get_manage_stock() above (always bool), the real
		// WC_Product_Variation::get_manage_stock() (class-wc-product-variation.php:323-331) can
		// also return the STRING 'parent' when the variation inherits the setting from its parent
		// product - the exact case Task 12 (includes/abilities/woocommerce/variations.php) guards
		// against. A bool-only signature here would make PHPStan flag that guard's
		// `'parent' === $manage_stock` check as always-false.
		/** @return bool|string */
		public function get_manage_stock() {
			return false;
		}
		public function get_data_store(): WC_Data_Store {
			return new WC_Data_Store();
		}
		public function get_image_id(): int {
			return 0;
		}
		/** @return array<int|string,mixed> */
		public function get_attributes(): array {
			return array();
		}
		/** @param mixed $value @return void */
		public function set_parent_id( $value ) {}
		/** @param mixed $value @return void */
		public function set_status( $value ) {}
		/** @param mixed $value @return void */
		public function set_sku( $value ) {}
		/** @param mixed $value @return void */
		public function set_description( $value ) {}
		/** @param mixed $value @return void */
		public function set_regular_price( $value ) {}
		/** @param mixed $value @return void */
		public function set_sale_price( $value ) {}
		/** @param mixed $value @return void */
		public function set_price( $value ) {}
		/** @param mixed $value @return void */
		public function set_stock_status( $value ) {}
		/** @param mixed $value @return void */
		public function set_stock_quantity( $value ) {}
		/** @param mixed $value @return void */
		public function set_manage_stock( $value ) {}
		/** @param mixed $value @return void */
		public function set_image_id( $value ) {}
		/** @param mixed $value @return void */
		public function set_attributes( $value ) {}
		public function save(): int {
			return 0;
		}
		/** @param bool $force_delete @return bool */
		public function delete( $force_delete = false ): bool {
			return true;
		}
	}
}

if ( ! class_exists( 'WC_Product_Attribute' ) ) {
	/**
	 * Minimal WooCommerce product-attribute signature for static analysis only.
	 */
	class WC_Product_Attribute {
		public function get_id(): int {
			return 0;
		}
		public function get_name(): string {
			return '';
		}
		/** @return array<int,mixed> */
		public function get_options(): array {
			return array();
		}
		public function get_position(): int {
			return 0;
		}
		public function get_visible(): bool {
			return false;
		}
		public function get_variation(): bool {
			return false;
		}
		/** @param mixed $value @return void */
		public function set_id( $value ) {}
		/** @param mixed $value @return void */
		public function set_name( $value ) {}
		/** @param mixed $value @return void */
		public function set_options( $value ) {}
		/** @param mixed $value @return void */
		public function set_position( $value ) {}
		/** @param mixed $value @return void */
		public function set_visible( $value ) {}
		/** @param mixed $value @return void */
		public function set_variation( $value ) {}
	}
}

if ( ! function_exists( 'wc_get_product' ) ) {
	/**
	 * @param int|false $the_product
	 * @return WC_Product|false
	 */
	function wc_get_product( $the_product = false ) {
		return false;
	}
}

if ( ! function_exists( 'wc_get_products' ) ) {
	/**
	 * Mirrors real WooCommerce: an array of products by default, or a stdClass carrying ->products and
	 * ->total when called with 'paginate' => true.
	 *
	 * @param array<string,mixed> $args
	 * @return WC_Product[]|\stdClass
	 */
	function wc_get_products( $args = array() ) {
		return array();
	}
}

if ( ! function_exists( 'wc_get_attribute_taxonomies' ) ) {
	/**
	 * @return \stdClass[]
	 */
	function wc_get_attribute_taxonomies() {
		return array();
	}
}

if ( ! function_exists( 'wc_get_attribute' ) ) {
	/**
	 * @param int $id
	 * @return \stdClass|null
	 */
	function wc_get_attribute( $id ) {
		return null;
	}
}

if ( ! function_exists( 'wc_get_product_terms' ) ) {
	/**
	 * @param int                  $product_id
	 * @param string               $taxonomy
	 * @param array<string,mixed>  $args
	 * @return array<int,mixed>
	 */
	function wc_get_product_terms( $product_id, $taxonomy, $args = array() ) {
		return array();
	}
}

if ( ! function_exists( 'wc_attribute_taxonomy_name' ) ) {
	/**
	 * @param string $attribute_name
	 * @return string
	 */
	function wc_attribute_taxonomy_name( $attribute_name ) {
		return '';
	}
}

if ( ! function_exists( 'wc_sanitize_taxonomy_name' ) ) {
	/**
	 * @param string $taxonomy
	 * @return string
	 */
	function wc_sanitize_taxonomy_name( $taxonomy ) {
		return '';
	}
}

if ( ! function_exists( 'wc_create_attribute' ) ) {
	/**
	 * @param array<string,mixed> $args
	 * @return int|\WP_Error
	 */
	function wc_create_attribute( $args ) {
		return 0;
	}
}

if ( ! function_exists( 'wc_update_attribute' ) ) {
	/**
	 * @param int                 $id
	 * @param array<string,mixed> $args
	 * @return int|\WP_Error
	 */
	function wc_update_attribute( $id, $args ) {
		return 0;
	}
}

if ( ! function_exists( 'wc_delete_attribute' ) ) {
	/**
	 * @param int $id
	 * @return bool|\WP_Error
	 */
	function wc_delete_attribute( $id ) {
		return false;
	}
}

if ( ! class_exists( 'WC_Order_Item_Tax' ) ) {
	/**
	 * Minimal WooCommerce order tax-line signature for static analysis only.
	 */
	class WC_Order_Item_Tax {
		// Real WooCommerce gives every one of these a $context param defaulting to 'view', and view
		// context runs the property's display filter. The snapshot passes 'edit' deliberately.
		/** @param string $context */
		public function get_rate_id( $context = 'view' ): int { return 0; }
		/** @param string $context */
		public function get_rate_code( $context = 'view' ): string { return ''; }
		/** @param string $context */
		public function get_label( $context = 'view' ): string { return ''; }
		/** @param string $context */
		public function get_compound( $context = 'view' ): bool { return false; }
		/** @param string $context @return int|float|string|null */
		public function get_rate_percent( $context = 'view' ) { return null; }
		/** @param string $context */
		public function get_tax_total( $context = 'view' ): string { return '0.00'; }
		/** @param string $context */
		public function get_shipping_tax_total( $context = 'view' ): string { return '0.00'; }
		/** @param mixed $value @return void */
		public function set_rate_id( $value ) {}
		/** @param mixed $value @return void */
		public function set_rate_code( $value ) {}
		/** @param mixed $value @return void */
		public function set_label( $value ) {}
		/** @param mixed $value @return void */
		public function set_compound( $value ) {}
		/** @param mixed $value @return void */
		public function set_rate_percent( $value ) {}
		/** @param mixed $value @return void */
		public function set_tax_total( $value ) {}
		/** @param mixed $value @return void */
		public function set_shipping_tax_total( $value ) {}
		public function save(): int { return 0; }
	}
}

if ( ! class_exists( 'WC_Order' ) ) {
	/**
	 * Stub WC_Order for PHPStan - mirrors the getters the order abilities call.
	 */
	class WC_Order {
		/**
		 * @param bool $and_taxes
		 * @return string
		 */
		public function calculate_totals( $and_taxes = true ) { return '0.00'; }
		public function is_editable() { return true; }
		/** @return int */
		public function get_id() { return 0; }
		/** @return string */
		public function get_order_number() { return ''; }
		/** @return string */
		public function get_status() { return ''; }
		/** @param string $context @return string */
		public function get_total( $context = 'view' ) { return '0.00'; }
		/** @return string */
		public function get_currency() { return 'USD'; }
		/** @return string|object|null */
		public function get_date_created() { return null; }
		/** @return string|object|null */
		public function get_date_paid() { return null; }
		/** @return int */
		public function get_customer_id() { return 0; }
		/** @return string */
		public function get_customer_note() { return ''; }
		public function get_payment_method() { return ''; }
		public function get_payment_method_title() { return ''; }
		/**
		 * Real WooCommerce runs `array_filter( (array) $types )`, so a list of types is as valid as
		 * a single one (abstract-wc-order.php:1068). The old string-only hint was a stub inaccuracy.
		 *
		 * @param string|array<int,string> $types
		 * @return array<mixed>
		 */
		public function get_items( $types = 'line_item' ) { return array(); }
		/** @return array<int,\WC_Order_Item_Tax> */
		public function get_taxes() { return array(); }
		/** @return string */
		public function get_total_tax() { return '0.00'; }
		/** @return string */
		public function get_subtotal() { return '0.00'; }
		/** @param string $context @return string */
		public function get_shipping_total( $context = 'view' ) { return '0.00'; }
		/** @param string $context @return string */
		public function get_cart_tax( $context = 'view' ) { return '0.00'; }
		/** @param string $context @return string */
		public function get_shipping_tax( $context = 'view' ) { return '0.00'; }
		/** @param string $context @return string */
		public function get_discount_total( $context = 'view' ) { return '0.00'; }
		/** @param string $context @return string */
		public function get_discount_tax( $context = 'view' ) { return '0.00'; }
		/** @param int $item_id @return void */
		public function remove_item( $item_id ) {}
		/** @param object $item @return void */
		public function add_item( $item ) {}
		/** @param mixed $value @return void */
		public function set_total( $value ) {}
		/** @param mixed $value @return void */
		public function set_cart_tax( $value ) {}
		/** @param mixed $value @return void */
		public function set_shipping_tax( $value ) {}
		/** @param mixed $value @return void */
		public function set_shipping_total( $value ) {}
		/** @param mixed $value @return void */
		public function set_discount_total( $value ) {}
		/** @param mixed $value @return void */
		public function set_discount_tax( $value ) {}
		/** @return string */
		public function get_billing_first_name() { return ''; }
		/** @return string */
		public function get_billing_last_name() { return ''; }
		/** @return string */
		public function get_billing_company() { return ''; }
		/** @return string */
		public function get_billing_address_1() { return ''; }
		/** @return string */
		public function get_billing_address_2() { return ''; }
		/** @return string */
		public function get_billing_city() { return ''; }
		/** @return string */
		public function get_billing_state() { return ''; }
		/** @return string */
		public function get_billing_postcode() { return ''; }
		/** @return string */
		public function get_billing_country() { return ''; }
		/** @return string */
		public function get_billing_email() { return ''; }
		/** @return string */
		public function get_billing_phone() { return ''; }
		/** @return string */
		public function get_shipping_first_name() { return ''; }
		/** @return string */
		public function get_shipping_last_name() { return ''; }
		/** @return string */
		public function get_shipping_company() { return ''; }
		/** @return string */
		public function get_shipping_address_1() { return ''; }
		/** @return string */
		public function get_shipping_address_2() { return ''; }
		/** @return string */
		public function get_shipping_city() { return ''; }
		/** @return string */
		public function get_shipping_state() { return ''; }
		/** @return string */
		public function get_shipping_postcode() { return ''; }
		/** @return string */
		public function get_shipping_country() { return ''; }
		/** @param string $v @return void */
		public function set_status( $v ) {}
		/** @param string $v @return bool */
		public function update_status( $v ) { return true; }
		/** @param int $v @return void */
		public function set_customer_id( $v ) {}
		/** @param string $v @return void */
		public function set_customer_note( $v ) {}
		/** @param string $v @return void */
		public function set_billing_first_name( $v ) {}
		/** @param string $v @return void */
		public function set_billing_last_name( $v ) {}
		/** @param string $v @return void */
		public function set_billing_company( $v ) {}
		/** @param string $v @return void */
		public function set_billing_address_1( $v ) {}
		/** @param string $v @return void */
		public function set_billing_address_2( $v ) {}
		/** @param string $v @return void */
		public function set_billing_city( $v ) {}
		/** @param string $v @return void */
		public function set_billing_state( $v ) {}
		/** @param string $v @return void */
		public function set_billing_postcode( $v ) {}
		/** @param string $v @return void */
		public function set_billing_country( $v ) {}
		/** @param string $v @return void */
		public function set_billing_email( $v ) {}
		/** @param string $v @return void */
		public function set_billing_phone( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_first_name( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_last_name( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_company( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_address_1( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_address_2( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_city( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_state( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_postcode( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_country( $v ) {}
		/**
		 * @param \WC_Product|false $product
		 * @param int $qty
		 * @return int
		 */
		public function add_product( $product, $qty = 1 ) { return 0; }
		/**
		 * @param string $note
		 * @param bool   $customer_note
		 * @param bool   $added_by_user
		 * @return int
		 */
		public function add_order_note( $note, $customer_note = false, $added_by_user = false ) { return 0; }
		/** @return array<int,\WC_Order_Refund> */
		public function get_refunds() { return array(); }
		/**
		 * Return a single order line item by id.
		 *
		 * @param int  $item_id      Order item id.
		 * @param bool $load_from_db Whether to re-read the item from the DB.
		 * @return \WC_Order_Item|false
		 */
		public function get_item( $item_id, $load_from_db = true ) { return false; }
		/** @return float */
		public function get_total_refunded() { return 0.0; }
		/** @return float */
		public function get_total_tax_refunded() { return 0.0; }
		/** @return float */
		public function get_total_shipping_refunded() { return 0.0; }
		/**
		 * @param bool $force
		 * @return bool
		 */
		public function delete( $force = false ) { return false; }
		/** @return int */
		public function save() { return 0; }
	}
}

if ( ! class_exists( 'WC_Order_Item' ) ) {
	/**
	 * Stub WC_Order_Item for PHPStan - mirrors the getters the order abilities call.
	 *
	 * The base class declares no get_taxes() - real WooCommerce only defines it on
	 * WC_Order_Item_Product (and the other taxed subtypes), never the base class (M13/refund
	 * crash-risk fix; pinned by WooCommerceContractTest::test_get_taxes_is_not_on_base_order_item()).
	 */
	class WC_Order_Item {
		/** @return int */
		public function get_id() { return 0; }

		/** @return string */
		public function get_type() { return 'line_item'; }
	}
}

if ( ! class_exists( 'WC_Order_Item_Product' ) ) {
	/**
	 * Stub WC_Order_Item_Product for PHPStan - the taxed line-item subtype get_item() can return.
	 */
	class WC_Order_Item_Product extends WC_Order_Item {
		/**
		 * Return the item's tax data, keyed by 'total' (and 'subtotal') => [ rate_id => amount ].
		 *
		 * @return array<string,array<int,string>>
		 */
		public function get_taxes() { return array(); }
	}
}

if ( ! class_exists( 'WC_Order_Refund' ) ) {
	class WC_Order_Refund {
		/** @return int */
		public function get_id() { return 0; }
		/** @return string */
		public function get_amount() { return '0.00'; }
		/** @return string */
		public function get_reason() { return ''; }
		/** @return string|null */
		public function get_date_created() { return null; }
		/**
		 * @param bool $force
		 * @return bool
		 */
		public function delete( $force = false ) { return false; }
	}
}

if ( ! function_exists( 'wc_get_orders' ) ) {
	/**
	 * @param array<string,mixed> $args
	 * @return array<int,\WC_Order>|object
	 */
	function wc_get_orders( $args = array() ) {
		return array();
	}
}

if ( ! function_exists( 'wc_orders_count' ) ) {
	/**
	 * 208 FIX-3 item 3.
	 *
	 * @param string $status
	 * @param string $type
	 * @return int
	 */
	function wc_orders_count( $status, string $type = '' ) {
		return 0;
	}
}

if ( ! function_exists( 'wc_get_order' ) ) {
	/**
	 * Real WooCommerce returns a WC_Order_Refund when given a refund post id, so the
	 * stub return type includes it - the refund resolver's instanceof check needs it.
	 *
	 * @param int|false $id
	 * @return \WC_Order|\WC_Order_Refund|false
	 */
	function wc_get_order( $id = false ) {
		return false;
	}
}
if ( ! function_exists( 'wc_get_order_statuses' ) ) {
	/**
	 * @return array<string,string>
	 */
	function wc_get_order_statuses() {
		return array();
	}
}
if ( ! function_exists( 'wc_get_order_notes' ) ) {
	/**
	 * @param array<string,mixed> $args
	 * @return array<int,object>
	 */
	function wc_get_order_notes( $args = array() ) {
		return array();
	}
}
if ( ! function_exists( 'wc_delete_order_note' ) ) {
	/**
	 * @param int $note_id
	 * @return bool
	 */
	function wc_delete_order_note( $note_id ) {
		return false;
	}
}
if ( ! function_exists( 'wc_create_refund' ) ) {
	/**
	 * @param array<string,mixed> $args
	 * @return \WC_Order_Refund|\WP_Error
	 */
	function wc_create_refund( $args = array() ) {
		return new \WP_Error();
	}
}
if ( ! function_exists( 'wc_delete_order_item' ) ) {
	/**
	 * @param int $item_id
	 * @return bool
	 */
	function wc_delete_order_item( $item_id ) {
		return false;
	}
}
if ( ! function_exists( 'wc_create_new_customer' ) ) {
	/**
	 * @param string              $email
	 * @param string              $username
	 * @param string              $password
	 * @param array<string,mixed> $args
	 * @return int|\WP_Error
	 */
	function wc_create_new_customer( $email, $username = '', $password = '', $args = array() ) {
		return new \WP_Error();
	}
}
if ( ! function_exists( 'wc_format_decimal' ) ) {
	/**
	 * @param string|float|int $number
	 * @param int|false        $dp
	 * @param bool             $trim_zeros
	 * @return string
	 */
	function wc_format_decimal( $number, $dp = false, $trim_zeros = false ) {
		return (string) $number;
	}
}
if ( ! function_exists( 'wc_get_price_decimals' ) ) {
	/**
	 * @return int
	 */
	function wc_get_price_decimals() {
		return 2;
	}
}
if ( ! class_exists( 'WC_Customer' ) ) {
	/**
	 * PHPStan stub for WC_Customer (W4-WC3). Never loaded in production; test-only.
	 */
	class WC_Customer {
		/** @param int $id */
		public function __construct( $id = 0 ) {}
		/** @return int */
		public function get_id() { return 0; }
		/** @return string */
		public function get_email() { return ''; }
		/** @return string */
		public function get_first_name() { return ''; }
		/** @return string */
		public function get_last_name() { return ''; }
		/** @return string */
		public function get_username() { return ''; }
		/** @return int */
		public function get_order_count() { return 0; }
		/** @return string */
		public function get_total_spent() { return '0.00'; }
		/** @return string|null */
		public function get_date_created() { return null; }
		/** @return string */
		public function get_billing_first_name() { return ''; }
		/** @return string */
		public function get_billing_last_name() { return ''; }
		/** @return string */
		public function get_billing_company() { return ''; }
		/** @return string */
		public function get_billing_address_1() { return ''; }
		/** @return string */
		public function get_billing_address_2() { return ''; }
		/** @return string */
		public function get_billing_city() { return ''; }
		/** @return string */
		public function get_billing_state() { return ''; }
		/** @return string */
		public function get_billing_postcode() { return ''; }
		/** @return string */
		public function get_billing_country() { return ''; }
		/** @return string */
		public function get_billing_email() { return ''; }
		/** @return string */
		public function get_billing_phone() { return ''; }
		/** @return string */
		public function get_shipping_first_name() { return ''; }
		/** @return string */
		public function get_shipping_last_name() { return ''; }
		/** @return string */
		public function get_shipping_company() { return ''; }
		/** @return string */
		public function get_shipping_address_1() { return ''; }
		/** @return string */
		public function get_shipping_address_2() { return ''; }
		/** @return string */
		public function get_shipping_city() { return ''; }
		/** @return string */
		public function get_shipping_state() { return ''; }
		/** @return string */
		public function get_shipping_postcode() { return ''; }
		/** @return string */
		public function get_shipping_country() { return ''; }
		/** @param string $v @return void */
		public function set_email( $v ) {}
		/** @param string $v @return void */
		public function set_first_name( $v ) {}
		/** @param string $v @return void */
		public function set_last_name( $v ) {}
		/** @param string $v @return void */
		public function set_username( $v ) {}
		/** @param string $v @return void */
		public function set_billing_first_name( $v ) {}
		/** @param string $v @return void */
		public function set_billing_last_name( $v ) {}
		/** @param string $v @return void */
		public function set_billing_company( $v ) {}
		/** @param string $v @return void */
		public function set_billing_address_1( $v ) {}
		/** @param string $v @return void */
		public function set_billing_address_2( $v ) {}
		/** @param string $v @return void */
		public function set_billing_city( $v ) {}
		/** @param string $v @return void */
		public function set_billing_state( $v ) {}
		/** @param string $v @return void */
		public function set_billing_postcode( $v ) {}
		/** @param string $v @return void */
		public function set_billing_country( $v ) {}
		/** @param string $v @return void */
		public function set_billing_email( $v ) {}
		/** @param string $v @return void */
		public function set_billing_phone( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_first_name( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_last_name( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_company( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_address_1( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_address_2( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_city( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_state( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_postcode( $v ) {}
		/** @param string $v @return void */
		public function set_shipping_country( $v ) {}
		/** @return int */
		public function save() { return 0; }
	}
}
if ( ! class_exists( 'WC_Coupon' ) ) {
	class WC_Coupon {
		/** @param int|string $code_or_id */
		public function __construct( $code_or_id = 0 ) {}
		/** @return int */
		public function get_id() { return 0; }
		/** @return string */
		public function get_code() { return ''; }
		/** @return string */
		public function get_amount() { return '0.00'; }
		/** @return string */
		public function get_discount_type() { return 'fixed_cart'; }
		/** @return string */
		public function get_description() { return ''; }
		/** @return string|null */
		public function get_date_expires() { return null; }
		/** @return int */
		public function get_usage_count() { return 0; }
		/** @return int|null */
		public function get_usage_limit() { return null; }
		/** @return int|null */
		public function get_usage_limit_per_user() { return null; }
		/** @return string */
		public function get_minimum_amount() { return ''; }
		/** @return string */
		public function get_maximum_amount() { return ''; }
		/** @return bool */
		public function get_individual_use() { return false; }
		/** @return bool */
		public function get_exclude_sale_items() { return false; }
		/** @return array<int,int> */
		public function get_product_ids() { return array(); }
		/** @return array<int,int> */
		public function get_excluded_product_ids() { return array(); }
		/** @return array<int,string> */
		public function get_email_restrictions() { return array(); }
		/** @param string $v @return void */
		public function set_code( $v ) {}
		/** @param string $v @return void */
		public function set_amount( $v ) {}
		/** @param string $v @return void */
		public function set_discount_type( $v ) {}
		/** @param string $v @return void */
		public function set_description( $v ) {}
		/** @param string|null $v @return void */
		public function set_date_expires( $v ) {}
		/** @param int|null $v @return void */
		public function set_usage_limit( $v ) {}
		/** @param int|null $v @return void */
		public function set_usage_limit_per_user( $v ) {}
		/** @param string $v @return void */
		public function set_minimum_amount( $v ) {}
		/** @param string $v @return void */
		public function set_maximum_amount( $v ) {}
		/** @param bool $v @return void */
		public function set_individual_use( $v ) {}
		/** @param bool $v @return void */
		public function set_exclude_sale_items( $v ) {}
		/** @param array<int,int> $v @return void */
		public function set_product_ids( $v ) {}
		/** @param array<int,int> $v @return void */
		public function set_excluded_product_ids( $v ) {}
		/** @param array<int,string> $v @return void */
		public function set_email_restrictions( $v ) {}
		/** @return int */
		public function save() { return 0; }
		/** @param bool $force @return bool */
		public function delete( $force = false ) { return false; }
	}
}
if ( ! function_exists( 'wc_get_coupon_id_by_code' ) ) {
	/**
	 * @param string $code
	 * @param int    $exclude
	 * @return int
	 */
	function wc_get_coupon_id_by_code( $code, $exclude = 0 ) {
		return 0;
	}
}
if ( ! function_exists( 'wc_format_coupon_code' ) ) {
	/**
	 * @param string $value
	 * @return string
	 */
	function wc_format_coupon_code( $value ) {
		return $value;
	}
}
if ( ! class_exists( 'WC_Shipping_Zone' ) ) {
	/**
	 * PHPStan stub for WC_Shipping_Zone (W4-WC5). Never loaded in production; test-only.
	 */
	class WC_Shipping_Zone {
		/** @param int $zone_id */
		public function __construct( $zone_id = 0 ) {}
		/** @return int */
		public function get_id() { return 0; }
		/** @return array<string,mixed> */
		public function get_data() { return array(); }
		/** @return string */
		public function get_zone_name() { return ''; }
		/** @return int */
		public function get_zone_order() { return 0; }
		/** @param string $v @return void */
		public function set_zone_name( $v ) {}
		/** @param int $v @return void */
		public function set_zone_order( $v ) {}
		/** @return int */
		public function save() { return 0; }
		/** @param bool $force @return bool */
		public function delete( $force = false ) { return false; }
		/**
		 * @param bool $enabled_only
		 * @return array<int,\WC_Shipping_Method>
		 */
		public function get_shipping_methods( $enabled_only = false ) { return array(); }
		/** @param string $type @return int */
		public function add_shipping_method( $type ) { return 0; }
		/** @param int $instance_id @return bool */
		public function delete_shipping_method( $instance_id ) { return false; }
	}
}
if ( ! class_exists( 'WC_Shipping_Method' ) ) {
	/**
	 * PHPStan stub for WC_Shipping_Method (W4-WC5). Never loaded in production; test-only.
	 */
	class WC_Shipping_Method {
		/** @var int */
		public $instance_id = 0;
		/** @var string */
		public $id = '';
		/** @var string */
		public $method_title = '';
		/** @var string */
		public $title = '';
		/** @var string */
		public $enabled = 'yes';
		/** @var array<string,mixed> */
		public $settings = array();
		/** @var array<string,mixed> */
		public $instance_settings = array();
		/**
		 * @param int $instance_id
		 * @param int $zone_id
		 */
		public function __construct( $instance_id = 0, $zone_id = 0 ) {}
		/** @return int */
		public function get_instance_id() { return 0; }
		/** @return void */
		public function init_instance_settings() {}
		/** @return string */
		public function get_instance_option_key() { return ''; }
	}
}
if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
	/**
	 * PHPStan stub for WC_Shipping_Zones (W4-WC5). Never loaded in production; test-only.
	 */
	class WC_Shipping_Zones {
		/**
		 * @param array<string,mixed> $args
		 * @return array<int,array<string,mixed>>
		 */
		public static function get_zones( $args = array() ) { return array(); }

		/**
		 * Get shipping zone using its ID (208 FIX-3 item 2).
		 *
		 * @param int $zone_id
		 * @return \WC_Shipping_Zone|bool
		 */
		public static function get_zone( $zone_id ) { return false; }
	}
}
if ( ! class_exists( 'WC_Tax' ) ) {
	/**
	 * PHPStan stub for WC_Tax (W4-WC6). Never loaded in production; test-only.
	 */
	class WC_Tax {
		/**
		 * Return all custom tax class slugs (standard is NOT included).
		 *
		 * @return string[]
		 */
		public static function get_tax_classes(): array { return array(); }

		/**
		 * Return all custom tax class slugs, parallel to get_tax_classes() names.
		 *
		 * @return string[]
		 */
		public static function get_tax_class_slugs(): array { return array(); }

		/**
		 * Create a tax class.
		 *
		 * @param string $name Class name.
		 * @param string $slug Optional slug.
		 * @return array<string,string>|\WP_Error
		 */
		public static function create_tax_class( string $name, string $slug = '' ) { return array(); }

		/**
		 * Get an existing tax class by field.
		 *
		 * @param string $field Field name (id, name, or slug).
		 * @param string $item  Field value.
		 * @return array<string,string>|bool
		 */
		public static function get_tax_class_by( string $field, string $item ) { return false; }

		/**
		 * Delete a tax class by field/value.
		 *
		 * @param string $field Field name.
		 * @param string $value Field value.
		 * @return bool|\WP_Error
		 */
		public static function delete_tax_class_by( string $field, string $value ) { return false; }

		/**
		 * Insert a single tax rate row and return its new id.
		 *
		 * @param array<string,mixed> $tax_rate Tax rate row fields.
		 * @return int
		 */
		public static function _insert_tax_rate( array $tax_rate ): int { return 0; }

		/**
		 * Update an existing tax rate row by id.
		 *
		 * @param int                 $tax_rate_id Tax rate id.
		 * @param array<string,mixed> $tax_rate    Tax rate row fields.
		 * @return void
		 */
		public static function _update_tax_rate( int $tax_rate_id, array $tax_rate ): void {}

		/**
		 * Get tax rate by id (208 FIX-3 item 1).
		 *
		 * @param int    $tax_rate_id Tax rate id.
		 * @param string $output_type ARRAY_A or OBJECT.
		 * @return array<string,mixed>|object|null
		 */
		public static function _get_tax_rate( int $tax_rate_id, string $output_type = ARRAY_A ) { return null; }
	}
}
if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
	/**
	 * PHPStan stub for WC_Payment_Gateway (W4-WC7). Never loaded in production; test-only.
	 */
	class WC_Payment_Gateway {
		/** @var string */
		public $id = '';
		/** @var string */
		public $title = '';
		/** @var string */
		public $description = '';
		/** @var string */
		public $enabled = 'yes';
		/** @var int|null */
		public ?int $order = null;
		/** @var array<string,mixed> */
		public $settings = array();
		/**
		 * @param array<string,mixed> $data
		 */
		public function __construct( array $data = array() ) {}
		/**
		 * @param string $key
		 * @param mixed  $value
		 * @return bool
		 */
		public function update_option( $key, $value ) { return false; }
		/**
		 * @param string $key
		 * @param mixed  $empty_value
		 * @return mixed
		 */
		public function get_option( $key, $empty_value = null ) { return $empty_value; }
		/** @return string */
		public function get_option_key() { return ''; }
		/** @return bool */
		public function save() { return false; }
		/** @return string */
		public function get_title() { return $this->title; }
		/** @return string */
		public function get_description() { return $this->description; }
	}
}
if ( ! class_exists( 'WC_Payment_Gateways' ) ) {
	/**
	 * PHPStan stub for WC_Payment_Gateways (W4-WC7). Never loaded in production; test-only.
	 */
	class WC_Payment_Gateways {
		/** @return static */
		public static function instance() { return new static(); }
		/** @return array<string,\WC_Payment_Gateway> */
		public function payment_gateways() { return array(); }
	}
}
if ( ! class_exists( 'AIOSEO\\Plugin\\Common\\Models\\Post' ) ) {
	/**
	 * PHPStan stub for the AIOSEO Post model (Wave 5 Slice B). Never loaded in production; the real
	 * plugin (or the test stub) supplies it at runtime. Mirrors the static getPost() factory, the
	 * save() persister, and the public props the aioseo ability touches.
	 */
	class Aafm_Phpstan_Aioseo_Post_Model {
		/** @var int */
		public $post_id = 0;
		/** @var string */
		public $title = '';
		/** @var string */
		public $description = '';
		/** @var string */
		public $canonical_url = '';
		/** @var string */
		public $og_title = '';
		/** @var string */
		public $og_description = '';
		/** @var string */
		public $og_image_custom_url = '';
		/** @var string */
		public $og_image_type = 'default';
		/** @var string */
		public $twitter_title = '';
		/** @var string */
		public $twitter_description = '';
		/** @var string */
		public $twitter_image_custom_url = '';
		/** @var string */
		public $twitter_image_type = 'default';
		/** @var bool */
		public $twitter_use_og = true;
		/** @var bool */
		public $robots_noindex = false;
		/** @var bool */
		public $robots_nofollow = false;
		/** @var bool */
		public $robots_default = true;
		/**
		 * @param int $post_id
		 * @return self
		 */
		public static function getPost( $post_id ) {
			return new self();
		}
		/** @return bool */
		public function save() {
			return true;
		}
	}
	class_alias( 'Aafm_Phpstan_Aioseo_Post_Model', 'AIOSEO\\Plugin\\Common\\Models\\Post' );
}

if ( ! class_exists( 'Tribe__Events__Main' ) ) {
	/**
	 * Minimal The Events Calendar main-class signature for static analysis only.
	 */
	class Tribe__Events__Main {
		const POSTTYPE = 'tribe_events';
		const VERSION  = '6.17.3.1';
	}
}

if ( ! class_exists( 'Tribe__Events__Venue' ) ) {
	class Tribe__Events__Venue {
		const POSTTYPE = 'tribe_venue';
	}
}

if ( ! class_exists( 'Tribe__Events__Organizer' ) ) {
	class Tribe__Events__Organizer {
		const POSTTYPE = 'tribe_organizer';
	}
}

if ( ! class_exists( 'Tribe__Tickets__Main' ) ) {
	class Tribe__Tickets__Main {
		const VERSION = '5.29.3.1';
	}
}

if ( ! class_exists( 'Aafm_Phpstan_Tec_Repository' ) ) {
	/**
	 * Minimal fluent repository signature (Tribe__Repository__Interface) for static analysis
	 * only - covers exactly the chain this plugin's TEC ability files call.
	 */
	class Aafm_Phpstan_Tec_Repository {
		/** @return self */
		public function page( int $page ) {
			return $this;
		}
		/** @return self */
		public function per_page( int $per_page ) {
			return $this;
		}
		/** @return self */
		public function search( string $term ) {
			return $this;
		}
		/**
		 * @param mixed $value
		 * @return self
		 */
		public function where( string $key, $value = null ) {
			return $this;
		}
		/**
		 * @param array<string,mixed> $args
		 * @return self
		 */
		public function set_args( array $args ) {
			return $this;
		}
		/** @return int[] */
		public function get_ids() {
			return array();
		}
		public function found(): int {
			return 0;
		}
		/** @return \WP_Post|false */
		public function create() {
			return false;
		}
		/**
		 * @param bool $return_promise
		 * @return array<int|string,mixed>
		 */
		public function save( $return_promise = false ) {
			return array();
		}
		/** @return int[] */
		public function delete() {
			return array();
		}
	}
}

if ( ! function_exists( 'tribe_events' ) ) {
	function tribe_events( string $repository = 'default' ): Aafm_Phpstan_Tec_Repository {
		return new Aafm_Phpstan_Tec_Repository();
	}
}

if ( ! function_exists( 'tribe_venues' ) ) {
	function tribe_venues( string $repository = 'default' ): Aafm_Phpstan_Tec_Repository {
		return new Aafm_Phpstan_Tec_Repository();
	}
}

if ( ! function_exists( 'tribe_organizers' ) ) {
	function tribe_organizers( string $repository = 'default' ): Aafm_Phpstan_Tec_Repository {
		return new Aafm_Phpstan_Tec_Repository();
	}
}

if ( ! function_exists( 'tribe_tickets' ) ) {
	/** @return mixed */
	function tribe_tickets( string $repository = 'default' ) {
		return null;
	}
}

if ( ! function_exists( 'tribe_get_start_date' ) ) {
	/**
	 * @param int|null    $event_id
	 * @param bool        $create_date
	 * @param string      $format
	 * @return string
	 */
	function tribe_get_start_date( $event_id = null, $create_date = true, $format = '' ) {
		return '';
	}
}

if ( ! function_exists( 'tribe_get_end_date' ) ) {
	/**
	 * @param int|null    $event_id
	 * @param bool        $create_date
	 * @param string      $format
	 * @return string
	 */
	function tribe_get_end_date( $event_id = null, $create_date = true, $format = '' ) {
		return '';
	}
}

if ( ! function_exists( 'tribe_beginning_of_day' ) ) {
	/** @param string|null $date */
	function tribe_beginning_of_day( $date = null ): string {
		return '';
	}

	/** @param string|null $date */
	function tribe_end_of_day( $date = null ): string {
		return '';
	}
}

if ( ! function_exists( 'tribe_event_is_all_day' ) ) {
	/** @param int|null $event_id */
	function tribe_event_is_all_day( $event_id = null ): bool {
		return false;
	}
}

if ( ! function_exists( 'tribe_get_venue_id' ) ) {
	/** @param int|null $event_id */
	function tribe_get_venue_id( $event_id = null ): int {
		return 0;
	}
}

if ( ! function_exists( 'tribe_get_organizer_ids' ) ) {
	/**
	 * @param int|null $event_id
	 * @return int[]
	 */
	function tribe_get_organizer_ids( $event_id = null ) {
		return array();
	}
}

if ( ! class_exists( 'Tribe__Tickets__Ticket_Object' ) ) {
	/**
	 * Minimal Event Tickets ticket-object signature for static analysis only.
	 */
	class Tribe__Tickets__Ticket_Object {
		/** @var int */
		public $ID = 0;
		/** @var string */
		public $name = '';
		/** @var string */
		public $description = '';
		/** @var float */
		public $price = 0.0;
		/** @var int */
		public $capacity = 0;
		/** @var bool */
		public $on_sale = false;
		/** @return \WP_Post|null */
		public function get_event() {
			return null;
		}
	}
}

if ( ! class_exists( 'Tribe__Tickets__Tickets' ) ) {
	/**
	 * Minimal Event Tickets aggregation-class signature for static analysis only.
	 */
	class Tribe__Tickets__Tickets {
		/**
		 * @param int $post_id
		 * @param string|null $context
		 * @return Tribe__Tickets__Ticket_Object[]
		 */
		public static function get_all_event_tickets( $post_id, $context = null ) {
			return array();
		}
		/**
		 * @param int $ticket_id
		 * @return Tribe__Tickets__Ticket_Object|null
		 */
		public static function load_ticket_object( $ticket_id ) {
			return null;
		}
		/**
		 * @param int $post_id
		 * @param array<string,mixed> $args
		 * @return array<int,array<string,mixed>>
		 */
		public static function get_event_attendees( $post_id, $args = array() ) {
			return array();
		}
	}
}

if ( ! function_exists( 'geodir_get_post_info' ) ) {
	/**
	 * Minimal GeoDirectory signature for static analysis only. Real GeoDirectory (or the test
	 * stub, tests/stubs/GeodirStubStore.php) supplies the real function at runtime.
	 *
	 * @param int|string $post_id Listing post id.
	 * @param bool       $cached  Whether to read the cached copy.
	 * @return object|false
	 */
	function geodir_get_post_info( $post_id = '', $cached = true ) {
		return false;
	}
}

if ( ! function_exists( 'geodir_save_post_meta' ) ) {
	/**
	 * Minimal GeoDirectory signature for static analysis only.
	 *
	 * @param int    $post_id    Listing post id.
	 * @param string $postmeta   Column name.
	 * @param mixed  $meta_value Value to store.
	 * @return bool
	 */
	function geodir_save_post_meta( $post_id, $postmeta = '', $meta_value = '' ) {
		return true;
	}
}

if ( ! class_exists( 'UpdraftPlus' ) ) {
	/**
	 * Minimal UpdraftPlus signature for static analysis only. Real UpdraftPlus (or the test stub,
	 * tests/stubs/UpdraftStubStore.php) supplies the real class at runtime.
	 */
	class UpdraftPlus {
	}
}

if ( ! class_exists( 'UpdraftPlus_Backup_History' ) ) {
	/**
	 * Minimal UpdraftPlus signature for static analysis only.
	 */
	class UpdraftPlus_Backup_History {
		/**
		 * The backup history, timestamp => entry, newest first.
		 *
		 * @param int|false $timestamp One set, or false for all.
		 * @return array<int|string,mixed>
		 */
		public static function get_history( $timestamp = false ) {
			unset( $timestamp );
			return array();
		}
	}
}

if ( ! class_exists( 'WP_CLI' ) ) {
	/**
	 * Minimal WP-CLI signature for static analysis only. Real WP_CLI is provided by the
	 * WP-CLI runtime, and the command is only registered behind defined( 'WP_CLI' ).
	 */
	class WP_CLI {
		/**
		 * @param string   $name     Command name.
		 * @param callable $callable Command callback.
		 * @param array<string,mixed> $args Registration args.
		 * @return void
		 */
		public static function add_command( $name, $callable, $args = array() ) {}
		/**
		 * @param string $message Line to print.
		 * @return void
		 */
		public static function line( $message = '' ) {}
	}
}
if ( ! class_exists( 'WPSEO_Meta' ) ) {
	/**
	 * Minimal Yoast SEO WPSEO_Meta signature for static analysis only.
	 */
	class WPSEO_Meta {
		/**
		 * @var array<string,string>
		 */
		public static $defaults = array();

		/**
		 * @param mixed  $check      Short-circuit value.
		 * @param int    $object_id  Post id.
		 * @param string $meta_key   Meta key.
		 * @param mixed  $meta_value Meta value.
		 * @param mixed  $prev_value Previous value.
		 * @return mixed
		 */
		public static function remove_meta_if_default( $check, $object_id, $meta_key, $meta_value, $prev_value = '' ) {
			return $check;
		}
	}
}
if ( ! function_exists( 'update_field' ) ) {
	/**
	 * Minimal ACF update_field() signature for static analysis only.
	 *
	 * @param string $selector Field name or key.
	 * @param mixed  $value    Value to save.
	 * @param mixed  $post_id  ACF object selector.
	 * @return int|bool
	 */
	function update_field( $selector, $value, $post_id = false ) {
		return false;
	}
}
if ( ! function_exists( 'get_supercache_dir' ) ) {
	/**
	 * Minimal WP Super Cache signature for static analysis only. The real plugin, or the test stub in
	 * tests/stubs/SiteopsCacheStubStore.php, supplies the real function at runtime.
	 *
	 * @param int $blog_id Blog id. Always 0 on a single site.
	 * @return string
	 */
	function get_supercache_dir( $blog_id = 0 ) {
		return '';
	}
}

if ( ! function_exists( 'wpsc_normalize_uri_case' ) ) {
	/**
	 * Minimal WP Super Cache signature for static analysis only. The real plugin, or the test stub in
	 * tests/stubs/SiteopsCacheStubStore.php, supplies the real function at runtime.
	 *
	 * @param string $uri URI.
	 * @return string
	 */
	function wpsc_normalize_uri_case( $uri ) {
		return $uri;
	}
}

if ( ! function_exists( 'wpsc_delete_url_cache' ) ) {
	/**
	 * Minimal WP Super Cache signature for static analysis only. The real plugin, or the test stub in
	 * tests/stubs/SiteopsCacheStubStore.php, supplies the real function at runtime.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	function wpsc_delete_url_cache( $url ) {
		return true;
	}
}

if ( ! function_exists( 'wpsc_delete_post_cache' ) ) {
	/**
	 * Minimal WP Super Cache signature for static analysis only. The real plugin, or the test stub in
	 * tests/stubs/SiteopsCacheStubStore.php, supplies the real function at runtime.
	 *
	 * @param int $id Post id.
	 * @return bool
	 */
	function wpsc_delete_post_cache( $id ) {
		return true;
	}
}

if ( ! function_exists( 'wp_cache_clear_cache' ) ) {
	/**
	 * Minimal WP Super Cache signature for static analysis only. The real plugin, or the test stub in
	 * tests/stubs/SiteopsCacheStubStore.php, supplies the real function at runtime.
	 *
	 * @param int $blog_id Blog id. Always 0 on a single site.
	 * @return void
	 */
	function wp_cache_clear_cache( $blog_id = 0 ) {
	}
}
if ( ! function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
	/**
	 * Minimal WP Fastest Cache signature for static analysis only. The real plugin, or the test stub in
	 * tests/stubs/SiteopsCacheStubStore.php, supplies the real function at runtime.
	 *
	 * @param int|false $post_id Post id.
	 * @return mixed
	 */
	function wpfc_clear_post_cache_by_id( $post_id = false ) {
		return null;
	}
}

if ( ! function_exists( 'wpfc_clear_cache_by_url' ) ) {
	/**
	 * Minimal WP Fastest Cache signature for static analysis only. The real plugin, or the test stub in
	 * tests/stubs/SiteopsCacheStubStore.php, supplies the real function at runtime.
	 *
	 * @param string|false $url URL.
	 * @return mixed
	 */
	function wpfc_clear_cache_by_url( $url = false ) {
		return null;
	}
}

if ( ! function_exists( 'wpfc_clear_all_cache' ) ) {
	/**
	 * Minimal WP Fastest Cache signature for static analysis only. The real plugin, or the test stub in
	 * tests/stubs/SiteopsCacheStubStore.php, supplies the real function at runtime.
	 *
	 * @param bool $minified Also clear minified files.
	 * @return mixed
	 */
	function wpfc_clear_all_cache( $minified = false ) {
		return null;
	}
}
if ( ! function_exists( 'w3tc_config' ) ) {
	/**
	 * Minimal W3 Total Cache signature for static analysis only. The real plugin, or the test stub in
	 * tests/stubs/SiteopsCacheStubStore.php, supplies the real function at runtime.
	 *
	 * @return mixed
	 */
	function w3tc_config() {
		return null;
	}
}

if ( ! function_exists( 'w3tc_flush_post' ) ) {
	/**
	 * Minimal W3 Total Cache signature for static analysis only. The real plugin, or the test stub in
	 * tests/stubs/SiteopsCacheStubStore.php, supplies the real function at runtime.
	 *
	 * @param int   $post_id Post id.
	 * @param bool  $force   Flush although the post type is excluded.
	 * @param mixed $extras  Extras.
	 * @return void
	 */
	function w3tc_flush_post( $post_id, $force = false, $extras = null ) {
	}
}

if ( ! function_exists( 'w3tc_flush_url' ) ) {
	/**
	 * Minimal W3 Total Cache signature for static analysis only. The real plugin, or the test stub in
	 * tests/stubs/SiteopsCacheStubStore.php, supplies the real function at runtime.
	 *
	 * @param string $w3tc_url URL.
	 * @param mixed  $extras   Extras.
	 * @return void
	 */
	function w3tc_flush_url( $w3tc_url, $extras = null ) {
	}
}

if ( ! function_exists( 'w3tc_flush_posts' ) ) {
	/**
	 * Minimal W3 Total Cache signature for static analysis only. The real plugin, or the test stub in
	 * tests/stubs/SiteopsCacheStubStore.php, supplies the real function at runtime.
	 *
	 * @param mixed $extras Extras.
	 * @return void
	 */
	function w3tc_flush_posts( $extras = null ) {
	}
}
if ( ! function_exists( 'WP_Optimize' ) ) {
	/**
	 * Minimal WP-Optimize signature for static analysis only. The real plugin, or the test stub in
	 * tests/stubs/SiteopsCacheStubStore.php, supplies the real function at runtime.
	 *
	 * @return mixed
	 */
	function WP_Optimize() {
		return null;
	}
}
if ( ! function_exists( 'breeze_get_cache_base_path' ) ) {
	/**
	 * Minimal Breeze signature for static analysis only. The real plugin, or the test stub in
	 * tests/stubs/SiteopsCacheStubStore.php, supplies the real function at runtime.
	 *
	 * @param bool $is_network        Network path.
	 * @param int  $blog_id_requested Blog id.
	 * @return string
	 */
	function breeze_get_cache_base_path( $is_network = false, $blog_id_requested = 0 ) {
		return '';
	}
}

if ( ! function_exists( 'breeze_purge_local_cache_for_urls' ) ) {
	/**
	 * Minimal Breeze signature for static analysis only. The real plugin, or the test stub in
	 * tests/stubs/SiteopsCacheStubStore.php, supplies the real function at runtime.
	 *
	 * @param array<int,string> $urls            URLs.
	 * @param string            $cache_base_path Cache base path.
	 * @return mixed
	 */
	function breeze_purge_local_cache_for_urls( array $urls, string $cache_base_path ) {
		return null;
	}
}
if ( ! function_exists( 'sg_cachepress_purge_cache' ) ) {
	/**
	 * Minimal SiteGround Speed Optimizer signature for static analysis only. The real plugin, or the test stub in
	 * tests/stubs/SiteopsCacheStubStore.php, supplies the real function at runtime.
	 *
	 * @param string|false $url URL.
	 * @return mixed
	 */
	function sg_cachepress_purge_cache( $url = false ) {
		return null;
	}
}
if ( ! defined( 'REDIRECTION_DB_VERSION' ) ) {
	define( 'REDIRECTION_DB_VERSION', '4.2' );
}

if ( ! class_exists( 'EPS_Redirects' ) ) {
	/**
	 * Minimal 301 Redirects (EPS) signature for static analysis only.
	 */
	class EPS_Redirects {
		/**
		 * @param bool $active_only Only rows that are on.
		 * @return mixed
		 */
		public static function get_redirects( $active_only = false ) {
			return array();
		}
	}
}

if ( ! class_exists( 'Red_Options' ) ) {
	/**
	 * Minimal Redirection signatures for static analysis only.
	 */
	class Red_Options {
		/** @return mixed */
		public static function get() {
			return array();
		}
		/** @return void */
		public static function reset() {}
	}
	class Red_Item {
		/** @var mixed */
		public $source_flags = null;
		/** @var mixed */
		public $match = null;
		/**
		 * @param array<string,mixed> $params Filter parameters.
		 * @return mixed
		 */
		public static function get_filtered( array $params ) {
			return array();
		}
		/**
		 * @param string $url URL to match.
		 * @return array<int,mixed>
		 */
		public static function get_for_url( $url ) {
			return array();
		}
		/** @return string */
		public function get_url() {
			return '';
		}
		/** @return int */
		public function get_id() {
			return 0;
		}
		/** @return int */
		public function get_action_code() {
			return 0;
		}
	}
	class Red_Url_Request {
		/** @param string $url URL. */
		public function __construct( $url ) {}
		/** @return string */
		public function get_original_url() {
			return '';
		}
		/** @return string */
		public function get_decoded_url() {
			return '';
		}
		/** @return bool */
		public function is_protected_url() {
			return false;
		}
	}
	class Red_Url {
		/** @param string $url URL. */
		public function __construct( $url = '' ) {}
		/**
		 * @param string $requested_url Requested URL.
		 * @param mixed  $flags         Source flags.
		 * @return bool
		 */
		public function is_match( $requested_url, $flags ) {
			return false;
		}
	}
	class Red_404_Log {
		/**
		 * @param string              $group  Group column.
		 * @param array<string,mixed> $params Query parameters.
		 * @return mixed
		 */
		public static function get_grouped( $group, array $params ) {
			return array();
		}
	}
}

if ( ! function_exists( 'red_is_disabled' ) ) {
	/**
	 * Minimal Redirection signature for static analysis only.
	 *
	 * @return bool
	 */
	function red_is_disabled() {
		return false;
	}
}

if ( ! function_exists( 'srm_get_redirect_data' ) ) {
	/**
	 * Minimal Safe Redirect Manager signatures for static analysis only.
	 *
	 * @param int               $redirect_id     Redirect post id.
	 * @param array<int,string> $optional_fields Extra fields.
	 * @return mixed
	 */
	function srm_get_redirect_data( $redirect_id, $optional_fields = array() ) {
		return array();
	}
	/** @return mixed */
	function srm_get_max_redirects() {
		return 1000;
	}
	/** @return mixed */
	function srm_get_valid_status_codes() {
		return array();
	}
}

if ( ! class_exists( 'RankMath\\Helper' ) ) {
	/**
	 * Minimal Rank Math signatures for static analysis only.
	 */
	class Aafm_Phpstan_Rank_Math_Helper {
		/**
		 * @param string $id Module id.
		 * @return mixed
		 */
		public static function is_module_active( $id ) {
			return false;
		}
		/**
		 * @param string $field_id      Setting id, group.field.
		 * @param mixed  $default_value Default.
		 * @return mixed
		 */
		public static function get_settings( $field_id = '', $default_value = false ) {
			return $default_value;
		}
		/**
		 * @return bool
		 */
		public static function is_invalid_registration() {
			return false;
		}
	}
	class Aafm_Phpstan_Rank_Math_Redirections_Db {
		/**
		 * @param array<string,mixed> $args Filters.
		 * @return mixed
		 */
		public static function get_redirections( $args = array() ) {
			return array();
		}
		/**
		 * @param string $uri URI to match.
		 * @param bool   $all Get all.
		 * @return mixed
		 */
		public static function match_redirections( $uri, $all = false ) {
			return false;
		}
	}
	class Aafm_Phpstan_Rank_Math_Redirection {
		/**
		 * @param string $url URL to strip from.
		 * @return string
		 */
		public static function strip_subdirectory( $url ) {
			return $url;
		}
	}
	class_alias( 'Aafm_Phpstan_Rank_Math_Helper', 'RankMath\\Helper' );
	class_alias( 'Aafm_Phpstan_Rank_Math_Redirections_Db', 'RankMath\\Redirections\\DB' );
	class_alias( 'Aafm_Phpstan_Rank_Math_Redirection', 'RankMath\\Redirections\\Redirection' );
}

if ( ! class_exists( 'SlimSEO\\Redirection\\Database\\Redirects' ) ) {
	/**
	 * Minimal Slim SEO redirection signatures for static analysis only.
	 */
	class Aafm_Phpstan_Slim_Seo_Redirects {
		/** @return mixed */
		public function list() {
			return array();
		}
	}
	class Aafm_Phpstan_Slim_Seo_Redirection_Helper {
		/**
		 * @param string $url     URL.
		 * @param bool   $unslash Unslash first.
		 * @return string
		 */
		public static function normalize_url( string $url, $unslash = true ) {
			return $url;
		}
	}
	class Aafm_Phpstan_Slim_Seo_Redirection_Settings {
		/**
		 * @param string $name Setting name.
		 * @return mixed
		 */
		public static function get( string $name ) {
			return false;
		}
	}
	class_alias( 'Aafm_Phpstan_Slim_Seo_Redirects', 'SlimSEO\\Redirection\\Database\\Redirects' );
	class_alias( 'Aafm_Phpstan_Slim_Seo_Redirection_Helper', 'SlimSEO\\Redirection\\Helper' );
	class_alias( 'Aafm_Phpstan_Slim_Seo_Redirection_Settings', 'SlimSEO\\Redirection\\Settings' );
}
// phpcs:enable
