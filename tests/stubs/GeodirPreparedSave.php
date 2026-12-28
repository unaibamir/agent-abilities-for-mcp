<?php
/**
 * Marks GeoDirectory 2.8.202 or later: that release added this function together with the prepared
 * query in geodir_save_post_meta(). The stub in GeodirStubStore.php follows it.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

/**
 * Copy of the behaviour in geodirectory/includes/post-functions.php.
 *
 * @param mixed $value The value.
 * @return string
 */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- the vendor's real function name.
function geodir_save_post_meta_scalar( $value ) {
	return is_scalar( $value ) ? (string) $value : '';
}
