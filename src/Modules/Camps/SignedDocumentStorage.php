<?php

declare(strict_types=1);

namespace BaseMgmt\Modules\Camps;

use BaseMgmt\Database\Schema;

defined('ABSPATH') || exit;

/**
 * Private storage for signed camp documents (served only through an authenticated handler).
 * Files live in wp-content/uploads/basemgmt/signed/ under random names without extension.
 */
final class SignedDocumentStorage {

	private const SUBDIR = 'signed';
	public const MIGRATED_OPTION = 'basemgmt_signed_docs_migrated';
	private const LOCK_OPTION = 'basemgmt_signed_docs_migrating';

	public static function base_dir(): string {
		$upload = wp_upload_dir();
		return trailingslashit($upload['basedir']) . 'basemgmt/' . self::SUBDIR;
	}

	private static function ensure_dir(): bool {
		$dir = self::base_dir();
		if ( ! wp_mkdir_p($dir) ) {
			return false;
		}
		if ( ! file_exists($dir . '/.htaccess') ) {
			file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\ndeny from all\n</IfModule>\n");
		}
		if ( ! file_exists($dir . '/index.php') ) {
			file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
		}
		return true;
	}

	/** Moves an uploaded file into private storage; returns the stored name or '' on failure. */
	public static function store_uploaded(string $tmp_path): string {
		if ( ! self::ensure_dir() || ! is_uploaded_file($tmp_path) ) {
			return '';
		}
		$name = bin2hex(random_bytes(16));
		return move_uploaded_file($tmp_path, self::base_dir() . '/' . $name) ? $name : '';
	}

	/** Resolves a stored name to an absolute path inside the private dir, or '' when invalid/missing. */
	public static function resolve(string $stored): string {
		if ( ! preg_match('/^[a-f0-9]{32}$/', $stored) ) {
			return '';
		}
		$base = realpath(self::base_dir());
		$real = realpath(self::base_dir() . '/' . $stored);
		if ( ! $base || ! $real || ! str_starts_with($real, $base . DIRECTORY_SEPARATOR) || ! is_file($real) ) {
			return '';
		}
		return $real;
	}

	public static function delete(string $stored): void {
		$path = self::resolve($stored);
		if ( $path !== '' ) {
			wp_delete_file($path);
		}
	}

	/** One-time move of legacy publicly uploaded signed documents into private storage. */
	public static function migrate_legacy(): void {
		if ( get_option(self::MIGRATED_OPTION) ) {
			return;
		}
		// add_option is atomic: only one concurrent request gets the lock; stale locks expire.
		if ( ! add_option(self::LOCK_OPTION, time(), '', false) ) {
			if ( (int) get_option(self::LOCK_OPTION, 0) > time() - 5 * MINUTE_IN_SECONDS ) {
				return;
			}
			update_option(self::LOCK_OPTION, time(), false);
		}
		try {
			self::run_legacy_migration();
		} finally {
			update_option(self::MIGRATED_OPTION, 1, false);
			delete_option(self::LOCK_OPTION);
		}
	}

	private static function run_legacy_migration(): void {
		global $wpdb;
		$table = Schema::table('camp_documents');
		if ( $table !== $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) ) {
			return;
		}
		$upload = wp_upload_dir();
		$base_url = trailingslashit($upload['baseurl']);
		$base_dir = realpath($upload['basedir']);
		if ( ! $base_dir || ! self::ensure_dir() ) {
			return;
		}
		$private_dir = realpath($base_dir . '/basemgmt');
		$rows = $wpdb->get_results("SELECT id, signed_file_url FROM {$table} WHERE signed_file_url <> '' AND (signed_file_path IS NULL OR signed_file_path = '')"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( (array) $rows as $row ) {
			$url = (string) $row->signed_file_url;
			if ( strpos($url, $base_url) !== 0 ) {
				continue;
			}
			$real = realpath($base_dir . '/' . ltrim(rawurldecode(substr($url, strlen($base_url))), '/'));
			if ( ! $real || ! str_starts_with($real, $base_dir . DIRECTORY_SEPARATOR) || ! is_file($real) ) {
				continue;
			}
			if ( $private_dir && str_starts_with($real, $private_dir . DIRECTORY_SEPARATOR) ) {
				continue;
			}
			$name = bin2hex(random_bytes(16));
			if ( ! @rename($real, self::base_dir() . '/' . $name) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( ! @copy($real, self::base_dir() . '/' . $name) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					continue;
				}
				wp_delete_file($real);
			}
			$wpdb->update($table, ['signed_file_path' => $name, 'signed_file_url' => ''], ['id' => (int) $row->id]);
		}
	}
}
