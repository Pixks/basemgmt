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
	 * Same-site check for state-changing requests. A missing Origin/Referer is
	 * accepted only together with a valid X-WP-Nonce.
	 */
	private function is_same_site_request(WP_REST_Request $request): bool {
		if ( in_array($request->get_method(), ['GET', 'HEAD', 'OPTIONS'], true) ) {
			return true;
		}

		$source = (string) $request->get_header('origin');
		if ( '' === $source ) {
			$source = (string) $request->get_header('referer');
		}

		if ( '' === $source ) {
			return (bool) wp_verify_nonce((string) $request->get_header('X-WP-Nonce'), 'wp_rest');
		}

		$host = wp_parse_url($source, PHP_URL_HOST);
		$home = wp_parse_url(home_url(), PHP_URL_HOST);
		return is_string($host) && is_string($home) && strtolower($host) === strtolower($home);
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
