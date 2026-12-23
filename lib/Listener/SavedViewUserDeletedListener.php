<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Listener;

use OCA\PlanCheck\Db\SavedViewMapper;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/** S6 (FM-SV-01): a deleted user's personal saved views go with the account. */
final class SavedViewUserDeletedListener implements IEventListener
{
	public function __construct(private readonly SavedViewMapper $views)
	{
	}

	public function handle(Event $event): void
	{
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		$this->views->deleteByUid((string)$event->getUser()->getUID());
	}
}
