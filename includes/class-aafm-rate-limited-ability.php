<?php
/**
 * The ability subclass whose execute() releases the per-call rate memo however a call resolves.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_Ability' ) ) {
	return; // Abilities API absent (WP below the 6.9 floor): nothing registers, so nothing needs the subclass.
}

/**
 * A WP_Ability that always releases its per-call rate-limit memo and any dangling audit-log
 * correlation when execute() resolves, however it resolves.
 *
 * The decorated permission callback (aafm_register_ability_with_log()) consumes a rate token on its
 * first fire and memoizes the allow so core's re-check inside execute() does not consume a second
 * token. The memo used to be released only inside the decorated EXECUTE callback - but core's
 * execute() refuses a schema-invalid input (and, on 7.0+, an output-schema violation or a callback
 * throw) BEFORE or INSTEAD OF that callback, leaving the allow memoized. The next tools/call for the
 * same ability in the same request then reused the stale allow and skipped its consume - a real
 * rate-limit bypass inside one JSON-RPC batch.
 *
 * The second responsibility: on WP 7.1+, wp_ability_invoked
 * (includes/register.php, aafm_log_ability_invocation()) pushes a pending audit row onto a per-name
 * correlation stack the instant execute() begins, before core does any work. An intentional
 * wp_pre_execute_ability short-circuit, a normalize_input() failure, or a validate_input() failure
 * all return from execute() without ever reaching a denial write or the decorated execute_callback,
 * so that entry would otherwise sit on the stack until a LATER, unrelated call for the same ability
 * name - denied at a preliminary permission check that never goes through execute() at all - popped
 * and resolved it instead of writing its own row, misattributing the second call's outcome onto the
 * first and leaving the second with no row of its own.
 *
 * An earlier version discarded whatever frame was
 * on top of the per-name stack, with no way to tell whose frame that was. That is exactly wrong
 * when the SAME ability is invoked recursively - a wp_pre_execute_ability filter that itself calls
 * the same ability, which the Abilities API does not forbid. The nested call's own cleanup would
 * discard the OUTER call's still-open frame: the outer row was left stuck at 'started' forever
 * while the outer callback, finding nothing pending, opened and resolved a duplicate row.
 * aafm_begin_invocation() now hands this specific execute() call a unique token before
 * parent::execute() runs, and the finally passes that SAME token, plus whatever parent::execute()
 * returned, to aafm_resolve_dangling_invocation_if_mine(), which touches the top frame only when
 * it is still the one this token opened - never a nested or outer invocation's frame. See that
 * function's own docblock in includes/register.php for the full mechanism, for why the other
 * consumers of this stack (the decorated permission and execute callbacks) do not need the same
 * check, and for which dangling frames it is now safe to resolve rather than merely discard.
 *
 * Releasing both in a finally around parent::execute() closes every in-execute path at once, for
 * both concerns: input refusal, the permission re-check, the callback itself, output refusal, and a
 * rethrown crash. The one dead-call path outside execute() - a consumer WP_Error on
 * mcp_adapter_pre_tool_call - is covered by aafm_release_rate_memo_on_aborted_tool_call() instead;
 * that path never reaches wp_ability_invoked either, so it never has a pending row to discard.
 *
 * WP 6.9 floor gap (found in the 1.7.1 CI review, 2026-08-27): wp_ability_invoked and
 * wp_pre_execute_ability are both `@since 7.1.0` in core - absent entirely below that floor, not
 * merely quieter. Without a fallback, a call core itself rejects before EITHER decorated callback
 * ever runs - malformed input failing core's own validate_input() - left ZERO audit trace at all on
 * 6.9, where 7.1+ at least leaves the stuck 'started' row wp_ability_invoked opens. This class
 * already runs unconditionally, on every WP version this plugin supports, before parent::execute()
 * does any work - exactly the choke point wp_ability_invoked exists to approximate for cores that
 * have it. So execute() below opens that same row directly, via the function
 * aafm_log_ability_invocation() itself calls, whenever the running core lacks the 7.1 surface.
 * class_exists( 'WP_Filter_Sentinel' ) is the capability probe: that class is core's own default
 * sentinel for the wp_pre_execute_ability filter, introduced in the exact same 7.1.0 release as
 * both hooks, so it is a reliable stand-in for "does this core fire wp_ability_invoked" - reliable
 * across a future core bump the way a hardcoded version-number comparison would not be. On any core
 * that has it (this plugin's 7.1 ceiling and beyond), the branch below is a no-op and
 * wp_ability_invoked keeps doing this exact job exactly as before - zero behavior change there.
 *
 * It also keeps the executing-ability stack (includes/review-origin.php) so a post an ability creates can be stamped.
 *
 * Stuck-row gap closed (found in the 1.7.1 CI review, 2026-08-28): a call core itself refuses at
 * WP_Ability::validate_input() - malformed input failing the ability's own JSON Schema - never
 * reaches either decorated callback, on EITHER version this plugin supports, and used to leave its
 * 'started' row stuck there forever: a real, deterministic, core-owned outcome recorded as though
 * the call were still in flight. This class already runs unconditionally, on every WP version this
 * plugin supports, immediately around parent::execute() - exactly the choke point needed to see
 * what parent::execute() returned and resolve that one class of dangling row. See
 * aafm_resolve_dangling_invocation_if_mine() and aafm_core_input_rejection_code() in
 * includes/register.php for the mechanism and for the other dangling-row cases (a
 * wp_pre_execute_ability short-circuit, a rethrown permission crash) that deliberately keep their
 * row stuck, unchanged.
 */
class AAFM_Rate_Limited_Ability extends WP_Ability {

	/**
	 * Execute the ability, releasing the per-call rate memo and resolving or releasing any dangling
	 * audit-log correlation however the call resolves.
	 *
	 * @param mixed $input Optional. The input data for the ability. Default `null`.
	 * @return mixed|WP_Error The result of the ability execution, or WP_Error on failure.
	 */
	public function execute( $input = null ) {
		$invocation_token = aafm_begin_invocation( $this->get_name() );
		if ( ! class_exists( 'WP_Filter_Sentinel' ) ) {
			// Pre-7.1 core: wp_ability_invoked will never fire for this call, so open the same
			// pending row here ourselves, before parent::execute() does any work. See the class
			// docblock above for why this check gates cleanly on every core this plugin supports.
			aafm_open_pending_invocation_row( $this->get_name(), $input );
		}
		// Captured so the finally below can decide, from what parent::execute() actually
		// returned, whether a still-dangling row names a real core refusal or must stay exactly
		// where the call left it. Stays null if parent::execute() never returns at all (an
		// uncaught Throwable from an unwrapped core filter) - aafm_core_input_rejection_code()
		// treats null as "nothing to recognise", so that path is unaffected by this change.
		$result = null;
		aafm_executing_ability_push( $this->get_name() );
		try {
			$result = parent::execute( $input );
			return $result;
		} finally {
			aafm_executing_ability_pop();
			if ( null === aafm_executing_ability() ) {
				aafm_refresh_after_meta_writes();
			}
			aafm_rate_limit_call_reset( $this->get_name() );
			aafm_resolve_dangling_invocation_if_mine( $this->get_name(), $invocation_token, $result );
		}
	}

	/**
	 * Normalize input, and govern a refusal from the adapter's pre-permission check.
	 *
	 * See govern_adapter_input_refusal(). On WordPress 7.1+ a wp_ability_normalize_input filter can
	 * return a WP_Error, which the adapter's checker returns before validation or permissions.
	 *
	 * @param mixed $input Optional. The raw input. Default `null`.
	 * @return mixed The normalized input, or a WP_Error.
	 */
	public function normalize_input( $input = null ) {
		$normalized = parent::normalize_input( $input );
		return is_wp_error( $normalized ) ? $this->govern_adapter_input_refusal( $normalized, $input, 'normalize_input' ) : $normalized;
	}

	/**
	 * Validate input, and govern a refusal from the adapter's pre-permission check.
	 *
	 * See govern_adapter_input_refusal().
	 *
	 * @param mixed $input Optional. The input data to validate. Default `null`.
	 * @return true|\WP_Error
	 */
	public function validate_input( $input = null ) {
		$validity = parent::validate_input( $input );
		return is_wp_error( $validity ) ? $this->govern_adapter_input_refusal( $validity, $input, 'validate_input' ) : $validity;
	}

	/**
	 * Sanitize input (WordPress 7.2 and later), and govern a refusal from the adapter's pre-permission check.
	 *
	 * 7.2's prepare_input() sanitizes after validating, and sanitizing can refuse input validation
	 * passed: ["1","01"] holds two distinct items for uniqueItems and the same integer once cast. See
	 * govern_adapter_input_refusal(). Below 7.2 core has no sanitize stage and never calls this.
	 *
	 * @param mixed $input Validated input.
	 * @return mixed|\WP_Error The sanitized input, or a WP_Error.
	 */
	protected function sanitize_input( $input ) {
		if ( ! method_exists( WP_Ability::class, 'sanitize_input' ) ) {
			return $input;
		}
		// @phpstan-ignore-next-line staticMethod.notFound (WordPress 7.2 core; the stubs predate it, and method_exists() guards it above)
		$sanitized = parent::sanitize_input( $input );
		return is_wp_error( $sanitized ) ? $this->govern_adapter_input_refusal( $sanitized, $input, 'sanitize_input' ) : $sanitized;
	}

	/**
	 * Answer an input refusal the MCP adapter hit before consulting our permission callback.
	 *
	 * MCP Adapter 0.7.2 prepares input inside McpTool::check_permission() (via
	 * AbilityPermissionChecker::check()) and stops on a WP_Error before it asks the permission
	 * callback. Left alone, such a call never reached the decorated permission callback or execute():
	 * no activity row, no rate token, and a caller the callback would refuse learned the input reason
	 * instead of being denied. So for that one call path this runs the decorated permission callback
	 * first, as the adapter did up to 0.7.1. Its refusal is returned as it is (the callback already
	 * audited it and released its rate memo). A caller it allows gets the input error and an 'error'
	 * row naming the stage and code, and its rate memo is released.
	 *
	 * Every other caller gets the plain answer with no side effects: core's execute(), which audits
	 * its own refusals, and code that only checks a value. The signal is the call path itself, read
	 * from the stack only after a refusal, because the adapter fires no hook before this check and a
	 * request-wide flag would also catch a probe or a nested call made in the same request.
	 *
	 * @param \WP_Error $refusal The normalize, validate or sanitize error.
	 * @param mixed     $input   The input the adapter passed in.
	 * @param string    $stage   normalize_input, validate_input or sanitize_input, for the row's detail.
	 * @return \WP_Error
	 */
	private function govern_adapter_input_refusal( WP_Error $refusal, $input, string $stage ): WP_Error {
		if ( ! self::called_by_adapter_permission_check() ) {
			return $refusal;
		}

		$name       = $this->get_name();
		$permission = $this->check_permissions( $input );
		if ( true !== $permission ) {
			// Never false: the adapter only stops on a WP_Error and would run the permission callback again.
			return is_wp_error( $permission ) ? $permission : new WP_Error( 'ability_invalid_permissions', __( 'Permission denied', 'agent-abilities-for-mcp' ) );
		}

		aafm_begin_invocation( $name );
		aafm_open_pending_invocation_row( $name, $input );
		$row_id = aafm_resolve_current_invocation_row( $name );
		aafm_rate_limit_call_reset( $name );
		if ( null !== $row_id && $row_id > 0 ) {
			// The code only, through the identifier allowlist: a filter's message may carry argument values.
			$code   = aafm_activity_detail_field( 'key', $refusal->get_error_code() );
			$detail = null !== $code ? "rejected by WP_Ability::{$stage}(): {$code}" : "rejected by WP_Ability::{$stage}()";
			if ( aafm_update_activity_status( $row_id, 'error', null, $detail ) ) {
				aafm_announce_ability_resolved( $row_id, 'error', null, $detail );
			}
		}

		return $refusal;
	}

	/**
	 * Whether the running normalize, validate or sanitize call came from the adapter's pre-permission check.
	 *
	 * Skips this ability's own input methods (prepare_input() on WordPress 7.2+ calls normalize,
	 * validate and sanitize), then asks whether the first caller outside them is
	 * AbilityPermissionChecker::check().
	 * Inside execute() that caller is WP_Ability::execute(), so a nested adapter call made while
	 * another ability executes is still recognised as its own call.
	 *
	 * @return bool
	 */
	private static function called_by_adapter_permission_check(): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- reads the caller to scope governance to the adapter's check; runs only after an input refusal.
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 8 );
		foreach ( array_slice( $frames, 2 ) as $frame ) {
			$class    = $frame['class'] ?? '';
			$function = $frame['function'];
			if ( in_array( $class, array( 'WP_Ability', self::class ), true ) && in_array( $function, array( 'prepare_input', 'normalize_input', 'validate_input', 'sanitize_input' ), true ) ) {
				continue;
			}
			return 'WP\\MCP\\Domain\\Utils\\AbilityPermissionChecker' === $class && 'check' === $function;
		}
		return false;
	}

	/**
	 * Validate a result against the output schema, except for a bridged wrapper.
	 *
	 * A bridged wrapper fronts someone else's ability. Its execute callback calls the source's own
	 * execute(), which has already validated the result under the source's own class rules, and a
	 * violation comes back as that ability's WP_Error. Checking the same data again against the
	 * schema copied onto the wrapper turned a source that skips validation on purpose (ACF's REST
	 * abilities) into a spurious ability_invalid_output after the change had landed. A source that keeps
	 * core's check keeps its advertised schema and only the second check is skipped; one that skips its
	 * own check has no schema advertised (aafm_register_enabled_bridged_abilities()). Native abilities
	 * keep core's validation.
	 *
	 * @param mixed $output The ability's result.
	 * @return true|\WP_Error
	 */
	protected function validate_output( $output ) {
		if ( str_starts_with( $this->get_name(), AAFM_BRIDGE_NAMESPACE . '/' ) ) {
			return true;
		}
		return parent::validate_output( $output );
	}
}
