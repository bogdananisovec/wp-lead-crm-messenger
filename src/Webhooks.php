<?php

namespace LeadCRM;

final class Webhooks
{
	private $repository;
	private $telegram;
	private $max;
	private $forum;
	private $gudok;

	public function __construct(Repository $repository, Telegram $telegram, MaxClient $max, ManagerForum $forum, Gudok $gudok)
	{
		$this->repository = $repository;
		$this->telegram   = $telegram;
		$this->max        = $max;
		$this->forum      = $forum;
		$this->gudok      = $gudok;
	}

	public function boot(): void
	{
		add_action('rest_api_init', array($this, 'register_routes'));
	}

	public function register_routes(): void
	{
		register_rest_route('lead-crm/v1', '/telegram', array(
			'methods'             => 'POST',
			'callback'            => array($this, 'telegram'),
			'permission_callback' => array($this, 'telegram_permission'),
		));
		register_rest_route('lead-crm/v1', '/max', array(
			'methods'             => 'POST',
			'callback'            => array($this, 'max'),
			'permission_callback' => array($this, 'max_permission'),
		));
		register_rest_route('lead-crm/v1', '/diagnostics', array(
			'methods'             => 'GET',
			'callback'            => array($this, 'diagnostics'),
			'permission_callback' => array($this, 'telegram_permission'),
		));
		register_rest_route('lead-crm/v1', '/leads', array(
			'methods'             => 'POST',
			'callback'            => array($this, 'create_lead'),
			'permission_callback' => array($this, 'api_permission'),
		));
		register_rest_route('lead-crm/v1', '/gudok', array(
			'methods'             => 'POST',
			'callback'            => array($this, 'gudok'),
			'permission_callback' => array($this, 'gudok_permission'),
		));
	}

	public function telegram_permission(\WP_REST_Request $request): bool
	{
		if (Settings::is_relay() && RelayEndpoints::verify($request)) {
			return true;
		}
		$configured = trim((string) Settings::value('telegram_webhook_key'));
		$provided   = (string) $request->get_param('key');

		return '' !== $configured && '' !== $provided && hash_equals($configured, $provided);
	}

	public function max_permission(\WP_REST_Request $request): bool
	{
		if (Settings::is_relay() && RelayEndpoints::verify($request)) {
			return true;
		}
		$configured = trim((string) Settings::value('max_webhook_secret'));
		$provided   = (string) $request->get_header('x-max-bot-api-secret');

		return '' !== $configured && '' !== $provided && hash_equals($configured, $provided);
	}

	public function api_permission(\WP_REST_Request $request): bool
	{
		$configured = trim((string) Settings::value('public_api_key'));
		$provided   = (string) $request->get_header('x-lead-crm-key');

		return '' !== $configured && '' !== $provided && hash_equals($configured, $provided);
	}

	public function gudok_permission(\WP_REST_Request $request): bool
	{
		return Settings::is_relay() && RelayEndpoints::verify($request);
	}

	public function telegram(\WP_REST_Request $request): \WP_REST_Response
	{
		if (empty(Settings::value('enabled'))) {
			return new \WP_REST_Response(array('ok' => true, 'disabled' => true), 200);
		}
		$update = json_decode($request->get_body(), true);
		if (!is_array($update)) {
			return new \WP_REST_Response(array('ok' => false, 'error' => 'bad_json'), 400);
		}

		if (!empty($update['callback_query']) && is_array($update['callback_query'])) {
			$this->forum->process_callback($update['callback_query']);
			return new \WP_REST_Response(array('ok' => true, 'type' => 'callback'), 200);
		}

		$message = isset($update['message']) && is_array($update['message']) ? $update['message'] : array();
		if (!$message) {
			return new \WP_REST_Response(array('ok' => true, 'ignored' => true), 200);
		}

		$chat = isset($message['chat']) && is_array($message['chat']) ? $message['chat'] : array();
		$text = trim((string) ($message['text'] ?? ''));

		if ('supergroup' === ($chat['type'] ?? '') && preg_match('/^\/crm_register(?:@\w+)?\s+(lcsite1\.[A-Za-z0-9_-]+\.[a-f0-9]{64})$/i', $text, $matches)) {
			$registration = RelayAuth::parse_registration_token($matches[1], (string) Settings::value('worker_registration_secret'));
			if ($registration && $registration['site_key'] === Settings::value('site_key', 'main')) {
				$settings = Settings::get();
				$settings['manager_group_id'] = sanitize_text_field((string) ($chat['id'] ?? ''));
				$settings['manager_group_title'] = sanitize_text_field((string) ($chat['title'] ?? ''));
				Settings::save($settings);
			}
			return new \WP_REST_Response(array('ok' => true, 'type' => 'register'), 200);
		}

		if ('supergroup' === ($chat['type'] ?? '') && preg_match('/^\/crm_connect(?:@\w+)?\s+([a-z0-9-]+)$/i', $text, $matches)) {
			if (strtolower($matches[1]) === Settings::value('site_key', 'main')) {
				$settings                        = Settings::get();
				$settings['manager_group_id']    = sanitize_text_field((string) ($chat['id'] ?? ''));
				$settings['manager_group_title'] = sanitize_text_field((string) ($chat['title'] ?? ''));
				Settings::save($settings);
				$this->forum->send_telegram_chat((string) $chat['id'], '✅ CRM-группа подключена к сайту ' . $settings['site_key'] . '.');
			}
			return new \WP_REST_Response(array('ok' => true, 'type' => 'connect'), 200);
		}

		if ($this->forum->process_manager_message($message)) {
			return new \WP_REST_Response(array('ok' => true, 'type' => 'manager_message'), 200);
		}

		if ('private' !== ($chat['type'] ?? 'private')) {
			return new \WP_REST_Response(array('ok' => true, 'ignored' => true), 200);
		}

		if (preg_match('/^\/start(?:@\w+)?\s+([A-Za-z0-9_-]+)$/', $text, $matches)) {
			$lead_id = $this->repository->find_by_payload($matches[1]);
			if ($lead_id) {
				$activated = $this->repository->activate_pending($lead_id);
				if (is_wp_error($activated)) {
					return new \WP_REST_Response(array('ok' => false, 'error' => 'activation_failed'), 503);
				}
				$this->forum->bind_telegram($lead_id, $message);
				$this->forum->send_telegram_chat((string) $chat['id'], "Заявка подключена. Менеджер ответит вам здесь.\n\n" . $this->repository->summary($lead_id), $lead_id);
			} else {
				$this->forum->send_telegram_chat((string) $chat['id'], __('Заявка не найдена или ссылка устарела.', 'lead-crm-messenger'));
			}
			return new \WP_REST_Response(array('ok' => true, 'type' => 'start'), 200);
		}

		$chat_id = sanitize_text_field((string) ($chat['id'] ?? ''));
		$lead_id = $this->repository->find_by_meta('_lead_crm_telegram_chat_id', $chat_id);
		if ($lead_id && '' !== $text) {
			$this->forum->client_message($lead_id, 'telegram', $text);
		}

		return new \WP_REST_Response(array('ok' => true, 'type' => $lead_id ? 'client_message' : 'unlinked'), 200);
	}

	public function max(\WP_REST_Request $request): \WP_REST_Response
	{
		if (empty(Settings::value('enabled'))) {
			return new \WP_REST_Response(array('ok' => true, 'disabled' => true), 200);
		}
		$update = json_decode($request->get_body(), true);
		if (!is_array($update)) {
			return new \WP_REST_Response(array('ok' => false, 'error' => 'bad_json'), 400);
		}

		$type = sanitize_key($update['update_type'] ?? '');
		if ('bot_started' === $type) {
			$lead_id = $this->repository->find_by_payload((string) ($update['payload'] ?? ''));
			$chat_id = sanitize_text_field((string) ($update['chat_id'] ?? ($update['user']['user_id'] ?? '')));
			if ($lead_id && $chat_id) {
				$activated = $this->repository->activate_pending($lead_id);
				if (is_wp_error($activated)) {
					return new \WP_REST_Response(array('ok' => false, 'error' => 'activation_failed'), 503);
				}
				$this->forum->bind_max($lead_id, $update);
				$this->forum->send_max_chat($chat_id, "Заявка подключена. Менеджер ответит вам здесь.\n\n" . $this->repository->summary($lead_id), $lead_id);
			}
			return new \WP_REST_Response(array('ok' => true, 'type' => 'start'), 200);
		}

		if (in_array($type, array('message_created', 'message_callback'), true)) {
			$message   = is_array($update['message'] ?? null) ? $update['message'] : array();
			$body      = is_array($message['body'] ?? null) ? $message['body'] : array();
			$recipient = is_array($message['recipient'] ?? null) ? $message['recipient'] : array();
			$chat_id   = sanitize_text_field((string) ($update['chat_id'] ?? ($recipient['chat_id'] ?? ($recipient['user_id'] ?? ''))));
			$text      = sanitize_textarea_field((string) ($body['text'] ?? ''));
			$lead_id   = $this->repository->find_by_meta('_lead_crm_max_chat_id', $chat_id);
			if ($lead_id && '' !== trim($text)) {
				$this->forum->client_message($lead_id, 'max', $text);
			}
		}

		return new \WP_REST_Response(array('ok' => true), 200);
	}

	public function create_lead(\WP_REST_Request $request): \WP_REST_Response
	{
		if (empty(Settings::value('enabled'))) {
			return new \WP_REST_Response(array('ok' => false, 'error' => 'crm_disabled'), 503);
		}
		$data = $request->get_json_params();
		$data = $this->repository->sanitize_data(is_array($data) ? $data : array());
		$id   = $this->repository->create($data);
		if (is_wp_error($id)) {
			return new \WP_REST_Response(array('ok' => false, 'error' => $id->get_error_message()), 500);
		}

		return new \WP_REST_Response(array(
			'ok'         => true,
			'lead_id'    => $id,
			'messengers' => $this->repository->messenger_links($id),
		), 201);
	}

	public function gudok(\WP_REST_Request $request): \WP_REST_Response
	{
		if (empty(Settings::value('enabled')) || empty(Settings::value('gudok_enabled'))) {
			return new \WP_REST_Response(array('ok' => true, 'disabled' => true), 200);
		}
		$data = json_decode((string) $request->get_body(), true);
		if (!is_array($data)) {
			return new \WP_REST_Response(array('ok' => false, 'error' => 'bad_json'), 400);
		}
		$result = $this->gudok->ingest($data);
		if (is_wp_error($result)) {
			$status = 'lead_crm_gudok_busy' === $result->get_error_code() ? 409 : 422;
			return new \WP_REST_Response(array('ok' => false, 'error' => $result->get_error_code()), $status);
		}

		return new \WP_REST_Response(array_merge(array('ok' => true), $result), !empty($result['created']) ? 201 : 200);
	}

	public function diagnostics(): \WP_REST_Response
	{
		$queue = (new Outbox())->counts();
		return new \WP_REST_Response(array(
			'ok'                    => true,
			'version'               => LEAD_CRM_MESSENGER_VERSION,
			'mode'                  => Settings::mode(),
			'site_key'              => Settings::value('site_key', 'main'),
			'telegram_enabled'      => (bool) Settings::value('telegram_enabled'),
			'max_enabled'           => (bool) Settings::value('max_enabled'),
			'gudok_enabled'         => (bool) Settings::value('gudok_enabled'),
			'manager_group_linked'  => '' !== (string) Settings::value('manager_group_id'),
			'manager_group_title'   => Settings::value('manager_group_title'),
			'queue'                 => $queue,
		), 200);
	}
}
