<?php

declare(strict_types=1);

namespace BaseMgmt\Admin\Pages;

use BaseMgmt\Admin\AdminMenu;
use BaseMgmt\Auth\Capabilities;
use BaseMgmt\Modules\Camps\CampRepository;
use BaseMgmt\Modules\Schedule\PlanTemplateRepository;
use BaseMgmt\Modules\Schedule\ScheduleRepository;

defined('ABSPATH') || exit;

/**
 * Admin page for Plan dnia (Day Schedule) module.
 */
final class SchedulePage {

	public function render(): void {
		Capabilities::require_admin();

		$action = sanitize_key($_GET['bm_action'] ?? '');
		$id     = (int) ($_GET['id'] ?? 0);
		$date   = sanitize_text_field($_GET['date'] ?? '');

		match ($action) {
			'edit'   => $this->render_edit($id),
			'new'    => $this->render_edit(0, $date),
			default  => $this->render_list(),
		};
	}

	private function render_list(): void {
		$filter_date = sanitize_text_field($_GET['filter_date'] ?? '');
		$headers     = ScheduleRepository::get_all_headers(
			$filter_date ? ['date' => $filter_date] : []
		);
		$templates   = PlanTemplateRepository::get_all();

		include BASEMGMT_DIR . 'templates/admin/schedule/list.php';
	}

	private function render_edit(int $id, string $default_date = ''): void {
		$header    = $id ? ScheduleRepository::get_header($id) : null;
		$items     = $id ? ScheduleRepository::get_items($id) : [];
		$all_camps = CampRepository::get_all(['status' => 'active']);
		$assigned  = $id ? ScheduleRepository::get_assigned_camps($id) : [];
		$date      = $header ? $header->plan_date : ($default_date ?: gmdate('Y-m-d'));

		$categories = ScheduleRepository::CATEGORIES;

		include BASEMGMT_DIR . 'templates/admin/schedule/edit.php';
	}

	// ── Form handlers ─────────────────────────────────────────────────────────

	public function handle_save(): void {
		Capabilities::require_admin();
		check_admin_referer('bm_save_schedule');

		$id        = (int) ($_POST['plan_id'] ?? 0);
		$plan_date = sanitize_text_field($_POST['plan_date'] ?? '');
		$is_global = (int) ($_POST['is_global'] ?? 1);
		$status    = sanitize_key($_POST['plan_status'] ?? ScheduleRepository::PLAN_ACTIVE);
		$title     = sanitize_text_field($_POST['plan_title'] ?? '');

		$plan_date = (string) \BaseMgmt\Core\Validator::date($plan_date);
		if ( ! $id && $plan_date === '' ) {
			AdminMenu::set_notice(__('Podaj poprawną datę planu.', 'basemgmt'), 'error');
			wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule'));
			exit;
		}

		if ( $id ) {
			ScheduleRepository::update_header($id, [
				'title'     => $title,
				'is_global' => $is_global,
				'status'    => $status,
			]);
		} else {
			$id = ScheduleRepository::create_header([
				'plan_date'  => $plan_date,
				'title'      => $title,
				'is_global'  => $is_global,
				'status'     => $status,
				'created_by' => get_current_user_id(),
			]);
		}

		if ( ! $is_global ) {
			$camp_ids = array_map('intval', (array) ($_POST['camp_ids'] ?? []));
			ScheduleRepository::assign_camps($id, $camp_ids);
		} else {
			ScheduleRepository::assign_camps($id, []);
		}

		AdminMenu::set_notice(__('Plan dnia zapisany.', 'basemgmt'));
		wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule&bm_action=edit&id=' . $id));
		exit;
	}

	public function handle_delete(): void {
		Capabilities::require_admin();
		$id = (int) ($_GET['id'] ?? 0);
		check_admin_referer('bm_delete_plan_' . $id);
		if ( $id ) ScheduleRepository::delete_header($id);
		AdminMenu::set_notice(__('Plan dnia usunięty.', 'basemgmt'));
		wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule'));
		exit;
	}

	public function handle_save_item(): void {
		Capabilities::require_admin();
		check_admin_referer('bm_save_plan_item');

		$plan_id  = (int) ($_POST['plan_id']  ?? 0);
		$item_id  = (int) ($_POST['item_id']  ?? 0);
		$user_id  = get_current_user_id();

		$category   = \BaseMgmt\Core\Validator::whitelist(sanitize_key($_POST['category'] ?? ''), array_keys(ScheduleRepository::CATEGORIES), ScheduleRepository::CAT_INNE);
		$title      = sanitize_text_field($_POST['item_title'] ?? '');
		$time_from  = trim((string) ($_POST['time_from'] ?? ''));
		$time_to    = trim((string) ($_POST['time_to'] ?? ''));
		$error      = '';
		if ( $title === '' ) {
			$error = __('Podaj tytuł pozycji.', 'basemgmt');
		} elseif ( $time_from !== '' && ! \BaseMgmt\Core\Validator::time($time_from) ) {
			$error = __('Nieprawidłowa godzina początkowa.', 'basemgmt');
		} elseif ( $time_to !== '' && ! \BaseMgmt\Core\Validator::time($time_to) ) {
			$error = __('Nieprawidłowa godzina końcowa.', 'basemgmt');
		} elseif ( $time_from !== '' && $time_to !== '' && $time_to < $time_from ) {
			$error = __('Godzina końcowa nie może być wcześniejsza niż początkowa.', 'basemgmt');
		}
		if ( $error ) {
			AdminMenu::set_notice($error, 'error');
			wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule&bm_action=edit&id=' . $plan_id));
			exit;
		}

		$data = [
			'plan_id'          => $plan_id,
			'time_from'        => $time_from,
			'time_to'          => $time_to,
			'title'            => $title,
			'description'      => sanitize_textarea_field($_POST['description']  ?? ''),
			'category'         => $category,
			'item_status'      => sanitize_key($_POST['item_status']             ?? ScheduleRepository::ITEM_ACTIVE),
			'is_mandatory'     => (int) ($_POST['is_mandatory']                  ?? 0),
			'sort_order'       => (int) ($_POST['sort_order']                    ?? 0),
			'is_new_today'     => (int) ($_POST['is_new_today']                  ?? 0),
			'is_updated_today' => (int) ($_POST['is_updated_today']              ?? 0),
		];

		if ( $item_id ) {
			ScheduleRepository::update_item($item_id, $data, $user_id);
		} else {
			ScheduleRepository::create_item($data);
		}

		AdminMenu::set_notice(__('Pozycja planu zapisana.', 'basemgmt'));
		wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule&bm_action=edit&id=' . $plan_id));
		exit;
	}

	public function handle_delete_item(): void {
		Capabilities::require_admin();
		$item_id = (int) ($_GET['item_id'] ?? 0);
		$plan_id = (int) ($_GET['plan_id'] ?? 0);
		check_admin_referer('bm_delete_item_' . $item_id);
		if ( $item_id ) ScheduleRepository::delete_item($item_id);
		AdminMenu::set_notice(__('Pozycja usunięta.', 'basemgmt'));
		wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule&bm_action=edit&id=' . $plan_id));
		exit;
	}

	public function handle_copy(): void {
		Capabilities::require_admin();
		check_admin_referer('bm_copy_plan');
		$from    = sanitize_text_field($_POST['copy_from'] ?? '');
		$to      = sanitize_text_field($_POST['copy_to']   ?? '');
		$user_id = get_current_user_id();
		$from = (string) \BaseMgmt\Core\Validator::date($from);
		$to   = (string) \BaseMgmt\Core\Validator::date($to);
		if ( $from === '' || $to === '' ) {
			AdminMenu::set_notice(__('Podaj poprawne daty kopiowania.', 'basemgmt'), 'error');
			wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule'));
			exit;
		}
		$new_id = ScheduleRepository::copy_from_date($from, $to, $user_id);
		if ( $new_id ) {
			AdminMenu::set_notice(__('Plan skopiowany.', 'basemgmt'));
			wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule&bm_action=edit&id=' . $new_id));
		} else {
			AdminMenu::set_notice(__('Nie znaleziono planu dla podanej daty lub plan na docelowy dzień już istnieje.', 'basemgmt'), 'error');
			wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule'));
		}
		exit;
	}

	/**
	 * Bulk-create plans for every day in a date range, optionally from a template or another day.
	 */
	public function handle_bulk_create(): void {
		Capabilities::require_admin();
		check_admin_referer('bm_bulk_create_plans');

		$date_from     = sanitize_text_field($_POST['bulk_date_from'] ?? '');
		$date_to       = sanitize_text_field($_POST['bulk_date_to']   ?? '');
		$title_tpl     = sanitize_text_field($_POST['bulk_title']     ?? '');
		$is_global     = (int) ($_POST['bulk_is_global'] ?? 1);
		$source_mode   = sanitize_key($_POST['bulk_source_mode'] ?? 'empty');
		$template_id   = (int) ($_POST['bulk_template_id'] ?? 0);
		$source_date   = sanitize_text_field($_POST['bulk_source_date'] ?? '');
		$existing_mode = sanitize_key($_POST['bulk_existing_mode'] ?? 'skip');
		$user_id       = get_current_user_id();

		$date_from = (string) \BaseMgmt\Core\Validator::date($date_from);
		$date_to   = (string) \BaseMgmt\Core\Validator::date($date_to);
		if ( $date_from === '' || $date_to === '' ) {
			AdminMenu::set_notice(__('Podaj poprawny zakres dat.', 'basemgmt'), 'error');
			wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule'));
			exit;
		}

		$ts_from = strtotime($date_from);
		$ts_to   = strtotime($date_to);

		if ( $ts_from > $ts_to ) {
			AdminMenu::set_notice(__('Data początkowa musi być przed datą końcową.', 'basemgmt'), 'error');
			wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule'));
			exit;
		}

		// Limit range to 90 days to prevent abuse.
		$max_days  = 90;
		$num_days  = (int) round(($ts_to - $ts_from) / DAY_IN_SECONDS) + 1;
		if ( $num_days > $max_days ) {
			AdminMenu::set_notice(
				sprintf(__('Zakres dat może wynosić maksymalnie %d dni.', 'basemgmt'), $max_days),
				'error'
			);
			wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule'));
			exit;
		}

		$source_plan = null;
		if ( $source_mode === 'template' && ! $template_id ) {
			AdminMenu::set_notice(__('Wybierz szablon planu.', 'basemgmt'), 'error');
			wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule'));
			exit;
		}

		if ( $source_mode === 'date' ) {
			if ( ! $source_date ) {
				AdminMenu::set_notice(__('Wskaż dzień źródłowy.', 'basemgmt'), 'error');
				wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule'));
				exit;
			}

			$source_plan = ScheduleRepository::get_header_for_date($source_date);
			if ( ! $source_plan ) {
				AdminMenu::set_notice(__('Nie znaleziono planu dla wskazanego dnia źródłowego.', 'basemgmt'), 'error');
				wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule'));
				exit;
			}
		}

		$created = 0;
		$skipped = 0;
		$updated = 0;
		$added_items = 0;

		for ( $ts = $ts_from; $ts <= $ts_to; $ts += DAY_IN_SECONDS ) {
			$date = gmdate('Y-m-d', $ts);

			if ( $source_mode === 'date' && $source_plan && $date === $source_date ) {
				continue;
			}

			$title = $title_tpl
				? sprintf('%s %s', $title_tpl, date_i18n('d.m.Y', $ts))
				: sprintf(__('Plan dnia %s', 'basemgmt'), date_i18n('d.m.Y', $ts));
			$new_title = $title;
			$new_is_global = $is_global;
			if ( $source_mode === 'date' && $source_plan ) {
				$new_title = ! $title_tpl ? (string) $source_plan->title : $title;
				$new_is_global = (int) $source_plan->is_global;
			}

			$existing = ScheduleRepository::get_header_for_date($date);
			if ( $existing && $existing_mode === 'skip' ) {
				$skipped++;
				continue;
			}

			$target_id = $existing
				? (int) $existing->id
				: ScheduleRepository::create_header([
					'plan_date'  => $date,
					'title'      => $new_title,
					'is_global'  => $new_is_global,
					'status'     => ScheduleRepository::PLAN_ACTIVE,
					'created_by' => $user_id,
				]);

			if ( ! $target_id ) {
				continue;
			}

			if ( ! $existing ) {
				$created++;
			} else {
				$updated++;
			}

			if ( $source_mode === 'empty' ) {
				if ( $existing_mode === 'replace' ) {
					ScheduleRepository::update_header($target_id, [
						'title'     => $title,
						'is_global' => $is_global,
						'status'    => ScheduleRepository::PLAN_ACTIVE,
					]);
					ScheduleRepository::assign_camps($target_id, []);
					ScheduleRepository::delete_items_for_plan($target_id);
				}
				continue;
			}

			if ( $source_mode === 'template' ) {
				$added_items += PlanTemplateRepository::apply_to_plan(
					$template_id,
					$target_id,
					$existing_mode === 'replace',
					$existing_mode === 'missing'
				);
				continue;
			}

			if ( ! $source_plan ) {
				continue;
			}

			if ( $existing_mode === 'replace' || ! $existing ) {
				ScheduleRepository::update_header($target_id, [
					'title'     => $source_plan->title,
					'is_global' => (int) $source_plan->is_global,
					'status'    => ScheduleRepository::PLAN_ACTIVE,
				]);
				ScheduleRepository::assign_camps(
					$target_id,
					$source_plan->is_global ? [] : ScheduleRepository::get_assigned_camps((int) $source_plan->id)
				);
			}

			$added_items += ScheduleRepository::copy_items_from_plan(
				(int) $source_plan->id,
				$target_id,
				$existing_mode === 'replace',
				$existing_mode === 'missing'
			);
		}

		AdminMenu::set_notice(
			sprintf(
				__('Utworzono %d planów, zaktualizowano %d, dodano %d pozycji i pominięto %d dni.', 'basemgmt'),
				$created,
				$updated,
				$added_items,
				$skipped
			)
		);
		wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule'));
		exit;
	}

	public function handle_reset_flags(): void {
		Capabilities::require_admin();
		$plan_id = (int) ($_GET['plan_id'] ?? 0);
		check_admin_referer('bm_reset_flags_' . $plan_id);
		if ( $plan_id ) ScheduleRepository::reset_daily_flags($plan_id);
		AdminMenu::set_notice(__('Flagi zmian zresetowane.', 'basemgmt'));
		wp_safe_redirect(admin_url('admin.php?page=basemgmt-schedule&bm_action=edit&id=' . $plan_id));
		exit;
	}
}
