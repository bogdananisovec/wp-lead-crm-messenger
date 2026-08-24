<?php

namespace LeadCRM;

final class ManagerForum
{
	private $repository;
	private $transport;
	private $outbox;

	public function __construct(Repository $repository, MessengerTransport $transport, Outbox $outbox)
	{
		$this->repository = $repository;
		$this->transport  = $transport;
		$this->outbox     = $outbox;
	}

	public function boot(): void
	{
		add_action('lead_crm_after_lead_created', array($this, 'after_lead_created'), 10, 2);
		add_filter('design_interera_lead_success_response', array($this, 'legacy_submission_response'), 100, 3);
		add_action('lead_crm_status_changed', array($this, 'status_changed'), 10, 2);
	}

	public function after_lead_created(int $lead_id, array $data): void
	{
		$this->ensure_topic($lead_id);
	}

	public function legacy_submission_response(array $response, int $lead_id, array $data = array()): array
	{
		$response['messengers']          = $this->repository->messenger_links($lead_id);
		$response['preferred_messenger'] = Domain::normalize_channel((string) ($data['messenger'] ?? ''));

		return $response;
	}

	public function ensure_topic(int $lead_id): int
	{
		$thread_id = (int) get_post_meta($lead_id, '_lead_crm_manager_thread_id', true);
		if ($thread_id) {
			return $thread_id;
		}

		$group_id = trim((string) Settings::value('manager_group_id'));
		if (!$this->transport->telegram_ready() || '' === $group_id) {
			update_post_meta($lead_id, '_lead_crm_topic_error', __('Не настроена Telegram-группа менеджеров.', 'lead-crm-messenger'));
			return 0;
		}
		if (Settings::is_relay() && $this->outbox->has_active('telegram', 'createForumTopic', $lead_id, 'topic_created')) {
			return 0;
		}

		$title  = get_the_title($lead_id);
		$name   = '#' . $lead_id . ($title ? ' — ' . $title : '');
		$result = $this->transport->create_topic($group_id, $name, array('effect' => 'topic_created', 'lead_id' => $lead_id, 'group_id' => $group_id));
		if (Settings::is_relay() && is_array($result) && !empty($result['queued'])) {
			delete_post_meta($lead_id, '_lead_crm_topic_error');
			return 0;
		}
		if (is_wp_error($result) || empty($result['message_thread_id'])) {
			update_post_meta($lead_id, '_lead_crm_topic_error', is_wp_error($result) ? $result->get_error_message() : __('Telegram не вернул ID темы.', 'lead-crm-messenger'));
			return 0;
		}

		$thread_id = (int) $result['message_thread_id'];
		update_post_meta($lead_id, '_lead_crm_manager_group_id', $group_id);
		update_post_meta($lead_id, '_lead_crm_manager_thread_id', $thread_id);
		delete_post_meta($lead_id, '_lead_crm_topic_error');

		$card = $this->transport->send_telegram($group_id, $this->card_text($lead_id), array(
			'message_thread_id' => $thread_id,
			'reply_markup'      => $this->keyboard($lead_id),
		), array('effect' => 'card_sent', 'lead_id' => $lead_id, 'group_id' => $group_id, 'thread_id' => $thread_id));
		if (!is_wp_error($card) && !empty($card['message_id'])) {
			update_post_meta($lead_id, '_lead_crm_manager_card_message_id', (int) $card['message_id']);
			$this->transport->pin_telegram($group_id, (int) $card['message_id'], array('effect' => 'card_pinned', 'lead_id' => $lead_id));
		}

		return $thread_id;
	}

	public function update_card(int $lead_id): void
	{
		$group_id  = (string) get_post_meta($lead_id, '_lead_crm_manager_group_id', true);
		$message_id = (int) get_post_meta($lead_id, '_lead_crm_manager_card_message_id', true);
		if (!$group_id || !$message_id) {
			$this->ensure_topic($lead_id);
			return;
		}

		$result = $this->transport->edit_telegram($group_id, $message_id, $this->card_text($lead_id), array(
			'reply_markup' => $this->keyboard($lead_id),
		), array('effect' => 'card_updated', 'lead_id' => $lead_id));
		if (is_wp_error($result) && false === strpos($result->get_error_message(), 'message is not modified')) {
			update_post_meta($lead_id, '_lead_crm_topic_error', $result->get_error_message());
		}
	}

	public function status_changed(int $lead_id, string $status): void
	{
		$this->update_card($lead_id);
	}

	public function process_callback(array $callback): void
	{
		$callback_id = sanitize_text_field((string) ($callback['id'] ?? ''));
		$data        = Domain::parse_callback((string) ($callback['data'] ?? ''), (string) Settings::value('callback_secret'));
		$user        = isset($callback['from']) && is_array($callback['from']) ? $callback['from'] : array();

		if (!$data || $data['site_key'] !== Settings::value('site_key', 'main')) {
			if ($callback_id) {
				$this->transport->answer_callback($callback_id, __('Эта кнопка относится к другому сайту.', 'lead-crm-messenger'), true);
			}
			return;
		}

		$lead_id = (int) $data['lead_id'];
		$post    = get_post($lead_id);
		if (!$post || Repository::POST_TYPE !== $post->post_type) {
			$this->transport->answer_callback($callback_id, __('Заявка не найдена.', 'lead-crm-messenger'), true);
			return;
		}
		$callback_message = isset($callback['message']) && is_array($callback['message']) ? $callback['message'] : array();
		$callback_chat    = isset($callback_message['chat']) && is_array($callback_message['chat']) ? $callback_message['chat'] : array();
		$stored_group     = (string) get_post_meta($lead_id, '_lead_crm_manager_group_id', true);
		$stored_thread    = (int) get_post_meta($lead_id, '_lead_crm_manager_thread_id', true);
		if (
			$stored_group !== (string) ($callback_chat['id'] ?? '')
			|| $stored_thread !== (int) ($callback_message['message_thread_id'] ?? 0)
		) {
			$this->transport->answer_callback($callback_id, __('Кнопка находится вне темы заявки.', 'lead-crm-messenger'), true);
			return;
		}

		if ('claim' === $data['action']) {
			$result = $this->repository->claim($lead_id, $user);
			$this->transport->answer_callback($callback_id, $result['message'], !$result['ok'], array('lead_id' => $lead_id));
			if ($result['ok']) {
				$this->send_to_topic($lead_id, '✅ ' . $result['message']);
			}
			return;
		}

		if (0 === strpos($data['action'], 'status_')) {
			$status      = substr($data['action'], 7);
			$telegram_id = (string) ($user['id'] ?? '');
			if (!$this->repository->manager_can_reply($lead_id, $telegram_id)) {
				$this->transport->answer_callback($callback_id, __('Сначала возьмите заявку в работу.', 'lead-crm-messenger'), true, array('lead_id' => $lead_id));
				return;
			}
			if (!$this->repository->set_status($lead_id, $status)) {
				$this->transport->answer_callback($callback_id, __('Неизвестный статус.', 'lead-crm-messenger'), true, array('lead_id' => $lead_id));
				return;
			}
			do_action('lead_crm_status_changed', $lead_id, $status);
			$this->transport->answer_callback($callback_id, __('Статус обновлён.', 'lead-crm-messenger'), false, array('lead_id' => $lead_id));
			$this->send_to_topic($lead_id, '🔄 Статус: ' . Domain::statuses()[$status]);
		}
	}

	public function process_manager_message(array $message): bool
	{
		$normalized = Domain::manager_topic_message(array('message' => $message));
		if (!$normalized) {
			return false;
		}

		$configured_group = trim((string) Settings::value('manager_group_id'));
		if ('' === $configured_group || $configured_group !== $normalized['group_id']) {
			return false;
		}

		$lead_id = $this->repository->find_by_meta(
			'_lead_crm_manager_thread_id',
			(string) $normalized['thread_id'],
			array('_lead_crm_manager_group_id' => $normalized['group_id'])
		);
		if (!$lead_id) {
			return false;
		}

		if (0 === strpos($normalized['text'], '/')) {
			return true;
		}
		if (!$this->repository->manager_can_reply($lead_id, $normalized['telegram_user_id'])) {
			$this->send_to_topic($lead_id, '⚠️ Сначала нажмите «Взять в работу». Ответ клиенту не отправлен.');
			return true;
		}

		$result = $this->send_to_client($lead_id, $normalized['text']);
		if (is_wp_error($result)) {
			$this->send_to_topic($lead_id, '❌ Не удалось отправить клиенту: ' . $result->get_error_message());
			return true;
		}

		$this->repository->add_message($lead_id, 'manager', $normalized['text'], array(
			'channel'             => get_post_meta($lead_id, '_lead_crm_channel', true),
			'manager_telegram_id' => $normalized['telegram_user_id'],
		));
		return true;
	}

	public function bind_telegram(int $lead_id, array $message): void
	{
		$chat = $message['chat'] ?? array();
		$from = $message['from'] ?? array();
		update_post_meta($lead_id, '_lead_crm_channel', 'telegram');
		update_post_meta($lead_id, '_lead_crm_telegram_chat_id', sanitize_text_field((string) ($chat['id'] ?? '')));
		update_post_meta($lead_id, '_lead_crm_telegram_user_id', sanitize_text_field((string) ($from['id'] ?? '')));
		update_post_meta($lead_id, '_lead_crm_telegram_username', sanitize_text_field((string) ($from['username'] ?? '')));
		update_post_meta($lead_id, '_lead_crm_telegram_name', sanitize_text_field(trim((string) ($from['first_name'] ?? '') . ' ' . (string) ($from['last_name'] ?? ''))));
		$this->repository->add_message($lead_id, 'system', __('Клиент подключил Telegram.', 'lead-crm-messenger'), array('channel' => 'telegram'));
		$this->ensure_topic($lead_id);
		$this->send_to_topic($lead_id, "🔗 Клиент подключил Telegram.\n" . $this->repository->summary($lead_id));
		$this->update_card($lead_id);
	}

	public function bind_max(int $lead_id, array $update): void
	{
		$user    = is_array($update['user'] ?? null) ? $update['user'] : array();
		$chat_id = (string) ($update['chat_id'] ?? ($user['user_id'] ?? ''));
		update_post_meta($lead_id, '_lead_crm_channel', 'max');
		update_post_meta($lead_id, '_lead_crm_max_chat_id', sanitize_text_field($chat_id));
		update_post_meta($lead_id, '_lead_crm_max_user_id', sanitize_text_field((string) ($user['user_id'] ?? '')));
		update_post_meta($lead_id, '_lead_crm_max_username', sanitize_text_field((string) ($user['username'] ?? '')));
		update_post_meta($lead_id, '_lead_crm_max_name', sanitize_text_field((string) ($user['name'] ?? '')));
		$this->repository->add_message($lead_id, 'system', __('Клиент подключил MAX.', 'lead-crm-messenger'), array('channel' => 'max'));
		$this->ensure_topic($lead_id);
		$this->send_to_topic($lead_id, "🔗 Клиент подключил MAX.\n" . $this->repository->summary($lead_id));
		$this->update_card($lead_id);
	}

	public function client_message(int $lead_id, string $channel, string $text): void
	{
		$this->repository->add_message($lead_id, 'lead', $text, array('channel' => $channel));
		$this->ensure_topic($lead_id);
		$this->send_to_topic($lead_id, "👤 Клиент ({$channel}):\n" . $text);
	}

	public function send_to_client(int $lead_id, string $text)
	{
		$channel = (string) get_post_meta($lead_id, '_lead_crm_channel', true);
		if ('phone' === $channel) {
			return new \WP_Error('lead_crm_phone_reply', __('Это телефонная заявка. Свяжитесь с клиентом по указанному номеру.', 'lead-crm-messenger'));
		}
		if ('max' === $channel) {
			$chat_id = (string) get_post_meta($lead_id, '_lead_crm_max_chat_id', true);
			return $chat_id ? $this->transport->send_max($chat_id, $text, array('lead_id' => $lead_id, 'effect' => 'client_message')) : new \WP_Error('lead_crm_max_unlinked', __('MAX клиента не привязан.', 'lead-crm-messenger'));
		}

		$chat_id = (string) get_post_meta($lead_id, '_lead_crm_telegram_chat_id', true);
		return $chat_id ? $this->transport->send_telegram($chat_id, $text, array(), array('lead_id' => $lead_id, 'effect' => 'client_message')) : new \WP_Error('lead_crm_telegram_unlinked', __('Telegram клиента не привязан.', 'lead-crm-messenger'));
	}

	public function send_to_topic(int $lead_id, string $text)
	{
		$group_id = (string) get_post_meta($lead_id, '_lead_crm_manager_group_id', true);
		$thread_id = (int) get_post_meta($lead_id, '_lead_crm_manager_thread_id', true);
		if (!$group_id || !$thread_id) {
			if (Settings::is_relay()) {
				$this->queue_pending_topic_message($lead_id, $text);
				$this->ensure_topic($lead_id);
				return array('queued' => true);
			}
			return new \WP_Error('lead_crm_topic_missing', __('Тема менеджеров не создана.', 'lead-crm-messenger'));
		}

		return $this->transport->send_telegram($group_id, $text, array('message_thread_id' => $thread_id), array('lead_id' => $lead_id, 'effect' => 'topic_message'));
	}

	public function send_telegram_chat(string $chat_id, string $text, int $lead_id = 0)
	{
		return $this->transport->send_telegram($chat_id, $text, array(), array('lead_id' => $lead_id, 'effect' => 'client_notice'));
	}

	public function send_max_chat(string $chat_id, string $text, int $lead_id = 0)
	{
		return $this->transport->send_max($chat_id, $text, array('lead_id' => $lead_id, 'effect' => 'client_notice'));
	}

	public function handle_relay_result(array $job, bool $ok, array $result, string $error): bool
	{
		$context = is_array($job['context'] ?? null) ? $job['context'] : array();
		$effect = (string) ($context['effect'] ?? '');
		$lead_id = (int) ($context['lead_id'] ?? 0);
		if (!$lead_id || !get_post($lead_id)) {
			return true;
		}
		if (!$ok) {
			if ('topic_created' === $effect) {
				update_post_meta($lead_id, '_lead_crm_topic_error', sanitize_text_field($error ?: __('Не удалось создать тему Telegram.', 'lead-crm-messenger')));
			} elseif (in_array($effect, array('client_message', 'client_notice'), true)) {
				update_post_meta($lead_id, '_lead_crm_last_send_error', sanitize_text_field($error ?: __('Не удалось отправить сообщение клиенту.', 'lead-crm-messenger')));
			}
			return true;
		}
		if (in_array($effect, array('client_message', 'client_notice'), true)) {
			delete_post_meta($lead_id, '_lead_crm_last_send_error');
		}

		if ('topic_created' === $effect) {
			$thread_id = (int) ($result['message_thread_id'] ?? 0);
			$group_id = sanitize_text_field((string) ($context['group_id'] ?? Settings::value('manager_group_id')));
			if (!$thread_id || '' === $group_id) {
				update_post_meta($lead_id, '_lead_crm_topic_error', __('Telegram не вернул ID темы.', 'lead-crm-messenger'));
				return false;
			}
			update_post_meta($lead_id, '_lead_crm_manager_group_id', $group_id);
			update_post_meta($lead_id, '_lead_crm_manager_thread_id', $thread_id);
			delete_post_meta($lead_id, '_lead_crm_topic_error');
			if (!get_post_meta($lead_id, '_lead_crm_manager_card_message_id', true) && !$this->outbox->has_active('telegram', 'sendMessage', $lead_id, 'card_sent')) {
				$this->transport->send_telegram($group_id, $this->card_text($lead_id), array(
					'message_thread_id' => $thread_id,
					'reply_markup' => $this->keyboard($lead_id),
				), array('effect' => 'card_sent', 'lead_id' => $lead_id, 'group_id' => $group_id, 'thread_id' => $thread_id));
			}
			$this->flush_pending_topic_messages($lead_id);
			return true;
		}

		if ('card_sent' === $effect) {
			$message_id = (int) ($result['message_id'] ?? 0);
			$group_id = (string) ($context['group_id'] ?? get_post_meta($lead_id, '_lead_crm_manager_group_id', true));
			if (!$message_id || '' === $group_id) {
				return false;
			}
			update_post_meta($lead_id, '_lead_crm_manager_card_message_id', $message_id);
			if (!$this->outbox->has_active('telegram', 'pinChatMessage', $lead_id, 'card_pinned')) {
				$this->transport->pin_telegram($group_id, $message_id, array('effect' => 'card_pinned', 'lead_id' => $lead_id));
			}
		}

		return true;
	}

	private function queue_pending_topic_message(int $lead_id, string $text): void
	{
		$messages = get_post_meta($lead_id, '_lead_crm_pending_topic_messages', true);
		$messages = is_array($messages) ? $messages : array();
		$key = sha1($text);
		$messages[$key] = $text;
		update_post_meta($lead_id, '_lead_crm_pending_topic_messages', array_slice($messages, -20, null, true));
	}

	private function flush_pending_topic_messages(int $lead_id): void
	{
		$messages = get_post_meta($lead_id, '_lead_crm_pending_topic_messages', true);
		delete_post_meta($lead_id, '_lead_crm_pending_topic_messages');
		if (!is_array($messages)) {
			return;
		}
		foreach ($messages as $text) {
			$this->send_to_topic($lead_id, (string) $text);
		}
	}

	private function card_text(int $lead_id): string
	{
		$manager = (string) get_post_meta($lead_id, '_lead_crm_manager_name', true);
		$channel = (string) get_post_meta($lead_id, '_lead_crm_channel', true);
		$text    = "📋 " . $this->repository->summary($lead_id);
		$text   .= "\nКанал: " . ($channel ?: 'ещё не подключён');
		$text   .= "\nОтветственный: " . ($manager ?: 'не назначен');
		$text   .= "\nCRM: " . admin_url('post.php?post=' . $lead_id . '&action=edit');

		return $text;
	}

	private function keyboard(int $lead_id): array
	{
		$site   = (string) Settings::value('site_key', 'main');
		$secret = (string) Settings::value('callback_secret');
		$rows   = array();
		if (!get_post_meta($lead_id, '_lead_crm_manager_name', true)) {
			$rows[] = array(array(
				'text'          => '🙋 Взять в работу',
				'callback_data' => Domain::build_callback('claim', $lead_id, $site, $secret),
			));
		}
		$rows[] = array(
			array(
				'text'          => '🟢 Целевой',
				'callback_data' => Domain::build_callback('status_processed', $lead_id, $site, $secret),
			),
			array(
				'text'          => '🔴 Не целевой',
				'callback_data' => Domain::build_callback('status_bad_fit', $lead_id, $site, $secret),
			),
		);

		return array('inline_keyboard' => $rows);
	}
}
