<?php

namespace LeadCRM;

final class AccessControl
{
	private const ROLE_SCHEMA = '1.0.0';
	private const ROLE_OPTION = 'lead_crm_role_schema';
	private const ROLE_SLUGS = array('lead_manager', 'lead_crm_manager');

	public function boot(): void
	{
		add_action('init', array(__CLASS__, 'maybe_sync_roles'), 1000);
		add_filter('user_has_cap', array($this, 'limit_capabilities'), PHP_INT_MAX, 4);
		add_action('current_screen', array($this, 'restrict_admin_screen'), PHP_INT_MAX);
		add_action('admin_menu', array($this, 'cleanup_menu'), PHP_INT_MAX);
		add_action('admin_bar_menu', array($this, 'cleanup_toolbar'), PHP_INT_MAX);
		add_filter('login_redirect', array($this, 'login_redirect'), 100, 3);
	}

	public static function maybe_sync_roles(): void
	{
		if (self::ROLE_SCHEMA !== (string) get_option(self::ROLE_OPTION, '')) {
			self::sync_roles();
		}
	}

	public static function sync_roles(): void
	{
		$manager_caps = array_fill_keys(self::manager_capabilities(), true);
		if (!get_role('lead_manager')) {
			add_role('lead_manager', __('Менеджер заявок', 'lead-crm-messenger'), $manager_caps);
		}
		if (!get_role('lead_crm_manager')) {
			add_role('lead_crm_manager', __('Менеджер CRM', 'lead-crm-messenger'), $manager_caps);
		}

		foreach (self::ROLE_SLUGS as $role_slug) {
			$role = get_role($role_slug);
			if (!$role) {
				continue;
			}
			foreach (array_keys((array) $role->capabilities) as $capability) {
				if (!isset($manager_caps[$capability])) {
					$role->remove_cap($capability);
				}
			}
			foreach (self::manager_capabilities() as $capability) {
				$role->add_cap($capability);
			}
		}

		$user_ids = get_users(array('role__in' => self::ROLE_SLUGS, 'fields' => 'ID'));
		foreach ($user_ids as $user_id) {
			$user = new \WP_User((int) $user_id);
			if (in_array('administrator', (array) $user->roles, true)) {
				continue;
			}
			foreach (array_keys((array) $user->caps) as $capability) {
				if (!in_array($capability, self::ROLE_SLUGS, true)) {
					$user->remove_cap($capability);
				}
			}
		}

		$administrator = get_role('administrator');
		if ($administrator) {
			foreach (Repository::capabilities() as $capability) {
				$administrator->add_cap($capability);
			}
		}
		update_option(self::ROLE_OPTION, self::ROLE_SCHEMA, false);
	}

	public static function manager_capabilities(): array
	{
		return array(
			'read',
			'edit_design_lead',
			'read_design_lead',
			'edit_design_leads',
			'edit_others_design_leads',
			'read_private_design_leads',
			'edit_private_design_leads',
			'edit_published_design_leads',
		);
	}

	public function limit_capabilities(array $allcaps, array $caps, array $args, \WP_User $user): array
	{
		if (!self::is_restricted_user($user)) {
			return $allcaps;
		}
		$allowed = array_fill_keys(array_merge(self::manager_capabilities(), self::ROLE_SLUGS), true);
		foreach (array_keys($allcaps) as $capability) {
			if (!isset($allowed[$capability])) {
				$allcaps[$capability] = false;
			}
		}
		foreach (self::manager_capabilities() as $capability) {
			$allcaps[$capability] = true;
		}

		return $allcaps;
	}

	public function restrict_admin_screen(\WP_Screen $screen): void
	{
		if (!self::is_restricted_user(wp_get_current_user())) {
			return;
		}
		if (in_array($screen->id, array('edit-design_lead', 'design_lead'), true)) {
			return;
		}
		wp_safe_redirect(admin_url('edit.php?post_type=' . Repository::POST_TYPE));
		exit;
	}

	public function cleanup_menu(): void
	{
		if (!self::is_restricted_user(wp_get_current_user())) {
			return;
		}
		global $menu, $submenu, $_wp_submenu_nopriv;
		foreach ((array) $menu as $item) {
			if (!empty($item[2]) && 'edit.php?post_type=' . Repository::POST_TYPE !== $item[2]) {
				remove_menu_page($item[2]);
			}
		}
		$parent = 'edit.php?post_type=' . Repository::POST_TYPE;
		if (!empty($submenu[$parent])) {
			$submenu[$parent] = array_values(array_filter($submenu[$parent], static function (array $item) use ($parent): bool {
				return isset($item[2]) && $parent === $item[2];
			}));
		}

		// WordPress records the inaccessible regular Posts list under edit.php before
		// admin_menu runs. Once every unrelated menu is removed, that record can be
		// mistaken for this custom post type list and cause a false 403.
		$request_post_type = isset($_REQUEST['post_type']) ? sanitize_key(wp_unslash($_REQUEST['post_type'])) : '';
		if (Repository::POST_TYPE === $request_post_type && isset($_wp_submenu_nopriv['edit.php']['edit.php'])) {
			unset($_wp_submenu_nopriv['edit.php']['edit.php']);
			if (empty($_wp_submenu_nopriv['edit.php'])) {
				unset($_wp_submenu_nopriv['edit.php']);
			}
		}
	}

	public function cleanup_toolbar(\WP_Admin_Bar $bar): void
	{
		if (!self::is_restricted_user(wp_get_current_user())) {
			return;
		}
		foreach ((array) $bar->get_nodes() as $node) {
			if (!in_array($node->id, array('top-secondary', 'my-account', 'user-actions', 'logout'), true)) {
				$bar->remove_node($node->id);
			}
		}
	}

	public function login_redirect(string $redirect_to, string $requested_redirect_to, $user): string
	{
		if ($user instanceof \WP_User && self::is_restricted_user($user)) {
			return admin_url('edit.php?post_type=' . Repository::POST_TYPE);
		}

		return $redirect_to;
	}

	public static function is_restricted_user($user): bool
	{
		if (!$user instanceof \WP_User || in_array('administrator', (array) $user->roles, true)) {
			return false;
		}

		return (bool) array_intersect(self::ROLE_SLUGS, (array) $user->roles);
	}
}
