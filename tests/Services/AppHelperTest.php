<?php

declare(strict_types=1);

namespace Shopware\Deployment\Tests\Services;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Deployment\Config\ProjectConfiguration;
use Shopware\Deployment\Config\ProjectExtensionManagement;
use Shopware\Deployment\Helper\ProcessHelper;
use Shopware\Deployment\Services\AppHelper;
use Shopware\Deployment\Services\AppLoader;
use Shopware\Deployment\Services\ShopwareState;
use Symfony\Component\Console\Output\BufferedOutput;

#[CoversClass(AppHelper::class)]
class AppHelperTest extends TestCase
{
    public function testInstallManagementDisabled(): void
    {
        $config = new ProjectConfiguration();
        $config->extensionManagement->enabled = false;

        $processHelper = $this->createMock(ProcessHelper::class);
        $processHelper
            ->expects($this->never())
            ->method('console');

        $appHelper = new AppHelper(
            $this->createAppLoader(),
            $processHelper,
            $this->createMock(Connection::class),
            $config,
            $this->createShopwareState(),
        );

        $appHelper->installApps();
    }

    public function testInstallsWhenNotInstalled(): void
    {
        $config = new ProjectConfiguration();

        $processHelper = $this->createMock(ProcessHelper::class);
        $processHelper
            ->expects($this->once())
            ->method('console')
            ->with(['app:install', 'TestApp', '--activate', '--force']);

        $appHelper = new AppHelper(
            $this->createAppLoader(),
            $processHelper,
            $this->createMock(Connection::class),
            $config,
            $this->createShopwareState(),
        );

        $appHelper->installApps();
    }

    public function testInstallsNotActive(): void
    {
        $config = new ProjectConfiguration();

        $processHelper = $this->createMock(ProcessHelper::class);
        $processHelper
            ->expects($this->once())
            ->method('console')
            ->with(['app:activate', 'TestApp']);

        $connection = $this->createMock(Connection::class);
        $connection
            ->method('fetchAllAssociativeIndexed')
            ->willReturn([
                'TestApp' => ['name' => 'TestApp', 'version' => '1.0.0', 'active' => false],
            ]);

        $appHelper = new AppHelper(
            $this->createAppLoader(),
            $processHelper,
            $connection,
            $config,
            $this->createShopwareState(),
        );

        $appHelper->installApps();
    }

    public function testUpdateManagementDisabled(): void
    {
        $config = new ProjectConfiguration();
        $config->extensionManagement->enabled = false;

        $processHelper = $this->createMock(ProcessHelper::class);
        $processHelper
            ->expects($this->never())
            ->method('console');

        $appHelper = new AppHelper(
            $this->createAppLoader(),
            $processHelper,
            $this->createMock(Connection::class),
            $config,
            $this->createShopwareState(),
        );

        $appHelper->updateApps();
    }

    public function testUpdateNotInstalledSkipped(): void
    {
        $config = new ProjectConfiguration();

        $processHelper = $this->createMock(ProcessHelper::class);
        $processHelper
            ->expects($this->never())
            ->method('console');

        $appHelper = new AppHelper(
            $this->createAppLoader(),
            $processHelper,
            $this->createMock(Connection::class),
            $config,
            $this->createShopwareState(),
        );

        $appHelper->updateApps();
    }

    public function testUpdateNoUpdateSkipped(): void
    {
        $config = new ProjectConfiguration();

        $processHelper = $this->createMock(ProcessHelper::class);
        $processHelper
            ->expects($this->never())
            ->method('console');

        $connection = $this->createMock(Connection::class);
        $connection
            ->method('fetchAllAssociativeIndexed')
            ->willReturn([
                'TestApp' => ['name' => 'TestApp', 'version' => '1.0.0', 'active' => false],
            ]);

        $appHelper = new AppHelper(
            $this->createAppLoader(),
            $processHelper,
            $connection,
            $config,
            $this->createShopwareState(),
        );

        $appHelper->updateApps();
    }

    public function testForceUpdateHappensWhileSameVersion(): void
    {
        $config = new ProjectConfiguration();
        $config->extensionManagement->forceUpdates = ['TestApp'];

        $processHelper = $this->createMock(ProcessHelper::class);
        $processHelper
            ->expects($this->once())
            ->method('console')
            ->with(['app:refresh', '--force']);

        $version = '0.0.1';
        $connection = $this->createMock(Connection::class);
        $connection
            ->method('fetchAllAssociativeIndexed')
            ->willReturn([
                'TestApp' => ['name' => 'TestApp', 'version' => $version, 'active' => false],
            ]);

        $appHelper = new AppHelper(
            $this->createAppLoader($version),
            $processHelper,
            $connection,
            $config,
            $this->createShopwareState(),
        );

        $appHelper->updateApps();
    }

    public function testNoUpdateNotForcedWithSameVersion(): void
    {
        $config = new ProjectConfiguration();

        $processHelper = $this->createMock(ProcessHelper::class);
        $processHelper
            ->expects($this->never())
            ->method('console');

        $version = '0.0.1';
        $connection = $this->createMock(Connection::class);
        $connection
            ->method('fetchAllAssociativeIndexed')
            ->willReturn([
                'TestApp' => ['name' => 'TestApp', 'version' => $version, 'active' => false],
            ]);

        $appHelper = new AppHelper(
            $this->createAppLoader($version),
            $processHelper,
            $connection,
            $config,
            $this->createShopwareState(),
        );

        $appHelper->updateApps();
    }

    public function testUpdate(): void
    {
        $config = new ProjectConfiguration();

        $processHelper = $this->createMock(ProcessHelper::class);
        $processHelper
            ->expects($this->once())
            ->method('console')
            ->with(['app:refresh', '--force']);

        $connection = $this->createMock(Connection::class);
        $connection
            ->method('fetchAllAssociativeIndexed')
            ->willReturn([
                'TestApp' => ['name' => 'TestApp', 'version' => '0.0.1', 'active' => false],
            ]);

        $appHelper = new AppHelper(
            $this->createAppLoader(),
            $processHelper,
            $connection,
            $config,
            $this->createShopwareState(),
        );

        $appHelper->updateApps();
    }

    public function testDeactivate(): void
    {
        $config = new ProjectConfiguration();
        $config->extensionManagement->overrides['TestApp'] = ['state' => ProjectExtensionManagement::LIFECYCLE_STATE_INACTIVE];

        $processHelper = $this->createMock(ProcessHelper::class);
        $processHelper
            ->expects($this->once())
            ->method('console')
            ->with(['app:deactivate', 'TestApp']);

        $connection = $this->createMock(Connection::class);
        $connection
            ->method('fetchAllAssociative')
            ->willReturn([
                ['name' => 'TestApp', 'version' => '0.0.1', 'active' => true],
            ]);

        $appHelper = new AppHelper(
            $this->createAppLoader(),
            $processHelper,
            $connection,
            $config,
            $this->createShopwareState(),
        );

        $appHelper->deactivateApps();
    }

    public function testDeactivateDoesNothingWhenDeactivated(): void
    {
        $config = new ProjectConfiguration();
        $config->extensionManagement->overrides['TestApp'] = ['state' => ProjectExtensionManagement::LIFECYCLE_STATE_INACTIVE];

        $processHelper = $this->createMock(ProcessHelper::class);
        $processHelper
            ->expects($this->never())
            ->method('console');

        $connection = $this->createMock(Connection::class);
        $connection
            ->method('fetchAllAssociative')
            ->willReturn([
                ['name' => 'TestApp', 'version' => '0.0.1', 'active' => false],
            ]);

        $appHelper = new AppHelper(
            $this->createAppLoader(),
            $processHelper,
            $connection,
            $config,
            $this->createShopwareState(),
        );

        $appHelper->deactivateApps();
    }

    public function testDeactivateDoesNothingWhenAppIsFine(): void
    {
        $config = new ProjectConfiguration();

        $processHelper = $this->createMock(ProcessHelper::class);
        $processHelper
            ->expects($this->never())
            ->method('console');

        $connection = $this->createMock(Connection::class);
        $connection
            ->method('fetchAllAssociative')
            ->willReturn([
                ['name' => 'TestApp', 'version' => '0.0.1', 'active' => true],
            ]);

        $appHelper = new AppHelper(
            $this->createAppLoader(),
            $processHelper,
            $connection,
            $config,
            $this->createShopwareState(),
        );

        $appHelper->deactivateApps();
    }

    public function testUninstall(): void
    {
        $config = new ProjectConfiguration();
        $config->extensionManagement->overrides['TestApp'] = ['state' => 'remove'];

        $processHelper = $this->createMock(ProcessHelper::class);
        $processHelper
            ->expects($this->once())
            ->method('console')
            ->with(['app:uninstall', 'TestApp']);

        $connection = $this->createMock(Connection::class);
        $connection
            ->method('fetchAllAssociative')
            ->willReturn([
                ['name' => 'TestApp', 'version' => '0.0.1', 'active' => true],
            ]);

        $appHelper = new AppHelper(
            $this->createAppLoader(),
            $processHelper,
            $connection,
            $config,
            $this->createShopwareState(),
        );

        $appHelper->removeApps();
    }

    public function testUninstallWhenNotMatching(): void
    {
        $config = new ProjectConfiguration();

        $processHelper = $this->createMock(ProcessHelper::class);
        $processHelper
            ->expects($this->never())
            ->method('console');

        $connection = $this->createMock(Connection::class);
        $connection
            ->method('fetchAllAssociative')
            ->willReturn([
                ['name' => 'TestApp', 'version' => '0.0.1', 'active' => true],
            ]);

        $appHelper = new AppHelper(
            $this->createAppLoader(),
            $processHelper,
            $connection,
            $config,
            $this->createShopwareState(),
        );

        $appHelper->removeApps();
    }

    public function testDeactivateMissingAppsDisabledByDefault(): void
    {
        static::assertFalse((new ProjectConfiguration())->extensionManagement->deactivateMissingApps);
    }

    public function testDeactivateMissingAppsIsNoOpWhenFlagIsOff(): void
    {
        $config = new ProjectConfiguration();
        $config->extensionManagement->deactivateMissingApps = false;

        $appLoader = $this->createMock(AppLoader::class);
        $appLoader->expects($this->never())->method('all');

        $processHelper = $this->createMock(ProcessHelper::class);
        $processHelper->expects($this->never())->method('console');

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchAllAssociative');
        $connection->expects($this->never())->method('fetchOne');
        $connection->expects($this->never())->method('executeStatement');
        $connection->expects($this->never())->method('transactional');

        $state = $this->createMock(ShopwareState::class);
        $state->expects($this->never())->method('isStorefrontInstalled');

        $output = new BufferedOutput();
        $appHelper = new AppHelper($appLoader, $processHelper, $connection, $config, $state);
        $appHelper->deactivateMissingApps($output);

        static::assertSame('', $output->fetch());
    }

    public function testDeactivateMissingAppsDeactivatesInDatabaseWithoutConsole(): void
    {
        $config = new ProjectConfiguration();
        $config->extensionManagement->deactivateMissingApps = true;

        $processHelper = $this->createMock(ProcessHelper::class);
        $processHelper->expects($this->never())->method('console');

        $connection = $this->createTransactionalConnection();
        $connection
            ->method('fetchAllAssociative')
            ->willReturn([
                ['id' => 'test-app-id', 'name' => 'TestApp', 'active' => '1'],
                ['id' => 'private-app-id', 'name' => 'PrivateApp', 'active' => '1'],
                ['id' => 'inactive-app-id', 'name' => 'InactivePrivateApp', 'active' => '0'],
            ]);
        $connection->method('fetchOne')->willReturn(false);

        $statements = [];
        $connection
            ->method('executeStatement')
            ->willReturnCallback(static function (string $sql, array $params) use (&$statements): int {
                $statements[] = [$sql, $params];

                return 1;
            });

        $output = new BufferedOutput();
        $appHelper = new AppHelper($this->createAppLoader(), $processHelper, $connection, $config, $this->createShopwareState());
        $appHelper->deactivateMissingApps($output);

        static::assertSame([
            ['UPDATE app SET active = 0 WHERE id = :id', ['id' => 'private-app-id']],
        ], $statements);
        static::assertStringContainsString('App "PrivateApp" is active but could not be found in the project, deactivating it', $output->fetch());
    }

    public function testDeactivateMissingAppsSkipsThemeHandlingWithoutStorefront(): void
    {
        $config = new ProjectConfiguration();
        $config->extensionManagement->deactivateMissingApps = true;

        $connection = $this->createTransactionalConnection();
        $connection->method('fetchAllAssociative')->willReturn([['id' => 'private-app-id', 'name' => 'PrivateApp', 'active' => 1]]);
        $connection->expects($this->never())->method('fetchOne');
        $connection->expects($this->once())->method('executeStatement')->with('UPDATE app SET active = 0 WHERE id = :id', ['id' => 'private-app-id']);

        $appHelper = new AppHelper($this->createAppLoader(), $this->createMock(ProcessHelper::class), $connection, $config, $this->createShopwareState(false));
        $appHelper->deactivateMissingApps(new BufferedOutput());
    }

    public function testDeactivateMissingThemeAppReassignsSalesChannelsToDefaultTheme(): void
    {
        $config = new ProjectConfiguration();
        $config->extensionManagement->deactivateMissingApps = true;

        $connection = $this->createTransactionalConnection();
        $connection->method('fetchAllAssociative')->willReturn([['id' => 'theme-app-id', 'name' => 'ThemeApp', 'active' => 1]]);
        $connection
            ->method('fetchOne')
            ->willReturnCallback(static fn (string $sql, array $params): string|false => match ($params['name']) {
                'ThemeApp' => 'app-theme-id',
                'Storefront' => 'storefront-theme-id',
                default => false,
            });
        $connection
            ->method('fetchFirstColumn')
            ->willReturnCallback(static fn (string $sql, array $params): array => $params['id'] === 'app-theme-id' ? ['child-theme-id'] : []);

        $statements = [];
        $connection
            ->method('executeStatement')
            ->willReturnCallback(static function (string $sql, array $params) use (&$statements): int {
                $statements[] = [$sql, $params];

                return 1;
            });

        $output = new BufferedOutput();
        $appHelper = new AppHelper($this->createAppLoader(), $this->createMock(ProcessHelper::class), $connection, $config, $this->createShopwareState());
        $appHelper->deactivateMissingApps($output);

        static::assertSame([
            ['UPDATE app SET active = 0 WHERE id = :id', ['id' => 'theme-app-id']],
            ['UPDATE theme_sales_channel SET theme_id = :defaultThemeId WHERE theme_id = :themeId', ['defaultThemeId' => 'storefront-theme-id', 'themeId' => 'app-theme-id']],
            ['UPDATE theme_sales_channel SET theme_id = :defaultThemeId WHERE theme_id = :themeId', ['defaultThemeId' => 'storefront-theme-id', 'themeId' => 'child-theme-id']],
            ['UPDATE theme SET active = 0 WHERE id = :id', ['id' => 'app-theme-id']],
            ['UPDATE theme SET active = 0 WHERE id = :id', ['id' => 'child-theme-id']],
        ], $statements);
        static::assertStringContainsString('Reassigned 2 sales channel(s) from theme "ThemeApp" to the default theme "Storefront"', $output->fetch());
    }

    public function testDeactivateMissingThemeAppReassignsAndDeactivatesNestedChildThemes(): void
    {
        $config = new ProjectConfiguration();
        $config->extensionManagement->deactivateMissingApps = true;

        $connection = $this->createTransactionalConnection();
        $connection->method('fetchAllAssociative')->willReturn([['id' => 'theme-app-id', 'name' => 'ThemeApp', 'active' => 1]]);
        $connection
            ->method('fetchOne')
            ->willReturnCallback(static fn (string $sql, array $params): string|false => match ($params['name']) {
                'ThemeApp' => 'app-theme-id',
                'Storefront' => 'storefront-theme-id',
                default => false,
            });

        // app-theme -> child-a -> grandchild -> great-grandchild, app-theme -> child-b
        // The great-grandchild also points back to child-a to make sure broken (cyclic) data terminates.
        $children = [
            'app-theme-id' => ['child-a-theme-id', 'child-b-theme-id'],
            'child-a-theme-id' => ['grandchild-theme-id'],
            'grandchild-theme-id' => ['great-grandchild-theme-id'],
            'great-grandchild-theme-id' => ['child-a-theme-id'],
        ];
        $connection
            ->method('fetchFirstColumn')
            ->willReturnCallback(static function (string $sql, array $params) use ($children): array {
                static::assertSame('SELECT id FROM theme WHERE parent_theme_id = :id', $sql);

                return $children[$params['id']] ?? [];
            });

        $reassignedThemes = [];
        $deactivatedThemes = [];
        $connection
            ->method('executeStatement')
            ->willReturnCallback(static function (string $sql, array $params) use (&$reassignedThemes, &$deactivatedThemes): int {
                if (str_starts_with($sql, 'UPDATE theme_sales_channel')) {
                    static::assertSame('storefront-theme-id', $params['defaultThemeId']);
                    $reassignedThemes[] = $params['themeId'];

                    // one sales channel per theme
                    return 1;
                }

                if (str_starts_with($sql, 'UPDATE theme SET active = 0')) {
                    $deactivatedThemes[] = $params['id'];
                }

                return 1;
            });

        $output = new BufferedOutput();
        $appHelper = new AppHelper($this->createAppLoader(), $this->createMock(ProcessHelper::class), $connection, $config, $this->createShopwareState());
        $appHelper->deactivateMissingApps($output);

        $expected = ['app-theme-id', 'child-a-theme-id', 'child-b-theme-id', 'grandchild-theme-id', 'great-grandchild-theme-id'];
        static::assertSame($expected, $reassignedThemes);
        static::assertSame($expected, $deactivatedThemes);
        static::assertStringContainsString('Reassigned 5 sales channel(s) from theme "ThemeApp" to the default theme "Storefront"', $output->fetch());
    }

    public function testDeactivateMissingThemeAppFailsWithoutDefaultTheme(): void
    {
        $config = new ProjectConfiguration();
        $config->extensionManagement->deactivateMissingApps = true;

        $connection = $this->createTransactionalConnection();
        $connection->method('fetchAllAssociative')->willReturn([['id' => 'theme-app-id', 'name' => 'ThemeApp', 'active' => 1]]);
        $connection
            ->method('fetchOne')
            ->willReturnCallback(static fn (string $sql, array $params): string|false => $params['name'] === 'ThemeApp' ? 'app-theme-id' : false);

        $appHelper = new AppHelper($this->createAppLoader(), $this->createMock(ProcessHelper::class), $connection, $config, $this->createShopwareState());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot deactivate theme app "ThemeApp": default theme "Storefront" not found');

        $appHelper->deactivateMissingApps(new BufferedOutput());
    }

    public function testDeactivateMissingAppsRespectsIgnoredApps(): void
    {
        $config = new ProjectConfiguration();
        $config->extensionManagement->deactivateMissingApps = true;
        $config->extensionManagement->overrides['PrivateApp'] = ['state' => ProjectExtensionManagement::LIFECYCLE_STATE_IGNORE];

        $connection = $this->createTransactionalConnection();
        $connection->method('fetchAllAssociative')->willReturn([['id' => 'private-app-id', 'name' => 'PrivateApp', 'active' => 1]]);
        $connection->expects($this->never())->method('executeStatement');

        $appHelper = new AppHelper($this->createAppLoader(), $this->createMock(ProcessHelper::class), $connection, $config, $this->createShopwareState());
        $appHelper->deactivateMissingApps(new BufferedOutput());
    }

    public function testDeactivateMissingAppsManagementDisabled(): void
    {
        $config = new ProjectConfiguration();
        $config->extensionManagement->enabled = false;
        $config->extensionManagement->deactivateMissingApps = true;

        $connection = $this->createTransactionalConnection();
        $connection->method('fetchAllAssociative')->willReturn([['id' => 'private-app-id', 'name' => 'PrivateApp', 'active' => 1]]);
        $connection->expects($this->never())->method('executeStatement');

        $appHelper = new AppHelper($this->createAppLoader(), $this->createMock(ProcessHelper::class), $connection, $config, $this->createShopwareState());
        $appHelper->deactivateMissingApps(new BufferedOutput());
    }

    private function createTransactionalConnection(): Connection&MockObject
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->method('transactional')
            ->willReturnCallback(static fn (\Closure $func): mixed => $func($connection));

        return $connection;
    }

    private function createShopwareState(bool $storefrontInstalled = true): ShopwareState&MockObject
    {
        $state = $this->createMock(ShopwareState::class);
        $state->method('isStorefrontInstalled')->willReturn($storefrontInstalled);

        return $state;
    }

    public function createAppLoader(?string $version = '1.0.0'): AppLoader&MockObject
    {
        $appLoader = $this->createMock(AppLoader::class);

        $appLoader
            ->method('all')
            ->willReturn([
                ['name' => 'TestApp', 'version' => $version],
            ]);

        return $appLoader;
    }
}
