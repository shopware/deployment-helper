<?php

declare(strict_types=1);

namespace Shopware\Deployment\Services\Plugin;

use Shopware\Deployment\Config\ProjectConfiguration;
use Shopware\Deployment\Services\SystemConfigHelper;
use Shopware\Deployment\Struct\PluginCollection;
use Symfony\Component\Console\Output\OutputInterface;

class DeployedPluginReferences
{
    private const CONFIG_KEY = 'deployment.pluginReferences';

    public function __construct(
        private readonly SystemConfigHelper $systemConfigHelper,
        private readonly ProjectConfiguration $configuration,
    ) {
    }

    /**
     * Unreadable stored references are reported and treated as none deployed, which makes the
     * deployment update every tracked plugin once instead of silently skipping changes.
     *
     * @return array<string, string>
     */
    public function load(OutputInterface $output, PluginCollection $plugins): array
    {
        if (!$this->configuration->extensionManagement->shouldUpdateOnReferenceChange()) {
            return [];
        }

        if ($plugins->references() === []) {
            $output->writeln('<comment>Plugin updates on reference change are enabled, but no plugin has a locked reference in composer.lock. Make sure composer.lock is deployed with the project.</comment>');

            return [];
        }

        $storedReferences = $this->readStoredReferences();

        if ($storedReferences === null) {
            $output->writeln('<comment>The stored plugin references in system_config "' . self::CONFIG_KEY . '" are unreadable, every plugin with a locked reference will be updated once.</comment>');

            return [];
        }

        return $storedReferences;
    }

    /**
     * @param list<string> $installedPluginNames
     */
    public function rememberInstalled(PluginCollection $plugins, array $installedPluginNames): void
    {
        if (!$this->configuration->extensionManagement->shouldUpdateOnReferenceChange()) {
            return;
        }

        $installedReferences = array_intersect_key($plugins->references(), array_flip($installedPluginNames));

        $this->storeMerged($installedReferences);
    }

    /**
     * Plugins excluded from lifecycle management keep their previously stored reference, so a
     * change made while they were excluded is still detected once they are managed again.
     */
    public function rememberDeployed(PluginCollection $plugins): void
    {
        if (!$this->configuration->extensionManagement->shouldUpdateOnReferenceChange()) {
            return;
        }

        $managedReferences = [];

        foreach ($plugins->references() as $pluginName => $reference) {
            if ($this->configuration->extensionManagement->canExtensionBeInstalled($pluginName)) {
                $managedReferences[$pluginName] = $reference;
            }
        }

        $this->storeMerged($managedReferences);
    }

    /**
     * @param array<string, string> $references
     */
    private function storeMerged(array $references): void
    {
        if ($references === []) {
            return;
        }

        $storedReferences = $this->readStoredReferences();
        $mergedReferences = array_merge($storedReferences ?? [], $references);

        if ($mergedReferences === $storedReferences) {
            return;
        }

        $this->systemConfigHelper->set(self::CONFIG_KEY, json_encode($mergedReferences, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, string>|null null when the stored value is unreadable
     */
    private function readStoredReferences(): ?array
    {
        try {
            $storedReferences = $this->systemConfigHelper->get(self::CONFIG_KEY);
        } catch (\JsonException|\UnexpectedValueException) {
            return null;
        }

        if ($storedReferences === null) {
            return [];
        }

        try {
            $decodedReferences = json_decode($storedReferences, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!\is_array($decodedReferences)) {
            return null;
        }

        $references = [];

        foreach ($decodedReferences as $pluginName => $reference) {
            if (!\is_string($pluginName) || !\is_string($reference)) {
                return null;
            }

            $references[$pluginName] = $reference;
        }

        return $references;
    }
}
