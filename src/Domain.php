<?php

declare(strict_types=1);

namespace LeadCRM;

final class Domain
{
	public static function statuses(): array
	{
		return array(
			'new'       => 'Новая',
			'in_work'   => 'В работе',
			'processed' => 'Обработана',
			'bad_fit'   => 'Не целевая',
		);
	}

	public static function site_key_from_payload(string $payload): string
	{
		if (!preg_match('/^([a-z0-9-]+)_l\d+_[a-z0-9]+$/i', trim($payload), $matches)) {
			return '';
		}

		return strtolower($matches[1]);
	}

	public static function parse_start_payload(string $payload): ?array
	{
		$payload = trim($payload);

		if (preg_match('/^([a-z0-9-]+)_l(\d+)_([a-z0-9]+)$/i', $payload, $matches)) {
			return array(
				'lead_id'  => (int) $matches[2],
				'token'    => strtolower($matches[3]),
				'site_key' => strtolower($matches[1]),
			);
		}

		if (preg_match('/^l(\d+)_([a-z0-9]+)$/i', $payload, $matches)) {
			return array(
				'lead_id'  => (int) $matches[1],
				'token'    => strtolower($matches[2]),
				'site_key' => '',
			);
		}

		return null;
	}

	public static function normalize_channel(string $channel): string
	{
		$channel = trim($channel);
		$lower   = function_exists('mb_strtolower') ? mb_strtolower($channel, 'UTF-8') : strtolower($channel);

		if (preg_match('/макс/iu', $channel) || preg_match('/(^|\W)max(\W|$)/i', $lower)) {
			return 'max';
		}

		if (preg_match('/телеграм/iu', $channel) || false !== strpos($lower, 'telegram') || 'tg' === $lower) {
			return 'telegram';
		}

		return preg_replace('/[^a-z0-9_-]/', '', strtolower($channel)) ?: '';
	}

	public static function contact_method_label(string $channel): string
	{
		$channel = self::normalize_channel($channel);
		$labels = array(
			'phone'    => 'Телефон',
			'telegram' => 'Telegram',
			'max'      => 'MAX',
			'whatsapp' => 'WhatsApp',
			'email'    => 'Email',
		);

		return $labels[$channel] ?? $channel;
	}

	public static function build_callback(string $action, int $lead_id, string $site_key, string $secret): string
	{
		$action   = preg_replace('/[^a-z_]/', '', strtolower($action)) ?: '';
		$site_key = preg_replace('/[^a-z0-9-]/', '', strtolower($site_key)) ?: 'main';
		$body     = implode('|', array('lc1', $action, $site_key, (string) $lead_id));
		$signature = substr(hash_hmac('sha256', $body, $secret), 0, 12);

		return $body . '|' . $signature;
	}

	public static function parse_callback(string $callback, string $secret): ?array
	{
		$parts = explode('|', $callback);

		if (5 !== count($parts) || 'lc1' !== $parts[0] || !ctype_digit($parts[3])) {
			return null;
		}

		$body     = implode('|', array_slice($parts, 0, 4));
		$expected = substr(hash_hmac('sha256', $body, $secret), 0, 12);

		if (!hash_equals($expected, $parts[4])) {
			return null;
		}

		return array(
			'action'   => $parts[1],
			'lead_id'  => (int) $parts[3],
			'site_key' => $parts[2],
		);
	}

	public static function manager_topic_message(array $update): ?array
	{
		$message = isset($update['message']) && is_array($update['message']) ? $update['message'] : array();
		$chat    = isset($message['chat']) && is_array($message['chat']) ? $message['chat'] : array();
		$from    = isset($message['from']) && is_array($message['from']) ? $message['from'] : array();

		if (
			empty($chat['id'])
			|| 'supergroup' !== ($chat['type'] ?? '')
			|| empty($message['message_thread_id'])
			|| empty($from['id'])
			|| !empty($from['is_bot'])
			|| !isset($message['text'])
			|| '' === trim((string) $message['text'])
		) {
			return null;
		}

		return array(
			'group_id'         => (string) $chat['id'],
			'thread_id'        => (int) $message['message_thread_id'],
			'telegram_user_id' => (string) $from['id'],
			'text'             => trim((string) $message['text']),
		);
	}
}
