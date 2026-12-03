<?php

declare(strict_types=1);

namespace Shopware\Deployment\Services\Plugin;

use Shopware\Deployment\Helper\ProcessHelper;
use Shopware\Deployment\Struct\Command\ConsoleCommand;
use Shopware\Deployment\Struct\Command\InstallPlugins;
use Symfony\Component\Console\Output\OutputInterface;

class PluginHelper
{
    public function __construct(
        private readonly PluginLoader $pluginLoader,
        private readonly ProcessHelper $processHelper,
        private readonly PluginManagementPlanner $planner,
        private readonly DeployedPluginReferences $deployedPluginReferences,
    ) {
    }

    public function installPlugins(OutputInterface $output, bool $skipAssetsInstall = false): void
    {
        $plugins = $this->pluginLoader->load($output);
        $commands = $this->planner->planInstall($plugins, $this->additionalParameters($skipAssetsInstall));

        $this->execute($commands);
        $this->deployedPluginReferences->rememberInstalled($plugins, $this->installedPluginNames($commands));
    }

    public function updatePlugins(OutputInterface $output, bool $skipAssetsInstall = false): void
    {
        $plugins = $this->pluginLoader->load($output);

        $this->execute($this->planner->planUpdate($plugins, $this->additionalParameters($skipAssetsInstall), $this->deployedPluginReferences->load($output, $plugins)));
        $this->deployedPluginReferences->rememberDeployed($plugins);
    }

    public function deactivatePlugins(OutputInterface $output, bool $skipAssetsInstall = false): void
    {
        $this->execute($this->planner->planDeactivate($this->pluginLoader->load($output), $this->additionalParameters($skipAssetsInstall)));
    }

    public function removePlugins(OutputInterface $output, bool $skipAssetsInstall = false): void
    {
        $this->execute($this->planner->planUninstall($this->pluginLoader->load($output), $this->additionalParameters($skipAssetsInstall)));
    }

    /**
     * @return list<string>
     */
    private function additionalParameters(bool $skipAssetsInstall): array
    {
        return $skipAssetsInstall ? ['--skip-asset-build'] : [];
    }

    /**
     * @param list<ConsoleCommand> $commands
     *
     * @return list<string>
     */
    private function installedPluginNames(array $commands): array
    {
        $installedPluginNames = [];

        foreach ($commands as $command) {
            if ($command instanceof InstallPlugins) {
                array_push($installedPluginNames, ...$command->names);
            }
        }

        return $installedPluginNames;
    }

    /**
     * @param list<ConsoleCommand> $commands
     */
    private function execute(array $commands): void
    {
        foreach ($commands as $command) {
            $this->processHelper->console($command->toArgs());
        }
    }
}
