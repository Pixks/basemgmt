<?php
declare(strict_types=1);

namespace BaseMgmt\Core;

defined('ABSPATH') || exit;

/**
 * Small shared input validators used by admin handlers and repositories.
 */
final class Validator {

	/** Strict Y-m-d date; returns normalized value or null. */
	public static function date(string $value): ?string {
		$value = trim($value);
		$dt    = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
		if ( ! $dt || $dt->format('Y-m-d') !== $value ) {
			return null;
		}
		return $value;
	}

	/** Strict HH:MM (00:00–23:59) time; returns normalized value or null. */
	public static function time(string $value): ?string {
		$value = trim($value);
		if ( ! preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $value) ) {
			return null;
		}
		return substr($value, 0, 5);
	}

	/** True if $to is not earlier than $from (both strict dates or times). */
	public static function range_ok(string $from, string $to): bool {
		return $to >= $from;
	}

	/** Numeric value >= 0, otherwise null. */
	public static function non_negative($value): ?float {
		if ( ! is_numeric($value) ) {
			return null;
		}
		$f = (float) $value;
		return $f < 0 ? null : $f;
	}

	/** Numeric value within 0–100 (percent), otherwise null. */
	public static function percent($value): ?float {
		$f = self::non_negative($value);
		return ( $f === null || $f > 100 ) ? null : $f;
	}

	/** Returns $value if present in $allowed, otherwise $default. */
	public static function whitelist(string $value, array $allowed, string $default): string {
		return in_array($value, $allowed, true) ? $value : $default;
	}
}
