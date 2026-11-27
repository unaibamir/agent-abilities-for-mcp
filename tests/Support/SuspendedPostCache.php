<?php
/**
 * Keeps post loads out of the object cache while cache additions are suspended.
 *
 * Several failure-path tests suspend cache additions so that every post load reaches the database,
 * where a query filter can fault it. Up to WordPress 7.1 that held, because WP_Post::get_instance()
 * stored a loaded post with wp_cache_add(), which wp_suspend_cache_addition() stops. WordPress 7.2
 * stores it with wp_cache_set(), which suspension does not stop, so the second load became a cache
 * hit and the fault never fired. While wrapped, a 'posts' set made under suspension is skipped, the
 * way the add was on 7.1. Every other call goes to the real cache unchanged, so on 7.1 this changes
 * nothing.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Support;

final class SuspendedPostCache {

	/**
	 * The real object cache.
	 *
	 * @var object
	 */
	private $inner;

	/**
	 * Wrap the global object cache. Pair every call with unwrap() in a finally.
	 */
	public static function wrap(): void {
		global $wp_object_cache;
		if ( ! $wp_object_cache instanceof self ) {
			$wp_object_cache = new self( $wp_object_cache ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test-only cache wrapper, restored by unwrap().
		}
	}

	/**
	 * Put the real object cache back.
	 */
	public static function unwrap(): void {
		global $wp_object_cache;
		if ( $wp_object_cache instanceof self ) {
			$wp_object_cache = $wp_object_cache->inner; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the cache wrap() replaced.
		}
	}

	/**
	 * Hold the real cache.
	 *
	 * @param object $inner The real object cache.
	 */
	private function __construct( $inner ) {
		$this->inner = $inner;
	}

	/**
	 * Skip a post set made while cache additions are suspended; pass anything else through.
	 *
	 * @param int|string $key    Cache key.
	 * @param mixed      $data   Value.
	 * @param string     $group  Cache group.
	 * @param int        $expire Expiry in seconds.
	 * @return bool
	 */
	public function set( $key, $data, $group = 'default', $expire = 0 ) {
		if ( 'posts' === $group && wp_suspend_cache_addition() ) {
			return true;
		}
		return $this->inner->set( $key, $data, $group, $expire );
	}

	/**
	 * Pass any other cache call through.
	 *
	 * @param string       $name Method name.
	 * @param array<mixed> $args Arguments.
	 * @return mixed
	 */
	public function __call( $name, $args ) {
		return $this->inner->$name( ...$args );
	}

	/**
	 * Pass a property read through.
	 *
	 * @param string $name Property name.
	 * @return mixed
	 */
	public function __get( $name ) {
		return $this->inner->$name;
	}
}
