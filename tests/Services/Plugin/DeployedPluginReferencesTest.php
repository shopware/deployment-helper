<?php

declare(strict_types=1);

namespace Shopware\Deployment\Tests\Services\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Deployment\Config\ProjectConfiguration;
use Shopware\Deployment\Config\ProjectExtensionManagement;
use Shopware\Deployment\Services\Plugin\DeployedPluginReferences;
use Shopware\Deployment\Services\SystemConfigHelper;
use Shopware\Deployment\Struct\PluginCollection;
use Symfony\Component\Console\Output\BufferedOutput;

#[CoversClass(DeployedPluginReferences::class)]
class DeployedPluginReferencesTest extends TestCase
{
    public function testLoadWithoutReferenceTrackingDoesNotReadSystemConfig(): void
    {
        $systemConfigHelper = $this->createMock(SystemConfigHelper::class);
        $systemConfigHelper->expects($this->never())->method('get');

        self::assertSame([], (new DeployedPluginReferences($systemConfigHelper, new ProjectConfiguration()))->load(new BufferedOutput(), $this->pluginsWithReferences()));
    }

    public function testLoadWithoutStoredReferences(): void
    {
        $systemConfigHelper = $this->createMock(SystemConfigHelper::class);
        $systemConfigHelper->method('get')->with('deployment.pluginReferences')->willReturn(null);
        $output = new BufferedOutput();

        self::assertSame([], $this->references($systemConfigHelper)->load($output, $this->pluginsWithReferences()));
        self::assertSame('', $output->fetch());
    }

    public function testLoadStoredReferences(): void
    {
        $systemConfigHelper = $this->createMock(SystemConfigHelper::class);
        $systemConfigHelper->method('get')->with('deployment.pluginReferences')->willReturn('{"PluginA":"abc123","PluginB":"def456"}');

        self::assertSame(
            ['PluginA' => 'abc123', 'PluginB' => 'def456'],
            $this->references($systemConfigHelper)->load(new BufferedOutput(), $this->pluginsWithReferences()),
        );
    }

    #[DataProvider('provideUnreadableStoredReferences')]
    public function testLoadWarnsAboutUnreadableStoredReferences(string $storedValue): void
    {
        $systemConfigHelper = $this->createMock(SystemConfigHelper::class);
        $systemConfigHelper->method('get')->willReturn($storedValue);
        $output = new BufferedOutput();

        self::assertSame([], $this->references($systemConfigHelper)->load($output, $this->pluginsWithReferences()));
        self::assertStringContainsString('deployment.pluginReferences', $output->fetch());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideUnreadableStoredReferences(): array
    {
        return [
            'invalid_json' => ['{not json'],
            'not_a_map' => ['"abc123"'],
            'list_instead_of_map' => ['["abc123"]'],
            'non_string_reference' => ['{"PluginA":123}'],
        ];
    }

    public function testLoadWarnsAboutUnexpectedConfigValue(): void
    {
        $systemConfigHelper = $this->createMock(SystemConfigHelper::class);
        $systemConfigHelper->method('get')->willThrowException(new \UnexpectedValueException('Expected string, got array'));
        $output = new BufferedOutput();

        self::assertSame([], $this->references($systemConfigHelper)->load($output, $this->pluginsWithReferences()));
        self::assertStringContainsString('deployment.pluginReferences', $output->fetch());
    }

    public function testLoadReportsMissingLockedReferencesWithoutReadingSystemConfig(): void
    {
        $systemConfigHelper = $this->createMock(SystemConfigHelper::class);
        $systemConfigHelper->expects($this->never())->method('get');
        $output = new BufferedOutput();

        self::assertSame([], $this->references($systemConfigHelper)->load($output, new PluginCollection([], [])));
        self::assertStringContainsString('no plugin has a locked reference in composer.lock', $output->fetch());
    }

    public function testLoadWithoutReferenceTrackingDoesNotReportMissingLockedReferences(): void
    {
        $output = new BufferedOutput();

        (new DeployedPluginReferences($this->createMock(SystemConfigHelper::class), new ProjectConfiguration()))->load($output, new PluginCollection([], []));

        self::assertSame('', $output->fetch());
    }

    public function testRememberInstalledMergesReferencesOfInstalledPluginsOnly(): void
    {
        $systemConfigHelper = $this->createMock(SystemConfigHelper::class);
        $systemConfigHelper->method('get')->willReturn('{"PluginC":"old-c"}');
        $systemConfigHelper->expects($this->once())
            ->method('set')
            ->with('deployment.pluginReferences', '{"PluginC":"old-c","PluginA":"abc123"}');

        $this->references($systemConfigHelper)->rememberInstalled(
            new PluginCollection([], [], ['PluginA' => 'abc123', 'PluginB' => 'def456']),
            ['PluginA'],
        );
    }

    public function testRememberDeployedMergesReferencesOfManagedPlugins(): void
    {
        $configuration = $this->referenceTrackingConfiguration();
        $configuration->extensionManagement->overrides['IgnoredPlugin'] = ['state' => ProjectExtensionManagement::LIFECYCLE_STATE_IGNORE];

        $systemConfigHelper = $this->createMock(SystemConfigHelper::class);
        $systemConfigHelper->method('get')->willReturn('{"IgnoredPlugin":"old-ignored","PluginA":"old-a"}');
        $systemConfigHelper->expects($this->once())
            ->method('set')
            ->with('deployment.pluginReferences', '{"IgnoredPlugin":"old-ignored","PluginA":"new-a"}');

        (new DeployedPluginReferences($systemConfigHelper, $configuration))->rememberDeployed(
            new PluginCollection([], [], ['PluginA' => 'new-a', 'IgnoredPlugin' => 'new-ignored']),
        );
    }

    public function testRememberDeployedKeepsStoredReferencesWhenNoPluginsWereLoaded(): void
    {
        $systemConfigHelper = $this->createMock(SystemConfigHelper::class);
        $systemConfigHelper->method('get')->willReturn('{"PluginA":"old-a"}');
        $systemConfigHelper->expects($this->never())->method('set');

        $this->references($systemConfigHelper)->rememberDeployed(new PluginCollection([], []));
    }

    public function testRememberDeployedSkipsWriteWhenReferencesAreUnchanged(): void
    {
        $systemConfigHelper = $this->createMock(SystemConfigHelper::class);
        $systemConfigHelper->method('get')->willReturn('{"PluginA":"abc123","PluginB":"def456"}');
        $systemConfigHelper->expects($this->never())->method('set');

        $this->references($systemConfigHelper)->rememberDeployed(new PluginCollection([], [], ['PluginA' => 'abc123']));
    }

    public function testRememberDeployedReplacesUnreadableStoredReferences(): void
    {
        $systemConfigHelper = $this->createMock(SystemConfigHelper::class);
        $systemConfigHelper->method('get')->willReturn('{not json');
        $systemConfigHelper->expects($this->once())
            ->method('set')
            ->with('deployment.pluginReferences', '{"PluginA":"abc123"}');

        $this->references($systemConfigHelper)->rememberDeployed(new PluginCollection([], [], ['PluginA' => 'abc123']));
    }

    public function testRememberWithoutReferenceTrackingDoesNotWriteSystemConfig(): void
    {
        $systemConfigHelper = $this->createMock(SystemConfigHelper::class);
        $systemConfigHelper->expects($this->never())->method('get');
        $systemConfigHelper->expects($this->never())->method('set');

        $references = new DeployedPluginReferences($systemConfigHelper, new ProjectConfiguration());
        $plugins = new PluginCollection([], [], ['PluginA' => 'abc123']);

        $references->rememberInstalled($plugins, ['PluginA']);
        $references->rememberDeployed($plugins);
    }

    private function pluginsWithReferences(): PluginCollection
    {
        return new PluginCollection([], [], ['PluginA' => 'abc123']);
    }

    private function references(SystemConfigHelper $systemConfigHelper): DeployedPluginReferences
    {
        return new DeployedPluginReferences($systemConfigHelper, $this->referenceTrackingConfiguration());
    }

    private function referenceTrackingConfiguration(): ProjectConfiguration
    {
        $configuration = new ProjectConfiguration();
        $configuration->extensionManagement->updateOnReferenceChange = true;

        return $configuration;
    }
}
