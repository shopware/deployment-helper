<?php

declare(strict_types=1);

namespace Shopware\Deployment\Config;

use Shopware\Deployment\Application;
use Shopware\Deployment\Helper\EnvironmentHelper;
use Shopware\Deployment\Struct\HookStep;
use Shopware\Deployment\Struct\OneTimeTask;
use Shopware\Deployment\Struct\OneTimeTaskWhen;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Yaml\Yaml;

class ConfigFactory
{
    /**
     * @var string[]
     */
    private const CONFIG_LOCATIONS = [
        '.config/shopware-project.yml',
        '.shopware-project.yaml',
        '.shopware-project.yml',
    ];

    public static function create(string $projectDir, Application $application): ProjectConfiguration
    {
        $file = EnvironmentHelper::getVariable('SHOPWARE_PROJECT_CONFIG_FILE', $application->projectConfigFile);

        if ($file === null) {
            $file = self::searchProjectConfig($projectDir);
        } else {
            // Handle relative paths by joining with project directory
            if (!Path::isAbsolute($file)) {
                $file = Path::join($projectDir, $file);
            }
        }

        if (!file_exists($file)) {
            return self::fillDefaults(new ProjectConfiguration());
        }

        $projectConfiguration = new ProjectConfiguration();
        $config = Yaml::parseFile($file);

        $localFile = self::resolveLocalFile($file);

        if ($localFile !== null) {
            $localConfig = Yaml::parseFile($localFile, Yaml::PARSE_CUSTOM_TAGS);
            $config = ConfigMerger::merge($config ?? [], $localConfig ?? []);
        }

        if (isset($config['deployment']) && \is_array($config['deployment'])) {
            self::fillConfig($projectConfiguration, $config['deployment']);
        }

        return self::fillDefaults($projectConfiguration);
    }

    /**
     * Searches $projectDir for the project config in documented priority.
     */
    private static function searchProjectConfig(string $projectDir): string
    {
        foreach (self::CONFIG_LOCATIONS as $location) {
            $file = Path::join($projectDir, $location);
            if (file_exists($file)) {
                return $file;
            }
        }

        // if no config exists, still return recommended path for failing downstream + error reporting
        return Path::join($projectDir, self::CONFIG_LOCATIONS[0]);
    }

    /**
     * @param array<string, mixed> $deployment
     */
    private static function fillConfig(ProjectConfiguration $projectConfiguration, array $deployment): void
    {
        if (isset($deployment['staging']) && \is_array($deployment['staging'])) {
            if (isset($deployment['staging']['enabled']) && \is_bool($deployment['staging']['enabled'])) {
                $projectConfiguration->staging->enabled = $deployment['staging']['enabled'];
            }
        }

        if (isset($deployment['maintenance']) && \is_array($deployment['maintenance'])) {
            if (isset($deployment['maintenance']['enabled']) && \is_bool($deployment['maintenance']['enabled'])) {
                $projectConfiguration->maintenance->enabled = $deployment['maintenance']['enabled'];
            }
        }

        if (isset($deployment['cache']) && \is_array($deployment['cache'])) {
            if (isset($deployment['cache']['always_clear']) && \is_bool($deployment['cache']['always_clear'])) {
                $projectConfiguration->alwaysClearCache = $deployment['cache']['always_clear'];
            }
        }

        if (isset($deployment['skip-assets-install']) && \is_bool($deployment['skip-assets-install'])) {
            $projectConfiguration->skipAssetsInstall = $deployment['skip-assets-install'];
        }

        if (isset($deployment['hooks']) && \is_array($deployment['hooks'])) {
            self::fillHooks($projectConfiguration->hooks, $deployment['hooks']);
        }

        if (isset($deployment['extension-management']) && \is_array($deployment['extension-management'])) {
            self::fillExtensionManagement($projectConfiguration->extensionManagement, $deployment['extension-management']);
        }

        if (isset($deployment['theme-compile']) && \is_array($deployment['theme-compile'])) {
            if (isset($deployment['theme-compile']['parallel']) && \is_bool($deployment['theme-compile']['parallel'])) {
                $projectConfiguration->themeCompile->parallel = $deployment['theme-compile']['parallel'];
            }

            if (isset($deployment['theme-compile']['force-theme-compile-sync']) && \is_bool($deployment['theme-compile']['force-theme-compile-sync'])) {
                $projectConfiguration->themeCompile->forceThemeCompileSync = $deployment['theme-compile']['force-theme-compile-sync'];
            }

            if (isset($deployment['theme-compile']['workers']) && \is_int($deployment['theme-compile']['workers']) && $deployment['theme-compile']['workers'] >= 1) {
                $projectConfiguration->themeCompile->workers = $deployment['theme-compile']['workers'];
            }
        }

        if (isset($deployment['opensearch']) && \is_array($deployment['opensearch'])) {
            if (isset($deployment['opensearch']['index-on-install']) && \is_bool($deployment['opensearch']['index-on-install'])) {
                $projectConfiguration->openSearch->indexOnInstall = $deployment['opensearch']['index-on-install'];
            }
        }

        if (isset($deployment['store']) && \is_array($deployment['store'])) {
            if (isset($deployment['store']['license-domain']) && \is_string($deployment['store']['license-domain'])) {
                $projectConfiguration->store->licenseDomain = $deployment['store']['license-domain'];
            }
        }

        if (isset($deployment['one-time-tasks']) && \is_array($deployment['one-time-tasks'])) {
            foreach ($deployment['one-time-tasks'] as $task) {
                if (isset($task['id'], $task['script']) && \is_string($task['id']) && \is_string($task['script'])) {
                    $when = OneTimeTaskWhen::AFTER;
                    if (isset($task['when']) && \is_string($task['when'])) {
                        $when = OneTimeTaskWhen::from($task['when']);
                    }

                    $projectConfiguration->oneTimeTasks[$task['id']] = new OneTimeTask(
                        $task['id'],
                        $task['script'],
                        $when
                    );
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function fillHooks(ProjectHooks $hooks, array $config): void
    {
        if (isset($config['pre'])) {
            $hooks->pre = self::parseHookSteps($config['pre']);
        }

        if (isset($config['post'])) {
            $hooks->post = self::parseHookSteps($config['post']);
        }

        if (isset($config['pre-install'])) {
            $hooks->preInstall = self::parseHookSteps($config['pre-install']);
        }

        if (isset($config['post-install'])) {
            $hooks->postInstall = self::parseHookSteps($config['post-install']);
        }

        if (isset($config['post-extension-on-project-install'])) {
            $hooks->postExtensionOnProjectInstall = self::parseHookSteps($config['post-extension-on-project-install']);
        }

        if (isset($config['pre-update'])) {
            $hooks->preUpdate = self::parseHookSteps($config['pre-update']);
        }

        if (isset($config['post-update'])) {
            $hooks->postUpdate = self::parseHookSteps($config['post-update']);
        }
    }

    /**
     * A hook can either be a single script (string) or a list of steps with
     * a "title" and a "script" key, which are executed as individual steps.
     *
     * @param string|list<string|array{script?: scalar|null, title?: scalar|null}> $value
     *
     * @return list<HookStep>
     */
    private static function parseHookSteps(string|array $value): array
    {
        if (\is_string($value)) {
            return $value === '' ? [] : [new HookStep($value)];
        }

        $steps = [];
        foreach ($value as $step) {
            if (\is_array($step) && isset($step['script']) && \is_string($step['script'])) {
                $title = isset($step['title']) && \is_string($step['title']) ? $step['title'] : '';
                $steps[] = new HookStep($step['script'], $title);

                continue;
            }

            // Allow a plain list of script strings as a shorthand.
            if (\is_string($step) && $step !== '') {
                $steps[] = new HookStep($step);
            }
        }

        return $steps;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fillExtensionManagement(ProjectExtensionManagement $extensionManagement, array $config): void
    {
        if (isset($config['enabled']) && \is_bool($config['enabled'])) {
            $extensionManagement->enabled = $config['enabled'];
        }

        if (isset($config['exclude']) && \is_array($config['exclude'])) {
            foreach ($config['exclude'] as $excludeExtension) {
                $extensionManagement->overrides[(string) $excludeExtension] = ['state' => 'ignore'];
            }
        }

        if (isset($config['forceUpdates']) && \is_array($config['forceUpdates'])) {
            @trigger_error('The config key "forceUpdates" is deprecated, use "force-update" instead.', \E_USER_DEPRECATED);
            foreach ($config['forceUpdates'] as $forceUpdateExtension) {
                $extensionManagement->forceUpdates[] = (string) $forceUpdateExtension;
            }
        }

        if (isset($config['force-update']) && \is_array($config['force-update'])) {
            foreach ($config['force-update'] as $forceUpdateExtension) {
                $extensionManagement->forceUpdates[] = (string) $forceUpdateExtension;
            }
        }

        if (isset($config['deactivate-missing-apps']) && \is_bool($config['deactivate-missing-apps'])) {
            $extensionManagement->deactivateMissingApps = $config['deactivate-missing-apps'];
        }

        if (isset($config['overrides']) && \is_array($config['overrides'])) {
            foreach ($config['overrides'] as $extension => $override) {
                if (isset($override['state']) && \is_string($override['state']) && \in_array($override['state'], ProjectExtensionManagement::ALLOWED_STATES, true)) {
                    $keepUserData = \array_key_exists('keepUserData', $override) && \is_bool($override['keepUserData']) && $override['keepUserData'];

                    $extensionManagement->overrides[(string) $extension] = ['state' => $override['state'], 'keepUserData' => $keepUserData];
                }
            }
        }
    }

    private static function resolveLocalFile(string $file): ?string
    {
        $extension = pathinfo($file, \PATHINFO_EXTENSION);
        $baseName = substr($file, 0, -\strlen('.' . $extension));

        $localFile = $baseName . '.local.' . $extension;

        if (file_exists($localFile)) {
            return $localFile;
        }

        return null;
    }

    private static function fillDefaults(ProjectConfiguration $config): ProjectConfiguration
    {
        if (EnvironmentHelper::hasVariable('SHOPWARE_STORE_LICENSE_DOMAIN')) {
            $config->store->licenseDomain = EnvironmentHelper::getVariable('SHOPWARE_STORE_LICENSE_DOMAIN', '');
        }

        if (EnvironmentHelper::getVariable('SHOPWARE_DEPLOYMENT_STAGING') === '1') {
            $config->staging->enabled = true;
        }

        if (EnvironmentHelper::getVariable('SHOPWARE_DEPLOYMENT_SKIP_ASSETS_INSTALL') === '1') {
            $config->skipAssetsInstall = true;
        }

        if (EnvironmentHelper::getVariable('SHOPWARE_DEPLOYMENT_DEACTIVATE_MISSING_APPS') === '1') {
            $config->extensionManagement->deactivateMissingApps = true;
        }

        $themeCompileWorkers = EnvironmentHelper::getVariable('SHOPWARE_DEPLOYMENT_THEME_COMPILE_WORKERS');
        if (is_numeric($themeCompileWorkers) && (int) $themeCompileWorkers >= 1) {
            $config->themeCompile->workers = (int) $themeCompileWorkers;
        }

        return $config;
    }
}
