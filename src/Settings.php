<?php

namespace LeadCRM;

final class Settings
{
	public const OPTION = 'lead_crm_messenger_settings';

	public static function defaults(): array
	{
		return array_merge(array(
			'settings_version'       => '1.5.0',
			'transport_mode'         => 'relay',
			'enabled'              => '1',
			'site_key'             => 'main',
			'callback_secret'       => '',
			'public_api_key'         => '',
			'telegram_enabled'      => '1',
			'telegram_bot_token'    => '',
			'telegram_bot_username' => '',
			'telegram_webhook_key'  => '',
			'worker_telegram_secret'=> '',
			'worker_url'            => '',
			'worker_public_url'     => '',
			'worker_registration_secret' => '',
			'manager_group_id'      => '',
			'manager_group_title'   => '',
			'max_enabled'           => '1',
			'max_bot_token'         => '',
			'max_bot_username'      => '',
			'max_webhook_secret'    => '',
			'max_api_url'           => '',
			'gudok_enabled'         => '',
			'gudok_project_id'      => '',
			'gudok_number'          => '',
			'metrika_enabled'       => '',
			'metrika_auto_detect'   => '1',
			'metrika_counter_id'    => '',
			'metrika_goal_new'      => 'lead_crm_new',
			'metrika_goal_in_work'  => 'lead_crm_in_work',
			'metrika_goal_processed'=> 'lead_crm_processed',
			'metrika_goal_bad_fit'  => 'lead_crm_bad_fit',
			'defer_messenger_leads' => '',
			'redirect_after_submit' => '1',
			'delete_data'           => '',
		), class_exists(PackageDefaults::class) ? PackageDefaults::values() : array());
	}

	public static function get(): array
	{
		$stored = get_option(self::OPTION, array());
		$stored = is_array($stored) ? self::restore_from_storage($stored) : array();

		return wp_parse_args($stored, self::defaults());
	}

	public static function value(string $key, $fallback = '')
	{
		$settings = self::get();

		return array_key_exists($key, $settings) ? $settings[$key] : $fallback;
	}

	public static function sanitize($input): array
	{
		$input = is_array($input) ? $input : array();
		$current = self::get();
		$mode = isset($input['transport_mode']) && 'direct' === $input['transport_mode'] ? 'direct' : 'relay';

		$settings = array(
			'settings_version'       => '1.5.0',
			'transport_mode'         => $mode,
			'enabled'              => empty($input['enabled']) ? '' : '1',
			'site_key'             => preg_replace('/[^a-z0-9-]/', '', strtolower(sanitize_text_field($input['site_key'] ?? 'main'))) ?: 'main',
			'callback_secret'       => preg_replace('/[^A-Za-z0-9_-]/', '', sanitize_text_field($input['callback_secret'] ?? '')),
			'public_api_key'         => preg_replace('/[^A-Za-z0-9_-]/', '', sanitize_text_field($input['public_api_key'] ?? '')),
			'telegram_enabled'      => empty($input['telegram_enabled']) ? '' : '1',
			'telegram_bot_token'    => sanitize_text_field($input['telegram_bot_token'] ?? ''),
			'telegram_bot_username' => preg_replace('/[^A-Za-z0-9_]/', '', ltrim(sanitize_text_field($input['telegram_bot_username'] ?? ''), '@')),
			'telegram_webhook_key'  => preg_replace('/[^A-Za-z0-9_-]/', '', sanitize_text_field($input['telegram_webhook_key'] ?? '')),
			'worker_telegram_secret'=> preg_replace('/[^A-Za-z0-9_-]/', '', sanitize_text_field($input['worker_telegram_secret'] ?? '')),
			'worker_url'            => untrailingslashit(esc_url_raw($input['worker_url'] ?? '')),
			'worker_public_url'     => untrailingslashit(esc_url_raw($input['worker_public_url'] ?? '')),
			'worker_registration_secret' => preg_replace('/[^A-Za-z0-9_-]/', '', sanitize_text_field($input['worker_registration_secret'] ?? '')),
			'manager_group_id'      => preg_replace('/[^0-9-]/', '', sanitize_text_field($input['manager_group_id'] ?? '')),
			'manager_group_title'   => sanitize_text_field($input['manager_group_title'] ?? ''),
			'max_enabled'           => empty($input['max_enabled']) ? '' : '1',
			'max_bot_token'         => sanitize_text_field($input['max_bot_token'] ?? ''),
			'max_bot_username'      => preg_replace('/[^A-Za-z0-9_]/', '', ltrim(sanitize_text_field($input['max_bot_username'] ?? ''), '@')),
			'max_webhook_secret'    => preg_replace('/[^A-Za-z0-9_-]/', '', sanitize_text_field($input['max_webhook_secret'] ?? '')),
			'max_api_url'           => untrailingslashit(esc_url_raw($input['max_api_url'] ?? '')),
			'gudok_enabled'         => empty($input['gudok_enabled']) ? '' : '1',
			'gudok_project_id'      => preg_replace('/[^A-Za-z0-9_-]/', '', sanitize_text_field($input['gudok_project_id'] ?? '')),
			'gudok_number'          => preg_replace('/[^0-9+]/', '', sanitize_text_field($input['gudok_number'] ?? '')),
			'metrika_enabled'       => empty($input['metrika_enabled']) ? '' : '1',
			'metrika_auto_detect'   => empty($input['metrika_auto_detect']) ? '' : '1',
			'metrika_counter_id'    => preg_replace('/\D/', '', sanitize_text_field($input['metrika_counter_id'] ?? '')),
			'metrika_goal_new'      => self::sanitize_goal($input['metrika_goal_new'] ?? 'lead_crm_new', 'lead_crm_new'),
			'metrika_goal_in_work'  => self::sanitize_goal($input['metrika_goal_in_work'] ?? 'lead_crm_in_work', 'lead_crm_in_work'),
			'metrika_goal_processed'=> self::sanitize_goal($input['metrika_goal_processed'] ?? 'lead_crm_processed', 'lead_crm_processed'),
			'metrika_goal_bad_fit'  => self::sanitize_goal($input['metrika_goal_bad_fit'] ?? 'lead_crm_bad_fit', 'lead_crm_bad_fit'),
			'defer_messenger_leads' => empty($input['defer_messenger_leads']) ? '' : '1',
			'redirect_after_submit' => empty($input['redirect_after_submit']) ? '' : '1',
			'delete_data'           => empty($input['delete_data']) ? '' : '1',
		);
		foreach (array('callback_secret', 'public_api_key', 'telegram_bot_token', 'telegram_webhook_key', 'worker_telegram_secret', 'worker_registration_secret', 'max_bot_token', 'max_webhook_secret') as $secret_key) {
			if ('' === (string) ($settings[$secret_key] ?? '') && '' !== (string) ($current[$secret_key] ?? '')) {
				$settings[$secret_key] = $current[$secret_key];
			}
		}

		return self::prepare_for_storage($settings);
	}

	public static function prepare_for_storage(array $settings): array
	{
		$url = (string) ($settings['worker_public_url'] ?? '');
		if ('' !== $url && 0 !== strpos($url, 'base64:')) {
			$settings['worker_public_url'] = 'base64:' . base64_encode($url);
		}

		return $settings;
	}

	public static function restore_from_storage(array $settings): array
	{
		$value = (string) ($settings['worker_public_url'] ?? '');
		if (0 === strpos($value, 'base64:')) {
			$decoded = base64_decode(substr($value, 7), true);
			$settings['worker_public_url'] = false === $decoded ? '' : $decoded;
		}

		return $settings;
	}

	public static function save(array $settings): bool
	{
		return update_option(self::OPTION, self::prepare_for_storage($settings), false);
	}

	public static function ensure_secrets(): void
	{
		$stored = get_option(self::OPTION, false);
		if (!self::can_write_secret_defaults($stored)) {
			return;
		}

		$public_url = function_exists('home_url') ? (string) home_url('/') : '';
		$settings = self::merge_install_defaults(is_array($stored) ? self::restore_from_storage($stored) : array(), $public_url);
		$prepared = self::prepare_for_storage($settings);
		if (!is_array($stored) || $prepared !== $stored) {
			update_option(self::OPTION, $prepared, false);
		}
	}

	public static function migrate(): void
	{
		self::ensure_secrets();
	}

	public static function mode(): string
	{
		return 'direct' === (string) self::value('transport_mode') ? 'direct' : 'relay';
	}

	public static function is_relay(): bool
	{
		return 'relay' === self::mode();
	}

	public static function merge_install_defaults(array $stored, string $public_url): array
	{
		$settings = array_merge(self::defaults(), $stored);
		foreach (PackageDefaults::values() as $key => $value) {
			if ('' === trim((string) ($settings[$key] ?? ''))) {
				$settings[$key] = $value;
			}
		}
		if ('' === trim((string) ($settings['worker_public_url'] ?? ''))) {
			$settings['worker_public_url'] = rtrim($public_url, '/');
		}
		foreach (array('callback_secret', 'public_api_key', 'telegram_webhook_key', 'worker_telegram_secret', 'max_webhook_secret') as $key) {
			if ('' === trim((string) ($settings[$key] ?? ''))) {
				$settings[$key] = self::random_secret();
			}
		}
		$settings['settings_version'] = '1.5.0';

		return $settings;
	}

	public static function relay_site_secret(array $settings = array()): string
	{
		$settings = $settings ?: self::get();

		return RelayAuth::derive_site_secret(
			(string) ($settings['worker_registration_secret'] ?? ''),
			(string) ($settings['site_key'] ?? 'main'),
			(string) ($settings['worker_public_url'] ?? '')
		);
	}

	private static function random_secret(): string
	{
		try {
			return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
		} catch (\Throwable $error) {
			return substr(hash('sha256', uniqid('', true) . mt_rand()), 0, 32);
		}
	}

	private static function sanitize_goal($value, string $fallback): string
	{
		$value = preg_replace('/[^A-Za-z0-9_-]/', '', sanitize_text_field((string) $value));

		return '' === $value ? $fallback : substr($value, 0, 100);
	}

	public static function can_write_secret_defaults($stored): bool
	{
		return false === $stored || is_array($stored);
	}
}
