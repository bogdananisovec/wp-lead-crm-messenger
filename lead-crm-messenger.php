<?php
/**
 * Plugin Name: Lead CRM Messenger
 * Description: CRM for website leads with Telegram/MAX client chats and one Telegram forum topic per lead.
 * Version: 1.4.3
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: Bogdan Anisovec
 * Text Domain: lead-crm-messenger
 */

if (!defined('ABSPATH')) {
	exit;
}

define('LEAD_CRM_MESSENGER_VERSION', '1.4.3');
define('LEAD_CRM_MESSENGER_FILE', __FILE__);
define('LEAD_CRM_MESSENGER_DIR', plugin_dir_path(__FILE__));
define('LEAD_CRM_MESSENGER_URL', plugin_dir_url(__FILE__));
define('LEAD_CRM_MESSENGER_ACTIVE', true);

require_once LEAD_CRM_MESSENGER_DIR . 'src/Domain.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/PackageDefaults.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/RelayAuth.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/Settings.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/WorkerRegistry.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/Repository.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/AccessControl.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/Outbox.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/Telegram.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/Max.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/MessengerTransport.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/ManagerForum.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/Metrika.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/Gudok.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/RelayResultProcessor.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/RelayEndpoints.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/Webhooks.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/Admin.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/LegacyCompatibility.php';
require_once LEAD_CRM_MESSENGER_DIR . 'src/Plugin.php';

register_activation_hook(__FILE__, array('LeadCRM\\Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('LeadCRM\\Plugin', 'deactivate'));

add_action('plugins_loaded', static function (): void {
	LeadCRM\Plugin::instance()->boot();
});
