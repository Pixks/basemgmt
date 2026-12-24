<?php

declare(strict_types=1);

namespace BaseMgmt\License;

defined('ABSPATH') || exit;

/**
 * HTTP client for the Pixks LicenseManager REST API.
 *
 * Wraps all API calls (activate, deactivate, check, heartbeat,
 * checkForUpdate, hookUpdates, registerCron) for the "camplink" product slug.
 * Based on the reference implementation in docs/wordpress-license-client.php
 * of the Pixks/licensemanager repository.
 */
final class LicenseClient {

	private const PRODUCT_SLUG  = 'camplink';
	private const OPTION_KEY    = 'basemgmt_license_key';
	private const OPTION_URL    = 'basemgmt_license_api_url';
	private const OPTION_CHANNEL = 'basemgmt_update_channel';
	private const CACHE_KEY     = 'basemgmt_license_status_cache';
	private const OPTION_LAST_OK = 'basemgmt_license_last_ok';

	private const FAIL_CACHE_KEY = 'basemgmt_license_remote_fail';
	private const FAIL_CACHE_TTL = 5 * MINUTE_IN_SECONDS;

	// ── Known servers ────────────────────────────────────────────────────────

	/**
	 * Returns a map of server preset key → URL for the license server dropdown.
	 *
	 * @return array<string,string>
	 */
	public static function known_servers(): array {
		return [
			'pixks_prod' => 'https://pixks.pl/licencje',
		];
	}

	// ── Accessors ────────────────────────────────────────────────────────────

	public function get_license_key(): string {
		return (string) get_option(self::OPTION_KEY, '');
	}

	public function save_license_key(string $license_key): void {
		update_option(self::OPTION_KEY, sanitize_text_field($license_key), false);
	}

	public function get_api_base(): string {
		return rtrim((string) get_option(self::OPTION_URL, ''), '/');
	}

	public function save_api_base(string $url): void {
		$url = esc_url_raw($url);
		if ( '' !== $url && ! $this->is_transport_allowed($url) ) {
			return;
		}
		update_option(self::OPTION_URL, $url, false);
	}

	/** Timestamp of the last successful license validation (0 if never). */
	public function get_last_success_at(): int {
		$last_ok = (int) get_option(self::OPTION_LAST_OK, 0);
		if ( 0 === $last_ok ) {
			// Existing installs: seed from the cached valid state so the grace period applies.
			$cached = get_transient(self::CACHE_KEY);
			if ( is_array($cached) && ! empty($cached['success']) ) {
				$last_ok = time();
				update_option(self::OPTION_LAST_OK, $last_ok, false);
			}
		}
		return $last_ok;
	}

	private function mark_success(): void {
		update_option(self::OPTION_LAST_OK, time(), false);
	}

	/**
	 * HTTPS is required; plain http only for local dev hosts outside production
	 * (overridable via the 'basemgmt_license_allow_insecure_url' filter).
	 */
	private function is_transport_allowed(string $url): bool {
		$parts  = wp_parse_url($url);
		$scheme = strtolower((string) ( $parts['scheme'] ?? '' ));
		$host   = strtolower((string) ( $parts['host'] ?? '' ));
		if ( '' === $host ) {
			return false;
		}
		if ( 'https' === $scheme ) {
			return true;
		}
		if ( 'http' !== $scheme ) {
			return false;
		}
		$is_dev_host = in_array($host, ['localhost', '127.0.0.1', '::1'], true)
			|| (bool) preg_match('/\.(test|local|localhost)$/', $host);
		$allowed = $is_dev_host && 'production' !== wp_get_environment_type();
		return (bool) apply_filters('basemgmt_license_allow_insecure_url', $allowed, $url);
	}

	/**
	 * Validates an update package URL: https and same host as the license API
	 * (or a host allowed through the 'basemgmt_license_download_hosts' filter).
	 */
	private function is_valid_download_url(string $url): bool {
		if ( '' === $url || ! $this->is_transport_allowed($url) ) {
			return false;
		}
		$host    = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
		$allowed = [strtolower((string) wp_parse_url($this->get_api_base(), PHP_URL_HOST))];
		$allowed = array_filter(array_map('strtolower', (array) apply_filters('basemgmt_license_download_hosts', $allowed)));
		return in_array($host, $allowed, true);
	}

	public function get_update_channel(): string {
		$channel = (string) get_option(self::OPTION_CHANNEL, 'stable');
		return in_array($channel, ['stable', 'beta'], true) ? $channel : 'stable';
	}

	public function save_update_channel(string $channel): void {
		$channel = in_array($channel, ['stable', 'beta'], true) ? $channel : 'stable';
		update_option(self::OPTION_CHANNEL, $channel, false);
	}

	/**
	 * Returns the channel that the license server has locked this license to
	 * ('beta' once switched, or 'stable'/'').
	 * Sourced from the last API response stored in cache.
	 */
	public function get_active_channel(): string {
		$cached = get_transient(self::CACHE_KEY);
		if ( is_array($cached) ) {
			return (string) ( $cached['data']['channel'] ?? '' );
		}
		return '';
	}

	/**
	 * Returns the comma-separated list of channels allowed by the license
	 * (e.g. 'stable,beta').  Defaults to 'stable' (not 'stable,beta') until
	 * the API explicitly confirms eligibility.
	 */
	public function get_allowed_channels(): string {
		$cached = get_transient(self::CACHE_KEY);
		if ( is_array($cached) ) {
			return (string) ( $cached['data']['allowed_channels'] ?? 'stable' );
		}
		return 'stable';
	}

	/**
	 * Returns the plan name from the last API response (e.g. 'starter', 'pro').
	 */
	public function get_plan(): string {
		$cached = get_transient(self::CACHE_KEY);
		if ( is_array($cached) ) {
			return (string) ( $cached['data']['plan_name'] ?? '' );
		}
		return '';
	}

	public function get_canonical_domain(): string {
		$host = wp_parse_url(home_url(), PHP_URL_HOST) ?: '';
		return trim((string) preg_replace('/^www\./', '', strtolower($host)), '.');
	}

	// ── API calls ────────────────────────────────────────────────────────────

	/** POST /api/v1/licenses/activate */
	public function activate(): array {
		if ( DeveloperOverride::is_active() ) {
			return DeveloperOverride::build_status();
		}

		delete_transient(self::CACHE_KEY);
		$response = $this->post('/api/v1/licenses/activate', [
			'product_slug' => self::PRODUCT_SLUG,
			'license_key'  => $this->get_license_key(),
			'domain'       => $this->get_canonical_domain(),
			'site_url'     => home_url(),
			'fingerprint'  => hash('sha256', home_url() . ABSPATH),
			'channel'      => $this->get_update_channel(),
		]);
		if ( ! empty($response['success']) ) {
			$ttl                    = max(6 * HOUR_IN_SECONDS, ((int) ($response['data']['grace_period_days'] ?? 10)) * DAY_IN_SECONDS);
			$response['valid_until'] = time() + $ttl;
			set_transient(self::CACHE_KEY, $response, $ttl);
			$this->mark_success();
		}
		return $response;
	}

	/** POST /api/v1/licenses/deactivate */
	public function deactivate(): array {
		if ( DeveloperOverride::is_active() ) {
			return [
				'success' => true,
				'data'    => [
					'developer_override' => true,
				],
			];
		}

		delete_transient(self::CACHE_KEY);
		return $this->post('/api/v1/licenses/deactivate', [
			'product_slug' => self::PRODUCT_SLUG,
			'license_key'  => $this->get_license_key(),
			'domain'       => $this->get_canonical_domain(),
			'reason'       => 'wp_admin_request',
		]);
	}

	/**
	 * POST /api/v1/licenses/check
	 * Result is cached in a transient for the grace period (min. 6 h).
	 */
	public function check(bool $force = false): array {
		if ( DeveloperOverride::is_active() ) {
			return DeveloperOverride::build_status();
		}

		$cached = get_transient(self::CACHE_KEY);
		if ( ! $force && is_array($cached) && ! empty($cached['valid_until']) && $cached['valid_until'] > time() ) {
			return $cached;
		}

		if ( ! $force ) {
			$failed = get_transient(self::FAIL_CACHE_KEY);
			if ( is_array($failed) ) {
				return $failed;
			}
		}

		$response = $this->post('/api/v1/licenses/check', [
			'product_slug' => self::PRODUCT_SLUG,
			'license_key'  => $this->get_license_key(),
			'domain'       => $this->get_canonical_domain(),
			'channel'      => $this->get_update_channel(),
		], 8);
		$this->remember_failure($response);

		if ( ! empty($response['success']) ) {
			$ttl                    = max(6 * HOUR_IN_SECONDS, ((int) ($response['data']['grace_period_days'] ?? 10)) * DAY_IN_SECONDS);
			$response['valid_until'] = time() + $ttl;
			set_transient(self::CACHE_KEY, $response, $ttl);
			$this->mark_success();
			delete_transient(self::FAIL_CACHE_KEY);
		}

		return $response;
	}

	/** Briefly caches transport-level failures so requests don't block on a dead server. */
	private function remember_failure(array $response): void {
		$code = $response['error']['code'] ?? '';
		if ( empty($response['success']) && in_array($code, ['transport_error', 'invalid_response'], true) ) {
			set_transient(self::FAIL_CACHE_KEY, $response, self::FAIL_CACHE_TTL);
		}
	}

	/** POST /api/v1/licenses/heartbeat */
	public function heartbeat(): array {
		if ( DeveloperOverride::is_active() ) {
			return DeveloperOverride::build_status();
		}

		$response = $this->post('/api/v1/licenses/heartbeat', [
			'product_slug' => self::PRODUCT_SLUG,
			'license_key'  => $this->get_license_key(),
			'domain'       => $this->get_canonical_domain(),
			'channel'      => $this->get_update_channel(),
		]);
		// Update cache with fresh heartbeat data.
		if ( ! empty($response['success']) ) {
			$ttl                    = max(6 * HOUR_IN_SECONDS, ((int) ($response['data']['grace_period_days'] ?? 10)) * DAY_IN_SECONDS);
			$response['valid_until'] = time() + $ttl;
			set_transient(self::CACHE_KEY, $response, $ttl);
			$this->mark_success();
		}
		return $response;
	}

	/** POST /api/v1/updates/check */
	public function check_for_update(string $channel = 'stable'): array {
		if ( DeveloperOverride::is_active() ) {
			return [
				'success' => true,
				'data'    => [
					'update_available'   => false,
					'developer_override' => true,
				],
			];
		}

		$failed = get_transient(self::FAIL_CACHE_KEY);
		if ( is_array($failed) ) {
			return $failed;
		}

		$response = $this->post('/api/v1/updates/check', [
			'product_slug'    => self::PRODUCT_SLUG,
			'license_key'     => $this->get_license_key(),
			'domain'          => $this->get_canonical_domain(),
			'current_version' => BASEMGMT_VERSION,
			'channel'         => $channel,
		], 8);
		$this->remember_failure($response);
		return $response;
	}

	/**
	 * Register WP-Cron heartbeat (twicedaily).
	 * Call from Bootstrap or Activator once.
	 */
	public function register_cron(): void {
		if ( DeveloperOverride::is_active() ) {
			return;
		}

		$hook = self::PRODUCT_SLUG . '_license_heartbeat';
		if ( ! wp_next_scheduled($hook) ) {
			wp_schedule_event(time() + HOUR_IN_SECONDS, 'twicedaily', $hook);
		}
		add_action($hook, [$this, 'heartbeat']);
	}

	/**
	 * Hook into WordPress update checks to deliver plugin updates.
	 *
	 * @param string $plugin_file The plugin's main file path relative to wp-content/plugins/
	 *                            (e.g. "basemgmt/basemgmt.php").
	 */
	public function hook_updates(string $plugin_file): void {
		if ( DeveloperOverride::is_active() ) {
			return;
		}

		add_filter('upgrader_pre_download', function ($reply, $package) use ($plugin_file) {
			if ( false !== $reply || ! is_string($package) || '' === $package ) {
				return $reply;
			}
			$updates = get_site_transient('update_plugins');
			$offer   = is_object($updates) && isset($updates->response[$plugin_file]) ? $updates->response[$plugin_file] : null;
			if ( ! is_object($offer) || ( $offer->package ?? '' ) !== $package ) {
				return $reply; // Not our package.
			}
			$expected = is_string($offer->basemgmt_sha256 ?? null) ? strtolower($offer->basemgmt_sha256) : '';
			if ( ! preg_match('/^[a-f0-9]{64}$/', $expected) || ! $this->is_valid_download_url($package) ) {
				return new \WP_Error('basemgmt_checksum', __('Brak sumy kontrolnej pakietu aktualizacji.', 'basemgmt'));
			}
			if ( ! function_exists('download_url') ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			$file = download_url($package);
			if ( is_wp_error($file) ) {
				return $file;
			}
			$actual = hash_file('sha256', $file);
			if ( ! is_string($actual) || ! hash_equals($expected, strtolower($actual)) ) {
				wp_delete_file($file);
				return new \WP_Error('basemgmt_checksum', __('Nieprawidłowa suma kontrolna pakietu aktualizacji.', 'basemgmt'));
			}
			return $file;
		}, 10, 2);

		add_filter('pre_set_site_transient_update_plugins', function ($transient) use ($plugin_file) {
			if ( ! is_object($transient) ) {
				$transient = new \stdClass();
			}

			$response = $this->check_for_update( $this->get_update_channel() );
			if ( ! empty($response['success']) && ! empty($response['data']['update_available']) ) {
				$data         = (array) $response['data'];
				$version      = is_scalar($data['latest_version'] ?? null) ? (string) $data['latest_version'] : '';
				$package      = is_scalar($data['download_url'] ?? null) ? esc_url_raw((string) $data['download_url']) : '';
				$sha256       = is_scalar($data['sha256'] ?? null) ? strtolower((string) $data['sha256']) : '';
				$str          = static fn($v): string => is_scalar($v) ? (string) $v : '';

				// Never offer an update without a valid sha256 (persisted in the update transient).
				if ( '' !== $version && preg_match('/^[0-9A-Za-z.\-+_]+$/', $version) && $this->is_valid_download_url($package)
					&& preg_match('/^[a-f0-9]{64}$/', $sha256) ) {
					$transient->response[$plugin_file] = (object) [
						'slug'         => dirname($plugin_file),
						'plugin'       => $plugin_file,
						'new_version'  => $version,
						'package'      => $package,
						'basemgmt_sha256' => $sha256,
						'tested'       => $str($data['tested_up_to'] ?? $data['min_wordpress_version'] ?? ''),
						'requires_php' => $str($data['min_php_version'] ?? ''),
					];
				}
			}

			return $transient;
		});
	}

	// ── HTTP transport ────────────────────────────────────────────────────────

	private function post(string $path, array $payload, int $timeout = 15): array {
		$api_base = $this->get_api_base();
		if ( '' === $api_base ) {
			return [
				'success' => false,
				'error'   => [
					'code'    => 'invalid_request',
					'message' => __('Brak skonfigurowanego URL serwera licencji.', 'basemgmt'),
				],
			];
		}

		$url = $api_base . $path;

		// SEC-01: Blokuj adresy lokalne/prywatne (SSRF prevention).
		if ( ! wp_http_validate_url( $url ) || ! $this->is_transport_allowed( $url ) ) {
			return [
				'success' => false,
				'error'   => [
					'code'    => 'invalid_url',
					'message' => __('Nieprawidłowy URL serwera licencji.', 'basemgmt'),
				],
			];
		}

		$response = wp_safe_remote_post(
			$url,
			[
				'timeout' => $timeout,
				'headers' => [
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json',
				],
				'body'    => wp_json_encode($payload),
			]
		);

		if ( is_wp_error($response) ) {
			return [
				'success' => false,
				'error'   => [
					'code'    => 'transport_error',
					'message' => $response->get_error_message(),
				],
			];
		}

		$body = json_decode((string) wp_remote_retrieve_body($response), true);

		return is_array($body)
			? $body
			: [
				'success' => false,
				'error'   => [
					'code'    => 'invalid_response',
					'message' => __('Nieoczekiwana odpowiedź serwera licencji.', 'basemgmt'),
				],
			];
	}
}
