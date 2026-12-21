<?php

/**
 * SPDX-FileCopyrightText: 2021-2024 Jankari Tech Pvt. Ltd.
 * SPDX-FileCopyrightText: 2021-2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenProject\AppInfo;

use Closure;
use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCA\Files\Event\LoadSidebar;
use OCA\OpenProject\Capabilities;
use OCA\OpenProject\Dashboard\OpenProjectWidget;
use OCA\OpenProject\Listener\BeforeGroupDeletedListener;
use OCA\OpenProject\Listener\BeforeNodeInsideOpenProjectGroupfilderChangedListener;
use OCA\OpenProject\Listener\BeforeUserAddedListener;
use OCA\OpenProject\Listener\BeforeUserDeletedListener;
use OCA\OpenProject\Listener\LoadAdditionalScriptsListener;
use OCA\OpenProject\Listener\LoadSidebarScript;
use OCA\OpenProject\Listener\OpenProjectReferenceListener;
use OCA\OpenProject\Listener\TermsOfServiceEventListener;
use OCA\OpenProject\Listener\UserChangedListener;
use OCA\OpenProject\Listener\UserLoggedInEventListener;
use OCA\OpenProject\Listener\UserRemovedListener;
use OCA\OpenProject\Reference\WorkPackageReferenceProvider;
use OCA\OpenProject\Search\OpenProjectSearchProvider;
use OCA\TermsOfService\Events\SignaturesResetEvent;
use OCA\TermsOfService\Events\TermsCreatedEvent;
use OCP\App\Events\AppEnableEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\Config\IUserConfig;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\BeforeNodeRenamedEvent;
use OCP\Group\Events\BeforeGroupDeletedEvent;
use OCP\Group\Events\BeforeUserAddedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\INavigationManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use OCP\User\Events\BeforeUserDeletedEvent;
use OCP\User\Events\UserChangedEvent;
use OCP\User\Events\UserLoggedInEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Class Application
 *
 * @package OCA\OpenProject\AppInfo
 */
class Application extends App implements IBootstrap {
	public const APP_ID = 'integration_openproject';
	public const OPEN_PROJECT_ENTITIES_NAME = 'OpenProject';
	public const OPENPROJECT_ALL_GROUP_NAME = 'OpenProjectNoAutomaticProjectFolders';
	public const OPENPROJECT_USER_MANAGEMENT_GROUP_NAME = '__OpenProject_internal_user_management';
	public const OPENPROJECT_API_SCOPES = ['api_v3'];

	public const AUTH_METHOD_OAUTH = 'oauth2';
	public const AUTH_METHOD_OIDC = 'oidc';
	public const NEXTCLOUD_HUB_OIDC_PROVIDER_TYPE = 'nextcloud_hub';
	public const NEXTCLOUD_HUB_OIDC_PROVIDER_LABEL = 'Nextcloud Hub';
	public const EXTERNAL_OIDC_PROVIDER_TYPE = 'external';

	public const MIN_SUPPORTED_USER_OIDC_APP_VERSION = '7.2.0';
	public const MIN_SUPPORTED_OIDC_APP_VERSION = '1.14.1';
	public const MIN_SUPPORTED_GROUPFOLDERS_APP_VERSION = '1.0.0';

	// default app name
	private const DEFAULT_APP_NAMES = [
		'activity' => 'Activity',
		'admin_audit' => 'Auditing / Logging',
		'groupfolders' => 'Team folders',
		'integration_openproject' => 'OpenProject Integration',
		'oidc' => 'OIDC Identity Provider',
		'user_oidc' => 'OpenID Connect user backend',
		'terms_of_service' => 'Terms of service',
	];

	/**
	 * @var mixed
	 */
	private $config;

	/**
	 * Constructor
	 *
	 * @param array<string> $urlParams
	 */
	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
		$this->config = Server::get(IConfig::class);
	}

	/**
	 * @param string $appId
	 *
	 * @return string
	 */
	public static function getDefaultAppName(string $appId): string {
		if (isset(self::DEFAULT_APP_NAMES[$appId])) {
			return self::DEFAULT_APP_NAMES[$appId];
		}

		return $appId;
	}

	public function register(IRegistrationContext $context): void {
		$context->registerCapability(Capabilities::class);
		$context->registerDashboardWidget(OpenProjectWidget::class);
		$context->registerSearchProvider(OpenProjectSearchProvider::class);

		// register sidebar tab
		$context->registerEventListener(LoadSidebar::class, LoadSidebarScript::class);
		$context->registerEventListener(LoadAdditionalScriptsEvent::class, LoadAdditionalScriptsListener::class);
		$context->registerEventListener(
			BeforeNodeDeletedEvent::class,
			BeforeNodeInsideOpenProjectGroupfilderChangedListener::class,
		);
		$context->registerEventListener(
			BeforeNodeRenamedEvent::class,
			BeforeNodeInsideOpenProjectGroupfilderChangedListener::class,
		);
		$context->registerEventListener(BeforeUserDeletedEvent::class, BeforeUserDeletedListener::class);
		$context->registerEventListener(BeforeGroupDeletedEvent::class, BeforeGroupDeletedListener::class);
		$context->registerEventListener(UserChangedEvent::class, UserChangedListener::class);
		$context->registerEventListener(UserLoggedInEvent::class, UserLoggedInEventListener::class);
		$context->registerEventListener(AppEnableEvent::class, TermsOfServiceEventListener::class);
		$context->registerEventListener(BeforeUserAddedEvent::class, BeforeUserAddedListener::class);
		$context->registerEventListener(UserRemovedEvent::class, UserRemovedListener::class);

		/** @psalm-suppress InvalidArgument */
		$context->registerEventListener(SignaturesResetEvent::class, TermsOfServiceEventListener::class);
		/** @psalm-suppress InvalidArgument */
		$context->registerEventListener(TermsCreatedEvent::class, TermsOfServiceEventListener::class);

		if (version_compare($this->config->getSystemValueString('version', '0.0.0'), '26.0.0', '>=')) {
			$context->registerReferenceProvider(WorkPackageReferenceProvider::class);
			// RenderReferenceEvent is dispatched when we know the smart picker or link previews will be used
			// so we need to load our scripts at this moment
			$context->registerEventListener(RenderReferenceEvent::class, OpenProjectReferenceListener::class);
		}
	}

	public function boot(IBootContext $context): void {
		$context->injectFn(Closure::fromCallable([$this, 'listenRemoveUserFromGroupRequest']));
		$context->injectFn(Closure::fromCallable([$this, 'registerNavigation']));
	}

	public function registerNavigation(
		IUserSession $userSession,
		IL10N $l10n,
		INavigationManager $navigationManager,
		IURLGenerator $urlGenerator,
		IAppConfig $appConfig,
		IUserConfig $userConfig
	): void {
		$user = $userSession->getUser();
		if ($user !== null) {
			$userId = $user->getUID();

			if ($userConfig->getValueString(
				$userId,
				self::APP_ID,
				'navigation_enabled',
				$appConfig->getValueString(self::APP_ID, 'default_enable_navigation', '0')) === '1') {
				$openprojectUrl = $appConfig->getValueString(self::APP_ID, 'openproject_instance_url', '');
				if ($openprojectUrl !== '') {
					$navigationManager->add(function () use ($openprojectUrl, $l10n, $urlGenerator) {
						return [
							'id' => self::APP_ID,

							'order' => 10,

							// the route that will be shown on startup
							'href' => $openprojectUrl,

							// the icon that will be shown in the navigation
							// this file needs to exist in img/
							'icon' => $urlGenerator->imagePath(self::APP_ID, 'app.svg'),

							// the title of your application. This will be used in the
							// navigation or on the settings page of your app
							'name' => $l10n->t('OpenProject'),
						];
					});
				}
			}
		}
	}

	/**
	 * Listen to remove user from group API requests
	 * and if the request is to remove user from OpenProject group
	 * check that the user is in OpenProjectNoAutomaticProjectFolders group and add to it if not
	 * then continue the request
	 *
	 * @param IRequest $request
	 * @param IGroupManager $groupManager
	 * @param IUserManager $userManager
	 * @param LoggerInterface $logger
	 *
	 * @return void
	 * @throws OCSBadRequestException
	 */
	public function listenRemoveUserFromGroupRequest(
		IRequest $request,
		IGroupManager $groupManager,
		IUserManager $userManager,
		LoggerInterface $logger,
	): void {
		// url path pattern to remove user from group
		// e.g: /cloud/users/{userid}/groups   (path returned by $request->getPathInfo())
		$urlPattern = '/.*\/users\/([^\/]+)\/groups$/';
		if ($request->getMethod() === Request::METHOD_DELETE && \preg_match($urlPattern, $request->getPathInfo())) {
			$fromGroup = $request->getParam('groupid');
			$userToRemove = \preg_replace($urlPattern, '$1', $request->getPathInfo());
			if (!$fromGroup || !$userToRemove) {
				return;
			}

			$user = $userManager->get($userToRemove);
			if ($user === null) {
				return;
			}

			// Only handle OpenProject group
			if ($fromGroup !== Application::OPEN_PROJECT_ENTITIES_NAME) {
				return;
			}

			if (!$groupManager->isInGroup($userToRemove, Application::OPENPROJECT_ALL_GROUP_NAME)) {
				$logger->debug('User not found in "' . Application::OPENPROJECT_ALL_GROUP_NAME . '" group.');
				$allGroup = $groupManager->get(Application::OPENPROJECT_ALL_GROUP_NAME);

				if ($allGroup === null) {
					$errorMessage = 'Group "' . Application::OPENPROJECT_ALL_GROUP_NAME . '" not found.' .
						' This group is required before removing users from "' . Application::OPEN_PROJECT_ENTITIES_NAME . '" group.';
					$logger->error($errorMessage);
					throw new OCSBadRequestException($errorMessage);
				}

				$allGroup->addUser($user);
				$logger->debug("User '$userToRemove' added to '" . Application::OPENPROJECT_ALL_GROUP_NAME . "' group.");
			} else {
				$logger->debug('User already exists in "' . Application::OPENPROJECT_ALL_GROUP_NAME . '" group');
			}
		}
	}
}
