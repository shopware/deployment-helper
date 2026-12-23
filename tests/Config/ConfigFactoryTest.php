<?php

declare(strict_types=1);

namespace Shopware\Deployment\Tests\Config;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Deployment\Application;
use Shopware\Deployment\Config\ConfigFactory;
use Shopware\Deployment\Config\ProjectExtensionManagement;
use Shopware\Deployment\Struct\OneTimeTaskWhen;
use Zalas\PHPUnit\Globals\Attribute\Env;

#[CoversClass(ConfigFactory::class)]
class ConfigFactoryTest extends TestCase
{
    private function createMockApplication(?string $projectConfig = null): Application
    {
        $application = $this->createMock(Application::class);
        $application->projectConfigFile = $projectConfig;

        return $application;
    }

    public function testCreateConfigWithoutFile(): void
    {
        $config = ConfigFactory::create(__DIR__, $this->createMockApplication());
        static::assertFalse($config->maintenance->enabled);
        static::assertTrue($config->extensionManagement->enabled);
        static::assertSame([], $config->extensionManagement->overrides);
        static::assertSame([], $config->oneTimeTasks);
        static::assertSame([], $config->hooks->pre);
        static::assertFalse($config->openSearch->indexOnInstall);
        static::assertFalse($config->skipAssetsInstall);
    }

    public static function files(): \Generator
    {
        yield [__DIR__ . '/_fixtures/configyml'];
        yield [__DIR__ . '/_fixtures/yml'];
        yield [__DIR__ . '/_fixtures/yaml'];
        yield [__DIR__ . '/_fixtures/multi-config-prio-recommended'];
        yield [__DIR__ . '/_fixtures/multi-config-prio-first-fallback'];
    }

    #[DataProvider('files')]
    public function testExistingConfigTest(string $configDir): void
    {
        $config = ConfigFactory::create($configDir, $this->createMockApplication());
        static::assertTrue($config->extensionManagement->enabled);
        static::assertSame('ignore', $config->extensionManagement->overrides['Name']['state']);
        static::assertArrayHasKey('foo', $config->oneTimeTasks);
        static::assertInstanceOf(\Shopware\Deployment\Struct\OneTimeTask::class, $config->oneTimeTasks['foo']);
        static::assertSame('foo', $config->oneTimeTasks['foo']->id);
        static::assertSame('test', $config->oneTimeTasks['foo']->script);
        static::assertSame(OneTimeTaskWhen::AFTER, $config->oneTimeTasks['foo']->when);
        static::assertNotEmpty($config->hooks->pre);
        static::assertNotEmpty($config->hooks->post);
        static::assertNotEmpty($config->hooks->preInstall);
        static::assertNotEmpty($config->hooks->postInstall);
        static::assertNotEmpty($config->hooks->postExtensionOnProjectInstall);
        static::assertNotEmpty($config->hooks->preUpdate);
        static::assertNotEmpty($config->hooks->postUpdate);
        static::assertStringContainsString('Before deployment general', $config->hooks->pre[0]->script);
    }

    public function testExistingConfigWithMultiStepHooks(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/multi-step-hooks', $this->createMockApplication());

        static::assertCount(2, $config->hooks->post);

        static::assertSame('Warm up the cache', $config->hooks->post[0]->title);
        static::assertStringContainsString('cache:warmup', $config->hooks->post[0]->script);

        static::assertSame('Notify the team', $config->hooks->post[1]->title);
        static::assertStringContainsString('notify.sh', $config->hooks->post[1]->script);

        // A plain string hook is still supported and becomes a single untitled step
        static::assertCount(1, $config->hooks->pre);
        static::assertSame('', $config->hooks->pre[0]->title);
        static::assertStringContainsString('Before deployment', $config->hooks->pre[0]->script);

        // A plain list of script strings is the shorthand for untitled steps
        static::assertCount(2, $config->hooks->preUpdate);
        static::assertSame('echo "first"', $config->hooks->preUpdate[0]->script);
        static::assertSame('', $config->hooks->preUpdate[0]->title);
        static::assertSame('echo "second"', $config->hooks->preUpdate[1]->script);
    }

    public function testExistingConfigWithMaintenance(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/maintenance-mode', $this->createMockApplication());
        static::assertTrue($config->maintenance->enabled);
    }

    public function testCreateConfigWithoutThemeCompileDefaults(): void
    {
        $config = ConfigFactory::create(__DIR__, $this->createMockApplication());
        static::assertFalse($config->themeCompile->parallel);
        static::assertFalse($config->themeCompile->forceThemeCompileSync);
        static::assertNull($config->themeCompile->workers);
    }

    public function testExistingConfigWithSkipAssetsInstall(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/skip-assets-install', $this->createMockApplication());
        static::assertTrue($config->skipAssetsInstall);
    }

    #[Env('SHOPWARE_DEPLOYMENT_SKIP_ASSETS_INSTALL', '1')]
    public function testSkipAssetsInstallEnvVar(): void
    {
        $config = ConfigFactory::create(__DIR__, $this->createMockApplication());
        static::assertTrue($config->skipAssetsInstall);
    }

    public function testExistingConfigWithThemeCompile(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/theme-compile', $this->createMockApplication());
        static::assertTrue($config->themeCompile->parallel);
        static::assertTrue($config->themeCompile->forceThemeCompileSync);
        static::assertSame(6, $config->themeCompile->workers);
    }

    public function testExistingConfigWithOpenSearchIndexOnInstall(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/opensearch-indexing', $this->createMockApplication());
        static::assertTrue($config->openSearch->indexOnInstall);
    }

    public function testOpenSearchIgnoresNonBooleanIndexOnInstallValue(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/opensearch-indexing-invalid', $this->createMockApplication());
        static::assertFalse($config->openSearch->indexOnInstall);
    }

    public function testThemeCompileWorkersBelowOneAreIgnored(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/theme-compile-invalid-workers', $this->createMockApplication());
        static::assertTrue($config->themeCompile->parallel);
        static::assertNull($config->themeCompile->workers);
    }

    #[Env('SHOPWARE_DEPLOYMENT_THEME_COMPILE_WORKERS', '7')]
    public function testThemeCompileWorkersOverriddenByEnv(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/theme-compile', $this->createMockApplication());
        static::assertTrue($config->themeCompile->parallel);
        static::assertSame(7, $config->themeCompile->workers);
    }

    #[Env('SHOPWARE_DEPLOYMENT_THEME_COMPILE_WORKERS', '0')]
    public function testThemeCompileWorkersEnvBelowOneIsIgnored(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/theme-compile', $this->createMockApplication());
        static::assertSame(6, $config->themeCompile->workers);
    }

    #[Env('SHOPWARE_STORE_LICENSE_DOMAIN', 'test')]
    public function testLicenseDomainPopulatedByEnv(): void
    {
        $config = ConfigFactory::create(__DIR__, $this->createMockApplication());
        static::assertSame('test', $config->store->licenseDomain);
    }

    public function testExistingConfigWithStoreConfig(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/license-domain', $this->createMockApplication());
        static::assertSame('example.com', $config->store->licenseDomain);
    }

    public function testExistingConfigWithAlwaysClearCache(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/always-clear-cache', $this->createMockApplication());
        static::assertTrue($config->alwaysClearCache);
    }

    public function testExistingConfigWithStaging(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/staging', $this->createMockApplication());
        static::assertTrue($config->staging->enabled);
    }

    #[Env('SHOPWARE_DEPLOYMENT_STAGING', '1')]
    public function testStagingEnvVar(): void
    {
        $config = ConfigFactory::create(__DIR__, $this->createMockApplication());
        static::assertTrue($config->staging->enabled);
    }

    public function testExistingConfigWithExtensionOverride(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/extension-override', $this->createMockApplication());
        static::assertNotEmpty($config->extensionManagement->overrides);

        // Test FroshTest (without keepUserData)
        static::assertArrayHasKey('FroshTest', $config->extensionManagement->overrides);
        static::assertSame(ProjectExtensionManagement::LIFECYCLE_STATE_REMOVE, $config->extensionManagement->overrides['FroshTest']['state']);
        static::assertArrayHasKey('keepUserData', $config->extensionManagement->overrides['FroshTest']);

        // Test FroshTest2 (with keepUserData)
        static::assertArrayHasKey('FroshTest2', $config->extensionManagement->overrides);
        static::assertSame(ProjectExtensionManagement::LIFECYCLE_STATE_REMOVE, $config->extensionManagement->overrides['FroshTest2']['state']);
        static::assertArrayHasKey('keepUserData', $config->extensionManagement->overrides['FroshTest2']);
        static::assertTrue($config->extensionManagement->overrides['FroshTest2']['keepUserData']);
    }

    public function testExistingConfigWithExtensionForceUpdate(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/force-update', $this->createMockApplication());
        static::assertNotEmpty($config->extensionManagement->forceUpdates);

        // Test FroshTest
        static::assertContains('FroshTest', $config->extensionManagement->forceUpdates);
    }

    public function testExistingConfigWithUpdateOnReferenceChange(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/update-on-reference-change', $this->createMockApplication());

        static::assertTrue($config->extensionManagement->updateOnReferenceChange);
    }

    public function testUpdateOnReferenceChangeDisabledByDefault(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/yml', $this->createMockApplication());

        static::assertTrue($config->extensionManagement->enabled);
        static::assertFalse($config->extensionManagement->updateOnReferenceChange);
    }

    public function testLocalOverrideDisablesUpdateOnReferenceChange(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/update-on-reference-change-local-disabled', $this->createMockApplication());

        static::assertFalse($config->extensionManagement->updateOnReferenceChange);
    }

    public function testExistingConfigWithExtensionForceUpdatesLegacy(): void
    {
        $deprecated = false;
        set_error_handler(static function (int $errno, string $errstr) use (&$deprecated): bool {
            if ($errno === \E_USER_DEPRECATED && $errstr === 'The config key "forceUpdates" is deprecated, use "force-update" instead.') {
                $deprecated = true;
            }

            return false;
        });

        $config = ConfigFactory::create(__DIR__ . '/_fixtures/force-updates', $this->createMockApplication());
        static::assertNotEmpty($config->extensionManagement->forceUpdates);

        // Test FroshTest
        static::assertContains('FroshTest', $config->extensionManagement->forceUpdates);
        static::assertTrue($deprecated, 'Deprecation was not triggered');
        restore_error_handler();
    }

    public function testCreateWithProjectConfigOption(): void
    {
        // Test with absolute path
        $customConfigPath = __DIR__ . '/_fixtures/yml/.shopware-project.yml';
        $config = ConfigFactory::create(__DIR__, $this->createMockApplication($customConfigPath));

        static::assertTrue($config->extensionManagement->enabled);
        static::assertArrayHasKey('foo', $config->oneTimeTasks);
        static::assertInstanceOf(\Shopware\Deployment\Struct\OneTimeTask::class, $config->oneTimeTasks['foo']);
        static::assertSame('test', $config->oneTimeTasks['foo']->script);
    }

    public function testCreateWithProjectConfigOptionRelativePath(): void
    {
        // Test with relative path - should be resolved relative to project dir
        $config = ConfigFactory::create(__DIR__ . '/_fixtures', $this->createMockApplication('yml/.shopware-project.yml'));

        static::assertTrue($config->extensionManagement->enabled);
        static::assertArrayHasKey('foo', $config->oneTimeTasks);
        static::assertInstanceOf(\Shopware\Deployment\Struct\OneTimeTask::class, $config->oneTimeTasks['foo']);
        static::assertSame('test', $config->oneTimeTasks['foo']->script);
    }

    #[Env('SHOPWARE_PROJECT_CONFIG_FILE', '_fixtures/yml/.shopware-project.yml')]
    public function testEnvironmentVariableOverridesProjectConfigOption(): void
    {
        // Environment variable should take precedence over CLI option
        $config = ConfigFactory::create(__DIR__, $this->createMockApplication('some-other-config.yml'));

        // Should load the config from environment variable, not the CLI option
        static::assertArrayHasKey('foo', $config->oneTimeTasks);
        static::assertInstanceOf(\Shopware\Deployment\Struct\OneTimeTask::class, $config->oneTimeTasks['foo']);
        static::assertSame('test', $config->oneTimeTasks['foo']->script);
    }

    public function testCreateWithNonExistentProjectConfig(): void
    {
        // Test with a config file that doesn't exist - should return default config
        $config = ConfigFactory::create(__DIR__, $this->createMockApplication('non-existent-config.yml'));

        static::assertFalse($config->maintenance->enabled);
        static::assertTrue($config->extensionManagement->enabled);
        static::assertSame([], $config->extensionManagement->overrides);
        static::assertSame([], $config->oneTimeTasks);
    }

    public function testOneTimeTasksWithWhenField(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/maintenance-mode', $this->createMockApplication());

        static::assertArrayHasKey('foo', $config->oneTimeTasks);
        static::assertSame(OneTimeTaskWhen::AFTER, $config->oneTimeTasks['foo']->when);

        static::assertArrayHasKey('early-task', $config->oneTimeTasks);
        static::assertSame(OneTimeTaskWhen::BEFORE, $config->oneTimeTasks['early-task']->when);

        static::assertArrayHasKey('late-task', $config->oneTimeTasks);
        static::assertSame(OneTimeTaskWhen::AFTER, $config->oneTimeTasks['late-task']->when);
    }

    public function testLocalOverrideMergesConfig(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/local-override', $this->createMockApplication());

        // Local override replaces scalar
        static::assertSame('local.example.com', $config->store->licenseDomain);

        // Local override replaces the pre hook
        static::assertStringContainsString('Local pre hook', $config->hooks->pre[0]->script);

        // Original post hook is preserved (deep merge)
        static::assertStringContainsString('After deployment general', $config->hooks->post[0]->script);

        // One-time tasks are appended (list append)
        static::assertArrayHasKey('foo', $config->oneTimeTasks);
        static::assertArrayHasKey('bar', $config->oneTimeTasks);
        static::assertSame('local-task', $config->oneTimeTasks['bar']->script);
    }

    public function testLocalResetTag(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/local-reset', $this->createMockApplication());

        // exclude list was reset, should only contain the local value
        static::assertArrayHasKey('OnlyThisPlugin', $config->extensionManagement->overrides);
        static::assertArrayNotHasKey('Name', $config->extensionManagement->overrides);
        static::assertArrayNotHasKey('OtherPlugin', $config->extensionManagement->overrides);

        // one-time-tasks was reset, should only contain the local task
        static::assertCount(1, $config->oneTimeTasks);
        static::assertArrayHasKey('only-task', $config->oneTimeTasks);
        static::assertSame('only-script', $config->oneTimeTasks['only-task']->script);
    }

    public function testLocalOverrideTag(): void
    {
        $config = ConfigFactory::create(__DIR__ . '/_fixtures/local-override-tag', $this->createMockApplication());

        // hooks was fully replaced with !override, post hook should be gone
        static::assertStringContainsString('Only this hook', $config->hooks->pre[0]->script);
        static::assertSame([], $config->hooks->post);

        // Other sections are preserved
        static::assertTrue($config->extensionManagement->enabled);
        static::assertSame('prod.example.com', $config->store->licenseDomain);
    }
}
