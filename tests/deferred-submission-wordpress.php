<?php

declare(strict_types=1);

if (!defined('DOING_AJAX')) {
	define('DOING_AJAX', true);
}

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

$original_settings = LeadCRM\Settings::get();
$settings = $original_settings;
$settings['defer_messenger_leads'] = '1';
$settings['manager_group_id'] = '';
$settings['metrika_enabled'] = '';
LeadCRM\Settings::save($settings);

$created_events = 0;
$created_listener = static function () use (&$created_events): void {
	$created_events++;
};
add_action('lead_crm_after_lead_created', $created_listener, 1, 2);

$die_filter = static function () {
	return static function (): void {
		throw new RuntimeException('wp_die');
	};
};
add_filter('wp_die_ajax_handler', $die_filter);

$original_post = $_POST;
$original_request = $_REQUEST;
$lead_id = 0;
$failures = 0;
$tests = 0;

$assert = static function ($condition, string $name) use (&$failures, &$tests): void {
	$tests++;
	if (!$condition) {
		$failures++;
		fwrite(STDERR, "FAIL: {$name}\n");
		return;
	}
	echo "PASS: {$name}\n";
};

try {
	$_POST = array(
		'action' => 'design_interera_submit_lead',
		'nonce' => wp_create_nonce('design_interera_submit_lead'),
		'messenger' => 'telegram',
		'form_context' => 'hero_quiz',
		'privacy' => '1',
		'source_url' => 'https://moskva.example/deferred-quiz-test',
	);
	$_REQUEST = $_POST;

	ob_start();
	try {
		(new LeadCRM\Repository())->ajax_submit();
	} catch (RuntimeException $error) {
		if ('wp_die' !== $error->getMessage()) {
			throw $error;
		}
	}
	$json = ob_get_clean();
	$response = json_decode((string) $json, true);
	$lead_id = (int) ($response['data']['lead_id'] ?? 0);

	$assert(!empty($response['success']), 'quiz messenger submission succeeds');
	$assert($lead_id > 0, 'quiz messenger submission returns a lead payload ID');
	$post = $lead_id ? get_post($lead_id) : null;
	$assert($post && 'auto-draft' === $post->post_status, 'quiz selection stays hidden before Telegram start');
	$assert('1' === get_post_meta($lead_id, '_lead_crm_pending', true), 'quiz selection receives the pending marker');
	$assert(0 === $created_events, 'quiz selection does not emit lead-created before Telegram start');
	$assert(!empty($response['data']['messengers']['telegram']['url']), 'messenger-only entry still returns the Telegram bot handoff');
} finally {
	if (ob_get_level()) {
		ob_end_clean();
	}
	$_POST = $original_post;
	$_REQUEST = $original_request;
	remove_filter('wp_die_ajax_handler', $die_filter);
	remove_action('lead_crm_after_lead_created', $created_listener, 1);
	if ($lead_id) {
		wp_delete_post($lead_id, true);
	}
	LeadCRM\Settings::save($original_settings);
}

echo "\n{$tests} integration tests, {$failures} failures\n";
exit($failures ? 1 : 0);
