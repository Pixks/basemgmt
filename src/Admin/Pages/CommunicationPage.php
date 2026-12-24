<?php

declare(strict_types=1);

namespace BaseMgmt\Admin\Pages;

use BaseMgmt\Admin\AdminMenu;
use BaseMgmt\Auth\Capabilities;
use BaseMgmt\Modules\Camps\CampRepository;
use BaseMgmt\Modules\Communication\ConversationRepository;

defined('ABSPATH') || exit;

/**
 * Admin page for Komunikacja (Communication) module.
 */
final class CommunicationPage {

	public function render(): void {
		Capabilities::require_admin();

		$action    = sanitize_key($_GET['bm_action'] ?? '');
		$thread_id = (int) ($_GET['id'] ?? 0);

		match ($action) {
			'view'  => $this->render_view($thread_id),
			'new'   => $this->render_new(),
			default => $this->render_list(),
		};
	}

	private function render_new(): void {
		$all_camps = CampRepository::get_all(['status' => 'active']);
		$priorities= ConversationRepository::PRIORITIES;
		include BASEMGMT_DIR . 'templates/admin/communication/new.php';
	}

	private function render_list(): void {
		$filter_camp   = (int) ($_GET['filter_camp']   ?? 0);
		$filter_status = sanitize_key($_GET['filter_status'] ?? 'all');
		$filter_unread = (bool) ($_GET['filter_unread'] ?? false);

		$filters = [];
		if ( $filter_camp )   $filters['camp_id']      = $filter_camp;
		if ( $filter_status !== 'all' ) $filters['status'] = $filter_status;
		if ( $filter_unread ) $filters['unread_admin']  = true;

		$threads   = ConversationRepository::get_all_threads($filters);
		$all_camps = CampRepository::get_all();
		$statuses  = ConversationRepository::STATUSES;
		$priorities= ConversationRepository::PRIORITIES;

		include BASEMGMT_DIR . 'templates/admin/communication/list.php';
	}

	private function render_view(int $thread_id): void {
		$thread = ConversationRepository::get_thread($thread_id);
		if ( ! $thread ) {
			AdminMenu::set_notice(__('Wątek nie znaleziony.', 'basemgmt'), 'error');
			wp_safe_redirect(admin_url('admin.php?page=basemgmt-communication'));
			exit;
		}

		// Mark as read for admin.
		ConversationRepository::mark_read_admin($thread_id);

		$messages  = ConversationRepository::get_messages($thread_id);
		$all_camps = CampRepository::get_all();
		$statuses  = ConversationRepository::STATUSES;
		$priorities= ConversationRepository::PRIORITIES;
		$wp_users  = get_users(['role__in' => ['administrator', 'editor'], 'number' => 50]);

		include BASEMGMT_DIR . 'templates/admin/communication/view.php';
	}

	// ── Form handlers ─────────────────────────────────────────────────────────

	public function handle_create_thread(): void {
		Capabilities::require_admin();
		check_admin_referer('bm_create_thread');

		$camp_id  = (int) ($_POST['camp_id']  ?? 0);
		$subject  = sanitize_text_field($_POST['subject']  ?? '');
		$content  = wp_kses_post(wp_unslash($_POST['content'] ?? ''));
		$priority = sanitize_key($_POST['priority'] ?? ConversationRepository::PRIORITY_NORMAL);
		$is_urgent = (int) ($_POST['is_urgent'] ?? 0);

		if ( ! $camp_id || ! $subject || ! $content ) {
			AdminMenu::set_notice(__('Obóz, temat i treść wiadomości są wymagane.', 'basemgmt'), 'error');
			wp_safe_redirect(admin_url('admin.php?page=basemgmt-communication&bm_action=new'));
			exit;
		}

		$thread_id = ConversationRepository::create_thread([
			'camp_id'      => $camp_id,
			'subject'      => $subject,
			'priority'     => $priority,
			'is_urgent'    => $is_urgent,
			'unread_admin' => 0,
			'unread_camp'  => 1,
		]);

		if ( ! $thread_id ) {
			AdminMenu::set_notice(__('Błąd tworzenia wątku.', 'basemgmt'), 'error');
			wp_safe_redirect(admin_url('admin.php?page=basemgmt-communication&bm_action=new'));
			exit;
		}

		ConversationRepository::add_message([
			'thread_id'   => $thread_id,
			'author_type' => 'admin',
			'author_id'   => get_current_user_id(),
			'content'     => $content,
		]);

		AdminMenu::set_notice(__('Wiadomość wysłana do obozu.', 'basemgmt'));
		wp_safe_redirect(admin_url('admin.php?page=basemgmt-communication&bm_action=view&id=' . $thread_id));
		exit;
	}

	public function handle_reply(): void {
		Capabilities::require_admin();
		check_admin_referer('bm_admin_reply');

		$thread_id = (int) ($_POST['thread_id'] ?? 0);
		$content   = wp_kses_post(wp_unslash($_POST['content'] ?? ''));

		if ( ! $thread_id || ! $content ) {
			AdminMenu::set_notice(__('Treść wiadomości jest wymagana.', 'basemgmt'), 'error');
			wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=basemgmt-communication'));
			exit;
		}

		$thread = ConversationRepository::get_thread($thread_id);
		if ( ! $thread ) {
			AdminMenu::set_notice(__('Wątek nie znaleziony.', 'basemgmt'), 'error');
			wp_safe_redirect(admin_url('admin.php?page=basemgmt-communication'));
			exit;
		}

		ConversationRepository::add_message([
			'thread_id'   => $thread_id,
			'author_type' => 'admin',
			'author_id'   => get_current_user_id(),
			'content'     => $content,
		]);

		AdminMenu::set_notice(__('Odpowiedź wysłana.', 'basemgmt'));
		wp_safe_redirect(admin_url('admin.php?page=basemgmt-communication&bm_action=view&id=' . $thread_id));
		exit;
	}

	public function handle_update_thread(): void {
		Capabilities::require_admin();
		check_admin_referer('bm_update_thread');

		$thread_id = (int) ($_POST['thread_id'] ?? 0);
		if ( ! $thread_id ) {
			wp_safe_redirect(admin_url('admin.php?page=basemgmt-communication'));
			exit;
		}

		$status   = sanitize_key($_POST['status'] ?? '');
		$priority = sanitize_key($_POST['priority'] ?? '');
		$update   = [
			'is_urgent'   => (int) ($_POST['is_urgent'] ?? 0),
			'assigned_to' => (int) ($_POST['assigned_to'] ?? 0) ?: null,
		];
		if ( isset(ConversationRepository::STATUSES[ $status ]) ) {
			$update['status'] = $status;
		}
		if ( isset(ConversationRepository::PRIORITIES[ $priority ]) ) {
			$update['priority'] = $priority;
		}
		ConversationRepository::update_thread($thread_id, $update);

		AdminMenu::set_notice(__('Wątek zaktualizowany.', 'basemgmt'));
		wp_safe_redirect(admin_url('admin.php?page=basemgmt-communication&bm_action=view&id=' . $thread_id));
		exit;
	}
}
