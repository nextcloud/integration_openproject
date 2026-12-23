<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Jankari Tech Pvt. Ltd.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenProject\Migration;

use Closure;
use OCA\OpenProject\AppInfo\Application;
use OCA\Settings\Service\AuthorizedGroupService;
use OCA\Settings\Service\ConflictException;
use OCA\Settings\Settings\Admin\Users;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

// Version<major><minor><minor><minor><extra-zero>Date<timestamp>
// extra zero so that it is in the right order compared to previous versions
class Version20120Date20261222172212 extends SimpleMigrationStep {
	public function __construct(
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private AuthorizedGroupService $authorizedGroupService,
	) {
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$serviceUser = $this->userManager->get(Application::OPEN_PROJECT_ENTITIES_NAME);
		$openprojectGroup = Application::OPEN_PROJECT_ENTITIES_NAME;

		if ($serviceUser === null || !$this->groupManager->groupExists($openprojectGroup)) {
			return;
		}

		$serviceUserID = $serviceUser->getUID();
		if (!$this->groupManager->isInGroup($serviceUserID, $openprojectGroup)) {
			return;
		}

		$userMgmtGroupName = Application::OPENPROJECT_USER_MANAGEMENT_GROUP_NAME;
		$group = $this->groupManager->get($userMgmtGroupName);
		if ($group === null) {
			$group = $this->groupManager->createGroup($userMgmtGroupName);
		}

		// grant users permissions
		try {
			$this->authorizedGroupService->create($group->getGID(), Users::class);
		} catch (ConflictException) {
			// Group is already authorized for Users::class
		}

		if ($group->inGroup($serviceUser)) {
			return;
		}

		$group->addUser($serviceUser);
	}
}
