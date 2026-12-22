<?php
/**
 * WP-CLI command entrypoint for WPMind Demo-Data Fixture Pack (DEMO-STD-2026-21).
 *
 * Usage:
 *   wp wpmind demo seed [--state=empty|demo|error|multisite] [--allow-prod]
 *   wp wpmind demo reset [--allow-prod]
 *   wp wpmind demo status [--format=table|json|yaml]
 *
 * @package WPMind\Demo
 * @since   0.16.0
 */

declare(strict_types=1);

namespace WPMind\Demo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages deterministic zero-PII demo states via WP-CLI.
 */
final class DemoCliCommand {

	/**
	 * Seed a deterministic WPMind demo fixture state.
	 *
	 * ## OPTIONS
	 *
	 * [--state=<state>]
	 * : Fixture state to apply (empty, demo, error, multisite). Default: demo.
	 *
	 * [--allow-prod]
	 * : Explicitly allow running when wp_get_environment_type() returns production.
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Named options.
	 * @return void
	 */
	public function seed( array $args, array $assoc_args ): void {
		unset( $args );
		$state      = isset( $assoc_args['state'] ) ? (string) $assoc_args['state'] : 'demo';
		$allow_prod = ! empty( $assoc_args['allow-prod'] );
		$result     = DemoFixtures::seed( $state, $allow_prod );

		if ( is_wp_error( $result ) ) {
			self::cli_call( 'error', [ $result->get_error_message() ] );
			return;
		}

		self::cli_call(
			'success',
			[
				sprintf(
					'WPMind demo fixture seeded (state=%s, backup=%s).',
					(string) $result['state'],
					! empty( $result['has_backup'] ) ? 'saved' : 'none'
				),
			]
		);
	}

	/**
	 * Restore exact pre-demo options and remove all _wpmind_demo_* keys.
	 *
	 * ## OPTIONS
	 *
	 * [--allow-prod]
	 * : Explicitly allow running when wp_get_environment_type() returns production.
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Named options.
	 * @return void
	 */
	public function reset( array $args, array $assoc_args ): void {
		unset( $args );
		$allow_prod = ! empty( $assoc_args['allow-prod'] );
		$result     = DemoFixtures::reset( $allow_prod );

		if ( is_wp_error( $result ) ) {
			self::cli_call( 'error', [ $result->get_error_message() ] );
			return;
		}

		self::cli_call( 'success', [ 'WPMind demo fixtures reset and original options restored.' ] );
	}

	/**
	 * Display current WPMind demo fixture status.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format (table, json, yaml). Default: table.
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Named options.
	 * @return void
	 */
	public function status( array $args, array $assoc_args ): void {
		unset( $args );
		$status = DemoFixtures::status();
		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';

		if ( 'json' === $format ) {
			self::cli_call( 'line', [ (string) wp_json_encode( $status ) ] );
			return;
		}

		$rows = [
			[
				'active'       => ! empty( $status['active'] ) ? 'yes' : 'no',
				'state'        => (string) $status['state'],
				'has_backup'   => ! empty( $status['has_backup'] ) ? 'yes' : 'no',
				'environment'  => (string) $status['environment'],
				'is_multisite' => ! empty( $status['is_multisite'] ) ? 'yes' : 'no',
				'seeded_at'    => (string) $status['seeded_at'],
			],
		];
		if ( self::call_fn( '\WP_CLI\Utils\format_items', [ $format, $rows, [ 'active', 'state', 'has_backup', 'environment', 'is_multisite', 'seeded_at' ] ] ) ) {
			return;
		}

		self::cli_call( 'line', [ (string) wp_json_encode( $status ) ] );
	}

	/**
	 * Call a named function dynamically when available.
	 *
	 * @param string            $func_name Fully-qualified function name.
	 * @param array<int, mixed> $params    Positional arguments.
	 * @return bool True when invoked.
	 */
	private static function call_fn( string $func_name, array $params ): bool {
		if ( is_callable( $func_name ) ) {
			call_user_func_array( $func_name, $params );
			return true;
		}
		return false;
	}

	/**
	 * Dispatch a static WP_CLI method safely without hard-requiring wp-cli stubs.
	 *
	 * @param string            $method WP_CLI static method name.
	 * @param array<int, mixed> $params Positional arguments.
	 * @return void
	 */
	private static function cli_call( string $method, array $params ): void {
		$callable = [ '\WP_CLI', $method ];
		if ( is_callable( $callable ) ) {
			call_user_func_array( $callable, $params );
		}
	}
}
