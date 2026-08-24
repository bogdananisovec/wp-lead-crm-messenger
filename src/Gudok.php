<?php

namespace LeadCRM;

final class Gudok
{
	private $repository;
	private $forum;

	public function __construct(Repository $repository, ManagerForum $forum)
	{
		$this->repository = $repository;
		$this->forum = $forum;
	}

	public function ingest(array $payload)
	{
		$call = self::sanitize_call($payload);
		if (is_wp_error($call)) {
			return $call;
		}
		$configured_project = trim((string) Settings::value('gudok_project_id'));
		if ('' !== $configured_project && !hash_equals($configured_project, $call['project_id'])) {
			return new \WP_Error('lead_crm_gudok_project', __('Звонок относится к другому проекту Gudok.', 'lead-crm-messenger'));
		}
		$existing = $this->repository->find_by_meta('_lead_crm_gudok_call_id', $call['id']);
		if ($existing) {
			return array('lead_id' => $existing, 'created' => false, 'duplicate' => true);
		}

		$lock = 'lead_crm_gudok_' . substr(hash('sha256', $call['id']), 0, 32);
		$locked_at = (int) get_option($lock, 0);
		if ($locked_at && $locked_at < time() - 60) {
			delete_option($lock);
		}
		if (!add_option($lock, time(), '', false)) {
			return new \WP_Error('lead_crm_gudok_busy', __('Звонок уже обрабатывается.', 'lead-crm-messenger'));
		}

		try {
			$existing = $this->repository->find_by_meta('_lead_crm_gudok_call_id', $call['id']);
			if ($existing) {
				return array('lead_id' => $existing, 'created' => false, 'duplicate' => true);
			}

			$match_days = (int) apply_filters('lead_crm_gudok_match_days', 30, $call);
			$lead_id = $this->repository->find_recent_by_phone($call['src'], $match_days);
			$created = false;
			if (!$lead_id) {
				$data = array(
					'name'               => self::display_phone($call['src']),
					'phone'              => self::display_phone($call['src']),
					'messenger'          => 'phone',
					'source_title'       => $call['project_title'] ?: 'Gudok',
					'lead_source'        => 'Gudok',
					'gudok_project'      => $call['project_title'],
					'gudok_channel'      => $call['adv_channel_name'],
					'gudok_region'       => $call['region'],
					'gudok_call_status'  => $call['callstatus'],
				);
				if ('' !== $call['metrika_client_id']) {
					$data['metrika_client_id'] = $call['metrika_client_id'];
				}
				$lead_id = $this->repository->create($data);
				if (is_wp_error($lead_id)) {
					return $lead_id;
				}
				$created = true;
				update_post_meta($lead_id, '_lead_crm_channel', 'phone');
			}

			$this->store_call((int) $lead_id, $call);
			$this->forum->send_to_topic((int) $lead_id, self::message($call));

			return array('lead_id' => (int) $lead_id, 'created' => $created, 'duplicate' => false);
		} finally {
			delete_option($lock);
		}
	}

	public static function sanitize_call(array $payload)
	{
		$id = preg_replace('/[^A-Za-z0-9_-]/', '', sanitize_text_field((string) ($payload['id'] ?? '')));
		$project_id = preg_replace('/[^A-Za-z0-9_-]/', '', sanitize_text_field((string) ($payload['project_id'] ?? '')));
		$src = Repository::normalize_phone((string) ($payload['src'] ?? ''));
		if ('' === $id || '' === $project_id || '' === $src) {
			return new \WP_Error('lead_crm_gudok_invalid', __('Gudok не передал ID звонка, проект или телефон клиента.', 'lead-crm-messenger'));
		}
		$status = strtoupper(trim(sanitize_text_field((string) ($payload['callstatus'] ?? ''))));
		if (!in_array($status, array('ANSWERED', 'NO ANSWER', 'BUSY'), true)) {
			$status = 'UNKNOWN';
		}
		$client_id = $payload['metrika_client_id'] ?? ($payload['client_id'] ?? ($payload['clientid'] ?? ''));

		return array(
			'id'                 => substr($id, 0, 100),
			'project_id'         => substr($project_id, 0, 100),
			'project_title'      => sanitize_text_field((string) ($payload['project_title'] ?? '')),
			'dst'                => Repository::normalize_phone((string) ($payload['dst'] ?? '')),
			'adv_channel_id'     => sanitize_text_field((string) ($payload['adv_channel_id'] ?? '')),
			'adv_channel_name'   => sanitize_text_field((string) ($payload['adv_channel_name'] ?? '')),
			'src'                => $src,
			'duration'           => max(0, (int) ($payload['duration'] ?? 0)),
			'billsec'            => max(0, (int) ($payload['billsec'] ?? 0)),
			'callstatus'         => $status,
			'date'               => sanitize_text_field((string) ($payload['date'] ?? '')),
			'region'             => sanitize_text_field((string) ($payload['region'] ?? '')),
			'call_number'        => max(0, (int) ($payload['call_number'] ?? 0)),
			'audio'              => esc_url_raw((string) ($payload['audio'] ?? '')),
			'metrika_client_id'  => Metrika::sanitize_client_id($client_id),
		);
	}

	private function store_call(int $lead_id, array $call): void
	{
		add_post_meta($lead_id, '_lead_crm_gudok_call_id', $call['id'], false);
		$calls = get_post_meta($lead_id, '_lead_crm_gudok_calls', true);
		$calls = is_array($calls) ? $calls : array();
		$calls[] = $call;
		update_post_meta($lead_id, '_lead_crm_gudok_calls', array_slice($calls, -100));
		update_post_meta($lead_id, '_lead_crm_gudok_last_call', $call);
		if ('' !== $call['metrika_client_id'] && '' === (string) get_post_meta($lead_id, '_lead_crm_metrika_client_id', true)) {
			update_post_meta($lead_id, '_lead_crm_metrika_client_id', $call['metrika_client_id']);
		}
		$this->repository->add_message($lead_id, 'system', self::message($call), array(
			'channel'       => 'phone',
			'gudok_call_id' => $call['id'],
		));
	}

	private static function message(array $call): string
	{
		$labels = array('ANSWERED' => 'Отвечен', 'NO ANSWER' => 'Пропущен', 'BUSY' => 'Занято', 'UNKNOWN' => 'Неизвестен');
		$lines = array(
			'☎️ Звонок Gudok',
			'Статус звонка: ' . ($labels[$call['callstatus']] ?? $call['callstatus']),
			'Клиент: ' . self::display_phone($call['src']),
			'Длительность: ' . $call['duration'] . ' сек.',
			'Разговор: ' . $call['billsec'] . ' сек.',
		);
		if ($call['adv_channel_name']) {
			$lines[] = 'Канал: ' . $call['adv_channel_name'];
		}
		if ($call['region']) {
			$lines[] = 'Регион: ' . $call['region'];
		}
		if ($call['date']) {
			$lines[] = 'Время: ' . $call['date'];
		}
		if ($call['audio']) {
			$lines[] = 'Запись: ' . $call['audio'];
		}

		return implode("\n", $lines);
	}

	private static function display_phone(string $phone): string
	{
		$phone = Repository::normalize_phone($phone);

		return '' === $phone ? '' : '+' . $phone;
	}
}
