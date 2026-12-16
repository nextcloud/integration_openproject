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
use OCP\Group\Events\UserRemovedEvent;
use Psr\Log\LoggerInterface;

/**
 * @template-implements IEventListener<Event>
 */
class UserRemovedListener implements IEventListener {

	/**
	 * @var LoggerInterface
	 */
	private $logger;

	public function __construct(LoggerInterface $logger) {
		$this->logger = $logger;
	}

	public function handle(Event $event): void {
		if (!($event instanceof UserRemovedEvent)) {
			return;
		}

		$user = $event->getUser();
		$group = $event->getGroup();
		$groupID = $group->getGID();
		if ($groupID === Application::OPENPROJECT_USER_MANAGEMENT_GROUP_NAME && $user->getUID() === Application::OPEN_PROJECT_ENTITIES_NAME) {
			$group->addUser($user);
			$this->logger->error("Group '$groupID' is needed to be protected by the app 'OpenProject Integration' and user '" . Application::OPEN_PROJECT_ENTITIES_NAME . "' shouldnot be removed from the group, thus the user is added back.");
			throw new OCSBadRequestException(
				"<p>&nbsp;Group '$groupID' is needed to be protected by the app 'OpenProject Integration' and user '" . Application::OPEN_PROJECT_ENTITIES_NAME . "'  shouldnot removed from the group, thus the user is added back.</p>"
			);
		}
	}
}
