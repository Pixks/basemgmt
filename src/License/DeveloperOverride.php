<?php

declare(strict_types=1);

namespace BaseMgmt\License;

defined('ABSPATH') || exit;

final class DeveloperOverride {

	public const CONFIG_CONSTANT = 'BASEMGMT_DEV_LICENSE_OVERRIDE';
	public const HASH_CONSTANT   = 'BASEMGMT_DEV_LICENSE_OVERRIDE_HASH';

	/**
	 * Requires BOTH constants in wp-config.php:
	 *  - BASEMGMT_DEV_LICENSE_OVERRIDE      the secret key,
	 *  - BASEMGMT_DEV_LICENSE_OVERRIDE_HASH hash_hmac('sha256', key, wp_salt('auth')) – site-specific.
	 *
	 * Generate the hash on the target site (the value is bound to its auth salt):
	 *   wp eval 'echo hash_hmac("sha256", "YOUR_KEY", wp_salt("auth"));'
	 *
	 * Compared in constant time with hash_equals().
	 */
	public static function is_active(): bool {
		if ( ! defined(self::CONFIG_CONSTANT) || ! defined(self::HASH_CONSTANT) ) {
			return false;
		}

		$key  = trim((string) constant(self::CONFIG_CONSTANT));
		$hash = strtolower(trim((string) constant(self::HASH_CONSTANT)));
		if ( '' === $key || '' === $hash ) {
			return false;
		}

		return hash_equals($hash, hash_hmac('sha256', $key, wp_salt('auth')));
	}

	public static function build_status(): array {
		return [
			'success' => true,
			'data'    => [
				'plan_name'           => 'developer',
				'channel'             => 'stable',
				'allowed_channels'    => 'stable,beta',
				'updates_allowed'     => true,
				'support_active'      => true,
				'grace_period_days'   => 0,
				'developer_override'  => true,
				'developer_message'   => __('Aktywowano na potrzeby rozwoju wtyczki poprzez kod deweloperski.', 'basemgmt'),
			],
		];
	}
}
