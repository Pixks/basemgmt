<?php

declare(strict_types=1);

namespace BaseMgmt\Auth;

use BaseMgmt\Database\Schema;

defined('ABSPATH') || exit;

/**
 * Tracks failed login attempts and enforces lockouts.
 *
 * Logic:
 *   • After BASEMGMT_MAX_ATTEMPTS (default 3) consecutive failures → temporary
 *     lockout for BASEMGMT_LOCKOUT_TTL minutes (default 15).
 *   • Further failures double the lockout, capped at 24h (never permanent).
 *   • Permanent lock is an administrative state (set outside this class) and
 *     can only be lifted by an administrator from the Staff panel; lifting
 *     requires a mandatory security-code reset.
 */
final class RateLimiter {

	/** Returns true when the staff member is currently locked out (temp or permanent). */
	public static function is_locked(object $staff): bool {
		if ( ! empty($staff->permanent_lock) && (int) $staff->permanent_lock === 1 ) {
			return true;
		}
		if ( empty($staff->locked_until) ) {
			return false;
		}
		return strtotime($staff->locked_until) > time();
	}

	/** Returns true only for permanent (admin-required) lock. */
	public static function is_permanently_locked(object $staff): bool {
		return ! empty($staff->permanent_lock) && (int) $staff->permanent_lock === 1;
	}

	/**
	 * Atomically reserve a login attempt BEFORE the code is verified.
	 *
	 * A single UPDATE increments the counter only when the account is neither
	 * temp- nor admin-locked, so parallel guesses cannot all slip through.
	 * When the reserved attempt reaches BASEMGMT_MAX_ATTEMPTS the temporary lock
	 * is set in the same statement (exponential back-off, capped at 24h).
	 * A successful login resets everything via clear(). There is no automatic
	 * permanent lock – remote attackers cannot lock an account forever.
	 *
	 * @return bool true when the attempt was reserved, false when locked.
	 */
	public static function reserve_attempt(int $staff_id): bool {
		global $wpdb;

		$table = Schema::table('staff');
		$base  = max(1, (int) get_option('bm_lockout_minutes', 15)) * MINUTE_IN_SECONDS;
		$max   = max(1, (int) BASEMGMT_MAX_ATTEMPTS);

		// MySQL applies SET assignments left to right, so locked_until sees the pre-increment counter.
		$affected = $wpdb->query($wpdb->prepare(
			"UPDATE `{$table}`
			 SET locked_until = IF(failed_attempts + 1 >= %d,
			         DATE_ADD(UTC_TIMESTAMP(), INTERVAL LEAST(%d, %d * POW(2, LEAST(10, failed_attempts + 1 - %d))) SECOND),
			         locked_until),
			     failed_attempts = LEAST(failed_attempts + 1, 250)
			 WHERE id = %d AND permanent_lock = 0
			   AND (locked_until IS NULL OR locked_until < UTC_TIMESTAMP())",
			$max,
			DAY_IN_SECONDS,
			$base,
			$max,
			$staff_id
		));

		return 1 === (int) $affected;
	}

	/**
	 * Atomically increment a fixed-window counter and return the new value.
	 * Uses the external object cache when present, otherwise an atomic
	 * INSERT ... ON DUPLICATE KEY UPDATE on the options table.
	 */
	public static function hit(string $key, int $window): int {
		$bucket = (int) floor(time() / $window);
		$name   = 'bm_rl_' . md5($key) . '_' . $bucket;

		if ( wp_using_ext_object_cache() ) {
			wp_cache_add($name, 0, 'bm_rate_limit', $window);
			$n = wp_cache_incr($name, 1, 'bm_rate_limit');
			return false === $n ? 1 : (int) $n;
		}

		global $wpdb;
		$expires = ($bucket + 1) * $window;
		$wpdb->query($wpdb->prepare(
			"INSERT INTO `{$wpdb->options}` (option_name, option_value, autoload)
			 VALUES (%s, '1', 'no')
			 ON DUPLICATE KEY UPDATE option_value = option_value + 1",
			$name . '_' . $expires
		));
		$n = (int) $wpdb->get_var($wpdb->prepare(
			"SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s",
			$name . '_' . $expires
		));

		if ( 1 === $n && 0 === random_int(0, 49) ) {
			$wpdb->query($wpdb->prepare(
				"DELETE FROM `{$wpdb->options}`
				 WHERE option_name LIKE %s AND CAST(SUBSTRING_INDEX(option_name, '_', -1) AS UNSIGNED) < %d",
				$wpdb->esc_like('bm_rl_') . '%',
				time()
			));
		}

		return max(1, $n);
	}

	/** Current value of a fixed-window counter without incrementing it. */
	public static function count(string $key, int $window): int {
		$bucket = (int) floor(time() / $window);
		$name   = 'bm_rl_' . md5($key) . '_' . $bucket;

		if ( wp_using_ext_object_cache() ) {
			return (int) wp_cache_get($name, 'bm_rate_limit');
		}

		global $wpdb;
		return (int) $wpdb->get_var($wpdb->prepare(
			"SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s",
			$name . '_' . (($bucket + 1) * $window)
		));
	}

	/** Reset all counters after a successful login. */
	public static function clear(int $staff_id): void {
		global $wpdb;
		$wpdb->update(
			Schema::table('staff'),
			[
				'failed_attempts' => 0,
				'locked_until'    => null,
				'permanent_lock'  => 0,
				'last_login'      => gmdate('Y-m-d H:i:s'),
			],
			['id' => $staff_id],
			['%d', '%s', '%d', '%s'],
			['%d']
		);
	}

	/**
	 * Administratively unlock a staff member.
	 * Clears temp lock, permanent lock, and resets attempt counter.
	 * Caller MUST also reset the security code.
	 */
	public static function admin_unlock(int $staff_id): void {
		global $wpdb;
		$wpdb->update(
			Schema::table('staff'),
			[
				'failed_attempts' => 0,
				'locked_until'    => null,
				'permanent_lock'  => 0,
			],
			['id' => $staff_id],
			['%d', '%s', '%d'],
			['%d']
		);
	}

	/** Remaining lockout seconds, or 0 if not temp-locked (permanent lock returns 0). */
	public static function lockout_remaining(object $staff): int {
		if ( self::is_permanently_locked($staff) ) {
			return 0;
		}
		if ( empty($staff->locked_until) || strtotime($staff->locked_until) <= time() ) {
			return 0;
		}
		return max(0, (int) strtotime($staff->locked_until) - time());
	}
}
