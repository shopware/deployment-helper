<?php

declare(strict_types=1);

namespace Shopware\Deployment\Struct;

use Shopware\Deployment\Services\Plugin\PluginLoader;

/**
 * @phpstan-import-type Plugin from PluginLoader
 */
class PluginCollection
{
    /**
     * @param array<string, Plugin> $plugins
     * @param array<string, true>   $pluginsWithDependencies
     * @param array<string, string> $references              installed composer reference by plugin name
     */
    public function __construct(
        private readonly array $plugins,
        private readonly array $pluginsWithDependencies,
        private readonly array $references = [],
    ) {
    }

    /**
     * @return array<string, Plugin>
     */
    public function all(): array
    {
        return $this->plugins;
    }

    public function hasDependencies(string $pluginName): bool
    {
        return \array_key_exists($pluginName, $this->pluginsWithDependencies);
    }

    public function referenceOf(string $pluginName): ?string
    {
        return $this->references[$pluginName] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public function references(): array
    {
        return $this->references;
    }
}
