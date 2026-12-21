<?php
/**
 * 密钥指纹与脱敏工具
 *
 * 任何日志、WP_Error 消息/数据、诊断导出、do_action 参数在输出前都要先过 redact()。
 *
 * @package WPMind
 * @since endpoint schema v2
 */

declare(strict_types=1);

namespace WPMind\Provider;

/**
 * 密钥工具。
 *
 * @since endpoint schema v2
 */
final class Secrets {

	/**
	 * 脱敏后的占位符。
	 */
	public const MASK = '[REDACTED]';

	/**
	 * Sodium secretbox 密文前缀（优先使用）。
	 */
	public const ENC_PREFIX_SODIUM = 'enc:na1:';

	/**
	 * OpenSSL AES-256-GCM 密文前缀（Sodium 不可用时回退）。
	 */
	public const ENC_PREFIX_GCM = 'enc:v1:';

	/**
	 * AES-256-GCM 附加认证数据。
	 */
	private const ENC_AAD = 'wpmind-secret-v1';

	/**
	 * 已知 key 的最短长度；更短的值不当作 key 替换，避免误伤普通文本。
	 */
	private const MIN_KNOWN_KEY_LENGTH = 6;

	/**
	 * 判断字符串是否已由 Secrets::encrypt() 加密封装。
	 *
	 * @param string $value 待判定字符串.
	 * @return bool
	 */
	public static function is_encrypted( string $value ): bool {
		return 0 === strpos( $value, self::ENC_PREFIX_SODIUM )
			|| 0 === strpos( $value, self::ENC_PREFIX_GCM );
	}

	/**
	 * 使用站点密钥认证加密敏感凭据（Sodium secretbox 优先，AES-256-GCM 回退，失败关闭绝不返回明文）。
	 *
	 * @param string $plaintext 待加密明文.
	 * @return string 密文字符串；空输入或加密不可用时返回空串.
	 */
	public static function encrypt( string $plaintext ): string {
		$plaintext = trim( $plaintext );
		if ( '' === $plaintext ) {
			return '';
		}

		if ( self::is_encrypted( $plaintext ) ) {
			return '' !== self::decrypt( $plaintext ) ? $plaintext : '';
		}

		$key = self::encryption_key();
		if ( '' === $key ) {
			return '';
		}

		if ( function_exists( 'sodium_crypto_secretbox' ) && defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' ) ) {
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = sodium_crypto_secretbox( $plaintext, $nonce, $key );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Authenticated ciphertext storage.
			return self::ENC_PREFIX_SODIUM . base64_encode( $nonce . $cipher );
		}

		if ( function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_get_cipher_methods' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			$iv     = random_bytes( 12 );
			$tag    = '';
			$cipher = openssl_encrypt(
				$plaintext,
				'aes-256-gcm',
				$key,
				OPENSSL_RAW_DATA,
				$iv,
				$tag,
				self::ENC_AAD,
				16
			);
			if ( is_string( $cipher ) && 16 === strlen( $tag ) ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Authenticated ciphertext storage.
				return self::ENC_PREFIX_GCM . base64_encode( $iv . $tag . $cipher );
			}
		}

		return '';
	}

	/**
	 * 解密由 Secrets::encrypt() 封装的密文；校验失败或非密文返回空串。
	 *
	 * @param string $ciphertext 存储的密文字符串.
	 * @return string
	 */
	public static function decrypt( string $ciphertext ): string {
		$ciphertext = trim( $ciphertext );
		if ( '' === $ciphertext || ! self::is_encrypted( $ciphertext ) ) {
			return '';
		}

		$key = self::encryption_key();
		if ( '' === $key ) {
			return '';
		}

		if ( 0 === strpos( $ciphertext, self::ENC_PREFIX_SODIUM ) ) {
			if ( ! function_exists( 'sodium_crypto_secretbox_open' ) || ! defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' ) ) {
				return '';
			}
			$encoded = substr( $ciphertext, strlen( self::ENC_PREFIX_SODIUM ) );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Authenticated ciphertext decoding.
			$raw       = base64_decode( $encoded, true );
			$nonce_len = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
			if ( ! is_string( $raw ) || strlen( $raw ) <= $nonce_len ) {
				return '';
			}
			$nonce   = substr( $raw, 0, $nonce_len );
			$payload = substr( $raw, $nonce_len );
			$plain   = sodium_crypto_secretbox_open( $payload, $nonce, $key );
			return is_string( $plain ) ? $plain : '';
		}

		if ( 0 === strpos( $ciphertext, self::ENC_PREFIX_GCM ) && function_exists( 'openssl_decrypt' ) ) {
			$encoded = substr( $ciphertext, strlen( self::ENC_PREFIX_GCM ) );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Authenticated ciphertext decoding.
			$raw = base64_decode( $encoded, true );
			if ( ! is_string( $raw ) || strlen( $raw ) <= 28 ) {
				return '';
			}
			$iv      = substr( $raw, 0, 12 );
			$tag     = substr( $raw, 12, 16 );
			$payload = substr( $raw, 28 );
			$plain   = openssl_decrypt(
				$payload,
				'aes-256-gcm',
				$key,
				OPENSSL_RAW_DATA,
				$iv,
				$tag,
				self::ENC_AAD
			);
			return is_string( $plain ) ? $plain : '';
		}

		return '';
	}

	/**
	 * 计算不可逆的 key 指纹（HMAC-SHA256，取前 12 位十六进制）。
	 *
	 * @param string $key API key.
	 * @return string 空 key 返回空串。
	 */
	public static function fingerprint( string $key ): string {
		if ( '' === $key ) {
			return '';
		}
		return substr( hash_hmac( 'sha256', $key, self::salt() ), 0, 12 );
	}

	/**
	 * 把文本里的密钥替换成占位符。
	 *
	 * 覆盖：已知 key 原文、`sk-…`、`bce-v3/…`、URL 查询串里的 `key=`/`api_key=`/`token=` 等、`Bearer …`。
	 *
	 * @param string       $text       原文.
	 * @param array<mixed> $known_keys 已知的 key 原文（比如当前保存的各家 key）；非字符串会被忽略.
	 * @return string
	 */
	public static function redact( string $text, array $known_keys = [] ): string {
		if ( '' === $text ) {
			return '';
		}

		$known = [];
		foreach ( $known_keys as $key ) {
			if ( is_string( $key ) && strlen( $key ) >= self::MIN_KNOWN_KEY_LENGTH ) {
				$known[] = $key;
			}
		}
		// 先替换长的，避免一个 key 是另一个 key 的前缀时只替换一半.
		usort(
			$known,
			static function ( string $a, string $b ): int {
				return strlen( $b ) <=> strlen( $a );
			}
		);
		foreach ( $known as $key ) {
			$text = str_replace( $key, self::MASK, $text );
		}

		$patterns = [
			// Authorization: Bearer xxx.
			[ '/(\bBearer\s+)[A-Za-z0-9._~+\/=\-]+/i', '$1' . self::MASK ],
			// 文派通行证服务令牌 wpw_<slug>_<hex/token>.
			[ '/\bwpw_[a-z0-9_-]+_(?:[a-f0-9]{6,}|[A-Za-z0-9_-]{8,})\b/i', self::MASK ],
			// 文派心思独立站点令牌 wmc_<token>.
			[ '/\bwmc_[A-Za-z0-9_-]{8,}\b/i', self::MASK ],
			// 文派充值卡卡密 WP-(CASH|GIFT|PROMO)-...（含连字符、空白、下划线、破折号或紧凑格式）.
			[ '/\bWP[\s\-_\x{2013}\x{2014}]*(?:CASH|GIFT|PROMO)(?:[\s\-_\x{2013}\x{2014}]*[A-Z0-9]){8,16}\b/iu', self::MASK ],
			// 百度千帆 bce-v3/ALTAK-xxx/yyy.
			[ '/\bbce-v3\/[A-Za-z0-9._~+\/=\-]+/', self::MASK ],
			// OpenAI 兼容 sk-xxx / sk-proj-xxx.
			[ '/\bsk-[A-Za-z0-9_\-]{8,}/', self::MASK ],
			// URL 查询串 ?key=xxx / &api_key=xxx / &access_token=xxx / &code=xxx.
			[ '/([?&](?:key|api_key|apikey|api-key|access_token|token|service_token|card_code|code)=)[^&#\s"\'<>]+/i', '$1' . self::MASK ],
		];
		foreach ( $patterns as [ $pattern, $replacement ] ) {
			$replaced = preg_replace( $pattern, $replacement, $text );
			if ( is_string( $replaced ) ) {
				$text = $replaced;
			}
		}

		return $text;
	}

	/**
	 * 递归脱敏任意标量或数组数据（用于 WP_Error error_data 与上游调试负载）。
	 *
	 * @param mixed        $data       原始数据.
	 * @param array<mixed> $known_keys 已知敏感值列表.
	 * @return mixed
	 */
	public static function redact_data( $data, array $known_keys = [] ) {
		if ( is_string( $data ) ) {
			return self::redact( $data, $known_keys );
		}
		if ( is_array( $data ) ) {
			$clean = [];
			foreach ( $data as $k => $v ) {
				$clean_key           = is_string( $k ) ? self::redact( $k, $known_keys ) : $k;
				$clean[ $clean_key ] = self::redact_data( $v, $known_keys );
			}
			return $clean;
		}
		return $data;
	}

	/**
	 * 对 WP_Error 的消息与附加 error_data 执行全量脱敏并返回新实例。
	 *
	 * @param \WP_Error    $error      原始错误对象.
	 * @param array<mixed> $known_keys 已知敏感值列表.
	 * @return \WP_Error
	 */
	public static function redact_wp_error( \WP_Error $error, array $known_keys = [] ): \WP_Error {
		return new \WP_Error(
			$error->get_error_code(),
			self::redact( $error->get_error_message(), $known_keys ),
			self::redact_data( $error->get_error_data(), $known_keys )
		);
	}

	/**
	 * 派生 32 字节认证加密密钥（优先 wp_salt，pluggable 加载前读取 AUTH_KEY/SALT 常量，生产无盐失败关闭）。
	 *
	 * @return string 32 字节二进制密钥，无有效盐源时返回空串.
	 */
	private static function encryption_key(): string {
		$parts = [];
		if ( function_exists( 'wp_salt' ) ) {
			$auth_salt   = (string) wp_salt( 'auth' );
			$secure_salt = (string) wp_salt( 'secure_auth' );
			if ( '' !== $auth_salt ) {
				$parts[] = $auth_salt;
			}
			if ( '' !== $secure_salt ) {
				$parts[] = $secure_salt;
			}
		}

		foreach ( [ 'AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_KEY', 'SECURE_AUTH_SALT' ] as $const_name ) {
			if ( defined( $const_name ) ) {
				$val = constant( $const_name );
				if ( is_string( $val ) && '' !== trim( $val ) && 'put your unique phrase here' !== trim( $val ) ) {
					$parts[] = $val;
				}
			}
		}

		if ( [] === $parts ) {
			if ( ( defined( 'WPMIND_TESTING' ) && constant( 'WPMIND_TESTING' ) ) || array_key_exists( 'wpmind_test_options', $GLOBALS ) ) {
				$parts[] = 'wpmind-unit-test-only-encryption-salt';
			} else {
				return '';
			}
		}

		return hash( 'sha256', implode( '|', $parts ) . '|wpmind-cloud-token-v1', true );
	}

	/**
	 * HMAC 用的盐。
	 *
	 * @return string
	 */
	private static function salt(): string {
		if ( function_exists( 'wp_salt' ) ) {
			$salt = (string) wp_salt( 'auth' );
			if ( '' !== $salt ) {
				return $salt;
			}
		}
		foreach ( [ 'AUTH_SALT', 'AUTH_KEY', 'SECURE_AUTH_SALT' ] as $const_name ) {
			if ( defined( $const_name ) && is_string( constant( $const_name ) ) && '' !== trim( (string) constant( $const_name ) ) ) {
				return (string) constant( $const_name );
			}
		}
		return 'wpmind-fingerprint';
	}
}
