<?php

declare(strict_types=1);

$plugin_dir = getenv('LEAD_CRM_PLUGIN_DIR') ?: dirname(__DIR__);
$wp_load = getenv('WP_LOAD_PATH') ?: dirname(__DIR__, 4) . '/wp-load.php';
if (!is_file($wp_load)) {
	fwrite(STDERR, "SKIP: wp-load.php is unavailable\n");
	exit(0);
}

require_once $wp_load;

if (!class_exists('LeadCRM\\Plugin')) {
	require_once rtrim($plugin_dir, '/\\') . '/lead-crm-messenger.php';
	LeadCRM\Plugin::instance()->boot();
	LeadCRM\Repository::register_post_type();
}

$failures = 0;
$tests = 0;

function integration_assert($condition, string $name): void
{
	global $failures, $tests;
	$tests++;
	if (!$condition) {
		$failures++;
		fwrite(STDERR, "FAIL: {$name}\n");
		return;
	}
	echo "PASS: {$name}\n";
}

integration_assert(class_exists('LeadCRM\\Outbox'), 'Outbox class is loaded');
integration_assert(class_exists('LeadCRM\\MessengerTransport'), 'Messenger transport is loaded');
integration_assert(class_exists('LeadCRM\\RelayEndpoints'), 'Relay REST endpoints are loaded');

if (class_exists('LeadCRM\\Outbox')) {
	$outbox = new LeadCRM\Outbox();
	LeadCRM\Outbox::install();
	$uuid = $outbox->enqueue('telegram', 'sendMessage', array('chat_id' => 'integration-test', 'text' => 'test'), array('test_run' => true));
	integration_assert(is_string($uuid) && 36 === strlen($uuid), 'Outbox creates an immutable UUID');
	$jobs = $outbox->lease(1, 'integration-lease', 30);
	integration_assert(1 === count($jobs) && $uuid === ($jobs[0]['uuid'] ?? ''), 'Outbox leases one due job');
	integration_assert(0 === count($outbox->lease(1, 'second-lease', 30)), 'Leased job is not concurrently leased');
	integration_assert($outbox->acknowledge($uuid, 'integration-lease', true, array('message_id' => 1), ''), 'Successful result acknowledges the job');
	$stored = $outbox->get($uuid);
	integration_assert('done' === ($stored['status'] ?? ''), 'Acknowledged job is done');
	$outbox->delete_by_context('test_run', true);

	$duplicate_uuid = '22222222-2222-4222-8222-222222222222';
	$first = $outbox->enqueue('telegram', 'sendMessage', array('chat_id' => 'retry-test', 'text' => 'test'), array('test_run' => true), $duplicate_uuid);
	$second = $outbox->enqueue('telegram', 'sendMessage', array('chat_id' => 'retry-test', 'text' => 'test'), array('test_run' => true), $duplicate_uuid);
	integration_assert($first === $duplicate_uuid && is_wp_error($second), 'Duplicate UUID is rejected');
	for ($attempt = 1; $attempt <= 6; $attempt++) {
		global $wpdb;
		$wpdb->update(LeadCRM\Outbox::table(), array('available_at' => gmdate('Y-m-d H:i:s')), array('uuid' => $duplicate_uuid));
		$lease = 'retry-' . $attempt;
		$leased = $outbox->lease(20, $lease, 30);
		$job = current(array_filter($leased, static function (array $candidate) use ($duplicate_uuid): bool { return $candidate['uuid'] === $duplicate_uuid; }));
		integration_assert(is_array($job), 'Retry attempt ' . $attempt . ' can be leased when due');
		$outbox->acknowledge($duplicate_uuid, $lease, false, array(), 'temporary test error');
	}
	$failed = $outbox->get($duplicate_uuid);
	integration_assert('failed' === ($failed['status'] ?? '') && 6 === ($failed['attempts'] ?? 0), 'Sixth provider failure becomes visible failed job');
	integration_assert($outbox->retry($duplicate_uuid), 'Failed job can be manually retried');
	integration_assert('pending' === ($outbox->get($duplicate_uuid)['status'] ?? ''), 'Manual retry returns job to pending');
	$outbox->delete_by_context('test_run', true);

	$original_settings = LeadCRM\Settings::get();
	$relay_settings = $original_settings;
	$relay_settings['transport_mode'] = 'relay';
	$relay_settings['manager_group_id'] = '-100999';
	LeadCRM\Settings::save($relay_settings);
	$http_calls = 0;
	$http_spy = static function ($preempt) use (&$http_calls) {
		$http_calls++;
		return $preempt;
	};
	add_filter('pre_http_request', $http_spy, 1);
	$transport = new LeadCRM\MessengerTransport($outbox, new LeadCRM\Telegram(), new LeadCRM\MaxClient());
	$queued = $transport->send_telegram('123', 'Relay test', array(), array('test_run' => true));
	remove_filter('pre_http_request', $http_spy, 1);
	integration_assert(is_array($queued) && !empty($queued['queued']), 'Relay transport queues Telegram operation');
	integration_assert(0 === $http_calls, 'Relay transport performs zero outbound WordPress HTTP requests');
	$outbox->delete_by_context('test_run', true);

	$repository = new LeadCRM\Repository();
	$lead_id = $repository->create(array('name' => 'Relay Integration', 'phone' => '+49000000000', 'message' => 'Queue chain', 'messenger' => 'phone'));
	integration_assert(is_int($lead_id) && $lead_id > 0, 'Integration lead is created');
	$table = LeadCRM\Outbox::table();
	$topic_row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE context LIKE %s AND operation='createForumTopic' ORDER BY id DESC LIMIT 1", '%\"lead_id\":' . (int) $lead_id . '%'), ARRAY_A);
	if (is_array($topic_row)) {
		$topic_row['payload'] = json_decode($topic_row['payload'], true) ?: array();
		$topic_row['context'] = json_decode($topic_row['context'], true) ?: array();
	}
	integration_assert(is_array($topic_row), 'New lead queues topic creation');
	$forum = new LeadCRM\ManagerForum($repository, $transport, $outbox);
	$keyboard_method = new ReflectionMethod($forum, 'keyboard');
	$keyboard = $keyboard_method->invoke($forum, $lead_id);
	$keyboard_buttons = array_merge(...$keyboard['inline_keyboard']);
	$keyboard_labels = array_column($keyboard_buttons, 'text');
	$keyboard_actions = array_map(static function (array $button): string {
		$parsed = LeadCRM\Domain::parse_callback((string) $button['callback_data'], (string) LeadCRM\Settings::value('callback_secret'));
		return (string) ($parsed['action'] ?? '');
	}, $keyboard_buttons);
	integration_assert(array('🟢 Целевой', '🔴 Не целевой') === $keyboard_labels, 'Manager card exposes the two outcome buttons without a separate claim button');
	integration_assert(array('status_processed', 'status_bad_fit') === $keyboard_actions, 'Outcome buttons preserve processed and bad-fit CRM statuses');
	$card_text_method = new ReflectionMethod($forum, 'card_text');
	$card_text = (string) $card_text_method->invoke($forum, $lead_id);
	integration_assert(false !== strpos($card_text, 'Способ связи: Телефон'), 'Manager card shows a human-readable contact method');
	integration_assert(false === strpos($card_text, 'Messenger:'), 'Manager card does not expose the internal Messenger field name');
	integration_assert(false === strpos($card_text, "\nКанал:"), 'Manager card does not expose the internal channel state');
	$metrika = new LeadCRM\Metrika($outbox);
	$processor = new LeadCRM\RelayResultProcessor($forum, $metrika);
	$processor->apply($topic_row, true, array('message_thread_id' => 987), '');
	integration_assert(987 === (int) get_post_meta($lead_id, '_lead_crm_manager_thread_id', true), 'Topic result stores Telegram thread ID');
	$card_row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE context LIKE %s AND operation='sendMessage' AND context LIKE %s ORDER BY id DESC LIMIT 1", '%\"lead_id\":' . (int) $lead_id . '%', '%\"effect\":\"card_sent\"%'), ARRAY_A);
	if (is_array($card_row)) {
		$card_row['payload'] = json_decode($card_row['payload'], true) ?: array();
		$card_row['context'] = json_decode($card_row['context'], true) ?: array();
	}
	integration_assert(is_array($card_row), 'Topic result queues manager card');
	$processor->apply($card_row, true, array('message_id' => 654), '');
	integration_assert(654 === (int) get_post_meta($lead_id, '_lead_crm_manager_card_message_id', true), 'Card result stores message ID');
	$pin_count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE context LIKE %s AND operation='pinChatMessage'", '%\"lead_id\":' . (int) $lead_id . '%'));
	integration_assert(1 === $pin_count, 'Card result queues one pin operation');
	$status_button = $keyboard_buttons[array_search('status_processed', $keyboard_actions, true)] ?? array();
	$forum->process_callback(array(
		'id' => 'status-callback-test',
		'data' => (string) ($status_button['callback_data'] ?? ''),
		'from' => array('id' => 7001, 'first_name' => 'Тестовый', 'last_name' => 'Менеджер'),
		'message' => array('chat' => array('id' => '-100999'), 'message_thread_id' => 987),
	));
	integration_assert('7001' === (string) get_post_meta($lead_id, '_lead_crm_manager_telegram_id', true), 'First outcome click automatically assigns the manager');
	integration_assert('processed' === (string) get_post_meta($lead_id, '_lead_status', true), 'First outcome click applies the selected status after automatic assignment');
	$outbox->delete_by_context('lead_id', (int) $lead_id);
	wp_delete_post($lead_id, true);

	$reply_lead_id = $repository->create(array('name' => 'Reply Integration', 'messenger' => 'telegram'));
	update_post_meta($reply_lead_id, '_lead_crm_manager_group_id', '-100999');
	update_post_meta($reply_lead_id, '_lead_crm_manager_thread_id', 988);
	update_post_meta($reply_lead_id, '_lead_crm_channel', 'telegram');
	update_post_meta($reply_lead_id, '_lead_crm_telegram_chat_id', '5001');
	$forum->process_manager_message(array(
		'chat' => array('id' => '-100999', 'type' => 'supergroup'),
		'message_thread_id' => 988,
		'from' => array('id' => 7002, 'first_name' => 'Ответивший', 'last_name' => 'Менеджер', 'is_bot' => false),
		'text' => 'Первый ответ менеджера',
	));
	integration_assert('7002' === (string) get_post_meta($reply_lead_id, '_lead_crm_manager_telegram_id', true), 'First topic reply automatically assigns the manager');
	$reply_messages = get_post_meta($reply_lead_id, '_lead_crm_messages', true);
	$reply_messages = is_array($reply_messages) ? $reply_messages : array();
	$last_reply = end($reply_messages);
	integration_assert('Первый ответ менеджера' === (string) ($last_reply['text'] ?? ''), 'First topic reply is delivered after automatic assignment');
	$outbox->delete_by_context('lead_id', (int) $reply_lead_id);
	wp_delete_post($reply_lead_id, true);

	$gudok_settings = $relay_settings;
	$gudok_settings['gudok_enabled'] = '1';
	$gudok_settings['gudok_project_id'] = '11';
	$gudok_settings['gudok_number'] = '+78612983444';
	LeadCRM\Settings::save($gudok_settings);
	$gudok = new LeadCRM\Gudok($repository, $forum);
	$call = array(
		'id' => 721,
		'project_id' => 11,
		'project_title' => 'Moscow',
		'dst' => '74950000000',
		'adv_channel_id' => '50',
		'adv_channel_name' => 'Яндекс Директ',
		'src' => '84951234567',
		'duration' => 23,
		'billsec' => 13,
		'callstatus' => 'ANSWERED',
		'date' => '2026-08-11 08:29:03 UTC',
		'region' => 'Москва',
		'call_number' => 1,
		'audio' => 'https://in.gudok.tel/api/audio/test.mp3',
	);
	$gudok_result = $gudok->ingest($call);
	integration_assert(is_array($gudok_result) && !empty($gudok_result['created']), 'Gudok call creates a CRM lead even when the test destination differs from the saved reference number');
	$gudok_lead_id = (int) ($gudok_result['lead_id'] ?? 0);
	integration_assert('phone' === get_post_meta($gudok_lead_id, '_lead_crm_channel', true), 'Gudok lead is marked as a phone channel');
	integration_assert('74951234567' === get_post_meta($gudok_lead_id, '_lead_phone_normalized', true), 'Gudok caller phone is normalized');
	integration_assert(1 === count((array) get_post_meta($gudok_lead_id, '_lead_crm_gudok_calls', true)), 'Gudok call history is stored');
	$duplicate_call = $gudok->ingest($call);
	integration_assert(is_array($duplicate_call) && !empty($duplicate_call['duplicate']) && $gudok_lead_id === (int) $duplicate_call['lead_id'], 'Repeated Gudok webhook is idempotent');
	$outbox->delete_by_context('lead_id', $gudok_lead_id);
	wp_delete_post($gudok_lead_id, true);
	LeadCRM\Settings::save($original_settings);
}

echo "\n{$tests} integration tests, {$failures} failures\n";
exit($failures ? 1 : 0);
