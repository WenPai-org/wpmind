<?php
/**
 * WPMind 套件站点身份与 WPCY 通行证自动开通 Trait.
 *
 * @package WPMind\Admin\SuiteIntegration
 */

declare( strict_types=1 );

namespace WPMind\Admin\SuiteIntegration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 站点身份查询、服务凭证签发、解绑清理与云端状态摘要.
 */
trait CloudProvisionTrait {

	/**
	 * Read-only site identity from WPCY Passport (`wenpai_site_identity`).
	 *
	 * Never contains raw tokens, passwords, or raw email addresses.
	 *
	 * @return array{
	 *     available: bool,
	 *     bound: bool,
	 *     site_uuid: string,
	 *     account_label: string,
	 *     wallet_status: array<string, mixed>
	 * }
	 */
	public static function site_identity(): array {
		$empty = [
			'available'     => false,
			'bound'         => false,
			'site_uuid'     => '',
			'account_label' => '',
			'wallet_status' => [],
		];

		if ( ! function_exists( 'apply_filters' ) ) {
			return $empty;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai Passport hook.
		$raw = apply_filters( 'wenpai_site_identity', null );
		if ( ! is_array( $raw ) ) {
			return $empty;
		}

		return [
			'available'     => true,
			'bound'         => ! empty( $raw['bound'] ),
			'site_uuid'     => isset( $raw['site_uuid'] ) && is_string( $raw['site_uuid'] ) ? trim( $raw['site_uuid'] ) : '',
			'account_label' => isset( $raw['account_label'] ) && is_string( $raw['account_label'] ) ? trim( $raw['account_label'] ) : '',
			'wallet_status' => isset( $raw['wallet_status'] ) && is_array( $raw['wallet_status'] ) ? $raw['wallet_status'] : [],
		];
	}

	/**
	 * Resolve WPCY-provisioned scoped service credential (`wenpai_service_credential`).
	 *
	 * @param string $service_slug Service slug (default `wpmind`).
	 * @return array{
	 *     token: string,
	 *     prefix: string,
	 *     scopes: list<string>,
	 *     expires_at: ?string
	 * }|null
	 */
	public static function service_credential( string $service_slug = 'wpmind' ): ?array {
		$service_slug = sanitize_key( $service_slug );
		if ( '' === $service_slug || ! function_exists( 'apply_filters' ) ) {
			return null;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai Passport hook.
		$raw = apply_filters( 'wenpai_service_credential', null, $service_slug );
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$token = isset( $raw['token'] ) && is_string( $raw['token'] ) ? trim( $raw['token'] ) : '';
		if ( '' === $token ) {
			return null;
		}

		$scopes = [];
		if ( isset( $raw['scopes'] ) && is_array( $raw['scopes'] ) ) {
			foreach ( $raw['scopes'] as $scope ) {
				if ( is_scalar( $scope ) && '' !== trim( (string) $scope ) ) {
					$scopes[] = trim( (string) $scope );
				}
			}
		}

		$expires_at = isset( $raw['expires_at'] ) && is_string( $raw['expires_at'] ) && '' !== trim( $raw['expires_at'] )
			? trim( $raw['expires_at'] )
			: null;

		return [
			'token'      => $token,
			'prefix'     => isset( $raw['prefix'] ) && is_string( $raw['prefix'] ) ? trim( $raw['prefix'] ) : '',
			'scopes'     => $scopes,
			'expires_at' => $expires_at,
		];
	}

	/**
	 * Request a WPMind service token from WPCY Passport (`wenpai_request_service_token`) in 1 click.
	 *
	 * Requires explicit administrator trigger (`manage_options`). Never stores raw WPCY tokens
	 * in WPMind's standalone option and never returns raw tokens to the browser.
	 *
	 * @param array<int, string> $scopes Requested scopes (default `['read', 'charge', 'redeem']`).
	 * @return array{
	 *     provisioned: bool,
	 *     service_slug: string,
	 *     prefix: string,
	 *     scopes: list<string>,
	 *     credits_balance: ?int,
	 *     formatted_balance: string,
	 *     breakdown: ?array{cash: int, gift: int, scoped_promo: int, next_expiring_amount: int, next_expiring_at: ?string},
	 *     breakdown_text: string,
	 *     wallet_status: array<string, mixed>,
	 *     message: string
	 * }|\WP_Error
	 */
	public static function provision_from_wpcy( array $scopes = [ 'read', 'charge', 'redeem' ] ) {
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'wpmind_forbidden', __( '权限不足，仅站点管理员可执行一键开通。', 'wpmind' ) );
		}

		$identity = self::site_identity();
		if ( empty( $identity['available'] ) && class_exists( 'Wenpai_Admin_UI', false ) && ! \Wenpai_Admin_UI::is_required_plugin_active( 'wp-china-yes' ) ) {
			return new \WP_Error(
				'wpmind_wpcy_inactive',
				__( '请先安装并启用文派叶子，再一键开通心思 AI。', 'wpmind' )
			);
		}
		if ( empty( $identity['bound'] ) ) {
			return new \WP_Error(
				'wpmind_wpcy_unbound',
				__( '请先在文派叶子中绑定文派账号，再一键开通心思 AI。', 'wpmind' )
			);
		}

		$clean_scopes = array_values(
			array_filter(
				array_map(
					static function ( string $scope ): string {
						return trim( $scope );
					},
					$scopes
				),
				static function ( string $scope ): bool {
					return '' !== $scope;
				}
			)
		);
		if ( empty( $clean_scopes ) ) {
			$clean_scopes = [ 'read', 'charge', 'redeem' ];
		}

		$issued = function_exists( 'apply_filters' )
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai Passport hook.
			? apply_filters( 'wenpai_request_service_token', null, 'wpmind', $clean_scopes )
			: null;

		if ( is_wp_error( $issued ) ) {
			return \WPMind\Provider\Secrets::redact_wp_error( $issued );
		}

		if ( ! is_array( $issued ) ) {
			return new \WP_Error(
				'wpmind_provision_unavailable',
				__( '当前文派叶子暂不支持自动下发服务令牌，请升级文派叶子或手动绑定。', 'wpmind' )
			);
		}

		$issued_token = isset( $issued['token'] ) && is_string( $issued['token'] ) ? trim( $issued['token'] ) : '';
		$cred         = self::service_credential( 'wpmind' );
		if ( '' === $issued_token && null === $cred ) {
			return new \WP_Error(
				'wpmind_provision_empty',
				__( '文派通行证未返回有效服务令牌，请稍后重试。', 'wpmind' )
			);
		}

		update_option( \WPMind\Provider\WenpaiCloud::OPTION_ENABLED, '1' );

		$wallet_status = isset( $issued['wallet_status'] ) && is_array( $issued['wallet_status'] )
			? $issued['wallet_status']
			: $identity['wallet_status'];

		if ( ! empty( $wallet_status ) ) {
			\WPMind\Provider\WenpaiCloud::cache_wallet_status( $wallet_status );
		}

		$prefix = isset( $issued['prefix'] ) && is_string( $issued['prefix'] ) && '' !== trim( $issued['prefix'] )
			? trim( $issued['prefix'] )
			: ( is_array( $cred ) ? (string) $cred['prefix'] : '' );
		if ( '' === $prefix && '' !== $issued_token ) {
			$prefix = \WPMind\Provider\Secrets::fingerprint( $issued_token );
		}

		$returned_scopes = isset( $issued['scopes'] ) && is_array( $issued['scopes'] )
			? array_values( array_map( 'strval', $issued['scopes'] ) )
			: $clean_scopes;

		$breakdown      = \WPMind\Provider\WenpaiCloud::normalize_wallet_breakdown( $wallet_status );
		$breakdown_text = null !== $breakdown ? \WPMind\Provider\WenpaiCloud::format_wallet_breakdown( $breakdown ) : '';
		$balance        = null;
		foreach ( [ 'available_for_service', 'points_balance', 'balance', 'credits_balance' ] as $bkey ) {
			if ( isset( $wallet_status[ $bkey ] ) && is_numeric( $wallet_status[ $bkey ] ) ) {
				$balance = max( 0, (int) $wallet_status[ $bkey ] );
				break;
			}
		}

		return [
			'provisioned'       => true,
			'service_slug'      => 'wpmind',
			'prefix'            => $prefix,
			'scopes'            => $returned_scopes,
			'credits_balance'   => $balance,
			'formatted_balance' => null !== $balance ? self::format_int( $balance ) : '',
			'breakdown'         => $breakdown,
			'breakdown_text'    => $breakdown_text,
			'wallet_status'     => $wallet_status,
			'message'           => __( '已通过文派账号一键开通心思 AI 官方通道。', 'wpmind' ),
		];
	}

	/**
	 * Handle `wenpai_site_unbound` action: clear locally cached WPCY wallet status and credentials.
	 *
	 * Ensures zero stale WPCY tokens or cached balances remain after agency handoff.
	 *
	 * @param string $site_uuid Unbound site UUID.
	 * @return void
	 */
	public static function handle_site_unbound( string $site_uuid = '' ): void {
		if ( class_exists( '\\WPMind\\Provider\\WenpaiCloud' ) ) {
			\WPMind\Provider\WenpaiCloud::clear_wpcy_caches( $site_uuid );
		}
	}

	/**
	 * Check whether the site is running in pure BYOK mode without official cloud enabled or bound.
	 *
	 * Per unified credits spec §3, when running pure BYOK without official cloud,
	 * wallet balance bars, recharge card inputs, and top-up controls stay hidden.
	 *
	 * @param array<string, mixed>|null $cloud Optional pre-fetched cloud status snapshot.
	 * @return bool
	 */
	public static function is_pure_byok_mode( ?array $cloud = null ): bool {
		$cloud = null !== $cloud ? $cloud : self::cloud_status();

		if ( ! empty( $cloud['enabled'] ) || ! empty( $cloud['bound'] ) || ! empty( $cloud['wpcy_provisioned'] ) ) {
			return false;
		}

		if ( class_exists( '\\WPMind\\Provider\\EndpointRepository' ) ) {
			$repo = new \WPMind\Provider\EndpointRepository();
			foreach ( $repo->all() as $provider_id => $endpoint ) {
				if ( \WPMind\Provider\WenpaiCloud::PROVIDER_ID === (string) $provider_id ) {
					continue;
				}
				if ( $endpoint->is_usable() ) {
					return true;
				}
			}
		}

		$raw_endpoints = function_exists( 'get_option' ) ? get_option( 'wpmind_custom_endpoints', [] ) : [];
		if ( is_array( $raw_endpoints ) ) {
			foreach ( $raw_endpoints as $provider_id => $cfg ) {
				if ( \WPMind\Provider\WenpaiCloud::PROVIDER_ID === (string) $provider_id || ! is_array( $cfg ) ) {
					continue;
				}
				$key = isset( $cfg['api_key'] ) && is_string( $cfg['api_key'] ) ? trim( $cfg['api_key'] ) : '';
				if ( ! empty( $cfg['enabled'] ) && '' !== $key ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Safely read WenpaiCloud status with class/method guards.
	 *
	 * @return array<string, mixed>
	 */
	public static function cloud_status(): array {
		$defaults = [
			'enabled'               => get_option( 'wpmind_cloud_enabled', '0' ) === '1',
			'mode'                  => (string) get_option( 'wpmind_cloud_mode', 'primary' ),
			'bound'                 => false,
			'binding_source'        => 'none',
			'managed_by_suite'      => false,
			'wpcy_bound'            => false,
			'wpcy_provisioned'      => false,
			'wpcy_account_label'    => '',
			'site_uuid'             => '',
			'token_fingerprint'     => '',
			'credits_balance'       => null,
			'credits_used_month'    => 0,
			'credits_limit_month'   => null,
			'wallet_breakdown'      => null,
			'wallet_breakdown_text' => '',
			'wallet_level'          => '',
			'redeem_supported'      => true,
			'starter_credits'       => 500,
			'unit_label'            => __( '积分', 'wpmind' ),
			'base_url'              => 'https://mind-api.wenpai.net/v1',
			'bind_url'              => 'https://wenpai.net/connect/mind',
			'topup_url'             => 'https://wenpai.net/checkout/credits?source=wpmind',
		];

		$cloud_class = '\\WPMind\\Provider\\WenpaiCloud';
		// @phpstan-ignore function.alreadyNarrowedType
		if ( class_exists( $cloud_class ) && method_exists( $cloud_class, 'get_status' ) ) {
			$status = $cloud_class::get_status();
			// @phpstan-ignore function.alreadyNarrowedType
			if ( is_array( $status ) ) {
				return array_merge( $defaults, $status );
			}
		}

		return $defaults;
	}

	/**
	 * Check whether a provider is locked by site configuration (with class/method guard).
	 *
	 * @param string $provider_id Provider identifier.
	 * @return bool
	 */
	public static function is_provider_locked( string $provider_id ): bool {
		$cloud_class = '\\WPMind\\Provider\\WenpaiCloud';
		// @phpstan-ignore function.alreadyNarrowedType
		if ( class_exists( $cloud_class ) && method_exists( $cloud_class, 'is_provider_locked' ) ) {
			return (bool) $cloud_class::is_provider_locked( $provider_id );
		}
		return false;
	}
}
