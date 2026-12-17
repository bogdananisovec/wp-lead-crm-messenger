<?php

namespace LeadCRM;

final class RelayEndpoints
{
	private $outbox;
	private $processor;

	public function __construct(Outbox $outbox, RelayResultProcessor $processor)
	{
		$this->outbox = $outbox;
		$this->processor = $processor;
	}

	public function boot(): void
	{
		add_action('rest_api_init', array($this, 'register_routes'));
	}

	public function register_routes(): void
	{
		register_rest_route('lead-crm/v1', '/relay/lease', array(
			'methods' => 'POST', 'callback' => array($this, 'lease'), 'permission_callback' => array($this, 'permission'),
		));
		register_rest_route('lead-crm/v1', '/relay/result', array(
			'methods' => 'POST', 'callback' => array($this, 'result'), 'permission_callback' => array($this, 'permission'),
		));
		register_rest_route('lead-crm/v1', '/relay/diagnostics', array(
			'methods' => 'GET', 'callback' => array($this, 'diagnostics'), 'permission_callback' => array($this, 'permission'),
		));
	}

	public function permission(\WP_REST_Request $request): bool
	{
		return self::verify($request);
	}

	public static function verify(\WP_REST_Request $request): bool
	{
		$body = (string) $request->get_body();
		if (strlen($body) > 65536) {
			return false;
		}
		$site = sanitize_key((string) $request->get_header('x-lead-crm-site'));
		$timestamp = (int) $request->get_header('x-lead-crm-timestamp');
		$signature = strtolower((string) $request->get_header('x-lead-crm-signature'));
		if ($site !== (string) Settings::value('site_key', 'main')) {
			return false;
		}
		$path = '/wp-json' . $request->get_route();

		return RelayAuth::verify_request(Settings::relay_site_secret(), $timestamp, $request->get_method(), $path, $body, $signature);
	}

	public function lease(\WP_REST_Request $request): \WP_REST_Response
	{
		$data = json_decode((string) $request->get_body(), true);
		$limit = is_array($data) ? (int) ($data['limit'] ?? 20) : 0;
		$lease_id = is_array($data) ? sanitize_key((string) ($data['lease_id'] ?? '')) : '';
		if ($limit < 1 || $limit > 20 || '' === $lease_id) {
			return new \WP_REST_Response(array('ok' => false, 'error' => 'invalid_lease'), 422);
		}
		$jobs = $this->outbox->lease($limit, $lease_id, 90);
		$public = array_map(static function (array $job): array {
			return array(
				'uuid' => $job['uuid'], 'channel' => $job['channel'], 'operation' => $job['operation'],
				'payload' => $job['payload'], 'attempts' => $job['attempts'],
			);
		}, $jobs);

		return new \WP_REST_Response(array('ok' => true, 'jobs' => $public), 200);
	}

	public function result(\WP_REST_Request $request): \WP_REST_Response
	{
		$data = json_decode((string) $request->get_body(), true);
		if (!is_array($data)) {
			return new \WP_REST_Response(array('ok' => false, 'error' => 'bad_json'), 400);
		}
		$uuid = strtolower(sanitize_text_field((string) ($data['uuid'] ?? '')));
		$lease_id = sanitize_key((string) ($data['lease_id'] ?? ''));
		$ok = !empty($data['ok']);
		$result = is_array($data['result'] ?? null) ? $data['result'] : array();
		$error = sanitize_textarea_field((string) ($data['error'] ?? ''));
		$job = $this->outbox->get($uuid);
		if (!$job) {
			return new \WP_REST_Response(array('ok' => false, 'error' => 'job_not_found'), 404);
		}
		if ('done' === $job['status'] && $ok) {
			return new \WP_REST_Response(array('ok' => true, 'duplicate' => true), 200);
		}
		if ('leased' !== $job['status'] || '' === $lease_id || !hash_equals((string) $job['lease_id'], $lease_id)) {
			return new \WP_REST_Response(array('ok' => false, 'error' => 'lease_mismatch'), 409);
		}
		if (
			!$ok
			&& 'telegram' === ($job['channel'] ?? '')
			&& 'editMessageText' === ($job['operation'] ?? '')
			&& false !== stripos($error, 'message is not modified')
		) {
			$ok = true;
			$result = array('unchanged' => true);
			$error = '';
		}
		$claim = $this->outbox->claim_result($uuid, $lease_id);
		if (null === $claim) {
			return new \WP_REST_Response(array('ok' => false, 'error' => 'lease_mismatch'), 409);
		}
		if ($ok && !$this->processor->apply($job, true, $result, '')) {
			$ok = false;
			$error = __('Не удалось применить результат провайдера.', 'lead-crm-messenger');
		} elseif (!$ok) {
			$this->processor->apply($job, false, array(), $error);
		}
		if (!$this->outbox->acknowledge($uuid, $claim, $ok, $result, $error)) {
			return new \WP_REST_Response(array('ok' => false, 'error' => 'lease_mismatch'), 409);
		}

		return new \WP_REST_Response(array('ok' => true, 'status' => $ok ? 'done' : 'retry'), 200);
	}

	public function diagnostics(): \WP_REST_Response
	{
		return new \WP_REST_Response(array(
			'ok' => true, 'version' => LEAD_CRM_MESSENGER_VERSION, 'mode' => Settings::mode(),
			'site_key' => Settings::value('site_key', 'main'), 'counts' => $this->outbox->counts(),
			'failures' => $this->outbox->recent_failures(10),
		), 200);
	}
}
