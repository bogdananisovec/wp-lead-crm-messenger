<?php

namespace LeadCRM;

final class Plugin
{
	private static $instance;

	private $repository;
	private $telegram;
	private $max;
	private $forum;
	private $outbox;
	private $transport;
	private $metrika;
	private $gudok;

	public static function instance(): self
	{
		if (!self::$instance) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function boot(): void
	{
		Settings::migrate();
		Outbox::maybe_install();
		$this->repository = new Repository();
		$access_control  = new AccessControl();
		$this->telegram   = new Telegram();
		$this->max        = new MaxClient();
		$this->outbox     = new Outbox();
		$this->transport  = new MessengerTransport($this->outbox, $this->telegram, $this->max);
		$this->forum      = new ManagerForum($this->repository, $this->transport, $this->outbox);
		$this->metrika    = new Metrika($this->outbox);
		$this->gudok      = new Gudok($this->repository, $this->forum);
		$processor        = new RelayResultProcessor($this->forum, $this->metrika);

		(new LegacyCompatibility())->boot();
		$access_control->boot();
		$this->repository->boot();
		$this->forum->boot();
		$this->metrika->boot();
		(new RelayEndpoints($this->outbox, $processor))->boot();
		(new Webhooks($this->repository, $this->telegram, $this->max, $this->forum, $this->gudok))->boot();
		(new Admin($this->repository, $this->telegram, $this->max, $this->forum, $this->outbox))->boot();
	}

	public static function activate(): void
	{
		Settings::ensure_secrets();
		Outbox::install();
		Repository::register_post_type();
		AccessControl::sync_roles();
		flush_rewrite_rules(false);
	}

	public static function deactivate(): void
	{
		flush_rewrite_rules(false);
	}

}
