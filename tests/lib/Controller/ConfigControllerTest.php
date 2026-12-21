<?php

/**
 * SPDX-FileCopyrightText: 2022-2025 Jankari Tech Pvt. Ltd.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OpenProject\Controller;

use OC\Authentication\Token\IProvider;
use OC\Settings\AuthorizedGroupMapper;
use OCA\OAuth2\Db\AccessTokenMapper;
use OCA\OAuth2\Db\Client;
use OCA\OAuth2\Db\ClientMapper;
use OCA\OAuth2\Service\ClientService;
use OCA\OpenProject\AppInfo\Application;
use OCA\OpenProject\AuditLog\Operation;
use OCA\OpenProject\Service\OauthService;
use OCA\OpenProject\Service\OpenProjectAPIService;
use OCA\OpenProject\Service\SettingsService;
use OCA\Settings\Service\AuthorizedGroupService;
use OCP\AppFramework\Http;
use OCP\Config\IUserConfig;
use OCP\DB\Exception;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Group\ISubAdmin;
use OCP\IAppConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ICrypto;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ConfigControllerTest extends TestCase {

	/**
	 * @var IUser|bool
	 */
	private $user1 = false;

	private AuthorizedGroupMapper&MockObject $authorizedGroupMapper;
	private AuthorizedGroupService $authorizedGroupService;

	protected function setUp(): void {
		parent::setUp();
		$this->authorizedGroupMapper = $this->createMock(AuthorizedGroupMapper::class);
		$this->authorizedGroupService = new AuthorizedGroupService($this->authorizedGroupMapper);
	}

	protected function tearDown(): void {
		if ($this->user1 instanceof IUser) {
			$this->user1->delete();
		}
	}

	/**
	 * @param MockObject $mock The mock object on which the method is expected to be called
	 * @param string $method The method name for which the expectations are set
	 * @param list<array{list<mixed>, mixed}>  $calls An array of [expected args, return value] tuples for each call
	 */
	private function expectMethodCalls(
		$mock,
		string $method,
		array $calls,
		?bool $exactly = false
	): void {
		if ($exactly) {
			$expectedCallsCount = $this->exactly(count($calls));
		} else {
			$expectedCallsCount = $this->any();
		}
		$mock
			->expects($expectedCallsCount)
			->method($method)
			->willReturnCallback(function (...$args) use (&$calls) {
				[$expectedArgs, $returnValue] = array_shift($calls);
				$this->assertSame($expectedArgs, $args);
				return $returnValue;
			});
	}

	/**
	 * @param string $codeVerifier The string that should be used as code_verifier
	 * @param string $clientSecret The string that should be used as openproject_client_secret
	 * @param string $startingPage JSON encoded string that defines the start of the OAuth journey
	 * @return array{0: IAppConfig|MockObject, 1: IUserConfig|MockObject}
	 */
	private function getConfigMock(
		$codeVerifier, $clientSecret, $startingPage = '{ page: "files" }'
	) {
		$appConfigMock = $this->createMock(IAppConfig::class);
		$userConfigMock = $this->createMock(IUserConfig::class);

		$this->expectMethodCalls($appConfigMock, 'getValueString', [
			[['integration_openproject', 'openproject_client_id', '', false], 'clientID'],
			[['integration_openproject', 'openproject_client_secret', '', false], (string)$clientSecret],
			[['integration_openproject', 'openproject_instance_url', '', false], 'http://openproject.org'],
			[['integration_openproject', 'openproject_client_id', '', false], 'clientID'],
			[['integration_openproject', 'openproject_client_secret', '', false], 'clientSecret'],
		]);

		$userConfigMock
			->method('getValueString')
			->willReturnMap([
				['testUser', 'integration_openproject', 'oauth_state', '', false, 'randomString'],
				['testUser', 'integration_openproject', 'code_verifier', '', false, (string)$codeVerifier],
				['testUser', 'integration_openproject', 'oauth_journey_starting_page', '', false, $startingPage],
				['testUser', 'integration_openproject', 'refresh_token', '', false, 'oAuthRefreshToken'],
				['testUser', 'integration_openproject', 'user_id', '', false, '7'],
			]);
		return [$appConfigMock, $userConfigMock];
	}

	/**
	 * @return IL10N
	 */
	public function getL10nMock(): IL10N {
		$l10nMock = $this->createMock(IL10N::class);
		$l10nMock->expects($this->any())
			->method('t')
			->willReturnCallback(function ($string, $args) {
				return vsprintf($string, $args);
			});
		return $l10nMock;
	}

	/**
	 * @return SettingsService
	 */
	public function getSettingsService(): SettingsService {
		return new SettingsService(
			$this->createMock(IUserManager::class),
			$this->createMock(IGroupManager::class),
			$this->createMock(OpenProjectAPIService::class),
			$this->createMock(ISecureRandom::class),
			$this->createMock(ISubAdmin::class),
			$this->authorizedGroupService,
		);
	}

	/**
	 * @param int $clientDbId
	 *
	 * @return Client
	 */
	protected function getClient(int $clientDbId): Client {
		$client = new Client();
		$name = 'Test Client';
		$redirectUri = 'https://example.com/callback';
		$clientId = 'randomString';
		$clientSecret = 'randomString';

		$this->setClientProperty($client, 'id', $clientDbId);
		$this->setClientProperty($client, 'name', $name);
		$this->setClientProperty($client, 'redirectUri', $redirectUri);
		$this->setClientProperty($client, 'clientIdentifier', $clientId);
		$this->setClientProperty($client, 'secret', $clientSecret);
		return $client;
	}

	/**
	 * @param Client $client
	 * @param string $property
	 * @param string|int $value
	 *
	 * @return Client
	 */
	protected function setClientProperty(Client $client, string $property, string|int $value): Client {
		$fn = 'set' . ucfirst($property);
		if (\method_exists(Client::class, 'addType')) {
			$client->$fn($value);
		} else {
			$client->{$property} = $value;
		}
		return $client;
	}

	/**
	 * @param ClientMapper|null $clientMapper
	 * @param IUserManager|null $userManager
	 * @param AccessTokenMapper|null $accessTokenMapper
	 *
	 * @return ClientService
	 */
	public function getClientService(
		ClientMapper $clientMapper = null,
		AccessTokenMapper $accessTokenMapper = null,
	): ClientService {
		if ($clientMapper === null) {
			$clientMapper = $this->createMock(ClientMapper::class);
			$clientMapper->method('getByUid')->willReturn($this->getClient(1));
		}

		$args = [
			$this->createMock(ISecureRandom::class),
			$this->createMock(ICrypto::class),
			$clientMapper,
			$this->createMock(IUserManager::class),
			$this->createMock(IProvider::class),
			$this->createMock(LoggerInterface::class),
			$accessTokenMapper ?? $this->createMock(AccessTokenMapper::class),
			$this->createMock(IEventDispatcher::class),
		];

		$reflectionClass = new \ReflectionClass(ClientService::class);
		$numberOfParams = $reflectionClass->getConstructor()->getNumberOfParameters();
		// use constructor arguments based on the number of parameters accepted by the constructor
		return $reflectionClass->newInstanceArgs(array_slice($args, 0, $numberOfParams));
	}

	/**
	 * Format has to be [<string> => <object|string>] with the first being the constructor parameter name and the second one the mock.
	 * Example: ['appConfig' => $createdMockObject]
	 * @param array<string, object|string> $constructParams specific mocks for the constructor of OpenProjectAPIService
	 *
	 * @return array
	 */
	private function getConfigControllerConstructArgs(array $constructParams = []): array {
		$constructArgs = [
			// order should be the same as in the constructor
			'request' => $this->createMock(IRequest::class),
			'appConfig' => $this->createMock(IAppConfig::class),
			'userConfig' => $this->createMock(IUserConfig::class),
			'urlGenerator' => $this->createMock(IURLGenerator::class),
			'userManager' => $this->createMock(IUserManager::class),
			'l10n' => $this->getL10nMock(),
			'openprojectAPIService' => $this->createMock(OpenProjectAPIService::class),
			'loggerInterface' => $this->createMock(LoggerInterface::class),
			'oauthService' => $this->createMock(OauthService::class),
			'clientService' => $this->getClientService(),
			'settingsService' => $this->getSettingsService(),
			'userId' => 'testUser'
		];

		// replace default mocks with manually passed in mocks
		foreach ($constructParams as $key => $value) {
			if (!array_key_exists($key, $constructArgs)) {
				throw new \InvalidArgumentException("Invalid construct parameter: $key");
			}

			$constructArgs[$key] = $value;
		}

		return [Application::APP_ID, ...array_values($constructArgs)];
	}

	/**
	 * @param array<string> $mockMethods
	 * @param array<string, object> $constructParams
	 *
	 * @return MockObject
	 */
	private function getConfigControllerMock(
		array $mockMethods = [],
		array $constructParams = [],
	): MockObject {
		$constructArgs = $this->getConfigControllerConstructArgs($constructParams);
		return $this->getMockBuilder(ConfigController::class)
			->setConstructorArgs($constructArgs)
			->onlyMethods($mockMethods)
			->getMock();
	}

	public function testOauthRedirectSuccess():void {
		[$appConfigMock, $userConfigMock] = $this->getConfigMock(
			str_repeat("A", 128), str_repeat("S", 50));
		$userConfigMock
			->method('setValueString')
			->with(
				'testUser', 'integration_openproject', 'oauth_connection_result', 'success'
			);

		$urlGeneratorMock = $this->getMockBuilder(IURLGenerator::class)
			->disableOriginalConstructor()
			->getMock();
		$urlGeneratorMock
			->method('linkToRoute')
			->with('files.view.index')
			->willReturn('https://nc.np/apps/files/');
		$apiServiceMock = $this->getMockBuilder(OpenProjectAPIService::class)
			->disableOriginalConstructor()
			->getMock();

		$apiServiceMock
			->method('initUserInfo')
			->with(
				'testUser',
				'oAuthAccessToken'
			)
			->willReturn(['user_name' => 'Tripathi Himal']);

		$apiServiceMock
			->method('requestOAuthAccessToken')
			->willReturn(['access_token' => 'oAuthAccessToken', 'refresh_token' => 'oAuthRefreshToken']);
		$apiServiceMock->expects($this->once())
			->method('logToAuditLog')
			->with(
				Operation::AccountConnected,
				'User %s has connected the OpenProject account %s in application integration_openproject',
				['userId' => 'testUser', 'openprojectUserId' => '7'],
			);

		$constructArgs = $this->getConfigControllerConstructArgs([
			'appConfig' => $appConfigMock,
			'userConfig' => $userConfigMock,
			'urlGenerator' => $urlGeneratorMock,
			'openprojectAPIService' => $apiServiceMock,
		]);
		$configController = new ConfigController(...$constructArgs);

		$result = $configController->oauthRedirect('code', 'randomString');
		$this->assertSame('https://nc.np/apps/files/', $result->getRedirectURL());
	}

	/**
	 * @return array<mixed>
	 */
	public function redirectUrlDataProvider() {
		return [
			[
				'{ "page": "dashboard" }',
				['dashboard.dashboard.index'],
				'https://nc.np/apps/dashboard'
			],
			[
				'{ "page": "settings" }',
				['settings.PersonalSettings.index', ['section' => 'openproject']],
				'https://nc.np/settings/user/openproject'
			],
			[
				'{ "page": "files", "file": {"dir": "/my/data", "name": "secret-data.txt"} }',
				['files.view.index', ['dir' => '/my/data', 'scrollto' => 'secret-data.txt']],
				'https://nc.np/apps/files/?dir=/my/data&scrollto=secret-data.txt'
			],
			[
				'{ "page": "invalid" }',
				['files.view.index'],
				'https://nc.np/apps/files'
			],
		];
	}
	/**
	 * @dataProvider redirectUrlDataProvider
	 * @param string $startingPage
	 * @param array<mixed> $linkToRouteArguments
	 * @param string $redirectUrl
	 * @return void
	 */
	public function testOauthRedirectCorrectRedirectUrl(
		string $startingPage, array $linkToRouteArguments, string $redirectUrl
	):void {
		[$appConfigMock, $userConfigMock] = $this->getConfigMock(
			str_repeat("A", 128), str_repeat("S", 50),
			$startingPage
		);
		$urlGeneratorMock = $this->getMockBuilder(IURLGenerator::class)
			->disableOriginalConstructor()
			->getMock();
		$urlGeneratorMock
			->method('linkToRoute')
			->with(...array_values($linkToRouteArguments))
			->willReturn($redirectUrl);

		$constructArgs = $this->getConfigControllerConstructArgs([
			'appConfig' => $appConfigMock,
			'userConfig' => $userConfigMock,
			'urlGenerator' => $urlGeneratorMock,
		]);
		$configController = new ConfigController(...$constructArgs);

		$result = $configController->oauthRedirect('code', 'randomString');
		$this->assertSame($redirectUrl, $result->getRedirectURL());
	}

	/**
	 * @return void
	 */
	public function testOauthRedirectWrongState() {
		[$appConfigMock, $userConfigMock] = $this->getConfigMock(
			str_repeat("A", 128), str_repeat("S", 50)
		);

		$this->expectMethodCalls($userConfigMock, 'setValueString', [
			[['testUser', 'integration_openproject', 'oauth_connection_result', 'error', false, 0], true],
			[['testUser', 'integration_openproject', 'oauth_connection_error_message', 'Error during OAuth exchanges', false, 0], true],
		]);

		$apiServiceMock = $this->createMock(OpenProjectAPIService::class);
		$apiServiceMock->expects($this->never())->method('logToAuditLog');

		$constructArgs = $this->getConfigControllerConstructArgs([
			'appConfig' => $appConfigMock,
			'userConfig' => $userConfigMock,
			'openprojectAPIService' => $apiServiceMock,
		]);
		$configController = new ConfigController(...$constructArgs);

		$configController->oauthRedirect('code', 'stateNotSameAsSaved');
	}

	/**
	 * @return array<mixed>
	 */
	public function codeVerifierDataProvider() {
		return [
			[null, false],
			['', false],
			[false, false],
			[str_repeat('A', 42), false], // too short
			[str_repeat('A', 43), true], // min length
			[str_repeat('A', 128), true], // max length
			[str_repeat('A', 129), false], // too long
			[str_repeat('A', 127) . '*', false], //invalid char
		];
	}

	/**
	 * @dataProvider codeVerifierDataProvider
	 * @param string $codeVerifier
	 * @param bool $valid
	 * @return void
	 */
	public function testOauthRedirectCodeVerifier($codeVerifier, $valid) {
		$loggerMock = $this->createMock(LoggerInterface::class);
		[$appConfigMock, $userConfigMock] = $this->getConfigMock($codeVerifier, str_repeat("S", 50));
		if ($valid) {
			$loggerMock->expects($this->never())
				->method('error');
			// even the secret is valid, we get an error because the token request is not mocked
			$this->expectMethodCalls($userConfigMock, 'setValueString', [
				[['testUser', 'integration_openproject', 'oauth_connection_result', 'error', false, 0], true],
				[['testUser', 'integration_openproject', 'oauth_connection_error_message', 'Error getting OAuth access token', false, 0], true],
			], true);
		} else {
			$loggerMock->expects($this->once())
				->method('error');
			$this->expectMethodCalls($userConfigMock, 'setValueString', [
				[['testUser', 'integration_openproject', 'oauth_connection_result', 'error', false, 0], true],
				[['testUser', 'integration_openproject', 'oauth_connection_error_message', 'Error during OAuth exchanges', false, 0], true],
			], true);
		}

		$constructArgs = $this->getConfigControllerConstructArgs([
			'appConfig' => $appConfigMock,
			'userConfig' => $userConfigMock,
			'loggerInterface' => $loggerMock,
		]);
		$configController = new ConfigController(...$constructArgs);

		$configController->oauthRedirect('code', 'randomString');
	}

	/**
	 * @return array<mixed>
	 */
	public function secretDataProvider() {
		return [
			[null, false],
			['', false],
			[false, false],
			[str_repeat('A', 127), true],
			['DRZ5hRGoT6Sm01n3at2Atrbj3sz8hFDHlGJkpzYFT4w', true],
			[str_repeat('A', 9), false] // too short
		];
	}

	/**
	 * @dataProvider secretDataProvider
	 * @param string $clientSecret
	 * @param string $valid
	 * @return void
	 */
	public function testOauthRedirectSecret($clientSecret, $valid) {
		$loggerMock = $this->createMock(LoggerInterface::class);
		[$appConfigMock, $userConfigMock] = $this->getConfigMock(
			str_repeat("A", 128), $clientSecret
		);
		if ($valid) {
			$loggerMock->expects($this->never())
				->method('error');
			// even the secret is valid, we get an error because the token request is not mocked
			$userConfigMock->expects($this->exactly(2))
				->method('setValueString')
				->willReturnMap([
					['testUser', 'integration_openproject', 'oauth_connection_result', 'error', false, 0, true],
					['testUser', 'integration_openproject', 'oauth_connection_error_message', 'Error getting OAuth access token', false, 0, true],
				]);
		} else {
			$loggerMock->expects($this->once())
				->method('error');
			$userConfigMock->expects($this->exactly(2))
				->method('setValueString')
				->willReturnMap([
					['testUser', 'integration_openproject', 'oauth_connection_result', 'error', false, 0, true],
					['testUser', 'integration_openproject', 'oauth_connection_error_message', 'Error during OAuth exchanges', false, 0, true],
				]);
		}

		$constructArgs = $this->getConfigControllerConstructArgs([
			'appConfig' => $appConfigMock,
			'userConfig' => $userConfigMock,
			'loggerInterface' => $loggerMock,
		]);
		$configController = new ConfigController(...$constructArgs);

		$configController->oauthRedirect('code', 'randomString');
	}

	/**
	 * @return array<mixed>
	 */
	public function badOAuthResponseDataProvider() {
		return [
			[
				['error' => 'something went wrong'],
				'Error getting OAuth access token. something went wrong'
			],
			[
				[],
				'Error getting OAuth access token'
			],
			[   // access token given but no refresh token
				['access_token' => '123'],
				'Error getting OAuth refresh token'
			],
			[   // access token & error given but no refresh token
				['access_token' => '123', 'error' => 'issue'],
				'Error getting OAuth refresh token. issue'
			],
			[   //refresh token given but no access token
				['refresh_token' => '123'],
				'Error getting OAuth access token'
			],
			[   //refresh token & error given but no access token
				['refresh_token' => '123', 'error' => 'issue'],
				'Error getting OAuth access token. issue'
			]
		];
	}

	/**
	 * @param array<string> $oauthResponse
	 * @param string $expectedErrorMessage
	 * @dataProvider badOAuthResponseDataProvider
	 *@return void
	 */
	public function testOauthNoAccessTokenInResponse($oauthResponse, $expectedErrorMessage) {
		$apiServiceMock = $this->getMockBuilder(OpenProjectAPIService::class)
			->disableOriginalConstructor()
			->getMock();

		$apiServiceMock
			->method('requestOAuthAccessToken')
			->willReturn($oauthResponse);
		$apiServiceMock->expects($this->never())->method('logToAuditLog');
		[$appConfigMock, $userConfigMock] = $this->getConfigMock(
			str_repeat("A", 128), str_repeat("S", 50)
		);
		$this->expectMethodCalls($userConfigMock, 'setValueString', [
			[['testUser', 'integration_openproject', 'oauth_connection_result', 'error', false, 0], true],
			[['testUser', 'integration_openproject', 'oauth_connection_error_message', $expectedErrorMessage, false, 0], true],
		], true);

		$constructArgs = $this->getConfigControllerConstructArgs([
			'appConfig' => $appConfigMock,
			'userConfig' => $userConfigMock,
			'openprojectAPIService' => $apiServiceMock,
		]);
		$configController = new ConfigController(...$constructArgs);

		$configController->oauthRedirect('code', 'randomString');
	}

	/**
	 * @return array<mixed>
	 */
	public function setAdminConfigStatusDataProviderForOauth2() {
		return [
			[
				[
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
					'openproject_client_id' => '$client_id',
					'openproject_client_secret' => '$client_secret',
					'openproject_instance_url' => 'http://openproject.com',
				],
				true
			],
			[
				[
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
					'openproject_client_id' => '',
					'openproject_client_secret' => '$client_secret',
					'openproject_instance_url' => 'http://openproject.com',
				],
				false
			],
		];
	}

	/**
	 * @param array<string> $credsToUpdate
	 * @param bool $adminConfigStatus
	 *
	 * @return void
	 * @dataProvider setAdminConfigStatusDataProviderForOauth2
	 */
	public function testSetAdminConfigForDifferentAdminConfigStatusForOauth2($credsToUpdate, $adminConfigStatus) {
		$userManager = \OC::$server->get(IUserManager::class);

		$appConfigMock = $this->createMock(IAppConfig::class);
		$appConfigMock
			->method('setValueString')
			->willReturnMap([
				['integration_openproject', 'authorization_method', $credsToUpdate['authorization_method'], false, false, true],
				['integration_openproject', 'openproject_client_id', $credsToUpdate['openproject_client_id'], false, false, true],
				['integration_openproject', 'openproject_client_secret', $credsToUpdate['openproject_client_secret'], false, false, true],
				['integration_openproject', 'openproject_instance_url', $credsToUpdate['openproject_instance_url'], false, false, true]
			]);
		$values = [
			'openproject_instance_url' => $credsToUpdate['openproject_instance_url'],
			'authorization_method' => Application::AUTH_METHOD_OAUTH,
			'openproject_client_id' => $credsToUpdate['openproject_client_id'],
			'openproject_client_secret' => $credsToUpdate['openproject_client_secret'],
			'nc_oauth_client_id' => '123',
		];
		$appConfigMock
			->method('getValueString')
			->willReturnCallback(
				fn (string $app, string $key, string $default = ''): string => $values[$key] ?? $default
			);
		$apiService = $this->getMockBuilder(OpenProjectAPIService::class)
			->disableOriginalConstructor()
			->getMock();

		$constructArgs = $this->getConfigControllerConstructArgs([
			'appConfig' => $appConfigMock,
			'userManager' => $userManager,
			'openprojectAPIService' => $apiService,
		]);
		$configController = new ConfigController(...$constructArgs);

		$result = $configController->setAdminConfig($credsToUpdate);

		$this->assertSame(
			[
				'status' => $adminConfigStatus,
				"oPUserAppPassword" => null
			],
			$result->getData()
		);
	}

	/**
	 * @return array<mixed>
	 */
	public function setAdminConfigStatusDataProviderForOIDC() {
		return [
			[
				[
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'oidc_provider' => 'test-oidc-provider',
					'targeted_audience_client_id' => 'test-client',
					'openproject_instance_url' => 'http://openproject.com'
				],
				true
			],
			[
				[
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'oidc_provider' => '',
					'targeted_audience_client_id' => 'test-client',
					'openproject_instance_url' => 'http://openproject.com'
				],
				false
			],
			[
				[
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'oidc_provider' => '',
					'targeted_audience_client_id' => '',
					'openproject_instance_url' => 'http://openproject.com'
				],
				false
			],
			[
				[
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'oidc_provider' => 'test-oidc-provider',
					'targeted_audience_client_id' => '',
					'openproject_instance_url' => 'http://openproject.com'
				],
				false
			],
		];
	}

	/**
	 * @param array<string> $credsToUpdate
	 * @param bool $adminConfigStatus
	 *
	 * @return void
	 * @dataProvider setAdminConfigStatusDataProviderForOIDC
	 */
	public function testSetAdminConfigForDifferentAdminConfigStatusForOIDC($credsToUpdate, $adminConfigStatus) {
		$userManager = \OC::$server->get(IUserManager::class);

		$appConfigMock = $this->createMock(IAppConfig::class);

		$this->expectMethodCalls($appConfigMock, 'setValueString', [
			[['integration_openproject', 'authorization_method', $credsToUpdate['authorization_method'], false, false], true],
			[['integration_openproject', 'oidc_provider', $credsToUpdate['oidc_provider'], false, false], true],
			[['integration_openproject', 'targeted_audience_client_id', $credsToUpdate['targeted_audience_client_id'], false, false], true],
			[['integration_openproject', 'openproject_instance_url', $credsToUpdate['openproject_instance_url'], false, false], true],
		], true);

		$values = [
			'openproject_instance_url' => $credsToUpdate['openproject_instance_url'],
			'authorization_method' => Application::AUTH_METHOD_OIDC,
			'oidc_provider' => $credsToUpdate['oidc_provider'],
			'sso_provider_type' => Application::NEXTCLOUD_HUB_OIDC_PROVIDER_TYPE,
			'targeted_audience_client_id' => $credsToUpdate['targeted_audience_client_id'],
		];
		$appConfigMock
			->method('getValueString')
			->willReturnCallback(
				fn (string $app, string $key, string $default = ''): string => $values[$key] ?? $default
			);

		$apiService = $this->getMockBuilder(OpenProjectAPIService::class)
			->disableOriginalConstructor()
			->getMock();

		$constructArgs = $this->getConfigControllerConstructArgs([
			'appConfig' => $appConfigMock,
			'userManager' => $userManager,
			'openprojectAPIService' => $apiService,
		]);
		$configController = new ConfigController(...$constructArgs);

		$result = $configController->setAdminConfig($credsToUpdate);

		$this->assertSame(
			[
				'status' => $adminConfigStatus,
				"oPUserAppPassword" => null
			],
			$result->getData()
		);
	}


	/**
	 * @return array<mixed>
	 */
	public function setAdminConfigClearUserDataChangeNCOauthClientDataProvider() {
		return [
			[ // everything changes so delete user values and change the oAuth Client
				[
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
					'openproject_client_id' => 'old-openproject_client_id',
					'openproject_client_secret' => 'old-openproject_client_secret',
					'openproject_instance_url' => 'http://old-openproject.com',
				],
				[
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
					'openproject_client_id' => 'openproject_client_id',
					'openproject_client_secret' => 'openproject_client_secret',
					'openproject_instance_url' => 'http://openproject.com',
				],
				true,
				'change'
			],
			[ // only client id changes so delete user values but don't change the oAuth Client
				[
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
					'openproject_client_id' => 'old-openproject_client_id',
					'openproject_client_secret' => 'openproject_client_secret',
					'openproject_instance_url' => 'http://openproject.com',
				],
				[
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
					'openproject_client_id' => 'openproject_client_id',
					'openproject_client_secret' => 'openproject_client_secret',
					'openproject_instance_url' => 'http://openproject.com',
				],
				true,
				false
			],
			[ // only client secret changes so delete user values but don't change the oAuth Client
				[
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
					'openproject_client_id' => 'openproject_client_id',
					'openproject_client_secret' => 'old-openproject_client_secret',
					'openproject_instance_url' => 'http://openproject.com',
				],
				[
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
					'openproject_client_id' => 'openproject_client_id',
					'openproject_client_secret' => 'openproject_client_secret',
					'openproject_instance_url' => 'http://openproject.com',
				],
				true,
				false
			],
			[ //only the openproject_instance_url changes so don't delete the user values but change the oAuth Client
				[
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
					'openproject_client_id' => 'openproject_client_id',
					'openproject_client_secret' => 'openproject_client_secret',
					'openproject_instance_url' => 'http://old-openproject.com',
				],
				[
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
					'openproject_client_id' => 'openproject_client_id',
					'openproject_client_secret' => 'openproject_client_secret',
					'openproject_instance_url' => 'http://openproject.com',
				],
				false,
				'change'
			],
			[ //everything cleared
				[
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
					'openproject_client_id' => 'openproject_client_id',
					'openproject_client_secret' => 'openproject_client_secret',
					'openproject_instance_url' => 'http://old-openproject.com',
				],
				[
					'authorization_method' => null,
					'openproject_client_id' => null,
					'openproject_client_secret' => null,
					'openproject_instance_url' => null,
				],
				true,
				'delete'
			],
			[ //everything cleared with empty strings
				[
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
					'openproject_client_id' => 'openproject_client_id',
					'openproject_client_secret' => 'openproject_client_secret',
					'openproject_instance_url' => 'http://old-openproject.com',
				],
				[
					'authorization_method' => '',
					'openproject_client_id' => '',
					'openproject_client_secret' => '',
					'openproject_instance_url' => '',
				],
				true,
				'delete'
			],
		];
	}

	/**
	 * @param array<string> $oldCreds
	 * @param array<string> $credsToUpdate
	 * @param bool $deleteUserValues
	 * @param bool|string $updateNCOAuthClient false => don't touch the client, 'change' => update it, 'delete' => remove it
	 * @return void
	 * @dataProvider setAdminConfigClearUserDataChangeNCOauthClientDataProvider
	 */
	public function testSetAdminConfigClearUserDataChangeNCOauthClient(
		$oldCreds, $credsToUpdate, $deleteUserValues, $updateNCOAuthClient
	) {
		$testUser = 'test101';
		$userManager = $this->checkForUsersCountBeforeTest();
		$this->user1 = $userManager->createUser($testUser, $testUser);

		$appConfigMock = $this->createMock(IAppConfig::class);
		$userConfigMock = $this->createMock(IUserConfig::class);
		$oauthServiceMock = $this->createMock(OauthService::class);

		$appValues = [
			'openproject_instance_url' => $oldCreds['openproject_instance_url'],
			'authorization_method' => $oldCreds['authorization_method'],
			'openproject_client_id' => $oldCreds['openproject_client_id'],
			'openproject_client_secret' => $oldCreds['openproject_client_secret'],
			'nc_oauth_client_id' => '123',
		];
		$appConfigMock
			->method('getValueString')
			->willReturnCallback(
				fn (string $app, string $key, string $default = ''): string => $appValues[$key] ?? $default
			);

		$userConfigMock
			->method('getValueString')
			->willReturnMap([
				['admin', Application::APP_ID, 'token', '', 'testtoken'],
				[$testUser, Application::APP_ID, 'token', '', 'testtoken'],
			]);

		$clientService = $this->getClientService();
		if ($updateNCOAuthClient) {
			if ($updateNCOAuthClient === 'change') {
				$oauthServiceMock
					->expects($this->once())
					->method('setClientRedirectUri')
					->with(123, $credsToUpdate['openproject_instance_url']);

				$clientMapperMock = $this->createMock(ClientMapper::class);
				$clientMapperMock->expects($this->never())->method('getByUid');
				$clientMapperMock->expects($this->never())->method('delete');
				$accessTokenMapperMock = $this->createMock(AccessTokenMapper::class);
				$accessTokenMapperMock->expects($this->never())->method('deleteByClientId');
				$clientService = $this->getClientService($clientMapperMock, $accessTokenMapperMock);
			} else {
				$oauthServiceMock
					->expects($this->never())
					->method('setClientRedirectUri');

				$clientMapperMock = $this->createMock(ClientMapper::class);
				$clientMapperMock->expects($this->once())->method('getByUid')->willReturn($this->getClient(1));
				$clientMapperMock->expects($this->once())->method('delete');
				$accessTokenMapperMock = $this->createMock(AccessTokenMapper::class);
				$accessTokenMapperMock->expects($this->once())->method('deleteByClientId');
				$clientService = $this->getClientService($clientMapperMock, $accessTokenMapperMock);
			}
		} else {
			$oauthServiceMock->expects($this->never())->method('setClientRedirectUri');
		}

		$expectedCalls = [];
		$deleteCalls = [];
		if ($deleteUserValues === true) {
			$userConfigMock
				->expects($this->exactly(12))
				->method('deleteUserConfig')
				->willReturnMap([
					['admin', Application::APP_ID, 'token', null],
					['admin', Application::APP_ID, 'login', null],
					['admin', Application::APP_ID, 'user_id', null],
					['admin', Application::APP_ID, 'user_name', null],
					['admin', Application::APP_ID, 'refresh_token', null],
					['admin', Application::APP_ID, 'token_expires_at', null],
					[$testUser, Application::APP_ID, 'token', null],
					[$testUser, Application::APP_ID, 'login', null],
					[$testUser, Application::APP_ID, 'user_id', null],
					[$testUser, Application::APP_ID, 'user_name', null],
					[$testUser, Application::APP_ID, 'refresh_token', null],
					[$testUser, Application::APP_ID, 'token_expires_at', null],
				]);
		} else {
			$userConfigMock
				->expects($this->never())
				->method('deleteUserConfig');
		}

		$apiService = $this->getMockBuilder(OpenProjectAPIService::class)
			->disableOriginalConstructor()
			->getMock();

		$constructArgs = $this->getConfigControllerConstructArgs([
			'appConfig' => $appConfigMock,
			'userConfig' => $userConfigMock,
			'userManager' => $userManager,
			'openprojectAPIService' => $apiService,
			'oauthService' => $oauthServiceMock,
			'clientService' => $clientService,
			'userId' => 'test101'
		]);
		$configController = new ConfigController(...$constructArgs);

		$configController->setAdminConfig($credsToUpdate);

		$this->assertEqualsCanonicalizing($expectedCalls, $deleteCalls);
	}

	/**
	 * @return void
	 */
	public function testSetAdminConfigNotAllowedConfigValues() {
		$apiService = $this->getMockBuilder(OpenProjectAPIService::class)
			->disableOriginalConstructor()
			->getMock();
		$userManager = \OC::$server->get(IUserManager::class);
		$appConfigMock = $this->createMock(IAppConfig::class);
		$userConfigMock = $this->createMock(IUserConfig::class);
		$oauthServiceMock = $this->createMock(OauthService::class);

		$constructArgs = $this->getConfigControllerConstructArgs([
			'appConfig' => $appConfigMock,
			'userConfig' => $userConfigMock,
			'userManager' => $userManager,
			'openprojectAPIService' => $apiService,
			'oauthService' => $oauthServiceMock,
			'userId' => 'test101'
		]);
		$configController = new ConfigController(...$constructArgs);

		$response = $configController->setAdminConfig([
			'client_id_top' => 'old-openproject_client_id',
		]);

		$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	/**
	 * Runs a check for the users count in the SUT database
	 * Throws an assertion error if the users count is not "1"
	 *
	 * @param int $expectedCount
	 *
	 * @return IUserManager UserManager instance for further user management
	 * @throws \Exception
	 */
	public function checkForUsersCountBeforeTest($expectedCount = 1): IUserManager {
		$userManager = \OC::$server->get(IUserManager::class);

		$actualCount = 0;
		$function = function () use (&$actualCount) {
			$actualCount++;
			return null;
		};

		$userManager->callForAllUsers($function);
		$this->assertSame(
			$actualCount, $expectedCount,
			'Expected to have only 1 user in the dB before this test'
		);
		return $userManager;
	}

	public function testSetupIntegrationProjectFoldersSetUp():void {
		$service = $this->getMockBuilder(OpenProjectAPIService::class)
			->disableOriginalConstructor()
			->getMock();
		$service
			->method('isSystemReadyForProjectFolderSetUp')
			->willReturn(true);
		$service
			->method('createGroupfolder');
		$service->method('deleteAppPassword');
		$service
			->method('generateAppPasswordTokenForUser')
			->willReturn('gliAcIJ3RwcgpF6ijPramBVzujfSQwJw2AVcz3Uj7bdXqxDbmkSukQhljAUf9HXItQTglvfx');
		$appConfigMock = $this->createMock(IAppConfig::class);
		$appValues = [
			'openproject_instance_url' => 'http://localhost:3000',
			'authorization_method' => Application::AUTH_METHOD_OAUTH,
			'openproject_client_id' => 'some_cilent_id',
			'openproject_client_secret' => 'some_cilent_secret',
		];
		$appConfigMock
			->method('getValueString')
			->willReturnCallback(
				fn (string $app, string $key, string $default = ''): string => $appValues[$key] ?? $default
			);

		$service
			->method('getPasswordLength')
			->willReturn(15);
		$userMock = $this->createMock(IUser::class);
		$userManagerMock = $this->getMockBuilder(IUserManager::class)->getMock();
		$userManagerMock
			->method('createUser')
			->with(Application::OPEN_PROJECT_ENTITIES_NAME)
			->willReturn($userMock);
		$userManagerMock
			->method('userExists')
			->with(Application::OPEN_PROJECT_ENTITIES_NAME)
			->willReturn(true);
		$groupMock = $this->getMockBuilder(IGroup::class)->getMock();
		$groupMock
			->method('addUser')
			->with($userMock);

		$constructArgs = $this->getConfigControllerConstructArgs([
			'appConfig' => $appConfigMock,
			'userManager' => $userManagerMock,
			'openprojectAPIService' => $service,
			'userId' => 'admin'
		]);
		$configController = new ConfigController(...$constructArgs);

		$result = $configController->setAdminConfig([
			"authorization_method" => Application::AUTH_METHOD_OAUTH,
			"setup_project_folder" => true,
			"setup_app_password" => true
		]);
		$this->assertEquals(Http::STATUS_OK, $result->getStatus());
		$data = $result->getData();
		$this->assertArrayHasKey('oPUserAppPassword', $data);
		$this->assertEquals("gliAcIJ3RwcgpF6ijPramBVzujfSQwJw2AVcz3Uj7bdXqxDbmkSukQhljAUf9HXItQTglvfx", $data['oPUserAppPassword']);
	}

	public function testSignTOSForUserOpenProject():void {
		$service = $this->getMockBuilder(OpenProjectAPIService::class)
			->disableOriginalConstructor()
			->getMock();
		$service->method('signTermsOfServiceForUserOpenProject');
		$service
			->method('isAllTermsOfServiceSignedForUserOpenProject')
			->willReturn(true);
		$appConfigMock = $this->createMock(IAppConfig::class);
		$userConfigMock = $this->createMock(IUserConfig::class);
		$userManagerMock = $this->getMockBuilder(IUserManager::class)->getMock();

		$constructArgs = $this->getConfigControllerConstructArgs([
			'appConfig' => $appConfigMock,
			'userConfig' => $userConfigMock,
			'userManager' => $userManagerMock,
			'openprojectAPIService' => $service,
			'userId' => 'admin'
		]);
		$configController = new ConfigController(...$constructArgs);

		$result = $configController->signTermsOfServiceForUserOpenProject();
		$this->assertEquals(Http::STATUS_OK, $result->getStatus());
		$data = $result->getData();
		$this->assertTrue($data['result']);
	}

	/**
	 * @throws \Exception
	 */
	public function testSignTOSForUserOpenProjectError():void {
		$service = $this->getMockBuilder(OpenProjectAPIService::class)
			->disableOriginalConstructor()
			->getMock();
		$service->method('signTermsOfServiceForUserOpenProject')->willThrowException(new Exception("Database Error!"));
		$appConfigMock = $this->createMock(IAppConfig::class);
		$userConfigMock = $this->createMock(IUserConfig::class);
		$userManagerMock = $this->getMockBuilder(IUserManager::class)->getMock();

		$constructArgs = $this->getConfigControllerConstructArgs([
			'appConfig' => $appConfigMock,
			'userConfig' => $userConfigMock,
			'userManager' => $userManagerMock,
			'openprojectAPIService' => $service,
			'userId' => 'admin'
		]);
		$configController = new ConfigController(...$constructArgs);

		$result = $configController->signTermsOfServiceForUserOpenProject();
		$this->assertEquals(Http::STATUS_INTERNAL_SERVER_ERROR, $result->getStatus());
		$data = $result->getData();
		$this->assertEquals("Database Error!", $data['error']);
	}

	/**
	 * @return array<mixed>
	 */
	public function setAdminConfigForOIDCAuthSettingProvider() {
		return [
			[ // set info if the authorization settings are changed
				[
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'oidc_provider' => 'old-oidc_provider',
					'targeted_audience_client_id' => 'old-targeted_audience_client_id',
					'openproject_instance_url' => 'http://old-openproject.com',
				],
				[
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'oidc_provider' => 'oidc_provider',
					'targeted_audience_client_id' => 'targeted_audience_client_id',
					'openproject_instance_url' => 'http://openproject.com',
				],
				false,
				'change'
			],
			[ // set info even if only 'targeted_audience_client_id' authorization settings are changed
				[
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'oidc_provider' => 'old-oidc_provider',
					'targeted_audience_client_id' => 'old-targeted_audience_client_id',
					'openproject_instance_url' => 'http://old-openproject.com',
				],
				[
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'oidc_provider' => 'old_oidc_provider',
					'targeted_audience_client_id' => 'new_targeted_audience_client_id',
					'openproject_instance_url' => 'http://openproject.com',
				],
				false,
				'change'
			],
			[ // setinfo even if only 'oidc_provider' authorization settings are changed
				[
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'oidc_provider' => 'old-oidc_provider',
					'targeted_audience_client_id' => 'old-targeted_audience_client_id',
					'openproject_instance_url' => 'http://old-openproject.com',
				],
				[
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'oidc_provider' => 'new_oidc_provider',
					'targeted_audience_client_id' => 'old-targeted_audience_client_id',
					'openproject_instance_url' => 'http://openproject.com',
				]
			],
			[ // set if authorization settings are empty string
				[
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'oidc_provider' => 'old-oidc_provider',
					'targeted_audience_client_id' => 'old-targeted_audience_client_id',
					'openproject_instance_url' => 'http://old-openproject.com',
				],
				[
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'oidc_provider' => '',
					'targeted_audience_client_id' => '',
					'openproject_instance_url' => 'http://openproject.com',
				]
			],
			[ // set if authorization settings are null
				[
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'oidc_provider' => 'old-oidc_provider',
					'targeted_audience_client_id' => 'old-targeted_audience_client_id',
					'openproject_instance_url' => 'http://old-openproject.com',
				],
				[
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'oidc_provider' => null,
					'targeted_audience_client_id' => null,
					'openproject_instance_url' => 'http://openproject.com',
				]
			],
		];
	}

	/**
	 * @param array<string> $oldCreds
	 * @param array<string> $credsToUpdate
	 * @param bool $deleteUserValues
	 * @param bool|string $updateNCOAuthClient false => don't touch the client, 'change' => update it, 'delete' => remove it
	 * @return void
	 * @dataProvider setAdminConfigForOIDCAuthSettingProvider
	 */
	public function testSetAdminConfigOIDCAuthSetting(
		$oldCreds, $credsToUpdate
	) {
		$userManager = $this->checkForUsersCountBeforeTest();
		$appConfigMock = $this->createMock(IAppConfig::class);
		$oauthServiceMock = $this->createMock(OauthService::class);
		$values = [
			'openproject_instance_url' => $oldCreds['openproject_instance_url'],
			'authorization_method' => $oldCreds['authorization_method'],
			'oidc_provider' => $oldCreds['oidc_provider'],
			'targeted_audience_client_id' => $oldCreds['targeted_audience_client_id'],
			'nc_oauth_client_id' => '123',
		];
		$appConfigMock
			->method('getValueString')
			->willReturnCallback(
				fn (string $app, string $key, string $default = ''): string => (string)($values[$key] ?? $default)
			);

		$apiService = $this->getMockBuilder(OpenProjectAPIService::class)
			->disableOriginalConstructor()
			->getMock();

		$constructArgs = $this->getConfigControllerConstructArgs([
			'appConfig' => $appConfigMock,
			'userManager' => $userManager,
			'openprojectAPIService' => $apiService,
			'oauthService' => $oauthServiceMock,
			'userId' => 'test101'
		]);
		$configController = new ConfigController(...$constructArgs);

		$configController->setAdminConfig($credsToUpdate);
	}


	/**
	 * @return array<mixed>
	 */
	public function setAdminConfigForOAuth2AlreadyConfiguredDataProvider() {
		return [
			[ // when switching from oauth2 to oidc, userdata gets deleted along with the nc client information
				[
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
					'openproject_client_id' => 'old-openproject_client_id',
					'openproject_client_secret' => 'old-openproject_client_secret',
					'openproject_instance_url' => 'http://old-openproject.com',
				],
				[
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'openproject_client_id' => '',
					'openproject_client_secret' => '',
					'openproject_instance_url' => 'http://old-openproject.com',
				]
			],
			[ // when resetting with OAUTH2 already configured, userdata gets deleted along with the nc client information
				[
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
					'openproject_client_id' => 'old-openproject_client_id',
					'openproject_client_secret' => 'old-openproject_client_secret',
					'openproject_instance_url' => 'http://old-openproject.com',
				],
				[
					'authorization_method' => '',
					'openproject_client_id' => '',
					'openproject_client_secret' => '',
					'openproject_instance_url' => '',
				]
			]
		];
	}

	/**
	 * @param array<string> $oldCreds
	 * @param array<string> $credsToUpdate
	 * @return void
	 * @dataProvider setAdminConfigForOAuth2AlreadyConfiguredDataProvider
	 */
	public function testSetAdminConfigForOAuth2AlreadyConfigured(
		$oldCreds, $credsToUpdate
	) {
		$userManager = $this->checkForUsersCountBeforeTest();
		$this->user1 = $userManager->createUser('test101', 'test101');

		$appConfigMock = $this->createMock(IAppConfig::class);
		$userConfigMock = $this->createMock(IUserConfig::class);
		$oauthServiceMock = $this->createMock(OauthService::class);
		$this->expectMethodCalls($appConfigMock, 'getValueString', [
			[['integration_openproject', 'openproject_instance_url', '', false], $oldCreds['openproject_instance_url']],
			[['integration_openproject', 'authorization_method', '', false], $oldCreds['authorization_method']],
			[['integration_openproject', 'openproject_client_id', '', false], $oldCreds['openproject_client_id']],
			[['integration_openproject', 'openproject_client_secret', '', false], $oldCreds['openproject_client_secret']],
			[['integration_openproject', 'nc_oauth_client_id', '', false], '123'],
			[['integration_openproject', 'authorization_method', '', false], Application::AUTH_METHOD_OAUTH],
			[['integration_openproject', 'openproject_client_id', '', false], $credsToUpdate['openproject_client_id']],
			[['integration_openproject', 'openproject_client_secret', '', false], $credsToUpdate['openproject_client_secret']],
			[['integration_openproject', 'openproject_instance_url', '', false], $credsToUpdate['openproject_instance_url']],
		]);

		$userConfigMock
			->expects($this->exactly(12))
			->method('deleteUserConfig')
			->willReturnMap([
				['admin', 'integration_openproject', 'token', null],
				['admin', 'integration_openproject', 'login', null],
				['admin', 'integration_openproject', 'user_id', null],
				['admin', 'integration_openproject', 'user_name', null],
				['admin', 'integration_openproject', 'refresh_token', null],
				['admin', 'integration_openproject', 'token_expires_at', null],
				[$this->user1->getUID(), 'integration_openproject', 'token', null],
				[$this->user1->getUID(), 'integration_openproject', 'login', null],
				[$this->user1->getUID(), 'integration_openproject', 'user_id', null],
				[$this->user1->getUID(), 'integration_openproject', 'user_name', null],
				[$this->user1->getUID(), 'integration_openproject', 'refresh_token', null],
				[$this->user1->getUID(), 'integration_openproject', 'token_expires_at', null],
			]);

		$clientMapperMock = $this->createMock(ClientMapper::class);
		$clientMapperMock->expects($this->once())->method('getByUid')->willReturn($this->getClient(1));
		$clientMapperMock->expects($this->once())->method('delete');
		$accessTokenMapperMock = $this->createMock(AccessTokenMapper::class);
		$accessTokenMapperMock->expects($this->once())->method('deleteByClientId');
		$clientService = $this->getClientService($clientMapperMock, $accessTokenMapperMock);

		$apiService = $this->getMockBuilder(OpenProjectAPIService::class)
			->disableOriginalConstructor()
			->getMock();

		$constructArgs = $this->getConfigControllerConstructArgs([
			'appConfig' => $appConfigMock,
			'userConfig' => $userConfigMock,
			'userManager' => $userManager,
			'openprojectAPIService' => $apiService,
			'oauthService' => $oauthServiceMock,
			'clientService' => $clientService,
			'userId' => 'test101'
		]);
		$configController = new ConfigController(...$constructArgs);

		$configController->setAdminConfig($credsToUpdate);
	}


	/**
	 * @return array<mixed>
	 */
	public function setAdminConfigForOIDCAlreadyConfigured() {
		return [
			[ // when switching from oidc to oauth2, just the user information get deleted
				'oldConfig' => [
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'oidc_provider' => 'old-oidc_provider',
					'targeted_audience_client_id' => 'old-targeted_audience_client_id',
					'openproject_instance_url' => 'http://old-openproject.com',
				],
				'newConfig' => [
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
					'oidc_provider' => '',
					'targeted_audience_client_id' => '',
					'openproject_instance_url' => 'http://old-openproject.com',
				],
			],
			[
				'oldConfig' => [
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'oidc_provider' => 'old-oidc_provider',
					'targeted_audience_client_id' => 'old-targeted_audience_client_id',
					'openproject_instance_url' => 'http://old-openproject.com',
				],
				'newConfig' => [
					'authorization_method' => '',
					'oidc_provider' => '',
					'targeted_audience_client_id' => '',
					'openproject_instance_url' => '',
				],
			],
		];
	}

	/**
	 * @param array<string> $oldConfig
	 * @param array<string> $newConfig
	 *
	 * @return void
	 * @dataProvider setAdminConfigForOIDCAlreadyConfigured
	 */
	public function testSetAdminConfigForOIDCAlreadyConfigured(
		array $oldConfig,
		array $newConfig,
	) {
		$testUser = 'test101';
		$userManager = $this->checkForUsersCountBeforeTest();
		$this->user1 = $userManager->createUser($testUser, $testUser);
		$appConfigMock = $this->createMock(IAppConfig::class);
		$userConfigMock = $this->createMock(IUserConfig::class);
		$oauthServiceMock = $this->createMock(OauthService::class);

		$this->expectMethodCalls($appConfigMock, 'getValueString', [
			[['integration_openproject', 'openproject_instance_url', '', false], $oldConfig['openproject_instance_url']],
			[['integration_openproject', 'authorization_method', '', false], $oldConfig['authorization_method']],
			[['integration_openproject', 'oidc_provider', '', false], $oldConfig['oidc_provider']],
			[['integration_openproject', 'targeted_audience_client_id', '', false], $oldConfig['targeted_audience_client_id']],
			[['integration_openproject', 'authorization_method', '', false], $newConfig['authorization_method']],
			[['integration_openproject', 'oidc_provider', '', false], $newConfig['oidc_provider']],
			[['integration_openproject', 'targeted_audience_client_id', '', false], $newConfig['targeted_audience_client_id']],
			[['integration_openproject', 'openproject_instance_url', '', false], $newConfig['openproject_instance_url']],
		]);

		$this->expectMethodCalls($userConfigMock, 'deleteUserConfig', [
			[['admin', 'integration_openproject', 'token'], null],
			[['admin', 'integration_openproject', 'login'], null],
			[['admin', 'integration_openproject', 'user_id'], null],
			[['admin', 'integration_openproject', 'user_name'], null],
			[['admin', 'integration_openproject', 'refresh_token'], null],
			[['admin', 'integration_openproject', 'token_expires_at'], null],
			[[$this->user1->getUID(), 'integration_openproject', 'token'], null],
			[[$this->user1->getUID(), 'integration_openproject', 'login'], null],
			[[$this->user1->getUID(), 'integration_openproject', 'user_id'], null],
			[[$this->user1->getUID(), 'integration_openproject', 'user_name'], null],
			[[$this->user1->getUID(), 'integration_openproject', 'refresh_token'], null],
			[[$this->user1->getUID(), 'integration_openproject', 'token_expires_at'], null],
		], true);

		$apiService = $this->getMockBuilder(OpenProjectAPIService::class)
			->disableOriginalConstructor()
			->getMock();

		$constructArgs = $this->getConfigControllerConstructArgs([
			'appConfig' => $appConfigMock,
			'userConfig' => $userConfigMock,
			'userManager' => $userManager,
			'openprojectAPIService' => $apiService,
			'oauthService' => $oauthServiceMock,
			'userId' => $testUser,
		]);

		$configController = new ConfigController(...$constructArgs);
		$configController->setAdminConfig($newConfig);
	}

	/**
	 * @return array<mixed>
	 */
	public function integrationDefaultSettingsProvider() {
		$defaultSettings = [
			'openproject_instance_url' => 'https://test.example.com',
			'default_enable_navigation' => false,
			'default_enable_unified_search' => false,
			'setup_project_folder' => false,
			'setup_app_password' => false,
		];
		return [
			"complete oauth2: without 'authorization_method'" => [
				'settings' => [
					...$defaultSettings,
					'openproject_client_id' => 'test',
					'openproject_client_secret' => 'test',
				],
				'expectedSettings' => [
					...$defaultSettings,
					'openproject_client_id' => 'test',
					'openproject_client_secret' => 'test',
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
				],
			],
			"complete oidc: NC Hub without 'oidc_provider'" => [
				'settings' => [
					...$defaultSettings,
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'sso_provider_type' => Application::NEXTCLOUD_HUB_OIDC_PROVIDER_TYPE,
					'targeted_audience_client_id' => 'test',
				],
				'expectedSettings' => [
					...$defaultSettings,
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'sso_provider_type' => Application::NEXTCLOUD_HUB_OIDC_PROVIDER_TYPE,
					'targeted_audience_client_id' => 'test',
					'oidc_provider' => Application::NEXTCLOUD_HUB_OIDC_PROVIDER_LABEL,
				],
			],
			"complete oidc: NC Hub with empty 'oidc_provider'" => [
				'settings' => [
					...$defaultSettings,
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'sso_provider_type' => Application::NEXTCLOUD_HUB_OIDC_PROVIDER_TYPE,
					'targeted_audience_client_id' => 'test',
					'oidc_provider' => '',
				],
				'expectedSettings' => [
					...$defaultSettings,
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'sso_provider_type' => Application::NEXTCLOUD_HUB_OIDC_PROVIDER_TYPE,
					'targeted_audience_client_id' => 'test',
					'oidc_provider' => Application::NEXTCLOUD_HUB_OIDC_PROVIDER_LABEL,
				],
			],
			"complete oidc: NC Hub with 'oidc_provider'" => [
				'settings' => [
					...$defaultSettings,
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'sso_provider_type' => Application::NEXTCLOUD_HUB_OIDC_PROVIDER_TYPE,
					'targeted_audience_client_id' => 'test',
					'oidc_provider' => 'test',
				],
				'expectedSettings' => [
					...$defaultSettings,
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'sso_provider_type' => Application::NEXTCLOUD_HUB_OIDC_PROVIDER_TYPE,
					'targeted_audience_client_id' => 'test',
					'oidc_provider' => 'test',
				],
			],
		];
	}

	/**
	 * @param array<string, bool|string> $settings
	 * @param array<string, bool|string> $expectedSettings
	 * @return void
	 * @dataProvider integrationDefaultSettingsProvider
	 */
	public function testSetUpIntegrationDefaultSettings(array $settings, array $expectedSettings): void {
		$userManager = $this->checkForUsersCountBeforeTest();
		$oauthMock = $this->createMock(OauthService::class);
		$oauthMock->method('createNcOauthClient')->willReturn(['id' => '1234']);
		$settingsService = $this->createMock(SettingsService::class);

		// check that correct settings are passed
		$settingsService->expects($this->once())
			->method('validateAdminSettingsForm')
			->with($expectedSettings);

		$constructArgs = $this->getConfigControllerConstructArgs([
			'oauthService' => $oauthMock,
			'userManager' => $userManager,
			'settingsService' => $settingsService,
		]);
		$configController = new ConfigController(...$constructArgs);
		$configController->setUpIntegration($settings);
	}

	/**
	 * @return array<mixed>
	 */
	public function setUpIntegrationSuccessProvider(): array {
		$defaultSettings = [
			'openproject_instance_url' => 'https://test.example.com',
			'default_enable_navigation' => false,
			'default_enable_unified_search' => false,
			'setup_project_folder' => false,
			'setup_app_password' => false,
		];
		return [
			"complete oauth2 setup" => [
				"authMethod" => Application::AUTH_METHOD_OAUTH,
				'settings' => [
					...$defaultSettings,
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
					'openproject_client_id' => 'test',
					'openproject_client_secret' => 'test',
				],
				'responseProps' => [
					'status',
					'nextcloud_oauth_client_name',
					'nextcloud_client_id',
					'nextcloud_client_secret',
					'openproject_redirect_uri',
				],
			],
			"complete oidc setup" => [
				"authMethod" => Application::AUTH_METHOD_OIDC,
				'settings' => [
					...$defaultSettings,
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'sso_provider_type' => Application::NEXTCLOUD_HUB_OIDC_PROVIDER_TYPE,
					'targeted_audience_client_id' => 'test',
				],
				'responseProps' => [
					'status',
				],
			],
			"with team folder" => [
				"authMethod" => Application::AUTH_METHOD_OIDC,
				'settings' => array_merge($defaultSettings, [
					'authorization_method' => Application::AUTH_METHOD_OIDC,
					'sso_provider_type' => Application::NEXTCLOUD_HUB_OIDC_PROVIDER_TYPE,
					'targeted_audience_client_id' => 'test',
					'setup_project_folder' => true,
					'setup_app_password' => true,
				]),
				'responseProps' => [
					'status',
					'openproject_user_app_password',
				],
			],
		];
	}

	/**
	 * @param string $authMethod
	 * @param array<string, bool|string> $settings
	 * @param array<string> $responseProps
	 * @return void
	 * @dataProvider setUpIntegrationSuccessProvider
	 */
	public function testSetUpIntegrationSuccess(string $authMethod, array $settings, array $responseProps): void {
		$userManagerMock = $this->createMock(IUserManager::class);
		$userManagerMock->method('userExists')->willReturn(true);
		$oauthMock = $this->createMock(OauthService::class);

		if ($authMethod === Application::AUTH_METHOD_OAUTH) {
			$oauthMock->expects($this->once())
				->method('createNcOauthClient')->willReturn([
					'id' => '1234',
					'nextcloud_oauth_client_name' => 'Openproject Client',
					'openproject_redirect_uri' => 'http://openproject.test/oauth/callback',
					'nextcloud_client_id' => 'client_id',
					'nextcloud_client_secret' => 'client_secret',
				]);
		} else {
			$oauthMock->expects($this->never())
				->method('createNcOauthClient');
		}

		$openprojectAPIServiceMock = $this->createMock(OpenProjectAPIService::class);
		if ($settings['setup_app_password']) {
			$openprojectAPIServiceMock->expects($this->once())
				->method('generateAppPasswordTokenForUser')
				->willReturn('app_pass');
		} else {
			$openprojectAPIServiceMock->expects($this->never())
				->method('generateAppPasswordTokenForUser');
		}
		$settingsServiceMock = $this->createMock(SettingsService::class);
		$settingsServiceMock->expects($this->once())
			->method('validateAdminSettingsForm');

		$constructArgs = [
			'oauthService' => $oauthMock,
			'settingsService' => $settingsServiceMock,
			'openprojectAPIService' => $openprojectAPIServiceMock,
			'userManager' => $userManagerMock,
		];
		$constructArgs = $this->getConfigControllerConstructArgs($constructArgs);
		$configController = new ConfigController(...$constructArgs);

		$response = $configController->setUpIntegration($settings);
		$data = $response->getData();

		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$this->assertArrayHasKey('status', $data);

		foreach ($responseProps as $prop) {
			$this->assertArrayHasKey($prop, $data);
		}
		if ($authMethod === Application::AUTH_METHOD_OIDC) {
			$this->assertArrayNotHasKey('nextcloud_oauth_client_name', $data);
			$this->assertArrayNotHasKey('nextcloud_client_id', $data);
			$this->assertArrayNotHasKey('nextcloud_client_secret', $data);
			$this->assertArrayNotHasKey('openproject_redirect_uri', $data);
		} else {
			$this->assertArrayHasKey('nextcloud_oauth_client_name', $data);
			$this->assertArrayHasKey('nextcloud_client_id', $data);
			$this->assertArrayHasKey('nextcloud_client_secret', $data);
			$this->assertArrayHasKey('openproject_redirect_uri', $data);
		}
		if (!$settings['setup_app_password']) {
			$this->assertArrayNotHasKey('openproject_user_app_password', $data);
		}
	}

	/**
	 * @return array<mixed>
	 */
	public function updateIntegrationSuccessProvider(): array {
		return [
			"oauth2: OpenProject url and existing Nextcloud client" => [
				"authMethod" => Application::AUTH_METHOD_OAUTH,
				"oauthClientId" => 1,
				'settings' => [
					'openproject_instance_url' => 'https://new.test',
				],
				'responseProps' => [
					'status',
					'nextcloud_oauth_client_name',
					'nextcloud_client_id',
					'nextcloud_client_secret',
					'openproject_redirect_uri',
				],
			],
			"oauth2: OpenProject client and non-existing Nextcloud client" => [
				"authMethod" => Application::AUTH_METHOD_OAUTH,
				"oauthClientId" => 0,
				'settings' => [
					'openproject_client_id' => 'test-new',
					'openproject_client_secret' => 'test-new',
				],
				'responseProps' => [
					'status',
					'nextcloud_oauth_client_name',
					'nextcloud_client_id',
					'nextcloud_client_secret',
					'openproject_redirect_uri',
				],
			],
			"oidc: external provider type" => [
				"authMethod" => Application::AUTH_METHOD_OIDC,
				"oauthClientId" => 0,
				'settings' => [
					'sso_provider_type' => Application::EXTERNAL_OIDC_PROVIDER_TYPE,
				],
				'responseProps' => [
					'status',
				],
			],
			"oidc: nextcloud hub provider type" => [
				"authMethod" => Application::AUTH_METHOD_OIDC,
				"oauthClientId" => 0,
				'settings' => [
					'sso_provider_type' => Application::NEXTCLOUD_HUB_OIDC_PROVIDER_TYPE,
				],
				'responseProps' => [
					'status',
				],
			],
			"oauth to oidc: no existing oauth client" => [
				"authMethod" => Application::AUTH_METHOD_OAUTH,
				"oauthClientId" => 0,
				'settings' => [
					'authorization_method' => Application::AUTH_METHOD_OIDC,
				],
				'responseProps' => [
					'status',
				],
			],
			"oauth to oidc: existing oauth client" => [
				"authMethod" => Application::AUTH_METHOD_OAUTH,
				"oauthClientId" => 1,
				'settings' => [
					'authorization_method' => Application::AUTH_METHOD_OIDC,
				],
				'responseProps' => [
					'status',
				],
			],
			"oidc to oauth" => [
				"authMethod" => Application::AUTH_METHOD_OIDC,
				"oauthClientId" => 0,
				'settings' => [
					'authorization_method' => Application::AUTH_METHOD_OAUTH,
				],
				'responseProps' => [
					'status',
					'nextcloud_oauth_client_name',
					'nextcloud_client_id',
					'nextcloud_client_secret',
					'openproject_redirect_uri',
				],
			],
		];
	}

	/**
	 * @param string $authMethod
	 * @param int $oauthClientId
	 * @param array<string, bool|string> $settings
	 * @param array<string> $responseProps
	 * @return void
	 * @dataProvider updateIntegrationSuccessProvider
	 */
	public function testUpdateIntegrationSuccess(string $authMethod, int $oauthClientId, array $settings, array $responseProps): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testUser');

		$userManagerMock = $this->createMock(IUserManager::class);
		$userManagerMock->method('userExists')->willReturn(true);
		$userManagerMock->method('callForAllUsers')
			->willReturnCallback(function (callable $callback) use ($user) {
				$callback($user);
			});

		$oauthMock = $this->createMock(OauthService::class);

		$oldAuthMethod = $authMethod;
		// change in authorization method
		if (isset($settings['authorization_method'])) {
			$authMethod = $settings['authorization_method'];
		}

		$configState = [
			'authorization_method' => $oldAuthMethod,
			'nc_oauth_client_id' => $oauthClientId,
		];

		$setAppValueCalls = [];
		$deletedKeys = [];

		$appConfigMock = $this->createMock(IAppConfig::class);
		$userConfigMock = $this->createMock(IUserConfig::class);

		$appConfigMock->method('getValueString')
			->willReturnCallback(function ($app, $key, $default = '') use (&$configState) {
				return (string)($configState[$key] ?? $default);
			});

		$appConfigMock->method('setValueString')
			->willReturnCallback(function ($app, $key, $value) use (&$configState, &$setAppValueCalls) {
				$setAppValueCalls[] = [$app, $key, $value];
				$configState[$key] = $value;
				return true;
			});

		$appConfigMock->method('deleteKey')
			->willReturnCallback(function ($app, $key) use (&$configState, &$deletedKeys) {
				$deletedKeys[] = $key;
				unset($configState[$key]);
				return true;
			});

		$deletedUserValues = [];
		$userConfigMock->method('deleteUserConfig')
			->willReturnCallback(function ($uid, $app, $key) use (&$deletedUserValues) {
				$deletedUserValues[] = [$uid, $app, $key];
				return true;
			});

		if ($authMethod === Application::AUTH_METHOD_OAUTH) {
			if ($oauthClientId) {
				$oauthMock->expects($this->never())
					->method('createNcOauthClient');
				$oauthMock->expects($this->once())
					->method('getClientInfo')->willReturn([
						'id' => $oauthClientId,
						'nextcloud_oauth_client_name' => 'Openproject Client',
						'openproject_redirect_uri' => 'https://openproject.test/oauth/callback',
						'nextcloud_client_id' => 'client_id_existing',
						'nextcloud_client_secret' => 'client_secret_existing',
					]);
			} else {
				$oauthMock->expects($this->never())
					->method('getClientInfo');
				$oauthMock->expects($this->once())
					->method('createNcOauthClient')->willReturn([
						'id' => '2',
						'nextcloud_oauth_client_name' => 'Openproject Client',
						'openproject_redirect_uri' => 'https://openproject.test/oauth/callback',
						'nextcloud_client_id' => 'client_id',
						'nextcloud_client_secret' => 'client_secret',
					]);
			}
		} else {
			$oauthMock->expects($this->never())
				->method('createNcOauthClient');
			$oauthMock->expects($this->never())
				->method('getClientInfo');
		}

		$openprojectAPIServiceMock = $this->createMock(OpenProjectAPIService::class);
		$settingsServiceMock = $this->createMock(SettingsService::class);
		$actualValues = null;
		$settingsServiceMock->expects($this->once())
			->method('validateAdminSettingsForm')->with(
				$this->callback(function (array $values) use (&$actualValues) {
					$actualValues = $values;
					return true;
				})
			);

		$constructArgs = [
			'appConfig' => $appConfigMock,
			'userConfig' => $userConfigMock,
			'oauthService' => $oauthMock,
			'settingsService' => $settingsServiceMock,
			'openprojectAPIService' => $openprojectAPIServiceMock,
			'userManager' => $userManagerMock,
		];
		$constructArgs = $this->getConfigControllerConstructArgs($constructArgs);
		$configController = new ConfigController(...$constructArgs);

		$response = $configController->updateIntegration($settings);
		if (isset($settings['sso_provider_type']) && $settings['sso_provider_type'] === Application::NEXTCLOUD_HUB_OIDC_PROVIDER_TYPE) {
			$this->assertArrayHasKey('oidc_provider', $actualValues);
			$this->assertSame(Application::NEXTCLOUD_HUB_OIDC_PROVIDER_LABEL, $actualValues['oidc_provider']);
		}

		$data = $response->getData();
		$this->assertEquals(Http::STATUS_OK, $response->getStatus());
		$this->assertArrayHasKey('status', $data);

		if ($oldAuthMethod === Application::AUTH_METHOD_OAUTH
			&& isset($settings['authorization_method'])
			&& $settings['authorization_method'] === Application::AUTH_METHOD_OIDC) {
			$this->assertContains([Application::APP_ID, 'openproject_client_id', ''], $setAppValueCalls);
			$this->assertContains([Application::APP_ID, 'openproject_client_secret', ''], $setAppValueCalls);
			$this->assertContains('nc_oauth_client_id', $deletedKeys);

			$expectedDeletedKeys = ['token', 'login', 'user_id', 'user_name', 'refresh_token', 'token_expires_at'];
			foreach ($expectedDeletedKeys as $key) {
				$this->assertContains(
					['testUser', Application::APP_ID, $key],
					$deletedUserValues
				);
			}
		}

		foreach ($responseProps as $prop) {
			$this->assertArrayHasKey($prop, $data);
		}
		if ($authMethod === Application::AUTH_METHOD_OIDC) {
			$this->assertArrayNotHasKey('nextcloud_oauth_client_name', $data);
			$this->assertArrayNotHasKey('nextcloud_client_id', $data);
			$this->assertArrayNotHasKey('nextcloud_client_secret', $data);
			$this->assertArrayNotHasKey('openproject_redirect_uri', $data);
		} else {
			$this->assertArrayHasKey('nextcloud_oauth_client_name', $data);
			$this->assertArrayHasKey('nextcloud_client_id', $data);
			$this->assertArrayHasKey('nextcloud_client_secret', $data);
			$this->assertArrayHasKey('openproject_redirect_uri', $data);
		}
	}

	/**
	 * @param list<array{Operation, string, array<string, mixed>}> $auditEntries filled with the audit log entries written through the service
	 */
	private function getApiServiceMockCollectingAuditEntries(array &$auditEntries): OpenProjectAPIService&MockObject {
		$apiService = $this->createMock(OpenProjectAPIService::class);
		$apiService->method('logToAuditLog')
			->willReturnCallback(function (Operation $operation, string $message, array $parameters = []) use (&$auditEntries): void {
				$auditEntries[] = [$operation, $message, $parameters];
			});
		return $apiService;
	}

	/**
	 * @param array<string, string> $appValues
	 */
	private function getConfigMockWithAppValues(array $appValues): IAppConfig&MockObject {
		$appConfigMock = $this->createMock(IAppConfig::class);
		$appConfigMock->method('getValueString')
			->willReturnCallback(fn (string $app, string $key, string $default = '') => $appValues[$key] ?? $default);
		return $appConfigMock;
	}

	/**
	 * @param array<string, mixed> $constructParams
	 */
	private function getConfigControllerForAuditLog(array &$auditEntries, array $appValues, array $constructParams = []): ConfigController {
		$constructArgs = $this->getConfigControllerConstructArgs(array_merge([
			'appConfig' => $this->getConfigMockWithAppValues($appValues),
			'userManager' => $this->createMock(IUserManager::class),
			'openprojectAPIService' => $this->getApiServiceMockCollectingAuditEntries($auditEntries),
		], $constructParams));
		return new ConfigController(...$constructArgs);
	}

	public function testSetAdminConfigLogsSavedSettings(): void {
		$auditEntries = [];
		$controller = $this->getConfigControllerForAuditLog($auditEntries, [
			'openproject_instance_url' => 'https://old.example.com',
			'authorization_method' => Application::AUTH_METHOD_OAUTH,
			'nc_oauth_client_id' => '12',
		]);

		$result = $controller->setAdminConfig(['openproject_instance_url' => 'https://openproject.example.com']);

		$this->assertSame(Http::STATUS_OK, $result->getStatus());
		$this->assertSame([[
			Operation::IntegrationConfigured,
			"OpenProject integration settings %s have been saved for the OpenProject instance '%s' in application integration_openproject",
			[
				'settings' => 'openproject_instance_url',
				'openprojectUrl' => 'https://openproject.example.com',
				'authorizationMethod' => Application::AUTH_METHOD_OAUTH,
				'usersDisconnected' => false,
			],
		]], $auditEntries);
	}

	public function testSetAdminConfigLogsOpenProjectOauthCredentialsWithoutSecret(): void {
		$auditEntries = [];
		$userManagerMock = $this->createMock(IUserManager::class);
		$userManagerMock->expects($this->once())->method('callForAllUsers');
		$controller = $this->getConfigControllerForAuditLog($auditEntries, [
			'openproject_instance_url' => 'https://openproject.example.com',
			'authorization_method' => Application::AUTH_METHOD_OAUTH,
			'openproject_client_id' => 'old-client-id',
			'openproject_client_secret' => 'old-client-secret',
		], ['userManager' => $userManagerMock]);

		$result = $controller->setAdminConfig([
			'openproject_instance_url' => 'https://openproject.example.com',
			'openproject_client_id' => 'op-client-id',
			'openproject_client_secret' => 'op-client-secret',
		]);

		$this->assertSame(Http::STATUS_OK, $result->getStatus());
		$this->assertSame([[
			Operation::IntegrationConfigured,
			"OpenProject integration settings %s have been saved for the OpenProject instance '%s' in application integration_openproject",
			[
				'settings' => 'openproject_instance_url, openproject_client_id, openproject_client_secret',
				'openprojectUrl' => 'https://openproject.example.com',
				'authorizationMethod' => Application::AUTH_METHOD_OAUTH,
				'usersDisconnected' => true,
			],
		]], $auditEntries);
		$this->assertStringNotContainsString('op-client-secret', json_encode($auditEntries));
	}

	public function testSetAdminConfigLogsProjectFolderDeactivation(): void {
		$auditEntries = [];
		$controller = $this->getConfigControllerForAuditLog($auditEntries, [
			'openproject_instance_url' => 'https://openproject.example.com',
			'authorization_method' => Application::AUTH_METHOD_OAUTH,
		]);

		// only the project folder flag is sent, so no settings are logged as saved
		$result = $controller->setAdminConfig(['setup_app_password' => false]);

		$this->assertSame(Http::STATUS_OK, $result->getStatus());
		$this->assertSame([[
			Operation::ProjectFolderDeactivated,
			'Project folder setup has been deactivated in application integration_openproject',
			[],
		]], $auditEntries);
	}

	public function testSetAdminConfigWithUnknownSettingDoesNotLog(): void {
		$auditEntries = [];
		$controller = $this->getConfigControllerForAuditLog($auditEntries, []);

		$result = $controller->setAdminConfig(['openproject_instance_url' => 'https://openproject.example.com', 'unknown' => 'value']);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $result->getStatus());
		$this->assertSame([], $auditEntries);
	}

	public function testResetIntegrationLogsReset(): void {
		$auditEntries = [];
		$controller = $this->getConfigControllerForAuditLog($auditEntries, [
			'openproject_instance_url' => 'https://openproject.example.com',
			'authorization_method' => Application::AUTH_METHOD_OAUTH,
		]);

		$result = $controller->resetIntegration();

		$this->assertSame(Http::STATUS_OK, $result->getStatus());
		$this->assertSame([[
			Operation::IntegrationReset,
			'OpenProject Integration admin configuration has been reset in application integration_openproject',
			['usersDisconnected' => true],
		]], $auditEntries);
	}

	public function testSetUpIntegrationLogsSettingsAndOauthClient(): void {
		$auditEntries = [];
		$oauthServiceMock = $this->createMock(OauthService::class);
		$oauthServiceMock->method('createNcOauthClient')->willReturn([
			'id' => 34,
			'nextcloud_oauth_client_name' => 'OpenProject client',
			'openproject_redirect_uri' => 'https://openproject.example.com/oauth_clients/client-id/callback',
			'nextcloud_client_id' => 'client-id',
			'nextcloud_client_secret' => 'nc-client-secret',
		]);
		$settingsServiceMock = $this->createMock(SettingsService::class);
		$controller = $this->getConfigControllerForAuditLog($auditEntries, [], [
			'oauthService' => $oauthServiceMock,
			'settingsService' => $settingsServiceMock,
		]);

		$result = $controller->setUpIntegration([
			'openproject_instance_url' => 'https://openproject.example.com',
			'authorization_method' => Application::AUTH_METHOD_OAUTH,
			'openproject_client_id' => 'op-client-id',
			'openproject_client_secret' => 'op-client-secret',
			'default_enable_navigation' => false,
			'default_enable_unified_search' => false,
			'setup_project_folder' => false,
			'setup_app_password' => false,
		]);

		$this->assertSame(Http::STATUS_OK, $result->getStatus());
		$this->assertSame([
			[
				Operation::ProjectFolderDeactivated,
				'Project folder setup has been deactivated in application integration_openproject',
				[],
			],
			[
				Operation::IntegrationConfigured,
				"OpenProject integration settings %s have been saved for the OpenProject instance '%s' in application integration_openproject",
				[
					'settings' => 'openproject_instance_url, authorization_method, openproject_client_id, openproject_client_secret, default_enable_navigation, default_enable_unified_search',
					'openprojectUrl' => 'https://openproject.example.com',
					'authorizationMethod' => Application::AUTH_METHOD_OAUTH,
					'usersDisconnected' => true,
				],
			],
			[
				Operation::OauthClientCreated,
				'Nextcloud OAuth client %s for OpenProject has been created in application integration_openproject',
				['oauthClientId' => 34, 'replaced' => false],
			],
		], $auditEntries);
		$encodedEntries = json_encode($auditEntries);
		$this->assertStringNotContainsString('op-client-secret', $encodedEntries);
		$this->assertStringNotContainsString('nc-client-secret', $encodedEntries);
	}

	public function testUpdateIntegrationLogsSavedSettings(): void {
		$auditEntries = [];
		$oauthServiceMock = $this->createMock(OauthService::class);
		$oauthServiceMock->method('getClientInfo')->willReturn(['id' => 12]);
		$oauthServiceMock->expects($this->never())->method('createNcOauthClient');
		$controller = $this->getConfigControllerForAuditLog($auditEntries, [
			'openproject_instance_url' => 'https://openproject.example.com',
			'authorization_method' => Application::AUTH_METHOD_OAUTH,
			'nc_oauth_client_id' => '12',
		], [
			'oauthService' => $oauthServiceMock,
			'settingsService' => $this->createMock(SettingsService::class),
		]);

		$result = $controller->updateIntegration(['default_enable_navigation' => true]);

		$this->assertSame(Http::STATUS_OK, $result->getStatus());
		$this->assertSame([[
			Operation::IntegrationConfigured,
			"OpenProject integration settings %s have been saved for the OpenProject instance '%s' in application integration_openproject",
			[
				'settings' => 'default_enable_navigation',
				'openprojectUrl' => 'https://openproject.example.com',
				'authorizationMethod' => Application::AUTH_METHOD_OAUTH,
				'usersDisconnected' => false,
			],
		]], $auditEntries);
	}

	public function testUpdateIntegrationWithInvalidSettingsDoesNotLog(): void {
		$auditEntries = [];
		$settingsServiceMock = $this->createMock(SettingsService::class);
		$settingsServiceMock->method('validateAdminSettingsForm')->willThrowException(new \InvalidArgumentException('invalid'));
		$controller = $this->getConfigControllerForAuditLog($auditEntries, [], ['settingsService' => $settingsServiceMock]);

		$result = $controller->updateIntegration(['openproject_instance_url' => 'invalid']);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $result->getStatus());
		$this->assertSame([], $auditEntries);
	}

	public function testAutoOauthCreationLogsOauthClientCreation(): void {
		$auditEntries = [];
		$oauthServiceMock = $this->createMock(OauthService::class);
		$oauthServiceMock->method('createNcOauthClient')->willReturn([
			'id' => 34,
			'nextcloud_oauth_client_name' => 'OpenProject client',
			'openproject_redirect_uri' => 'https://openproject.example.com/oauth_clients/client-id/callback',
			'nextcloud_client_id' => 'client-id',
			'nextcloud_client_secret' => 'client-secret',
		]);
		$controller = $this->getConfigControllerForAuditLog($auditEntries, [
			'openproject_instance_url' => 'https://openproject.example.com',
			'nc_oauth_client_id' => '12',
		], ['oauthService' => $oauthServiceMock]);

		$controller->autoOauthCreation();

		$this->assertSame([[
			Operation::OauthClientCreated,
			'Nextcloud OAuth client %s for OpenProject has replaced the previous one in application integration_openproject',
			['oauthClientId' => 34, 'replaced' => true],
		]], $auditEntries);
		$this->assertStringNotContainsString('client-secret', json_encode($auditEntries));
	}

	public function testSetAdminConfigPassesAppPasswordReplacementToService(): void {
		$auditEntries = [];
		$apiService = $this->getApiServiceMockCollectingAuditEntries($auditEntries);
		$apiService->method('hasAppPassword')->willReturn(true);
		$apiService->expects($this->once())
			->method('generateAppPasswordTokenForUser')
			->with(true)
			->willReturn('app-password');
		$userManagerMock = $this->createMock(IUserManager::class);
		$userManagerMock->method('userExists')->willReturn(true);
		$controller = $this->getConfigControllerForAuditLog($auditEntries, [
			'openproject_instance_url' => 'https://openproject.example.com',
			'authorization_method' => Application::AUTH_METHOD_OAUTH,
		], ['openprojectAPIService' => $apiService, 'userManager' => $userManagerMock]);

		$result = $controller->setAdminConfig(['setup_app_password' => true]);

		$this->assertSame(Http::STATUS_OK, $result->getStatus());
	}

	public function testSetConfigWithTokenLogsConnectedAccountWithoutToken(): void {
		$auditEntries = [];
		$apiService = $this->getApiServiceMockCollectingAuditEntries($auditEntries);
		$apiService->method('initUserInfo')->with('testUser', 'personal-token')->willReturn(['user_name' => 'Some User']);
		$userConfigMock = $this->createMock(IUserConfig::class);
		$userConfigMock->method('getValueString')
			->willReturnCallback(
				fn (string $userId, string $app, string $key, string $default = ''): string => $key === 'user_id' ? '7' : $default
			);
		$controller = $this->getConfigControllerForAuditLog($auditEntries, [], [
			'userConfig' => $userConfigMock,
			'openprojectAPIService' => $apiService,
		]);

		$result = $controller->setConfig(['token' => 'personal-token']);

		$this->assertSame(Http::STATUS_OK, $result->getStatus());
		$this->assertSame([[
			Operation::AccountConnected,
			'User %s has connected the OpenProject account %s in application integration_openproject',
			['userId' => 'testUser', 'openprojectUserId' => '7'],
		]], $auditEntries);
		$this->assertStringNotContainsString('personal-token', json_encode($auditEntries));
	}

	public function testSetConfigWithInvalidTokenDoesNotLog(): void {
		$auditEntries = [];
		$apiService = $this->getApiServiceMockCollectingAuditEntries($auditEntries);
		$apiService->method('initUserInfo')->willReturn(['error' => 'Unauthorized']);
		$controller = $this->getConfigControllerForAuditLog($auditEntries, [], ['openprojectAPIService' => $apiService]);

		$result = $controller->setConfig(['token' => 'invalid-token']);

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $result->getStatus());
		$this->assertSame([], $auditEntries);
	}

	public function testSetConfigWithEmptyTokenLogsDisconnectedAccount(): void {
		$auditEntries = [];
		$controller = $this->getConfigControllerForAuditLog($auditEntries, []);

		$result = $controller->setConfig(['token' => '']);

		$this->assertSame(Http::STATUS_OK, $result->getStatus());
		$this->assertSame([[
			Operation::AccountDisconnected,
			'User %s has disconnected the OpenProject account in application integration_openproject',
			['userId' => 'testUser'],
		]], $auditEntries);
	}

	public function testSetConfigWithoutTokenDoesNotLog(): void {
		$auditEntries = [];
		$controller = $this->getConfigControllerForAuditLog($auditEntries, []);

		$controller->setConfig(['search_enabled' => '1']);

		$this->assertSame([], $auditEntries);
	}
}
