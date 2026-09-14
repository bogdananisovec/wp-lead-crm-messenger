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

function deferred_assert($condition, string $name): void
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

$repository = new LeadCRM\Repository();
$has_create_pending = method_exists($repository, 'create_pending');
$has_activate_pending = method_exists($repository, 'activate_pending');
deferred_assert($has_create_pending, 'repository can create a hidden pending messenger lead');
deferred_assert($has_activate_pending, 'repository can activate a pending messenger lead');

if (!$has_create_pending || !$has_activate_pending) {
	echo "\n{$tests} integration tests, {$failures} failures\n";
	exit(1);
}

$original_settings = LeadCRM\Settings::get();
$settings = $original_settings;
$settings['transport_mode'] = 'relay';
$settings['manager_group_id'] = '';
$settings['metrika_enabled'] = '';
$settings['defer_messenger_leads'] = '1';
LeadCRM\Settings::save($settings);

$created_events = 0;
$created_listener = static function () use (&$created_events): void {
	$created_events++;
};
add_action('lead_crm_after_lead_created', $created_listener, 1, 2);

$lead_id = 0;
try {
	$lead_id = $repository->create_pending(array(
		'name' => 'Deferred Integration',
		'messenger' => 'telegram',
		'source_url' => 'https://moskva.example/deferred-test',
		'metrika_client_id' => '1234567890.1234567890',
	));
	deferred_assert(is_int($lead_id) && $lead_id > 0, 'pending messenger lead receives a stable payload ID');

	$post = $lead_id ? get_post($lead_id) : null;
	deferred_assert($post && 'auto-draft' === $post->post_status, 'pending messenger lead is hidden as an auto-draft');
	deferred_assert('1' === get_post_meta($lead_id, '_lead_crm_pending', true), 'pending marker is stored');
	deferred_assert(0 === $created_events, 'pending click does not emit the lead-created event');

	$visible_ids = get_posts(array(
		'post_type' => LeadCRM\Repository::POST_TYPE,
		'post_status' => 'any',
		'numberposts' => -1,
		'fields' => 'ids',
	));
	deferred_assert(!in_array($lead_id, $visible_ids, true), 'pending click is absent from regular CRM queries');

	$payload = $repository->start_payload($lead_id);
	deferred_assert($lead_id === $repository->find_by_payload($payload), 'pending payload resolves before bot connection');

	deferred_assert(true === $repository->activate_pending($lead_id), 'bot connection activates the pending lead');
	$post = get_post($lead_id);
	deferred_assert($post && 'private' === $post->post_status, 'activated lead becomes a regular private CRM lead');
	deferred_assert('' === get_post_meta($lead_id, '_lead_crm_pending', true), 'activation removes the pending marker');
	deferred_assert(1 === $created_events, 'activation emits the lead-created event exactly once');

	deferred_assert(true === $repository->activate_pending($lead_id), 'repeated bot start is idempotent');
	deferred_assert(1 === $created_events, 'repeated bot start does not emit another lead-created event');
} finally {
	remove_action('lead_crm_after_lead_created', $created_listener, 1);
	if ($lead_id) {
		wp_delete_post($lead_id, true);
	}
	LeadCRM\Settings::save($original_settings);
}

echo "\n{$tests} integration tests, {$failures} failures\n";
exit($failures ? 1 : 0);
