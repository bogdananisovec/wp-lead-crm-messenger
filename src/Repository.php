<?php

namespace LeadCRM;

final class Repository
{
	public const POST_TYPE = 'design_lead';

	public function boot(): void
	{
		add_action('init', array(__CLASS__, 'register_post_type'), 5);
		add_filter('register_post_type_args', array($this, 'filter_post_type_args'), 999, 2);
		add_action('wp_ajax_design_interera_submit_lead', array($this, 'ajax_submit'));
		add_action('wp_ajax_nopriv_design_interera_submit_lead', array($this, 'ajax_submit'));
		add_action('wp_ajax_lead_crm_submit_lead', array($this, 'ajax_submit'));
		add_action('wp_ajax_nopriv_lead_crm_submit_lead', array($this, 'ajax_submit'));
	}

	public static function capabilities(): array
	{
		return array(
			'edit_design_lead', 'read_design_lead', 'delete_design_lead',
			'edit_design_leads', 'edit_others_design_leads', 'delete_design_leads',
			'publish_design_leads', 'read_private_design_leads', 'delete_private_design_leads',
			'delete_published_design_leads', 'delete_others_design_leads',
			'edit_private_design_leads', 'edit_published_design_leads',
		);
	}

	public static function register_post_type(): void
	{
		register_post_type(self::POST_TYPE, self::post_type_args());
	}

	private static function post_type_args(): array
	{
		return array(
			'labels' => array(
				'name'               => __('CRM — Заявки', 'lead-crm-messenger'),
				'singular_name'      => __('Заявка', 'lead-crm-messenger'),
				'menu_name'          => __('CRM — Заявки', 'lead-crm-messenger'),
				'all_items'          => __('Все заявки', 'lead-crm-messenger'),
				'edit_item'          => __('Карточка заявки', 'lead-crm-messenger'),
				'search_items'       => __('Найти заявку', 'lead-crm-messenger'),
				'not_found'          => __('Заявки не найдены', 'lead-crm-messenger'),
				'not_found_in_trash' => __('В корзине заявок нет', 'lead-crm-messenger'),
			),
			'public'              => false,
			'show_ui'             => true,
			'show_in_menu'        => true,
			'menu_icon'           => 'dashicons-format-chat',
			'menu_position'       => 23,
			'supports'            => array('title'),
			'exclude_from_search' => true,
			'publicly_queryable'  => false,
			'show_in_rest'        => false,
			'map_meta_cap'        => true,
			'capability_type'     => array('design_lead', 'design_leads'),
			'capabilities'        => array(
				'edit_post'              => 'edit_design_lead',
				'read_post'              => 'read_design_lead',
				'delete_post'            => 'delete_design_lead',
				'edit_posts'             => 'edit_design_leads',
				'edit_others_posts'      => 'edit_others_design_leads',
				'delete_posts'           => 'delete_design_leads',
				'publish_posts'          => 'publish_design_leads',
				'read_private_posts'     => 'read_private_design_leads',
				'delete_private_posts'   => 'delete_private_design_leads',
				'delete_published_posts' => 'delete_published_design_leads',
				'delete_others_posts'    => 'delete_others_design_leads',
				'edit_private_posts'     => 'edit_private_design_leads',
				'edit_published_posts'   => 'edit_published_design_leads',
				'create_posts'           => 'do_not_allow',
			),
		);
	}

	public function filter_post_type_args(array $args, string $post_type): array
	{
		return self::POST_TYPE === $post_type ? array_merge($args, self::post_type_args()) : $args;
	}

	public function ajax_submit(): void
	{
		check_ajax_referer('design_interera_submit_lead', 'nonce');
		if (empty(Settings::value('enabled'))) {
			wp_send_json_error(array('message' => __('CRM временно отключена.', 'lead-crm-messenger')), 503);
		}

		if (!empty($_POST['website'])) {
			wp_send_json_error(array('message' => __('Заявка не отправлена.', 'lead-crm-messenger')), 400);
		}

		$data = $this->sanitize_data(wp_unslash($_POST));
		unset($data['action'], $data['nonce'], $data['website']);
		$channel         = Domain::normalize_channel((string) ($data['messenger'] ?? ''));
		$messenger_entry = !empty($data['messenger_entry']) && in_array($channel, array('telegram', 'max'), true);
		$has_contact     = $this->has_contact($data);

		if (!$messenger_entry && empty($data['privacy_optional']) && empty($data['privacy'])) {
			wp_send_json_error(array('message' => __('Подтвердите согласие на обработку персональных данных.', 'lead-crm-messenger')), 422);
		}

		if (!$messenger_entry && !in_array($channel, array('telegram', 'max'), true) && !$has_contact) {
			wp_send_json_error(array('message' => __('Заполните телефон или email.', 'lead-crm-messenger')), 422);
		}

		$defer   = self::should_defer_messenger_lead($channel, !empty(Settings::value('defer_messenger_leads'))) && !$has_contact;
		$lead_id = $defer ? $this->create_pending($data) : $this->create($data);
		if (is_wp_error($lead_id)) {
			wp_send_json_error(array('message' => __('Не удалось сохранить заявку.', 'lead-crm-messenger')), 500);
		}

		$response = array(
			'message'             => sanitize_text_field($data['success_message'] ?? __('Спасибо! Мы скоро свяжемся с вами.', 'lead-crm-messenger')),
			'lead_id'             => $lead_id,
			'preferred_messenger' => $channel,
			'messengers'          => $has_contact ? array() : $this->messenger_links($lead_id),
		);

		wp_send_json_success(apply_filters('lead_crm_submission_response', $response, $lead_id, $data));
	}

	public function sanitize_data(array $data): array
	{
		$clean = array();
		foreach ($data as $key => $value) {
			$key = sanitize_key($key);
			if ('' === $key) {
				continue;
			}
			$clean[$key] = is_array($value)
				? array_map('sanitize_text_field', $value)
				: sanitize_textarea_field((string) $value);
		}

		return $clean;
	}

	public function has_contact(array $data): bool
	{
		foreach ($data as $key => $value) {
			if (!is_scalar($value) || '' === trim((string) $value)) {
				continue;
			}
			if (preg_match('/phone|tel|email|mail/i', (string) $key) || false !== strpos((string) $value, '@')) {
				return true;
			}
		}

		return false;
	}

	public static function should_defer_messenger_lead(string $channel, bool $enabled): bool
	{
		return $enabled && in_array(Domain::normalize_channel($channel), array('telegram', 'max'), true);
	}

	public function create(array $data)
	{
		$id = $this->insert_lead($data, 'private');
		if (is_wp_error($id)) {
			return $id;
		}

		$this->finalize_created((int) $id, $data);

		return $id;
	}

	public function create_pending(array $data)
	{
		$id = $this->insert_lead($data, 'auto-draft');
		if (is_wp_error($id)) {
			return $id;
		}

		update_post_meta($id, '_lead_crm_pending', '1');
		update_post_meta($id, '_lead_crm_pending_at', time());

		return $id;
	}

	public function activate_pending(int $lead_id)
	{
		$post = get_post($lead_id);
		if (!$post || self::POST_TYPE !== $post->post_type || 'trash' === $post->post_status) {
			return new \WP_Error('lead_crm_invalid_pending_lead', __('Временная заявка не найдена.', 'lead-crm-messenger'));
		}
		if ('1' !== (string) get_post_meta($lead_id, '_lead_crm_pending', true)) {
			return true;
		}

		$lock_name = 'lead_crm_activate_' . $lead_id;
		$lock_time = (int) get_option($lock_name, 0);
		if ($lock_time && $lock_time < time() - 30) {
			delete_option($lock_name);
		}
		if (!add_option($lock_name, time(), '', 'no')) {
			return new \WP_Error('lead_crm_activation_busy', __('Заявка уже подключается.', 'lead-crm-messenger'));
		}

		try {
			if ('1' !== (string) get_post_meta($lead_id, '_lead_crm_pending', true)) {
				return true;
			}
			$result = wp_update_post(array(
				'ID'          => $lead_id,
				'post_status' => 'private',
			), true);
			if (is_wp_error($result)) {
				return $result;
			}

			$data = get_post_meta($lead_id, '_lead_data', true);
			$this->finalize_created($lead_id, is_array($data) ? $data : array());
			delete_post_meta($lead_id, '_lead_crm_pending');
			update_post_meta($lead_id, '_lead_crm_activated_at', time());

			return true;
		} finally {
			delete_option($lock_name);
		}
	}

	private function insert_lead(array $data, string $post_status)
	{
		$name = $this->name_from_data($data);
		$id   = wp_insert_post(array(
			'post_type'    => self::POST_TYPE,
			'post_status'  => $post_status,
			'post_title'   => $name ? $name : __('Новая заявка', 'lead-crm-messenger'),
			'post_content' => '',
		), true);

		if (is_wp_error($id)) {
			return $id;
		}

		$channel = Domain::normalize_channel((string) ($data['messenger'] ?? ''));
		update_post_meta($id, '_lead_data', $data);
		$phone = $this->first_value($data, array('phone', 'tel', 'telephone'));
		update_post_meta($id, '_lead_phone', $phone);
		update_post_meta($id, '_lead_phone_normalized', self::normalize_phone($phone));
		update_post_meta($id, '_lead_email', $this->first_value($data, array('email', 'mail')));
		update_post_meta($id, '_lead_source_url', esc_url_raw($data['source_url'] ?? ''));
		update_post_meta($id, '_lead_source_title', sanitize_text_field($data['source_title'] ?? ''));
		update_post_meta($id, '_lead_crm_channel_requested', $channel);
		update_post_meta($id, '_lead_crm_token', bin2hex(random_bytes(12)));
		update_post_meta($id, '_lead_created_ip', $this->request_ip());

		return $id;
	}

	private function finalize_created(int $id, array $data): void
	{
		if ('1' === (string) get_post_meta($id, '_lead_crm_created_fired', true)) {
			return;
		}

		$channel = Domain::normalize_channel((string) ($data['messenger'] ?? ''));
		update_post_meta($id, '_lead_status', 'new');
		$this->add_message($id, 'system', __('Заявка создана.', 'lead-crm-messenger'), array('channel' => $channel));
		$initial_message = $this->first_value($data, array('message', 'comment', 'question', 'description', 'details'));
		if ($initial_message) {
			$this->add_message($id, 'lead', $initial_message, array('channel' => 'website'));
		}
		update_post_meta($id, '_lead_crm_created_fired', '1');
		do_action('lead_crm_after_lead_created', $id, $data);
		do_action('design_interera_after_lead_created', $id, $data);
	}

	public function messenger_links(int $lead_id): array
	{
		$settings = Settings::get();
		$payload  = $this->start_payload($lead_id);
		$links    = array();

		if (!empty($settings['telegram_enabled']) && $settings['telegram_bot_username']) {
			$links['telegram'] = array(
				'label' => __('Продолжить в Telegram', 'lead-crm-messenger'),
				'url'   => 'https://t.me/' . rawurlencode($settings['telegram_bot_username']) . '?start=' . rawurlencode($payload),
			);
		}
		if (!empty($settings['max_enabled']) && $settings['max_bot_username']) {
			$links['max'] = array(
				'label' => __('Продолжить в MAX', 'lead-crm-messenger'),
				'url'   => 'https://max.ru/' . rawurlencode($settings['max_bot_username']) . '?start=' . rawurlencode($payload),
			);
		}

		return $links;
	}

	public function start_payload(int $lead_id): string
	{
		$token = (string) get_post_meta($lead_id, '_lead_crm_token', true);
		if ('' === $token) {
			$token = bin2hex(random_bytes(12));
			update_post_meta($lead_id, '_lead_crm_token', $token);
		}
		$site = sanitize_key((string) Settings::value('site_key', 'main')) ?: 'main';

		return $site . '_l' . $lead_id . '_' . $token;
	}

	public function find_by_payload(string $payload): int
	{
		$parsed = Domain::parse_start_payload($payload);
		if (!$parsed || ($parsed['site_key'] && $parsed['site_key'] !== Settings::value('site_key', 'main'))) {
			return 0;
		}
		$post = get_post($parsed['lead_id']);
		if (!$post || self::POST_TYPE !== $post->post_type || !hash_equals((string) get_post_meta($post->ID, '_lead_crm_token', true), $parsed['token'])) {
			return 0;
		}

		return (int) $post->ID;
	}

	public function find_by_meta(string $key, string $value, array $extra = array()): int
	{
		global $wpdb;

		$pairs  = array_merge(array($key => $value), $extra);
		$joins  = array();
		$params = array();
		$index  = 0;
		foreach ($pairs as $meta_key => $meta_value) {
			$alias    = 'lead_meta_' . $index;
			$joins[]  = "INNER JOIN {$wpdb->postmeta} {$alias} ON {$alias}.post_id = p.ID AND {$alias}.meta_key = %s AND {$alias}.meta_value = %s";
			$params[] = sanitize_key((string) $meta_key);
			$params[] = (string) $meta_value;
			$index++;
		}
		$params[] = self::POST_TYPE;
		$sql      = "SELECT p.ID FROM {$wpdb->posts} p " . implode(' ', $joins) . " WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft') ORDER BY p.post_date DESC LIMIT 1";
		$lead_id  = $wpdb->get_var($wpdb->prepare($sql, $params));

		return $lead_id ? (int) $lead_id : 0;
	}

	public function find_recent_by_phone(string $phone, int $days = 30): int
	{
		global $wpdb;

		$phone = self::normalize_phone($phone);
		if ('' === $phone) {
			return 0;
		}
		$days = max(1, min(365, $days));
		$after = gmdate('Y-m-d H:i:s', (int) current_time('timestamp') - ($days * DAY_IN_SECONDS));
		$sql = "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID AND pm.meta_key='_lead_phone_normalized' AND pm.meta_value=%s WHERE p.post_type=%s AND p.post_status NOT IN ('trash','auto-draft') AND p.post_date >= %s ORDER BY p.post_date DESC LIMIT 1";
		$lead_id = $wpdb->get_var($wpdb->prepare($sql, $phone, self::POST_TYPE, $after));
		if ($lead_id) {
			return (int) $lead_id;
		}

		$legacy_sql = "SELECT p.ID, pm.meta_value FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID AND pm.meta_key='_lead_phone' WHERE p.post_type=%s AND p.post_status NOT IN ('trash','auto-draft') AND p.post_date >= %s ORDER BY p.post_date DESC LIMIT 200";
		$legacy = $wpdb->get_results($wpdb->prepare($legacy_sql, self::POST_TYPE, $after), ARRAY_A);
		foreach (is_array($legacy) ? $legacy : array() as $row) {
			if ($phone === self::normalize_phone((string) ($row['meta_value'] ?? ''))) {
				$lead_id = (int) ($row['ID'] ?? 0);
				if ($lead_id) {
					update_post_meta($lead_id, '_lead_phone_normalized', $phone);
					return $lead_id;
				}
			}
		}

		return 0;
	}

	public static function normalize_phone(string $phone): string
	{
		$digits = preg_replace('/\D+/', '', $phone);
		if (11 === strlen($digits) && '8' === $digits[0]) {
			$digits = '7' . substr($digits, 1);
		} elseif (10 === strlen($digits)) {
			$digits = '7' . $digits;
		}

		return strlen($digits) >= 7 && strlen($digits) <= 15 ? $digits : '';
	}

	public function add_message(int $lead_id, string $author, string $text, array $extra = array()): void
	{
		$text = trim(wp_strip_all_tags($text));
		if ('' === $text) {
			return;
		}
		$messages   = get_post_meta($lead_id, '_lead_crm_messages', true);
		$messages   = is_array($messages) ? $messages : array();
		$messages[] = array_merge(array(
			'time'   => current_time('mysql'),
			'author' => sanitize_key($author),
			'text'   => $text,
		), $extra);
		update_post_meta($lead_id, '_lead_crm_messages', array_slice($messages, -1000));
		update_post_meta($lead_id, '_lead_crm_last_activity', current_time('mysql'));
	}

	public function summary(int $lead_id): string
	{
		$data    = get_post_meta($lead_id, '_lead_data', true);
		$data    = is_array($data) ? $data : array();
		$status  = get_post_meta($lead_id, '_lead_status', true) ?: 'new';
		$labels  = Domain::statuses();
		$lines   = array('Заявка #' . $lead_id, 'Статус: ' . ($labels[$status] ?? $status));
		$name    = $this->name_from_data($data);
		$phone   = (string) get_post_meta($lead_id, '_lead_phone', true);
		$email   = (string) get_post_meta($lead_id, '_lead_email', true);
		$source  = (string) get_post_meta($lead_id, '_lead_source_url', true);
		$contact_method = Domain::normalize_channel((string) ($data['messenger'] ?? ''));
		if ('' === $contact_method) {
			$contact_method = Domain::normalize_channel((string) get_post_meta($lead_id, '_lead_crm_channel', true));
		}

		if ($name) {
			$lines[] = 'Клиент: ' . $name;
		}
		if ($phone) {
			$lines[] = 'Телефон: ' . $phone;
		}
		if ($email) {
			$lines[] = 'Email: ' . $email;
		}
		if ($source) {
			$lines[] = 'Источник: ' . $source;
		}
		if ('' !== $contact_method) {
			$lines[] = 'Способ связи: ' . Domain::contact_method_label($contact_method);
		}

		$ignored = array('privacy', 'privacy_optional', 'success_message', 'source_url', 'source_title', 'messenger', 'messenger_entry', 'metrika_client_id', 'website');
		foreach ($data as $key => $value) {
			if (in_array($key, $ignored, true) || in_array($key, array('name', 'full_name', 'client_name', 'phone', 'tel', 'telephone', 'email', 'mail'), true)) {
				continue;
			}
			$value = is_array($value) ? implode(', ', $value) : trim((string) $value);
			if ('' !== $value) {
				$lines[] = ucfirst(str_replace('_', ' ', $key)) . ': ' . $value;
			}
		}

		return implode("\n", $lines);
	}

	public function set_status(int $lead_id, string $status): bool
	{
		if (!array_key_exists($status, Domain::statuses())) {
			return false;
		}
		if ($status === (string) get_post_meta($lead_id, '_lead_status', true)) {
			return true;
		}
		update_post_meta($lead_id, '_lead_status', $status);
		$this->add_message($lead_id, 'system', 'Статус изменён: ' . Domain::statuses()[$status], array('status' => $status));

		return true;
	}

	public function assign_wp_user(int $lead_id, int $user_id): void
	{
		if (!$user_id) {
			delete_post_meta($lead_id, '_lead_crm_manager_id');
			delete_post_meta($lead_id, '_lead_crm_manager_name');
			delete_post_meta($lead_id, '_lead_crm_manager_telegram_id');
			return;
		}
		$user = get_user_by('id', $user_id);
		if (!$user) {
			return;
		}
		update_post_meta($lead_id, '_lead_crm_manager_id', $user_id);
		update_post_meta($lead_id, '_lead_crm_manager_name', $user->display_name);
		$telegram_id = (string) get_user_meta($user_id, '_lead_crm_telegram_id', true);
		if ($telegram_id) {
			update_post_meta($lead_id, '_lead_crm_manager_telegram_id', $telegram_id);
		} else {
			delete_post_meta($lead_id, '_lead_crm_manager_telegram_id');
		}
		$this->add_message($lead_id, 'system', 'Ответственный: ' . $user->display_name, array('wp_user_id' => $user_id));
	}

	public function claim(int $lead_id, array $telegram_user): array
	{
		$telegram_id = sanitize_text_field((string) ($telegram_user['id'] ?? ''));
		if ('' === $telegram_id) {
			return array('ok' => false, 'message' => __('Не удалось определить менеджера.', 'lead-crm-messenger'));
		}

		$lock_name = 'lead_crm_claim_lock_' . $lead_id;
		$locked_at = (int) get_option($lock_name, 0);
		if ($locked_at && $locked_at < time() - 10) {
			delete_option($lock_name);
		}
		if (!add_option($lock_name, time(), '', false)) {
			return array('ok' => false, 'message' => __('Заявку сейчас забирает другой менеджер.', 'lead-crm-messenger'));
		}

		try {
			$current = (string) get_post_meta($lead_id, '_lead_crm_manager_telegram_id', true);
			$current_name = (string) get_post_meta($lead_id, '_lead_crm_manager_name', true);
			if (!$current && $current_name) {
				return array('ok' => false, 'message' => sprintf(__('Заявка уже закреплена за %s. Для ответов из Telegram укажите его Telegram ID в профиле WordPress.', 'lead-crm-messenger'), $current_name));
			}
			if ($current && $current !== $telegram_id) {
				$name = (string) get_post_meta($lead_id, '_lead_crm_manager_name', true);
				return array('ok' => false, 'message' => sprintf(__('Заявка уже закреплена за %s.', 'lead-crm-messenger'), $name ?: __('другим менеджером', 'lead-crm-messenger')));
			}

			$name = trim((string) ($telegram_user['first_name'] ?? '') . ' ' . (string) ($telegram_user['last_name'] ?? ''));
			$name = $name ?: (isset($telegram_user['username']) ? '@' . $telegram_user['username'] : 'Telegram #' . $telegram_id);
			update_post_meta($lead_id, '_lead_crm_manager_telegram_id', $telegram_id);
			update_post_meta($lead_id, '_lead_crm_manager_name', sanitize_text_field($name));
			$user = get_users(array('number' => 1, 'meta_key' => '_lead_crm_telegram_id', 'meta_value' => $telegram_id));
			if ($user) {
				update_post_meta($lead_id, '_lead_crm_manager_id', (int) $user[0]->ID);
			}
			if ($this->set_status($lead_id, 'in_work')) {
				do_action('lead_crm_status_changed', $lead_id, 'in_work');
			}
			$this->add_message($lead_id, 'system', 'Ответственный: ' . $name, array('manager_telegram_id' => $telegram_id));

			return array('ok' => true, 'message' => sprintf(__('Заявка закреплена за %s.', 'lead-crm-messenger'), $name));
		} finally {
			delete_option($lock_name);
		}
	}

	public function manager_can_reply(int $lead_id, string $telegram_id): bool
	{
		$assigned = (string) get_post_meta($lead_id, '_lead_crm_manager_telegram_id', true);

		return '' !== $assigned && hash_equals($assigned, $telegram_id);
	}

	private function first_value(array $data, array $keys): string
	{
		foreach ($keys as $key) {
			if (!empty($data[$key]) && is_scalar($data[$key])) {
				return sanitize_text_field((string) $data[$key]);
			}
		}

		return '';
	}

	private function name_from_data(array $data): string
	{
		return $this->first_value($data, array('name', 'full_name', 'client_name', 'your_name'));
	}

	private function request_ip(): string
	{
		return isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
	}
}
