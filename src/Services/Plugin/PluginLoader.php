<?php

declare(strict_types=1);

namespace Shopware\Deployment\Services\Plugin;

use Digilist\DependencyGraph\DependencyGraph;
use Digilist\DependencyGraph\DependencyNode;
use Shopware\Deployment\Helper\ProcessHelper;
use Shopware\Deployment\Struct\PluginCollection;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;

/**
 * @phpstan-type Plugin array{name: string, composerName: string, path: string, installedAt: string|null, version: string, upgradeVersion: string|null, active: boolean}
 */
class PluginLoader
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        private readonly ProcessHelper $processHelper,
    ) {
    }

    /**
     * @return array<string, Plugin>
     */
    public function all(OutputInterface $output): array
    {
        return $this->load($output)->all();
    }

    public function load(OutputInterface $output): PluginCollection
    {
        $projectLockPath = Path::join($this->projectDir, 'composer.lock');
        $projectAliases = [];
        $lockedReferences = [];

        if (is_file($projectLockPath)) {
            $lockData = json_decode((string) file_get_contents($projectLockPath), true, flags: \JSON_THROW_ON_ERROR);

            foreach ($lockData['packages'] as $package) {
                if (isset($package['replace'])) {
                    foreach ($package['replace'] as $replace => $_) {
                        $projectAliases[$replace] = $package['name'];
                    }
                }

                $reference = self::lockedReference($package);

                if ($reference !== null) {
                    $lockedReferences[$package['name']] = $reference;
                }
            }
        }

        $pluginJsonString = $this->processHelper->getPluginList();
        try {
            $data = json_decode($pluginJsonString, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $output->writeln('<error>Unable to parse plugin list. Error: ' . $e->getMessage() . '</error>');
            $output->writeln('<error>Invalid JSON string: ' . $pluginJsonString . '</error>');

            return new PluginCollection([], []);
        }

        $graph = new DependencyGraph();
        $byName = [];
        $nodes = [];
        $pluginsWithDependencies = [];
        $references = [];

        foreach ($data as $item) {
            $byName[$item['name']] = $item;
            $nodes[$item['composerName']] = new DependencyNode($item['name'], $item['name']);
            $graph->addNode($nodes[$item['composerName']]);

            if (isset($lockedReferences[$item['composerName']])) {
                $references[$item['name']] = $lockedReferences[$item['composerName']];
            }
        }

        foreach ($data as $item) {
            $composerJson = Path::join($this->projectDir, $item['path'], 'composer.json');

            if (is_file($composerJson)) {
                $composer = json_decode((string) file_get_contents($composerJson), true, flags: \JSON_THROW_ON_ERROR);

                if (isset($composer['require'])) {
                    foreach ($composer['require'] as $require => $version) {
                        if (isset($projectAliases[$require])) {
                            $require = $projectAliases[$require];
                        }

                        if (isset($nodes[$require])) {
                            $graph->addDependency($nodes[$item['composerName']], $nodes[$require]);
                            $pluginsWithDependencies[$item['name']] = true;
                        }
                    }
                }
            }
        }

        $formatted = [];

        foreach ($graph->resolve() as $name) {
            $formatted[$name] = $byName[$name];
        }

        return new PluginCollection($formatted, $pluginsWithDependencies, $references);
    }

    /**
     * Composer records VCS installs with a source reference (the commit) and path repository
     * installs with a dist reference only.
     *
     * @param array<string, mixed> $package
     */
    private static function lockedReference(array $package): ?string
    {
        $sourceReference = $package['source']['reference'] ?? null;

        if (\is_string($sourceReference) && $sourceReference !== '') {
            return $sourceReference;
        }

        $distReference = $package['dist']['reference'] ?? null;

        if (\is_string($distReference) && $distReference !== '') {
            return $distReference;
        }

        return null;
    }
}
