<?php

declare(strict_types=1);

$domain_file = dirname(__DIR__) . '/src/Domain.php';
$registry_file = dirname(__DIR__) . '/src/WorkerRegistry.php';
$settings_file = dirname(__DIR__) . '/src/Settings.php';
$package_defaults_file = dirname(__DIR__) . '/src/PackageDefaults.php';
$relay_auth_file = dirname(__DIR__) . '/src/RelayAuth.php';
$metrika_file = dirname(__DIR__) . '/src/Metrika.php';
$repository_file = dirname(__DIR__) . '/src/Repository.php';
$gudok_file = dirname(__DIR__) . '/src/Gudok.php';
$access_control_file = dirname(__DIR__) . '/src/AccessControl.php';

if (is_file($domain_file)) {
	require_once $domain_file;
}
if (is_file($registry_file)) {
	require_once $registry_file;
}
if (is_file($settings_file)) {
	require_once $settings_file;
}
if (is_file($package_defaults_file)) {
	require_once $package_defaults_file;
}
if (is_file($relay_auth_file)) {
	require_once $relay_auth_file;
}
if (is_file($metrika_file)) {
	require_once $metrika_file;
}
if (is_file($repository_file)) {
	require_once $repository_file;
}
if (is_file($gudok_file)) {
	require_once $gudok_file;
}
if (is_file($access_control_file)) {
	require_once $access_control_file;
}

$failures = 0;
$tests    = 0;

function assert_same($expected, $actual, string $name): void
{
	global $failures, $tests;
	$tests++;

	if ($expected !== $actual) {
		$failures++;
		fwrite(STDERR, "FAIL: {$name}\nExpected: " . var_export($expected, true) . "\nActual:   " . var_export($actual, true) . "\n\n");
		return;
	}

	echo "PASS: {$name}\n";
}

if (!class_exists('LeadCRM\\Domain')) {
	fwrite(STDERR, "FAIL: LeadCRM\\Domain is not implemented\n");
	exit(1);
}

if (!class_exists('LeadCRM\\WorkerRegistry')) {
	fwrite(STDERR, "FAIL: LeadCRM\\WorkerRegistry is not implemented\n");
	exit(1);
}

assert_same(true, method_exists('LeadCRM\\Settings', 'can_write_secret_defaults'), 'settings expose a guard for secret initialization');
assert_same(true, class_exists('LeadCRM\\Metrika'), 'Metrika integration is available');
assert_same(true, class_exists('LeadCRM\\AccessControl'), 'lead-manager access control is available');
assert_same(true, class_exists('LeadCRM\\Gudok'), 'Gudok call integration is available');
if (class_exists('LeadCRM\\AccessControl')) {
	$manager_caps = LeadCRM\AccessControl::manager_capabilities();
	assert_same(true, in_array('read', $manager_caps, true), 'lead manager may enter WordPress admin');
	assert_same(true, in_array('edit_design_leads', $manager_caps, true), 'lead manager may access CRM leads');
	assert_same(false, in_array('edit_posts', $manager_caps, true), 'lead manager cannot access regular posts');
	assert_same(false, in_array('level_0', $manager_caps, true), 'lead manager does not inherit legacy dashboard access');
	assert_same(false, in_array('delete_design_leads', $manager_caps, true), 'lead manager cannot delete CRM leads');
	assert_same(false, in_array('manage_options', $manager_caps, true), 'lead manager cannot access site settings');
}
if (class_exists('LeadCRM\\Metrika')) {
	assert_same('1234567890.1234567890', LeadCRM\Metrika::sanitize_client_id('1234567890.1234567890'), 'Metrika ClientID is accepted');
	assert_same('', LeadCRM\Metrika::sanitize_client_id('bad client id'), 'invalid Metrika ClientID is rejected');
}
if (method_exists('LeadCRM\\Settings', 'can_write_secret_defaults')) {
	assert_same(false, LeadCRM\Settings::can_write_secret_defaults(''), 'corrupt existing settings are never overwritten with defaults');
	assert_same(true, LeadCRM\Settings::can_write_secret_defaults(false), 'missing settings may be initialized on first activation');
	assert_same(true, LeadCRM\Settings::can_write_secret_defaults(array('site_key' => 'local')), 'valid settings may receive missing secrets');
}

assert_same(true, class_exists('LeadCRM\\PackageDefaults'), 'private package defaults are available');
assert_same(true, method_exists('LeadCRM\\Settings', 'merge_install_defaults'), 'settings expose an install migration helper');
assert_same(true, method_exists('LeadCRM\\Settings', 'mode'), 'settings expose transport mode');
if (class_exists('LeadCRM\\PackageDefaults') && method_exists('LeadCRM\\Settings', 'merge_install_defaults')) {
	$package = LeadCRM\PackageDefaults::values();
	assert_same('relay', $package['transport_mode'] ?? '', 'fresh package selects relay mode');
	assert_same('', $package['worker_url'] ?? '', 'public package has no production Worker');
	assert_same('', $package['telegram_bot_username'] ?? '', 'public package has no configured Telegram bot');
	assert_same('', $package['max_bot_username'] ?? '', 'public package has no configured MAX bot');
	assert_same('', $package['worker_registration_secret'] ?? '', 'public package contains no registration secret');
	assert_same('', LeadCRM\Settings::defaults()['metrika_enabled'], 'Metrika stays opt-in on new sites');
	assert_same('lead_crm_processed', LeadCRM\Settings::defaults()['metrika_goal_processed'], 'Metrika status goals have portable defaults');

	$migrated = LeadCRM\Settings::merge_install_defaults(array(
		'site_key' => 'moskva',
		'telegram_bot_token' => 'saved-direct-token',
	), 'https://moskva.example/');
	assert_same('moskva', $migrated['site_key'], 'existing site key is preserved');
	assert_same('saved-direct-token', $migrated['telegram_bot_token'], 'saved Direct token is preserved');
	assert_same('https://moskva.example', $migrated['worker_public_url'], 'missing public URL is populated');
	assert_same('relay', $migrated['transport_mode'], 'missing mode migrates to relay');
	foreach (array('callback_secret', 'public_api_key', 'telegram_webhook_key', 'worker_telegram_secret', 'max_webhook_secret') as $secret_key) {
		assert_same(true, 1 === preg_match('/^[A-Za-z0-9_-]{32}$/', (string) $migrated[$secret_key]), $secret_key . ' is generated');
	}
	assert_same(5, count(array_unique(array_intersect_key($migrated, array_flip(array('callback_secret', 'public_api_key', 'telegram_webhook_key', 'worker_telegram_secret', 'max_webhook_secret'))))), 'generated site secrets are distinct');
}

assert_same(true, class_exists('LeadCRM\\RelayAuth'), 'relay authentication helper is available');
if (class_exists('LeadCRM\\RelayAuth')) {
	$registration_secret = 'test-registration-secret-1234567890';
	$token = LeadCRM\RelayAuth::registration_token('main', 'https://dizaininteriera.ru/', $registration_secret);
	assert_same(
		'lcsite1.eyJ2IjoxLCJzaXRlX2tleSI6Im1haW4iLCJzaXRlX3VybCI6Imh0dHBzOi8vZGl6YWluaW50ZXJpZXJhLnJ1In0.579ba1a24ee4e8275701f386634f8ea1d2334ff3b75658b2bc37c94b7e70b362',
		$token,
		'registration token matches the shared PHP/Worker vector'
	);
	assert_same(array('v' => 1, 'site_key' => 'main', 'site_url' => 'https://dizaininteriera.ru'), LeadCRM\RelayAuth::parse_registration_token($token, $registration_secret), 'registration token round-trips');
	assert_same(null, LeadCRM\RelayAuth::parse_registration_token($token . '0', $registration_secret), 'tampered registration token is rejected');
	assert_same('d07e3c1a88ae2c15f4d8a23f3f83c3ce33c1543d0fcfbd2a30205ba7bccec196', LeadCRM\RelayAuth::derive_site_secret($registration_secret, 'main', 'https://dizaininteriera.ru/'), 'site secret matches the shared PHP/Worker vector');
	assert_same('21b1d9fd0ef71f835919b8a3e20961929445bef5172e3106b866f70feba9d979', LeadCRM\RelayAuth::derive_gudok_token($registration_secret, 'main', 'https://dizaininteriera.ru/'), 'Gudok webhook token matches the shared PHP/Worker vector');
	$body = '{"limit":20}';
	$site_secret = LeadCRM\RelayAuth::derive_site_secret($registration_secret, 'main', 'https://dizaininteriera.ru/');
	$signature = LeadCRM\RelayAuth::sign_request($site_secret, 1723300000, 'POST', '/wp-json/lead-crm/v1/relay/lease', $body);
	assert_same('5b44f208d175220812e9a65f2f2a91a875c9725cce998bce6adfbf31929a222f', $signature, 'request signature matches the shared PHP/Worker vector');
	assert_same(true, LeadCRM\RelayAuth::verify_request($site_secret, 1723300000, 'POST', '/wp-json/lead-crm/v1/relay/lease', $body, $signature, 1723300000), 'valid relay request is accepted');
	assert_same(false, LeadCRM\RelayAuth::verify_request($site_secret, 1723300000, 'POST', '/wp-json/lead-crm/v1/relay/lease', $body . 'x', $signature, 1723300000), 'tampered relay body is rejected');
	assert_same(false, LeadCRM\RelayAuth::verify_request($site_secret, 1723300000, 'POST', '/wp-json/lead-crm/v1/relay/result', $body, $signature, 1723300000), 'wrong relay path is rejected');
	assert_same(false, LeadCRM\RelayAuth::verify_request($site_secret, 1723300000, 'POST', '/wp-json/lead-crm/v1/relay/lease', $body, $signature, 1723300301), 'stale relay request is rejected');
}

assert_same(true, method_exists('LeadCRM\\Settings', 'prepare_for_storage'), 'settings expose tunnel-safe storage encoding');
assert_same(true, method_exists('LeadCRM\\Settings', 'restore_from_storage'), 'settings expose tunnel-safe storage decoding');
if (method_exists('LeadCRM\\Settings', 'prepare_for_storage') && method_exists('LeadCRM\\Settings', 'restore_from_storage')) {
	$tunnel_settings = array('site_key' => 'local', 'worker_public_url' => 'https://adaptable-volcano.localsite.io');
	$stored_settings = LeadCRM\Settings::prepare_for_storage($tunnel_settings);
	assert_same(false, false !== strpos(serialize($stored_settings), 'adaptable-volcano.localsite.io'), 'serialized option never exposes the Live Link hostname');
	assert_same($tunnel_settings, LeadCRM\Settings::restore_from_storage($stored_settings), 'encoded public URL round-trips for plugin consumers');
}

use LeadCRM\Domain;

assert_same(
	array(
		'site_key'     => 'local',
		'telegram_url' => 'https://adaptable-volcano.localsite.io/wp-json/lead-crm/v1/telegram?key=webhook-key',
		'max_url'      => 'https://adaptable-volcano.localsite.io/wp-json/lead-crm/v1/max',
		'gudok_url'    => 'https://adaptable-volcano.localsite.io/wp-json/lead-crm/v1/gudok',
	),
	LeadCRM\WorkerRegistry::registration_payload(array(
		'site_key'            => 'local',
		'worker_public_url'    => 'https://adaptable-volcano.localsite.io/',
		'telegram_webhook_key' => 'webhook-key',
	)),
	'WordPress builds a complete Worker registration without manual route editing'
);

assert_same(
	'/crm_register lcsite1.eyJ2IjoxLCJzaXRlX2tleSI6Im1haW4iLCJzaXRlX3VybCI6Imh0dHBzOi8vZGl6YWluaW50ZXJpZXJhLnJ1In0.579ba1a24ee4e8275701f386634f8ea1d2334ff3b75658b2bc37c94b7e70b362',
	LeadCRM\WorkerRegistry::registration_command(array(
		'site_key' => 'main',
		'worker_public_url' => 'https://dizaininteriera.ru/',
		'worker_registration_secret' => 'test-registration-secret-1234567890',
	)),
	'WordPress generates the signed group registration command without HTTP'
);

assert_same(
	'moskva',
	Domain::site_key_from_payload('moskva_l4262_fei3sj1iefxvb2zkxtxmrw258vutq4at'),
	'site payload routes to the named site'
);

assert_same(
	'',
	Domain::site_key_from_payload('l4262_fei3sj1iefxvb2zkxtxmrw258vutq4at'),
	'legacy payload stays on the default site'
);

assert_same(
	array('lead_id' => 4262, 'token' => 'abc123', 'site_key' => 'moskva'),
	Domain::parse_start_payload('moskva_l4262_abc123'),
	'start payload exposes lead, token, and site'
);

assert_same(
	array('lead_id' => 4262, 'token' => 'abc123', 'site_key' => ''),
	Domain::parse_start_payload('l4262_abc123'),
	'legacy start payload remains supported'
);

assert_same(null, Domain::parse_start_payload('moskva-l4262-abc123'), 'malformed payload is rejected');

assert_same('telegram', Domain::normalize_channel('Телеграм'), 'Russian Telegram label is normalized');
assert_same('max', Domain::normalize_channel('МАКС'), 'Russian MAX label is normalized');
assert_same('74951234567', LeadCRM\Repository::normalize_phone('8 (495) 123-45-67'), 'Russian phone is normalized for Gudok matching');
assert_same('491701234567', LeadCRM\Repository::normalize_phone('+49 170 1234567'), 'international phone is normalized for Gudok matching');

$has_deferred_policy = method_exists('LeadCRM\\Repository', 'should_defer_messenger_lead');
assert_same(true, $has_deferred_policy, 'repository exposes the deferred messenger lead policy');
if ($has_deferred_policy) {
	assert_same(true, LeadCRM\Repository::should_defer_messenger_lead('telegram', true), 'Telegram entry is deferred when the setting is enabled');
	assert_same(true, LeadCRM\Repository::should_defer_messenger_lead('max', true), 'MAX entry is deferred when the setting is enabled');
	assert_same(false, LeadCRM\Repository::should_defer_messenger_lead('telegram', false), 'Telegram entry remains immediate when the setting is disabled');
	assert_same(false, LeadCRM\Repository::should_defer_messenger_lead('phone', true), 'phone leads are never deferred');
}

$callback = Domain::build_callback('claim', 4262, 'moskva', 'secret-key');
assert_same(
	array('action' => 'claim', 'lead_id' => 4262, 'site_key' => 'moskva'),
	Domain::parse_callback($callback, 'secret-key'),
	'signed manager callback round-trips'
);
assert_same(null, Domain::parse_callback($callback . 'x', 'secret-key'), 'tampered callback is rejected');
assert_same(null, Domain::parse_callback($callback, 'different-secret'), 'callback signed by another site is rejected');

assert_same(
	array('new', 'in_work', 'processed', 'bad_fit'),
	array_keys(Domain::statuses()),
	'portable CRM exposes the agreed status workflow'
);

$manager_update = array(
	'message' => array(
		'chat'              => array('id' => -100123, 'type' => 'supergroup'),
		'message_thread_id' => 77,
		'from'              => array('id' => 9001, 'is_bot' => false),
		'text'              => 'Ответ менеджера',
	),
);
assert_same(
	array('group_id' => '-100123', 'thread_id' => 77, 'telegram_user_id' => '9001', 'text' => 'Ответ менеджера'),
	Domain::manager_topic_message($manager_update),
	'manager topic message is normalized'
);

$manager_update['message']['from']['is_bot'] = true;
assert_same(null, Domain::manager_topic_message($manager_update), 'bot topic messages do not loop back to clients');

echo "\n{$tests} tests, {$failures} failures\n";
exit($failures > 0 ? 1 : 0);
