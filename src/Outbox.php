<?php

namespace LeadCRM;

final class Outbox
{
	public const SCHEMA_VERSION = '1.0.0';
	private const MAX_ATTEMPTS = 6;

	public static function table(): string
	{
		global $wpdb;
		return $wpdb->prefix . 'lead_crm_outbox';
	}

	public static function install(): void
	{
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			uuid char(36) NOT NULL,
			channel varchar(20) NOT NULL,
			operation varchar(80) NOT NULL,
			payload longtext NOT NULL,
			context longtext NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			available_at datetime NOT NULL,
			lease_id varchar(64) NOT NULL DEFAULT '',
			lease_until datetime NULL,
			last_error text NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			KEY due_jobs (status,available_at),
			KEY lease_expiry (status,lease_until),
			KEY retention (status,updated_at)
		) {$charset};";
		dbDelta($sql);
		update_option('lead_crm_outbox_schema', self::SCHEMA_VERSION, false);
	}

	public static function maybe_install(): void
	{
		if (self::SCHEMA_VERSION !== (string) get_option('lead_crm_outbox_schema', '')) {
			self::install();
		}
	}

	public function enqueue(string $channel, string $operation, array $payload, array $context = array(), string $uuid = '')
	{
		global $wpdb;
		$uuid = $uuid ?: wp_generate_uuid4();
		if (!preg_match('/^[a-f0-9-]{36}$/i', $uuid) || !preg_match('/^(telegram|max|metrika)$/', $channel) || !preg_match('/^[A-Za-z][A-Za-z0-9.]{1,79}$/', $operation)) {
			return new \WP_Error('lead_crm_outbox_invalid', __('Некорректное задание очереди.', 'lead-crm-messenger'));
		}
		if ($this->get($uuid)) {
			return new \WP_Error('lead_crm_outbox_duplicate', __('Задание с таким UUID уже существует.', 'lead-crm-messenger'));
		}
		$now = gmdate('Y-m-d H:i:s');
		$inserted = $wpdb->insert(self::table(), array(
			'uuid' => strtolower($uuid), 'channel' => $channel, 'operation' => $operation,
			'payload' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			'context' => wp_json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			'status' => 'pending', 'attempts' => 0, 'available_at' => $now, 'lease_id' => '',
			'lease_until' => null, 'last_error' => '', 'created_at' => $now, 'updated_at' => $now,
		), array('%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s'));

		return false === $inserted ? new \WP_Error('lead_crm_outbox_insert', __('Не удалось записать задание в очередь.', 'lead-crm-messenger')) : strtolower($uuid);
	}

	public function lease(int $limit, string $lease_id, int $seconds = 60): array
	{
		global $wpdb;
		$limit = max(1, min(20, $limit));
		$seconds = max(15, min(300, $seconds));
		$lease_id = preg_replace('/[^A-Za-z0-9_-]/', '', $lease_id);
		if ('' === $lease_id) {
			return array();
		}
		$now = gmdate('Y-m-d H:i:s');
		$until = gmdate('Y-m-d H:i:s', time() + $seconds);
		$table = self::table();
		$wpdb->query($wpdb->prepare("UPDATE {$table} SET status='pending', lease_id='', lease_until=NULL, updated_at=%s WHERE status='leased' AND lease_until IS NOT NULL AND lease_until < %s", $now, $now));
		$ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE status='pending' AND available_at <= %s ORDER BY id ASC LIMIT %d", $now, $limit));
		$leased = array();
		foreach ($ids as $id) {
			$updated = $wpdb->query($wpdb->prepare("UPDATE {$table} SET status='leased', lease_id=%s, lease_until=%s, updated_at=%s WHERE id=%d AND status='pending'", $lease_id, $until, $now, (int) $id));
			if (1 === $updated) {
				$row = $this->get_by_id((int) $id);
				if ($row) {
					$leased[] = $row;
				}
			}
		}

		return $leased;
	}

	/** Rotate the lease before applying provider side effects. One callback can win. */
	public function claim_result(string $uuid, string $lease_id): ?string
	{
		global $wpdb;
		if ('' === $lease_id) {
			return null;
		}
		$claim = wp_generate_uuid4();
		$now = gmdate('Y-m-d H:i:s');
		$table = self::table();
		$updated = $wpdb->query($wpdb->prepare(
			"UPDATE {$table} SET lease_id=%s, lease_until=%s, updated_at=%s
			 WHERE uuid=%s AND status='leased' AND lease_id=%s AND lease_until >= %s",
			$claim, gmdate('Y-m-d H:i:s', time() + 300), $now, $uuid, $lease_id, $now
		));
		return 1 === $updated ? $claim : null;
	}

	public function acknowledge(string $uuid, string $lease_id, bool $ok, array $result = array(), string $error = ''): bool
	{
		global $wpdb;
		$row = $this->get($uuid);
		if (!$row) {
			return false;
		}
		if ('done' === $row['status'] && $ok) {
			return true;
		}
		if ('leased' !== $row['status'] || !hash_equals((string) $row['lease_id'], $lease_id)) {
			return false;
		}
		$now = gmdate('Y-m-d H:i:s');
		if ($ok) {
			$context = $row['context'];
			$context['provider_result'] = $result;
			return 1 === $wpdb->update(self::table(), array(
				'status' => 'done', 'context' => wp_json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
				'lease_id' => '', 'lease_until' => null, 'last_error' => '', 'updated_at' => $now,
			), array('id' => (int) $row['id'], 'status' => 'leased', 'lease_id' => $lease_id), array('%s', '%s', '%s', '%s', '%s', '%s'), array('%d', '%s', '%s'));
		}
		$attempts = (int) $row['attempts'] + 1;
		$status = $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending';
		$delays = array(30, 120, 600, 1800, 3600);
		$delay = $delays[min($attempts - 1, count($delays) - 1)];
		return 1 === $wpdb->update(self::table(), array(
			'status' => $status, 'attempts' => $attempts, 'available_at' => gmdate('Y-m-d H:i:s', time() + $delay),
			'lease_id' => '', 'lease_until' => null, 'last_error' => $this->clean_error($error), 'updated_at' => $now,
		), array('id' => (int) $row['id'], 'status' => 'leased', 'lease_id' => $lease_id), array('%s', '%d', '%s', '%s', '%s', '%s', '%s'), array('%d', '%s', '%s'));
	}

	public function retry(string $uuid): bool
	{
		global $wpdb;
		return 1 === $wpdb->update(self::table(), array(
			'status' => 'pending', 'attempts' => 0, 'available_at' => gmdate('Y-m-d H:i:s'), 'lease_id' => '',
			'lease_until' => null, 'last_error' => '', 'updated_at' => gmdate('Y-m-d H:i:s'),
		), array('uuid' => strtolower($uuid), 'status' => 'failed'), array('%s', '%d', '%s', '%s', '%s', '%s', '%s'), array('%s', '%s'));
	}

	public function get(string $uuid): ?array
	{
		global $wpdb;
		$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE uuid=%s LIMIT 1', strtolower($uuid)), ARRAY_A);
		return is_array($row) ? $this->hydrate($row) : null;
	}

	public function has_active(string $channel, string $operation, int $lead_id, string $effect): bool
	{
		global $wpdb;
		$table = self::table();
		$lead = '%"lead_id":' . $lead_id . '%';
		$effect_like = '%"effect":"' . $wpdb->esc_like($effect) . '"%';
		$count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE channel=%s AND operation=%s AND status IN ('pending','leased') AND context LIKE %s AND context LIKE %s", $channel, $operation, $lead, $effect_like));
		return (int) $count > 0;
	}

	public function counts(): array
	{
		global $wpdb;
		$rows = $wpdb->get_results('SELECT status, COUNT(*) AS total FROM ' . self::table() . ' GROUP BY status', ARRAY_A);
		$counts = array('pending' => 0, 'leased' => 0, 'done' => 0, 'failed' => 0);
		foreach ($rows as $row) {
			if (isset($counts[$row['status']])) {
				$counts[$row['status']] = (int) $row['total'];
			}
		}
		return $counts;
	}

	public function recent_failures(int $limit = 10): array
	{
		global $wpdb;
		$limit = max(1, min(20, $limit));
		$rows = $wpdb->get_results($wpdb->prepare("SELECT uuid,channel,operation,attempts,last_error,updated_at FROM " . self::table() . " WHERE status='failed' ORDER BY updated_at DESC LIMIT %d", $limit), ARRAY_A);
		return is_array($rows) ? $rows : array();
	}

	public function prune(int $days = 30): int
	{
		global $wpdb;
		$before = gmdate('Y-m-d H:i:s', time() - max(1, $days) * DAY_IN_SECONDS);
		return (int) $wpdb->query($wpdb->prepare("DELETE FROM " . self::table() . " WHERE status='done' AND updated_at < %s", $before));
	}

	public function delete_by_context(string $key, $value): int
	{
		global $wpdb;
		$needle = '%"' . $wpdb->esc_like($key) . '":' . $wpdb->esc_like(wp_json_encode($value)) . '%';
		return (int) $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . ' WHERE context LIKE %s', $needle));
	}

	private function get_by_id(int $id): ?array
	{
		global $wpdb;
		$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id=%d LIMIT 1', $id), ARRAY_A);
		return is_array($row) ? $this->hydrate($row) : null;
	}

	private function hydrate(array $row): array
	{
		$row['id'] = (int) $row['id'];
		$row['attempts'] = (int) $row['attempts'];
		$row['payload'] = json_decode((string) $row['payload'], true) ?: array();
		$row['context'] = json_decode((string) $row['context'], true) ?: array();
		return $row;
	}

	private function clean_error(string $error): string
	{
		$error = preg_replace('/bot[A-Za-z0-9:_-]+/i', 'bot[redacted]', $error);
		return function_exists('mb_substr') ? mb_substr($error, 0, 1000, 'UTF-8') : substr($error, 0, 1000);
	}
}
