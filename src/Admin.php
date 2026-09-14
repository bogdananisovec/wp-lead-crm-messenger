<?php

namespace LeadCRM;

final class Admin
{
	private $repository;
	private $telegram;
	private $max;
	private $forum;
	private $registry;
	private $outbox;

	public function __construct(Repository $repository, Telegram $telegram, MaxClient $max, ManagerForum $forum, Outbox $outbox)
	{
		$this->repository = $repository;
		$this->telegram   = $telegram;
		$this->max        = $max;
		$this->forum      = $forum;
		$this->registry   = new WorkerRegistry();
		$this->outbox     = $outbox;
	}

	public function boot(): void
	{
		add_action('admin_menu', array($this, 'menu'));
		add_action('admin_init', array($this, 'register_settings'));
		add_action('admin_enqueue_scripts', array($this, 'assets'));
		add_action('admin_notices', array($this, 'notices'));
		add_action('add_meta_boxes_' . Repository::POST_TYPE, array($this, 'meta_boxes'), 100);
		add_action('save_post_' . Repository::POST_TYPE, array($this, 'save'), 100);
		add_filter('manage_' . Repository::POST_TYPE . '_posts_columns', array($this, 'columns'), 100);
		add_action('manage_' . Repository::POST_TYPE . '_posts_custom_column', array($this, 'column'), 100, 2);
		add_action('admin_post_lead_crm_set_telegram_webhook', array($this, 'set_telegram_webhook'));
		add_action('admin_post_lead_crm_set_max_webhook', array($this, 'set_max_webhook'));
		add_action('admin_post_lead_crm_sync_worker', array($this, 'sync_worker'));
		add_action('admin_post_lead_crm_retry_topic', array($this, 'retry_topic'));
		add_action('admin_post_lead_crm_retry_job', array($this, 'retry_job'));
		add_action('show_user_profile', array($this, 'user_field'));
		add_action('edit_user_profile', array($this, 'user_field'));
		add_action('personal_options_update', array($this, 'save_user_field'));
		add_action('edit_user_profile_update', array($this, 'save_user_field'));
	}

	public function menu(): void
	{
		add_submenu_page(
			'edit.php?post_type=' . Repository::POST_TYPE,
			__('Настройки CRM', 'lead-crm-messenger'),
			__('Настройки', 'lead-crm-messenger'),
			'manage_options',
			'lead-crm-settings',
			array($this, 'settings_page')
		);
	}

	public function register_settings(): void
	{
		register_setting('lead_crm_messenger', Settings::OPTION, array(
			'type'              => 'array',
			'sanitize_callback' => array(Settings::class, 'sanitize'),
			'default'           => Settings::defaults(),
		));
		Settings::ensure_secrets();
	}

	public function assets(string $hook): void
	{
		$screen = get_current_screen();
		if (!$screen || Repository::POST_TYPE !== $screen->post_type) {
			return;
		}
		wp_enqueue_style('lead-crm-messenger-admin', LEAD_CRM_MESSENGER_URL . 'assets/css/admin.css', array(), LEAD_CRM_MESSENGER_VERSION);
		wp_enqueue_script('lead-crm-messenger-admin', LEAD_CRM_MESSENGER_URL . 'assets/js/admin.js', array(), LEAD_CRM_MESSENGER_VERSION, true);
		$settings = Settings::get();
		wp_localize_script('lead-crm-messenger-admin', 'leadCrmAdmin', array(
			'workerUrl' => untrailingslashit((string) Settings::value('worker_url')),
			'siteKey' => (string) Settings::value('site_key', 'main'),
			'relayMode' => Settings::is_relay(),
			'siteUrl' => untrailingslashit((string) ($settings['worker_public_url'] ?: home_url('/'))),
			'registrationToken' => RelayAuth::registration_token(
				(string) $settings['site_key'],
				(string) ($settings['worker_public_url'] ?: home_url('/')),
				(string) $settings['worker_registration_secret']
			),
			'metrikaGoals' => array(
				'new' => (string) $settings['metrika_goal_new'],
				'in_work' => (string) $settings['metrika_goal_in_work'],
				'processed' => (string) $settings['metrika_goal_processed'],
				'bad_fit' => (string) $settings['metrika_goal_bad_fit'],
			),
		));
	}

	public function settings_page(): void
	{
		if (!current_user_can('manage_options')) {
			return;
		}
		$s = Settings::get();
		if (!empty($_GET['settings-updated']) && !Settings::is_relay()) {
			$result = $this->registry->sync();
			add_settings_error(
				Settings::OPTION,
				'lead_crm_worker_sync',
				is_wp_error($result) ? $result->get_error_message() : __('Сайт автоматически зарегистрирован в Worker.', 'lead-crm-messenger'),
				is_wp_error($result) ? 'error' : 'success'
			);
		}
		$telegram_endpoint = rest_url('lead-crm/v1/telegram') . '?key=' . rawurlencode($s['telegram_webhook_key']);
		$max_endpoint      = rest_url('lead-crm/v1/max');
		$gudok_endpoint    = WorkerRegistry::gudok_webhook_url($s);
		$registration_command = WorkerRegistry::registration_command($s);
		$queue_counts = $this->outbox->counts();
		$queue_failures = $this->outbox->recent_failures(5);
		?>
		<div class="wrap lead-crm-settings">
			<h1><?php esc_html_e('Lead CRM Messenger', 'lead-crm-messenger'); ?></h1>
			<?php settings_errors(); ?>
			<form method="post" action="options.php">
				<?php settings_fields('lead_crm_messenger'); ?>
				<table class="form-table" role="presentation">
					<tr><th><?php esc_html_e('CRM включена', 'lead-crm-messenger'); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr(Settings::OPTION); ?>[enabled]" value="1" <?php checked($s['enabled']); ?>> <?php esc_html_e('Принимать заявки и сообщения', 'lead-crm-messenger'); ?></label></td></tr>
					<tr><th><label for="lead-crm-mode"><?php esc_html_e('Режим подключения', 'lead-crm-messenger'); ?></label></th><td><select id="lead-crm-mode" name="<?php echo esc_attr(Settings::OPTION); ?>[transport_mode]"><option value="relay" <?php selected($s['transport_mode'], 'relay'); ?>>Worker Relay</option><option value="direct" <?php selected($s['transport_mode'], 'direct'); ?>><?php esc_html_e('Прямое подключение', 'lead-crm-messenger'); ?></option></select><p class="description"><?php esc_html_e('Worker Relay не требует исходящих HTTPS-соединений от WordPress.', 'lead-crm-messenger'); ?></p></td></tr>
					<tr><th><label for="lead-crm-site-key">Site key</label></th><td><input id="lead-crm-site-key" class="regular-text" name="<?php echo esc_attr(Settings::OPTION); ?>[site_key]" value="<?php echo esc_attr($s['site_key']); ?>"><p class="description">main, moskva, krasnodar…</p></td></tr>
					<tr><th><label for="lead-crm-worker">Cloudflare Worker URL</label></th><td><input id="lead-crm-worker" class="large-text" type="url" name="<?php echo esc_attr(Settings::OPTION); ?>[worker_url]" value="<?php echo esc_attr($s['worker_url']); ?>" placeholder="https://relay.example.com"></td></tr>
					<tr><th><label for="lead-crm-public-url"><?php esc_html_e('Публичный URL сайта', 'lead-crm-messenger'); ?></label></th><td><input id="lead-crm-public-url" class="large-text" type="url" name="<?php echo esc_attr(Settings::OPTION); ?>[worker_public_url]" value="<?php echo esc_attr($s['worker_public_url']); ?>" placeholder="https://example.com"><p class="description"><?php esc_html_e('На хостинге можно оставить пустым: используется адрес WordPress. Для локального сайта укажите адрес HTTPS-туннеля.', 'lead-crm-messenger'); ?></p></td></tr>
					<tr><th><label for="lead-crm-registration-secret"><?php esc_html_e('Ключ регистрации Worker', 'lead-crm-messenger'); ?></label></th><td><input id="lead-crm-registration-secret" class="large-text code" type="password" autocomplete="off" name="<?php echo esc_attr(Settings::OPTION); ?>[worker_registration_secret]" value="<?php echo esc_attr($s['worker_registration_secret']); ?>"><p class="description"><?php esc_html_e('Общий ключ уже заполнен. Не публикуйте его и меняйте только при ротации секрета Worker.', 'lead-crm-messenger'); ?></p></td></tr>
					<?php if (Settings::is_relay()) : ?><tr><th><?php esc_html_e('Команда регистрации', 'lead-crm-messenger'); ?></th><td><textarea id="lead-crm-registration-command" class="large-text code" rows="4" readonly><?php echo esc_textarea($registration_command); ?></textarea><p><button type="button" class="button" data-lead-crm-copy="#lead-crm-registration-command"><?php esc_html_e('Скопировать команду регистрации', 'lead-crm-messenger'); ?></button></p><p class="description"><?php esc_html_e('Отправьте команду один раз в общей теме нужной супергруппы менеджеров.', 'lead-crm-messenger'); ?></p></td></tr><?php endif; ?>
					<tr><th><?php esc_html_e('Telegram', 'lead-crm-messenger'); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr(Settings::OPTION); ?>[telegram_enabled]" value="1" <?php checked($s['telegram_enabled']); ?>> <?php esc_html_e('Включить', 'lead-crm-messenger'); ?></label></td></tr>
					<tr><th><label for="lead-crm-tg-token">Bot token</label></th><td><input id="lead-crm-tg-token" class="regular-text" type="password" autocomplete="off" name="<?php echo esc_attr(Settings::OPTION); ?>[telegram_bot_token]" value="<?php echo esc_attr($s['telegram_bot_token']); ?>"><p class="description"><?php echo esc_html(Settings::is_relay() ? __('В Relay-режиме токен хранится в Cloudflare Worker; это поле не используется.', 'lead-crm-messenger') : __('Используется WordPress в прямом режиме.', 'lead-crm-messenger')); ?></p></td></tr>
					<tr><th><label for="lead-crm-tg-user">Bot username</label></th><td><input id="lead-crm-tg-user" class="regular-text" name="<?php echo esc_attr(Settings::OPTION); ?>[telegram_bot_username]" value="<?php echo esc_attr($s['telegram_bot_username']); ?>" placeholder="my_bot"></td></tr>
					<tr><th><label for="lead-crm-group">Manager group ID</label></th><td><input id="lead-crm-group" class="regular-text" name="<?php echo esc_attr(Settings::OPTION); ?>[manager_group_id]" value="<?php echo esc_attr($s['manager_group_id']); ?>" placeholder="<?php esc_attr_e('Заполнится автоматически', 'lead-crm-messenger'); ?>"><input type="hidden" name="<?php echo esc_attr(Settings::OPTION); ?>[manager_group_title]" value="<?php echo esc_attr($s['manager_group_title']); ?>"><p class="description"><?php echo esc_html(sprintf(__('Сейчас: %s', 'lead-crm-messenger'), $s['manager_group_title'] ?: __('не подключена; отправьте команду регистрации выше', 'lead-crm-messenger'))); ?></p></td></tr>
					<tr><th>Telegram endpoint</th><td><code><?php echo esc_html($telegram_endpoint); ?></code></td></tr>
					<tr><th><?php esc_html_e('MAX', 'lead-crm-messenger'); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr(Settings::OPTION); ?>[max_enabled]" value="1" <?php checked($s['max_enabled']); ?>> <?php esc_html_e('Включить', 'lead-crm-messenger'); ?></label></td></tr>
					<tr><th><label for="lead-crm-max-token">MAX token</label></th><td><input id="lead-crm-max-token" class="regular-text" type="password" autocomplete="off" name="<?php echo esc_attr(Settings::OPTION); ?>[max_bot_token]" value="<?php echo esc_attr($s['max_bot_token']); ?>"><p class="description"><?php echo esc_html(Settings::is_relay() ? __('В Relay-режиме токен хранится в Cloudflare Worker; это поле не используется.', 'lead-crm-messenger') : __('Используется WordPress в прямом режиме.', 'lead-crm-messenger')); ?></p></td></tr>
					<tr><th><label for="lead-crm-max-user">MAX username</label></th><td><input id="lead-crm-max-user" class="regular-text" name="<?php echo esc_attr(Settings::OPTION); ?>[max_bot_username]" value="<?php echo esc_attr($s['max_bot_username']); ?>"></td></tr>
					<tr><th><label for="lead-crm-max-api">MAX API URL</label></th><td><input id="lead-crm-max-api" class="large-text" type="url" name="<?php echo esc_attr(Settings::OPTION); ?>[max_api_url]" value="<?php echo esc_attr($s['max_api_url']); ?>" placeholder="<?php echo esc_attr(untrailingslashit($s['worker_url']) . '/max-api'); ?>"><p class="description"><?php esc_html_e('Оставьте пустым, чтобы использовать /max-api текущего Worker.', 'lead-crm-messenger'); ?></p></td></tr>
					<tr><th>MAX endpoint</th><td><code><?php echo esc_html($max_endpoint); ?></code></td></tr>
					<tr><th><?php esc_html_e('Gudok', 'lead-crm-messenger'); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr(Settings::OPTION); ?>[gudok_enabled]" value="1" <?php checked($s['gudok_enabled']); ?>> <?php esc_html_e('Принимать звонки в CRM', 'lead-crm-messenger'); ?></label></td></tr>
					<tr><th><label for="lead-crm-gudok-project"><?php esc_html_e('Gudok Project ID', 'lead-crm-messenger'); ?></label></th><td><input id="lead-crm-gudok-project" class="regular-text code" name="<?php echo esc_attr(Settings::OPTION); ?>[gudok_project_id]" value="<?php echo esc_attr($s['gudok_project_id']); ?>" placeholder="11"><p class="description"><?php esc_html_e('Оставьте пустым до получения ID; после заполнения звонки других проектов будут отклоняться.', 'lead-crm-messenger'); ?></p></td></tr>
					<tr><th><label for="lead-crm-gudok-number"><?php esc_html_e('Номер Gudok', 'lead-crm-messenger'); ?></label></th><td><input id="lead-crm-gudok-number" class="regular-text code" name="<?php echo esc_attr(Settings::OPTION); ?>[gudok_number]" value="<?php echo esc_attr($s['gudok_number']); ?>" placeholder="+74951234567"><p class="description"><?php esc_html_e('Справочный номер проекта. Маршрутизация выполняется по защищённому webhook URL.', 'lead-crm-messenger'); ?></p></td></tr>
					<tr><th><?php esc_html_e('Gudok webhook', 'lead-crm-messenger'); ?></th><td><input id="lead-crm-gudok-webhook" class="large-text code" value="<?php echo esc_attr($gudok_endpoint); ?>" readonly><p><button type="button" class="button" data-lead-crm-copy="#lead-crm-gudok-webhook"><?php esc_html_e('Скопировать webhook', 'lead-crm-messenger'); ?></button></p><p class="description"><?php esc_html_e('Укажите этот URL в настройках проекта Gudok и выберите POST.', 'lead-crm-messenger'); ?></p></td></tr>
					<tr><th><?php esc_html_e('Яндекс Метрика', 'lead-crm-messenger'); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr(Settings::OPTION); ?>[metrika_enabled]" value="1" <?php checked($s['metrika_enabled']); ?>> <?php esc_html_e('Передавать статусы CRM как офлайн-конверсии', 'lead-crm-messenger'); ?></label></td></tr>
					<tr><th><label for="lead-crm-metrika-counter"><?php esc_html_e('ID счётчика Метрики', 'lead-crm-messenger'); ?></label></th><td><input id="lead-crm-metrika-counter" class="regular-text code" inputmode="numeric" name="<?php echo esc_attr(Settings::OPTION); ?>[metrika_counter_id]" value="<?php echo esc_attr($s['metrika_counter_id']); ?>" placeholder="111067447"><p><label><input type="checkbox" name="<?php echo esc_attr(Settings::OPTION); ?>[metrika_auto_detect]" value="1" <?php checked($s['metrika_auto_detect']); ?>> <?php esc_html_e('Искать счётчик автоматически в коде сайта', 'lead-crm-messenger'); ?></label></p><p><button type="button" class="button" data-lead-crm-metrika-check><?php esc_html_e('Найти и проверить подключение', 'lead-crm-messenger'); ?></button> <span data-lead-crm-metrika-status></span></p></td></tr>
					<tr><th><?php esc_html_e('Цели статусов Метрики', 'lead-crm-messenger'); ?></th><td><p><label><?php esc_html_e('Новая', 'lead-crm-messenger'); ?> <input class="regular-text code" name="<?php echo esc_attr(Settings::OPTION); ?>[metrika_goal_new]" value="<?php echo esc_attr($s['metrika_goal_new']); ?>"></label></p><p><label><?php esc_html_e('В работе', 'lead-crm-messenger'); ?> <input class="regular-text code" name="<?php echo esc_attr(Settings::OPTION); ?>[metrika_goal_in_work]" value="<?php echo esc_attr($s['metrika_goal_in_work']); ?>"></label></p><p><label><?php esc_html_e('Обработана', 'lead-crm-messenger'); ?> <input class="regular-text code" name="<?php echo esc_attr(Settings::OPTION); ?>[metrika_goal_processed]" value="<?php echo esc_attr($s['metrika_goal_processed']); ?>"></label></p><p><label><?php esc_html_e('Не целевая', 'lead-crm-messenger'); ?> <input class="regular-text code" name="<?php echo esc_attr(Settings::OPTION); ?>[metrika_goal_bad_fit]" value="<?php echo esc_attr($s['metrika_goal_bad_fit']); ?>"></label></p><p class="description"><?php esc_html_e('Цели создаются и проверяются через Cloudflare Worker; OAuth-токены в WordPress не хранятся.', 'lead-crm-messenger'); ?></p></td></tr>
					<tr><th><?php esc_html_e('Webhook key', 'lead-crm-messenger'); ?></th><td><input class="large-text code" name="<?php echo esc_attr(Settings::OPTION); ?>[telegram_webhook_key]" value="<?php echo esc_attr($s['telegram_webhook_key']); ?>"></td></tr>
					<tr><th><?php esc_html_e('Worker Telegram secret', 'lead-crm-messenger'); ?></th><td><input class="large-text code" name="<?php echo esc_attr(Settings::OPTION); ?>[worker_telegram_secret]" value="<?php echo esc_attr($s['worker_telegram_secret']); ?>"><p class="description">Cloudflare secret TELEGRAM_WEBHOOK_SECRET</p></td></tr>
					<tr><th><?php esc_html_e('MAX webhook secret', 'lead-crm-messenger'); ?></th><td><input class="large-text code" name="<?php echo esc_attr(Settings::OPTION); ?>[max_webhook_secret]" value="<?php echo esc_attr($s['max_webhook_secret']); ?>"></td></tr>
					<tr><th><?php esc_html_e('REST API key', 'lead-crm-messenger'); ?></th><td><input class="large-text code" name="<?php echo esc_attr(Settings::OPTION); ?>[public_api_key]" value="<?php echo esc_attr($s['public_api_key']); ?>"><p class="description">POST <?php echo esc_html(rest_url('lead-crm/v1/leads')); ?>, header X-Lead-CRM-Key</p></td></tr>
					<tr><th><?php esc_html_e('Callback secret', 'lead-crm-messenger'); ?></th><td><input class="large-text code" name="<?php echo esc_attr(Settings::OPTION); ?>[callback_secret]" value="<?php echo esc_attr($s['callback_secret']); ?>"></td></tr>
					<tr><th><?php esc_html_e('Создание заявки', 'lead-crm-messenger'); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr(Settings::OPTION); ?>[defer_messenger_leads]" value="1" <?php checked($s['defer_messenger_leads']); ?>> <?php esc_html_e('Создавать заявку только после подключения клиента к Telegram или MAX', 'lead-crm-messenger'); ?></label><p class="description"><?php esc_html_e('До запуска бота переход с сайта хранится как скрытая временная запись и не отправляется в CRM, группу менеджеров или Метрику.', 'lead-crm-messenger'); ?></p></td></tr>
					<tr><th><?php esc_html_e('После заявки', 'lead-crm-messenger'); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr(Settings::OPTION); ?>[redirect_after_submit]" value="1" <?php checked($s['redirect_after_submit']); ?>> <?php esc_html_e('Открывать выбранный мессенджер', 'lead-crm-messenger'); ?></label></td></tr>
					<tr><th><?php esc_html_e('Удаление плагина', 'lead-crm-messenger'); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr(Settings::OPTION); ?>[delete_data]" value="1" <?php checked($s['delete_data']); ?>> <?php esc_html_e('Удалить заявки и настройки при удалении плагина', 'lead-crm-messenger'); ?></label></td></tr>
				</table>
				<?php if (Settings::is_relay()) : ?><h2><?php esc_html_e('Очередь Worker Relay', 'lead-crm-messenger'); ?></h2><p><?php echo esc_html(sprintf(__('Ожидают: %1$d · Взяты Worker: %2$d · Ошибки: %3$d · Выполнены: %4$d', 'lead-crm-messenger'), $queue_counts['pending'], $queue_counts['leased'], $queue_counts['failed'], $queue_counts['done'])); ?></p><?php foreach ($queue_failures as $failure) : ?><p><code><?php echo esc_html($failure['operation'] . ' · ' . $failure['last_error']); ?></code> <a class="button button-small" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=lead_crm_retry_job&uuid=' . rawurlencode($failure['uuid'])), 'lead_crm_retry_job_' . $failure['uuid'])); ?>"><?php esc_html_e('Повторить', 'lead-crm-messenger'); ?></a></p><?php endforeach; ?><?php endif; ?>
				<?php submit_button(); ?>
			</form>
			<?php if (!Settings::is_relay()) : ?>
			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="lead_crm_sync_worker">
				<?php wp_nonce_field('lead_crm_sync_worker'); ?>
				<?php submit_button(__('Синхронизировать сайт с Worker', 'lead-crm-messenger'), 'secondary', 'submit', false); ?>
			</form>
			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="lead_crm_set_telegram_webhook">
				<?php wp_nonce_field('lead_crm_set_telegram_webhook'); ?>
				<?php submit_button(__('Установить Telegram webhook на Worker', 'lead-crm-messenger'), 'secondary', 'submit', false); ?>
			</form>
			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="lead_crm_set_max_webhook">
				<?php wp_nonce_field('lead_crm_set_max_webhook'); ?>
				<?php submit_button(__('Установить MAX webhook на Worker', 'lead-crm-messenger'), 'secondary', 'submit', false); ?>
			</form>
			<?php endif; ?>
		</div>
		<?php
	}

	public function meta_boxes(): void
	{
		remove_meta_box('design-interera-lead-status', Repository::POST_TYPE, 'side');
		remove_meta_box('design-interera-lead-crm-state', Repository::POST_TYPE, 'side');
		remove_meta_box('design-interera-lead-crm-data', Repository::POST_TYPE, 'normal');
		remove_meta_box('design-interera-lead-crm', Repository::POST_TYPE, 'normal');
		add_meta_box('lead-crm-state', __('Статус и ответственный', 'lead-crm-messenger'), array($this, 'state_box'), Repository::POST_TYPE, 'side', 'high');
		add_meta_box('lead-crm-card', __('Клиент и переписка', 'lead-crm-messenger'), array($this, 'card_box'), Repository::POST_TYPE, 'normal', 'high');
	}

	public function state_box(\WP_Post $post): void
	{
		wp_nonce_field('lead_crm_save_state', 'lead_crm_state_nonce');
		$status  = get_post_meta($post->ID, '_lead_status', true) ?: 'new';
		$manager_id = (int) get_post_meta($post->ID, '_lead_crm_manager_id', true);
		$manager = get_post_meta($post->ID, '_lead_crm_manager_name', true) ?: __('Не назначен', 'lead-crm-messenger');
		$users   = get_users(array('role__in' => array('administrator', 'lead_crm_manager'), 'orderby' => 'display_name'));
		?>
		<p><label for="lead-crm-status"><strong><?php esc_html_e('Статус', 'lead-crm-messenger'); ?></strong></label></p>
		<select class="widefat" id="lead-crm-status" name="lead_crm_status"><?php foreach (Domain::statuses() as $key => $label) : ?><option value="<?php echo esc_attr($key); ?>" <?php selected($status, $key); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select>
		<p><label for="lead-crm-manager"><strong><?php esc_html_e('Ответственный', 'lead-crm-messenger'); ?></strong></label></p>
		<select class="widefat" id="lead-crm-manager" name="lead_crm_manager_id"><option value="0"><?php esc_html_e('Не назначен', 'lead-crm-messenger'); ?></option><?php foreach ($users as $user) : ?><option value="<?php echo esc_attr($user->ID); ?>" <?php selected($manager_id, $user->ID); ?>><?php echo esc_html($user->display_name); ?></option><?php endforeach; ?></select>
		<?php if (!$manager_id && __('Не назначен', 'lead-crm-messenger') !== $manager) : ?><p class="description"><?php echo esc_html(sprintf(__('Назначен из Telegram: %s', 'lead-crm-messenger'), $manager)); ?></p><?php endif; ?>
		<?php
	}

	public function card_box(\WP_Post $post): void
	{
		$messages = get_post_meta($post->ID, '_lead_crm_messages', true);
		$messages = is_array($messages) ? $messages : array();
		$thread   = (int) get_post_meta($post->ID, '_lead_crm_manager_thread_id', true);
		$error    = (string) get_post_meta($post->ID, '_lead_crm_topic_error', true);
		$send_error = (string) get_post_meta($post->ID, '_lead_crm_last_send_error', true);
		$metrika_client_id = (string) get_post_meta($post->ID, '_lead_crm_metrika_client_id', true);
		$metrika_error = (string) get_post_meta($post->ID, '_lead_crm_metrika_error', true);
		$metrika_sent = get_post_meta($post->ID, '_lead_crm_metrika_sent', true);
		echo '<pre class="lead-crm-summary">' . esc_html($this->repository->summary($post->ID)) . '</pre>';
		echo '<p><strong>' . esc_html__('Telegram-тема:', 'lead-crm-messenger') . '</strong> ' . ($thread ? '#' . esc_html((string) $thread) : esc_html__('не создана', 'lead-crm-messenger')) . '</p>';
		if ($metrika_client_id) {
			echo '<p><strong>' . esc_html__('Метрика ClientID:', 'lead-crm-messenger') . '</strong> <code>' . esc_html($metrika_client_id) . '</code></p>';
		}
		if (is_array($metrika_sent) && $metrika_sent) {
			echo '<p><strong>' . esc_html__('Передано в Метрику:', 'lead-crm-messenger') . '</strong> ' . esc_html(implode(', ', array_map(static function (string $status): string { return Domain::statuses()[$status] ?? $status; }, array_keys($metrika_sent)))) . '</p>';
		}
		if ($metrika_error) {
			echo '<div class="notice notice-error inline"><p>' . esc_html(sprintf(__('Метрика: %s', 'lead-crm-messenger'), $metrika_error)) . '</p></div>';
		}
		if ($error) {
			echo '<div class="notice notice-error inline"><p>' . esc_html($error) . '</p></div>';
		}
		if ($send_error) {
			echo '<div class="notice notice-error inline"><p>' . esc_html($send_error) . '</p></div>';
		}
		if (!$thread) {
			echo '<p><a class="button" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=lead_crm_retry_topic&lead_id=' . $post->ID), 'lead_crm_retry_topic_' . $post->ID)) . '">' . esc_html__('Создать тему повторно', 'lead-crm-messenger') . '</a></p>';
		}
		echo '<div class="lead-crm-thread">';
		foreach ($messages as $message) {
			$author = sanitize_html_class($message['author'] ?? 'system');
			echo '<div class="lead-crm-message lead-crm-message--' . esc_attr($author) . '"><small>' . esc_html($message['time'] ?? '') . ' · ' . esc_html($message['author'] ?? '') . '</small><div>' . nl2br(esc_html($message['text'] ?? '')) . '</div></div>';
		}
		echo '</div>';
		?>
		<div class="lead-crm-reply">
			<textarea class="widefat" rows="4" name="lead_crm_reply" placeholder="<?php esc_attr_e('Ответ клиенту…', 'lead-crm-messenger'); ?>"></textarea>
			<button class="button button-primary" type="submit" name="lead_crm_send_reply" value="1"><?php esc_html_e('Сохранить карточку и отправить клиенту', 'lead-crm-messenger'); ?></button>
		</div>
		<?php
	}

	public function save(int $post_id): void
	{
		if (wp_is_post_revision($post_id) || !current_user_can('edit_post', $post_id) || empty($_POST['lead_crm_state_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['lead_crm_state_nonce'])), 'lead_crm_save_state')) {
			return;
		}
		$status = sanitize_key(wp_unslash($_POST['lead_crm_status'] ?? 'new'));
		$manager_id = absint($_POST['lead_crm_manager_id'] ?? 0);
		if ($manager_id !== (int) get_post_meta($post_id, '_lead_crm_manager_id', true)) {
			$this->repository->assign_wp_user($post_id, $manager_id);
		}
		if ($this->repository->set_status($post_id, $status)) {
			do_action('lead_crm_status_changed', $post_id, $status);
		}
		if (!empty($_POST['lead_crm_send_reply'])) {
			$reply = sanitize_textarea_field(wp_unslash($_POST['lead_crm_reply'] ?? ''));
			if ('' !== trim($reply)) {
				$result = $this->forum->send_to_client($post_id, $reply);
				if (is_wp_error($result)) {
					update_post_meta($post_id, '_lead_crm_last_send_error', $result->get_error_message());
				} else {
					delete_post_meta($post_id, '_lead_crm_last_send_error');
					$this->repository->add_message($post_id, 'manager', $reply, array('channel' => get_post_meta($post_id, '_lead_crm_channel', true), 'wp_user_id' => get_current_user_id()));
				}
			}
		}
	}

	public function notices(): void
	{
		if (empty($_GET['lead_crm_notice'])) {
			return;
		}
		$message = sanitize_text_field(wp_unslash($_GET['lead_crm_notice']));
		$class   = empty($_GET['lead_crm_error']) ? 'notice-success' : 'notice-error';
		echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
	}

	public function columns(array $columns): array
	{
		return array(
			'cb'               => $columns['cb'] ?? '<input type="checkbox">',
			'title'            => __('Клиент', 'lead-crm-messenger'),
			'lead_crm_status'  => __('Статус', 'lead-crm-messenger'),
			'lead_crm_channel' => __('Канал', 'lead-crm-messenger'),
			'lead_crm_manager' => __('Ответственный', 'lead-crm-messenger'),
			'lead_crm_topic'   => __('Тема', 'lead-crm-messenger'),
			'date'             => $columns['date'] ?? __('Дата', 'lead-crm-messenger'),
		);
	}

	public function column(string $column, int $post_id): void
	{
		if ('lead_crm_status' === $column) {
			$status = get_post_meta($post_id, '_lead_status', true) ?: 'new';
			echo '<span class="lead-crm-status lead-crm-status--' . esc_attr($status) . '">' . esc_html(Domain::statuses()[$status] ?? $status) . '</span>';
		} elseif ('lead_crm_channel' === $column) {
			echo esc_html(get_post_meta($post_id, '_lead_crm_channel', true) ?: '—');
		} elseif ('lead_crm_manager' === $column) {
			echo esc_html(get_post_meta($post_id, '_lead_crm_manager_name', true) ?: __('Не назначен', 'lead-crm-messenger'));
		} elseif ('lead_crm_topic' === $column) {
			$thread = get_post_meta($post_id, '_lead_crm_manager_thread_id', true);
			echo $thread ? '#' . esc_html((string) $thread) : '—';
		}
	}

	public function set_telegram_webhook(): void
	{
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Недостаточно прав.', 'lead-crm-messenger'));
		}
		check_admin_referer('lead_crm_set_telegram_webhook');
		if (Settings::is_relay()) {
			$this->redirect_notice(__('В Relay-режиме webhook управляется Cloudflare Worker.', 'lead-crm-messenger'), false);
		}
		$worker = untrailingslashit((string) Settings::value('worker_url'));
		$result = $worker ? $this->telegram->set_webhook($worker . '/telegram', (string) Settings::value('worker_telegram_secret')) : new \WP_Error('lead_crm_worker_missing', __('Не указан Worker URL.', 'lead-crm-messenger'));
		$this->redirect_notice(is_wp_error($result) ? $result->get_error_message() : __('Telegram webhook установлен.', 'lead-crm-messenger'), is_wp_error($result));
	}

	public function sync_worker(): void
	{
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Недостаточно прав.', 'lead-crm-messenger'));
		}
		check_admin_referer('lead_crm_sync_worker');
		if (Settings::is_relay()) {
			$this->redirect_notice(__('Отправьте команду регистрации в супергруппе Telegram.', 'lead-crm-messenger'), false);
		}
		$result = $this->registry->sync();
		$this->redirect_notice(is_wp_error($result) ? $result->get_error_message() : __('Сайт зарегистрирован в Worker.', 'lead-crm-messenger'), is_wp_error($result));
	}

	public function retry_topic(): void
	{
		$lead_id = absint($_GET['lead_id'] ?? 0);
		if (!$lead_id || !current_user_can('edit_post', $lead_id)) {
			wp_die(esc_html__('Недостаточно прав.', 'lead-crm-messenger'));
		}
		check_admin_referer('lead_crm_retry_topic_' . $lead_id);
		$this->forum->ensure_topic($lead_id);
		wp_safe_redirect(admin_url('post.php?post=' . $lead_id . '&action=edit'));
		exit;
	}

	public function retry_job(): void
	{
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Недостаточно прав.', 'lead-crm-messenger'));
		}
		$uuid = strtolower(sanitize_text_field(wp_unslash($_GET['uuid'] ?? '')));
		check_admin_referer('lead_crm_retry_job_' . $uuid);
		$ok = $this->outbox->retry($uuid);
		$this->redirect_notice($ok ? __('Задание возвращено в очередь.', 'lead-crm-messenger') : __('Задание не найдено или уже выполняется.', 'lead-crm-messenger'), !$ok);
	}

	public function set_max_webhook(): void
	{
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Недостаточно прав.', 'lead-crm-messenger'));
		}
		check_admin_referer('lead_crm_set_max_webhook');
		if (Settings::is_relay()) {
			$this->redirect_notice(__('В Relay-режиме webhook управляется Cloudflare Worker.', 'lead-crm-messenger'), false);
		}
		$worker = untrailingslashit((string) Settings::value('worker_url'));
		$result = $worker
			? $this->max->request('POST', 'subscriptions', array(
				'url'          => $worker . '/max',
				'update_types' => array('bot_started', 'message_created'),
				'secret'       => (string) Settings::value('max_webhook_secret'),
			))
			: new \WP_Error('lead_crm_worker_missing', __('Не указан Worker URL.', 'lead-crm-messenger'));
		$this->redirect_notice(is_wp_error($result) ? $result->get_error_message() : __('MAX webhook установлен.', 'lead-crm-messenger'), is_wp_error($result));
	}

	public function user_field(\WP_User $user): void
	{
		if (!current_user_can('edit_user', $user->ID)) {
			return;
		}
		?>
		<h2><?php esc_html_e('Lead CRM Messenger', 'lead-crm-messenger'); ?></h2>
		<table class="form-table"><tr><th><label for="lead-crm-telegram-id">Telegram user ID</label></th><td><input class="regular-text" id="lead-crm-telegram-id" name="lead_crm_telegram_id" value="<?php echo esc_attr(get_user_meta($user->ID, '_lead_crm_telegram_id', true)); ?>"><p class="description"><?php esc_html_e('Необязательно: связывает Telegram-менеджера с пользователем WordPress.', 'lead-crm-messenger'); ?></p></td></tr></table>
		<?php
	}

	public function save_user_field(int $user_id): void
	{
		if (current_user_can('edit_user', $user_id)) {
			update_user_meta($user_id, '_lead_crm_telegram_id', preg_replace('/\D/', '', sanitize_text_field(wp_unslash($_POST['lead_crm_telegram_id'] ?? ''))));
		}
	}

	private function redirect_notice(string $message, bool $error): void
	{
		$url = add_query_arg(array('page' => 'lead-crm-settings', 'post_type' => Repository::POST_TYPE, 'lead_crm_notice' => $message, 'lead_crm_error' => $error ? '1' : '0'), admin_url('edit.php'));
		wp_safe_redirect($url);
		exit;
	}
}
