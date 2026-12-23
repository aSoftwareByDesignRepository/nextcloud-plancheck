<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Listener;

use OCA\PlanCheck\Db\TemplateMapper;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/** S8 (FM-DP-02): a deleted user's personal templates go with the account. */
final class TemplateUserDeletedListener implements IEventListener
{
	public function __construct(private readonly TemplateMapper $templates)
	{
	}

	public function handle(Event $event): void
	{
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		$this->templates->deleteByUid((string)$event->getUser()->getUID());
	}
}
