<?php

namespace LeadCRM;

final class WorkerRegistry
{
	public static function registration_payload(array $settings): array
	{
		$base = rtrim((string) ($settings['worker_public_url'] ?? ''), '/');
		$key  = rawurlencode((string) ($settings['telegram_webhook_key'] ?? ''));

		return array(
			'site_key'     => (string) ($settings['site_key'] ?? ''),
			'telegram_url' => $base . '/wp-json/lead-crm/v1/telegram?key=' . $key,
			'max_url'      => $base . '/wp-json/lead-crm/v1/max',
			'gudok_url'    => $base . '/wp-json/lead-crm/v1/gudok',
		);
	}

	public static function registration_command(array $settings = array()): string
	{
		$settings = $settings ?: Settings::get();
		$token = RelayAuth::registration_token(
			(string) ($settings['site_key'] ?? 'main'),
			(string) ($settings['worker_public_url'] ?? ''),
			(string) ($settings['worker_registration_secret'] ?? '')
		);

		return '' === $token ? '' : '/crm_register ' . $token;
	}

	public static function gudok_webhook_url(array $settings = array()): string
	{
		$settings = $settings ?: Settings::get();
		$worker = untrailingslashit((string) ($settings['worker_url'] ?? ''));
		$site_key = strtolower(trim((string) ($settings['site_key'] ?? '')));
		$site_url = (string) ($settings['worker_public_url'] ?? '');
		if ('' === trim($site_url) && function_exists('home_url')) {
			$site_url = (string) home_url('/');
		}
		$token = RelayAuth::derive_gudok_token(
			(string) ($settings['worker_registration_secret'] ?? ''),
			$site_key,
			$site_url
		);
		if ('' === $worker || '' === $token) {
			return '';
		}

		return $worker . '/gudok/' . rawurlencode($site_key) . '/' . rawurlencode($token);
	}

	public function sync()
	{
		if (Settings::is_relay()) {
			return new \WP_Error('lead_crm_relay_no_sync', __('В режиме Worker Relay отправьте команду регистрации в Telegram-группе.', 'lead-crm-messenger'));
		}
		$settings = Settings::get();
		$worker   = untrailingslashit((string) $settings['worker_url']);
		$secret   = (string) $settings['worker_registration_secret'];
		$public   = untrailingslashit((string) $settings['worker_public_url']);
		if ('' === $public) {
			$public = untrailingslashit(home_url('/'));
			$settings['worker_public_url'] = $public;
		}

		if ('' === $worker || '' === $secret || '' === $public) {
			return new \WP_Error('lead_crm_registry_settings', __('Укажите Worker URL и ключ регистрации Worker.', 'lead-crm-messenger'));
		}

		$response = wp_remote_post($worker . '/sites/register', array(
			'timeout'     => 15,
			'redirection' => 0,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $secret,
				'Content-Type'  => 'application/json; charset=utf-8',
			),
			'body'        => wp_json_encode(self::registration_payload($settings)),
		));
		if (is_wp_error($response)) {
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code($response);
		$body   = json_decode((string) wp_remote_retrieve_body($response), true);
		if ($status < 200 || $status >= 300 || !is_array($body) || empty($body['ok'])) {
			$error = is_array($body) && !empty($body['error']) ? sanitize_key((string) $body['error']) : 'http_' . $status;
			return new \WP_Error('lead_crm_registry_failed', sprintf(__('Worker не зарегистрировал сайт: %s', 'lead-crm-messenger'), $error));
		}

		return true;
	}
}
