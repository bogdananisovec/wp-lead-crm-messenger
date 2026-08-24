<?php

namespace LeadCRM;

final class Metrika
{
	private $outbox;

	public function __construct(Outbox $outbox)
	{
		$this->outbox = $outbox;
	}

	public function boot(): void
	{
		add_action('lead_crm_after_lead_created', array($this, 'after_lead_created'), 20, 2);
		add_action('lead_crm_status_changed', array($this, 'status_changed'), 20, 2);
	}

	public function after_lead_created(int $lead_id, array $data): void
	{
		$client_id = self::sanitize_client_id($data['metrika_client_id'] ?? '');
		if ('' !== $client_id) {
			update_post_meta($lead_id, '_lead_crm_metrika_client_id', $client_id);
		}
		$this->queue_status($lead_id, 'new');
	}

	public function status_changed(int $lead_id, string $status): void
	{
		$this->queue_status($lead_id, $status);
	}

	public function queue_status(int $lead_id, string $status)
	{
		if (!$this->ready() || !array_key_exists($status, Domain::statuses())) {
			return false;
		}
		$client_id = self::sanitize_client_id(get_post_meta($lead_id, '_lead_crm_metrika_client_id', true));
		$target = self::target_for_status($status);
		if ('' === $client_id || '' === $target) {
			return false;
		}

		$sent = get_post_meta($lead_id, '_lead_crm_metrika_sent', true);
		$sent = is_array($sent) ? $sent : array();
		if (!empty($sent[$status])) {
			return true;
		}
		$effect = 'metrika_status_' . $status;
		if ($this->outbox->has_active('metrika', 'offlineConversion', $lead_id, $effect)) {
			return true;
		}

		$result = $this->outbox->enqueue('metrika', 'offlineConversion', array(
			'counter_id' => (string) Settings::value('metrika_counter_id'),
			'client_id'  => $client_id,
			'target'     => $target,
			'date_time'  => max(1, time() - 1),
		), array(
			'effect'  => $effect,
			'lead_id' => $lead_id,
			'status'  => $status,
			'target'  => $target,
		));
		if (is_wp_error($result)) {
			update_post_meta($lead_id, '_lead_crm_metrika_error', $result->get_error_message());
		}

		return $result;
	}

	public function handle_relay_result(array $job, bool $ok, array $result, string $error = ''): bool
	{
		if ('metrika' !== ($job['channel'] ?? '') || 'offlineConversion' !== ($job['operation'] ?? '')) {
			return false;
		}
		$context = is_array($job['context'] ?? null) ? $job['context'] : array();
		$lead_id = (int) ($context['lead_id'] ?? 0);
		$status = sanitize_key((string) ($context['status'] ?? ''));
		if (!$lead_id || !array_key_exists($status, Domain::statuses())) {
			return false;
		}
		if (!$ok) {
			update_post_meta($lead_id, '_lead_crm_metrika_error', sanitize_textarea_field($error));
			return true;
		}

		$sent = get_post_meta($lead_id, '_lead_crm_metrika_sent', true);
		$sent = is_array($sent) ? $sent : array();
		$sent[$status] = array(
			'target'    => sanitize_key((string) ($context['target'] ?? '')),
			'upload_id' => absint($result['upload_id'] ?? 0),
			'time'      => current_time('mysql'),
		);
		update_post_meta($lead_id, '_lead_crm_metrika_sent', $sent);
		delete_post_meta($lead_id, '_lead_crm_metrika_error');

		return true;
	}

	public function ready(): bool
	{
		return Settings::is_relay()
			&& !empty(Settings::value('metrika_enabled'))
			&& '' !== (string) Settings::value('metrika_counter_id')
			&& '' !== trim((string) Settings::value('worker_url'));
	}

	public static function target_for_status(string $status): string
	{
		return preg_replace('/[^A-Za-z0-9_-]/', '', (string) Settings::value('metrika_goal_' . $status));
	}

	public static function sanitize_client_id($value): string
	{
		$value = trim((string) $value);

		return preg_match('/^[A-Za-z0-9._-]{1,128}$/', $value) ? $value : '';
	}
}
