<?php

namespace LeadCRM;

final class Telegram
{
	public function ready(): bool
	{
		return '' !== trim((string) Settings::value('telegram_bot_token'));
	}

	public function request(string $method, array $body = array())
	{
		$token = trim((string) Settings::value('telegram_bot_token'));
		if ('' === $token) {
			return new \WP_Error('lead_crm_telegram_token', __('Не указан токен Telegram-бота.', 'lead-crm-messenger'));
		}

		$response = wp_remote_post(
			'https://api.telegram.org/bot' . preg_replace('/[^A-Za-z0-9:_-]/', '', $token) . '/' . rawurlencode($method),
			array(
				'timeout' => 15,
				'body'    => $this->encode_body($body),
			)
		);

		if (is_wp_error($response)) {
			return $response;
		}

		$data = json_decode((string) wp_remote_retrieve_body($response), true);
		if (wp_remote_retrieve_response_code($response) < 200 || wp_remote_retrieve_response_code($response) >= 300 || empty($data['ok'])) {
			return new \WP_Error(
				'lead_crm_telegram_api',
				sanitize_text_field($data['description'] ?? __('Telegram API вернул ошибку.', 'lead-crm-messenger')),
				array('response' => $data)
			);
		}

		return $data['result'] ?? true;
	}

	public function send(string $chat_id, string $text, array $extra = array())
	{
		return $this->request('sendMessage', array_merge(array(
			'chat_id'                  => $chat_id,
			'text'                     => $this->truncate($text, 4000),
			'disable_web_page_preview' => true,
		), $extra));
	}

	public function create_topic(string $group_id, string $name)
	{
		return $this->request('createForumTopic', array(
			'chat_id' => $group_id,
			'name'    => $this->truncate($name, 128),
		));
	}

	public function edit_message(string $chat_id, int $message_id, string $text, array $extra = array())
	{
		return $this->request('editMessageText', array_merge(array(
			'chat_id'                  => $chat_id,
			'message_id'               => $message_id,
			'text'                     => $this->truncate($text, 4000),
			'disable_web_page_preview' => true,
		), $extra));
	}

	public function answer_callback(string $callback_id, string $text, bool $alert = false)
	{
		return $this->request('answerCallbackQuery', array(
			'callback_query_id' => $callback_id,
			'text'              => $this->truncate($text, 200),
			'show_alert'        => $alert,
		));
	}

	public function set_webhook(string $url, string $secret = '')
	{
		$body = array(
			'url'             => esc_url_raw($url),
			'allowed_updates' => array('message', 'callback_query'),
			'drop_pending_updates' => false,
		);
		if ('' !== $secret) {
			$body['secret_token'] = $secret;
		}

		return $this->request('setWebhook', $body);
	}

	private function encode_body(array $body): array
	{
		foreach ($body as $key => $value) {
			if (is_array($value)) {
				$body[$key] = wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			} elseif (is_bool($value)) {
				$body[$key] = $value ? 'true' : 'false';
			}
		}

		return $body;
	}

	private function truncate(string $value, int $length): string
	{
		return function_exists('mb_substr') ? mb_substr($value, 0, $length, 'UTF-8') : substr($value, 0, $length);
	}
}
