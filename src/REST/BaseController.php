<?php

declare(strict_types=1);

namespace BaseMgmt\REST;

use BaseMgmt\Auth\SessionManager;
use WP_REST_Request;
use WP_REST_Response;

defined('ABSPATH') || exit;

/**
 * Base class for plugin REST controllers.
 * Provides shared helpers: session auth, JSON success/error responses.
 */
abstract class BaseController {

	protected const NAMESPACE = 'bm/v1';

	abstract public function register_routes(): void;

	// ── Session auth helper ───────────────────────────────────────────────────

	/**
	 * Permission callback for endpoints that require a valid camp session.
	 * Also populates $request['_session'] and $request['_camp_id'] for handlers.
	 */
	protected function require_session(WP_REST_Request $request): bool|\WP_Error {
		$session = SessionManager::current();
		if ( ! $session ) {
			return new \WP_Error('bm_unauthorized', __('Wymagane zalogowanie.', 'basemgmt'), ['status' => 401]);
		}

		if ( ! $this->is_same_site_request($request) ) {
			return new \WP_Error('bm_bad_origin', __('Nieprawidłowe źródło żądania.', 'basemgmt'), ['status' => 403]);
		}

		// Store on request for use by handler – avoids re-querying DB.
		$request->set_param('_session',  $session);
		$request->set_param('_camp_id',  (int) $session->camp_id);
		$request->set_param('_staff_id', (int) $session->staff_id);

		return true;
	}

	/**
	 * Same-site check for state-changing requests. Origin (or Referer) must match
	 * scheme+host+port of home_url()/site_url() or an entry of the
	 * `basemgmt_allowed_origins` filter. www/non-www are treated as different.
	 * When both headers are missing the request is rejected.
	 */
	private function is_same_site_request(WP_REST_Request $request): bool {
		if ( in_array($request->get_method(), ['GET', 'HEAD', 'OPTIONS'], true) ) {
			return true;
		}

		$source = (string) $request->get_header('origin');
		if ( '' === $source || 'null' === $source ) {
			$source = (string) $request->get_header('referer');
		}

		if ( '' === $source ) {
			return false;
		}

		$origin = self::normalize_origin($source);
		if ( null === $origin ) {
			return false;
		}

		$allowed = [self::normalize_origin(home_url()), self::normalize_origin(site_url())];

		/**
		 * Filters additional allowed origins (e.g. "https://www.example.com") for state-changing requests.
		 *
		 * @param string[] $origins Extra origins.
		 */
		foreach ( (array) apply_filters('basemgmt_allowed_origins', []) as $extra ) {
			$allowed[] = is_string($extra) ? self::normalize_origin($extra) : null;
		}

		return in_array($origin, $allowed, true);
	}

	/** Returns "scheme://host:port" (lowercase, default ports filled in) or null. */
	private static function normalize_origin(string $url): ?string {
		$parts = wp_parse_url($url);
		if ( ! is_array($parts) || empty($parts['scheme']) || empty($parts['host']) ) {
			return null;
		}

		$scheme = strtolower($parts['scheme']);
		if ( ! in_array($scheme, ['http', 'https'], true) ) {
			return null;
		}

		$port = isset($parts['port']) ? (int) $parts['port'] : ('https' === $scheme ? 443 : 80);
		return $scheme . '://' . strtolower($parts['host']) . ':' . $port;
	}

	/**
	 * Nonce check for state-changing panel actions.
	 */
	protected function require_panel_nonce(WP_REST_Request $request): bool|\WP_Error {
		$nonce = (string) ($request->get_param('nonce') ?? '');
		if ( ! wp_verify_nonce($nonce, 'bm_panel') ) {
			return new \WP_Error('bm_invalid_nonce', __('Nieprawidłowy token. Odśwież stronę.', 'basemgmt'), ['status' => 403]);
		}

		return true;
	}

	// ── Response helpers ──────────────────────────────────────────────────────

	protected function ok(array $data = [], int $status = 200): WP_REST_Response {
		return new WP_REST_Response($data, $status);
	}

	protected function error(string $code, string $message, int $status = 400): \WP_Error {
		return new \WP_Error($code, $message, ['status' => $status]);
	}
}
