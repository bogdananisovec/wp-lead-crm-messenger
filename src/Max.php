<?php

namespace LeadCRM;

final class MaxClient
{
	public function ready(): bool
	{
		return !empty(Settings::value('max_enabled')) && '' !== trim((string) Settings::value('max_bot_token'));
	}

	public function request(string $method, string $path, ?array $body = null)
	{
		$token = trim((string) Settings::value('max_bot_token'));
		if ('' === $token) {
			return new \WP_Error('lead_crm_max_token', __('Не указан токен MAX-бота.', 'lead-crm-messenger'));
		}

		$base = untrailingslashit((string) Settings::value('max_api_url', ''));
		if ('' === $base && Settings::value('worker_url')) {
			$base = untrailingslashit((string) Settings::value('worker_url')) . '/max-api';
		}
		$base = $base ?: 'https://platform-api2.max.ru';
		$url  = $base . '/' . ltrim($path, '/');
		$args = array(
			'method'  => strtoupper($method),
			'timeout' => 15,
			'headers' => array(
				'Authorization' => $token,
				'Content-Type'  => 'application/json; charset=utf-8',
			),
		);
		if (null !== $body) {
			$args['body'] = wp_json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		}

		$response = wp_remote_request($url, $args);
		if (is_wp_error($response)) {
			return $response;
		}
		$data = json_decode((string) wp_remote_retrieve_body($response), true);
		if (wp_remote_retrieve_response_code($response) < 200 || wp_remote_retrieve_response_code($response) >= 300) {
			return new \WP_Error('lead_crm_max_api', sanitize_text_field($data['message'] ?? $data['error'] ?? __('MAX API вернул ошибку.', 'lead-crm-messenger')));
		}

		return is_array($data) ? $data : true;
	}

	public function send(string $chat_id, string $text)
	{
		return $this->request('POST', 'messages?chat_id=' . rawurlencode($chat_id), array('text' => $text));
	}
}
