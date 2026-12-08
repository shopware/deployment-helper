<?php

declare(strict_types=1);

namespace Shopware\Deployment\Services;

use Doctrine\DBAL\Connection;
use Shopware\Deployment\Config\ProjectConfiguration;
use Shopware\Deployment\Helper\ProcessHelper;
use Symfony\Component\Console\Output\OutputInterface;

class AppHelper
{
    private const DEFAULT_THEME = 'Storefront';

    public function __construct(
        private readonly AppLoader $appLoader,
        private readonly ProcessHelper $processHelper,
        private readonly Connection $connection,
        private readonly ProjectConfiguration $configuration,
        private readonly ShopwareState $state,
    ) {
    }

    /**
     * Deactivate apps that are active in the database but cannot be found in the project.
     * This happens e.g. when deploying with a database snapshot that contains private apps of a customer.
     *
     * The deactivation is done directly in the database, as Shopware's app:deactivate (and theme:refresh) need the app source,
     * which is missing for these apps.
     */
    public function deactivateMissingApps(OutputInterface $output): void
    {
        if (!$this->configuration->extensionManagement->deactivateMissingApps) {
            return;
        }

        $available = array_column($this->appLoader->all(), 'name', 'name');

        /** @var list<array{id: string, name: string, active: int|string|bool}> $installed */
        $installed = $this->connection->fetchAllAssociative('SELECT id, name, active FROM app');

        foreach ($installed as $app) {
            if (!(bool) $app['active'] || isset($available[$app['name']])) {
                continue;
            }

            if (!$this->configuration->extensionManagement->canExtensionBeInstalled($app['name'])) {
                continue;
            }

            $output->writeln(\sprintf('App "%s" is active but could not be found in the project, deactivating it', $app['name']));

            $this->connection->transactional(function () use ($app, $output): void {
                $this->deactivateMissingApp($app['id'], $app['name'], $output);
            });
        }
    }

    private function deactivateMissingApp(string $appId, string $appName, OutputInterface $output): void
    {
        $this->connection->executeStatement('UPDATE app SET active = 0 WHERE id = :id', ['id' => $appId]);

        if (!$this->state->isStorefrontInstalled()) {
            return;
        }

        $themeId = $this->connection->fetchOne('SELECT id FROM theme WHERE technical_name = :name', ['name' => $appName]);

        if (!\is_string($themeId)) {
            return;
        }

        $defaultThemeId = $this->connection->fetchOne('SELECT id FROM theme WHERE technical_name = :name', ['name' => self::DEFAULT_THEME]);

        if (!\is_string($defaultThemeId)) {
            throw new \RuntimeException(\sprintf('Cannot deactivate theme app "%s": default theme "%s" not found', $appName, self::DEFAULT_THEME));
        }

        // Sales channels using the app theme or a child theme of it, need to fall back to the default theme, otherwise theme:compile fails
        $themeIds = [$themeId, ...$this->connection->fetchFirstColumn('SELECT id FROM theme WHERE parent_theme_id = :id', ['id' => $themeId])];

        $reassigned = 0;
        foreach ($themeIds as $id) {
            $reassigned += (int) $this->connection->executeStatement(
                'UPDATE theme_sales_channel SET theme_id = :defaultThemeId WHERE theme_id = :themeId',
                ['defaultThemeId' => $defaultThemeId, 'themeId' => $id],
            );
        }

        $this->connection->executeStatement('UPDATE theme SET active = 0 WHERE id = :id', ['id' => $themeId]);

        if ($reassigned > 0) {
            $output->writeln(\sprintf('Reassigned %d sales channel(s) from theme "%s" to the default theme "%s"', $reassigned, $appName, self::DEFAULT_THEME));
        }
    }

    /**
     * Install all apps that are not installed.
     */
    public function installApps(): void
    {
        $installed = $this->connection->fetchAllAssociativeIndexed('SELECT name, version, active FROM app');

        foreach ($this->appLoader->all() as $app) {
            if (!$this->configuration->extensionManagement->canExtensionBeInstalled($app['name'])) {
                continue;
            }

            if (isset($installed[$app['name']])) {
                if (!(bool) $installed[$app['name']]['active'] && $this->configuration->extensionManagement->canExtensionBeActivated($app['name'])) {
                    $this->processHelper->console(['app:activate', $app['name']]);
                }

                continue;
            }

            $this->processHelper->console(['app:install', $app['name'], '--activate', '--force']);
        }
    }

    /**
     * Install all apps that are not installed.
     */
    public function updateApps(): void
    {
        $installed = $this->connection->fetchAllAssociativeIndexed('SELECT name, version, active FROM app');

        $appNeedsToBeUpdated = false;

        foreach ($this->appLoader->all() as $app) {
            if (!$this->configuration->extensionManagement->canExtensionBeInstalled($app['name'])) {
                continue;
            }

            if (!isset($installed[$app['name']])) {
                continue;
            }

            if ($this->configuration->extensionManagement->shouldExtensionBeForceUpdated($app['name'])) {
                $appNeedsToBeUpdated = true;
                break;
            }

            if (version_compare($installed[$app['name']]['version'], $app['version'], '>=')) {
                continue;
            }

            $appNeedsToBeUpdated = true;
            break;
        }

        if ($appNeedsToBeUpdated) {
            $this->processHelper->console(['app:refresh', '--force']);
        }
    }

    public function deactivateApps(): void
    {
        $installed = $this->connection->fetchAllAssociative('SELECT name, version, active FROM app');

        foreach ($installed as $app) {
            if (!(bool) $app['active'] || !$this->configuration->extensionManagement->canExtensionBeDeactivated($app['name'])) {
                continue;
            }

            $this->processHelper->console(['app:deactivate', $app['name']]);
        }
    }

    public function removeApps(): void
    {
        $installed = $this->connection->fetchAllAssociative('SELECT name, version, active FROM app');

        foreach ($installed as $app) {
            if (!$this->configuration->extensionManagement->canExtensionBeRemoved($app['name'])) {
                continue;
            }

            $this->processHelper->console(['app:uninstall', $app['name']]);
        }
    }
}
