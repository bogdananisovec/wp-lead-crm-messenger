<?php

namespace LeadCRM;

final class MessengerTransport
{
	private $outbox;
	private $telegram;
	private $max;

	public function __construct(Outbox $outbox, Telegram $telegram, MaxClient $max)
	{
		$this->outbox = $outbox;
		$this->telegram = $telegram;
		$this->max = $max;
	}

	public function telegram_ready(): bool
	{
		return Settings::is_relay()
			? !empty(Settings::value('telegram_enabled')) && '' !== trim((string) Settings::value('worker_url'))
			: $this->telegram->ready();
	}

	public function max_ready(): bool
	{
		return Settings::is_relay()
			? !empty(Settings::value('max_enabled')) && '' !== trim((string) Settings::value('worker_url'))
			: $this->max->ready();
	}

	public function telegram(string $method, array $payload, array $context = array())
	{
		$allowed = array('createForumTopic', 'sendMessage', 'editMessageText', 'pinChatMessage', 'answerCallbackQuery');
		if (!in_array($method, $allowed, true)) {
			return new \WP_Error('lead_crm_transport_operation', __('Недопустимая операция Telegram.', 'lead-crm-messenger'));
		}
		if (!Settings::is_relay()) {
			return $this->telegram->request($method, $payload);
		}
		$uuid = $this->outbox->enqueue('telegram', $method, $payload, $context);

		return is_wp_error($uuid) ? $uuid : array('queued' => true, 'uuid' => $uuid);
	}

	public function send_telegram(string $chat_id, string $text, array $extra = array(), array $context = array())
	{
		return $this->telegram('sendMessage', array_merge(array(
			'chat_id' => $chat_id,
			'text' => $this->truncate($text, 4000),
			'disable_web_page_preview' => true,
		), $extra), $context);
	}

	public function create_topic(string $group_id, string $name, array $context = array())
	{
		return $this->telegram('createForumTopic', array('chat_id' => $group_id, 'name' => $this->truncate($name, 128)), $context);
	}

	public function edit_telegram(string $chat_id, int $message_id, string $text, array $extra = array(), array $context = array())
	{
		return $this->telegram('editMessageText', array_merge(array(
			'chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $this->truncate($text, 4000),
			'disable_web_page_preview' => true,
		), $extra), $context);
	}

	public function pin_telegram(string $chat_id, int $message_id, array $context = array())
	{
		return $this->telegram('pinChatMessage', array('chat_id' => $chat_id, 'message_id' => $message_id, 'disable_notification' => true), $context);
	}

	public function answer_callback(string $callback_id, string $text, bool $alert = false, array $context = array())
	{
		return $this->telegram('answerCallbackQuery', array(
			'callback_query_id' => $callback_id, 'text' => $this->truncate($text, 200), 'show_alert' => $alert,
		), $context);
	}

	public function send_max(string $chat_id, string $text, array $context = array())
	{
		if (!Settings::is_relay()) {
			return $this->max->send($chat_id, $text);
		}
		$uuid = $this->outbox->enqueue('max', 'sendMessage', array('chat_id' => $chat_id, 'text' => $this->truncate($text, 4000)), $context);

		return is_wp_error($uuid) ? $uuid : array('queued' => true, 'uuid' => $uuid);
	}

	private function truncate(string $value, int $length): string
	{
		return function_exists('mb_substr') ? mb_substr($value, 0, $length, 'UTF-8') : substr($value, 0, $length);
	}
}
