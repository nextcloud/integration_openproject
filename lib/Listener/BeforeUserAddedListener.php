<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Jankari Tech Pvt. Ltd.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenProject\Listener;

use OCA\OpenProject\AppInfo\Application;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\BeforeUserAddedEvent;
use Psr\Log\LoggerInterface;

/**
 * @template-implements IEventListener<Event>
 */
class BeforeUserAddedListener implements IEventListener {

	/**
	 * @var LoggerInterface
	 */
	private $logger;

	public function __construct(LoggerInterface $logger) {
		$this->logger = $logger;
	}

	public function handle(Event $event): void {
		if (!($event instanceof BeforeUserAddedEvent)) {
			return;
		}

		$userID = $event->getUser()->getUID();
		$groupID = $event->getGroup()->getGID();
		if ($groupID === Application::OPENPROJECT_USER_MANAGEMENT_GROUP_NAME && $userID !== Application::OPEN_PROJECT_ENTITIES_NAME) {
			$this->logger->error("Group '$groupID' is needed to be protected by the app 'OpenProject Integration', thus user other than '" . Application::OPEN_PROJECT_ENTITIES_NAME . "' cannot be added to the group.");
			throw new OCSBadRequestException(
				"<p>&nbsp;Group '$groupID' is needed to be protected by the app 'OpenProject Integration', thus user other than '" . Application::OPEN_PROJECT_ENTITIES_NAME . "' cannot be added to the group.</p>"
			);
		}
	}
}
