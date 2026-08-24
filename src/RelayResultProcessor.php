<?php

namespace LeadCRM;

final class RelayResultProcessor
{
	private $forum;
	private $metrika;

	public function __construct(ManagerForum $forum, Metrika $metrika)
	{
		$this->forum = $forum;
		$this->metrika = $metrika;
	}

	public function apply(array $job, bool $ok, array $result, string $error = ''): bool
	{
		if ('metrika' === ($job['channel'] ?? '')) {
			return $this->metrika->handle_relay_result($job, $ok, $result, $error);
		}

		return $this->forum->handle_relay_result($job, $ok, $result, $error);
	}
}
