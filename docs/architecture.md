---
title: Deployment Helper Architecture
date: 2026-07-22
area: architecture
tags: [boundaries, orchestration, pipeline, patterns]
---

# Deployment Helper Architecture

## Why Deployment Helper (DH) exists

DH unifies post-upload deploy steps: install fresh shops and upgrade live ones, independent of Shopware version (6.5.8+). One run handles both paths. Shopware CLI authors and validates `deployment:` config; DH executes it on the server.

## How it's invoked

Server-side Deployer recipe calls `vendor/bin/shopware-deployment-helper run`. CI may invoke that recipe directly or through another action/wrapper. Config-driven execution: CLI prepares config (e.g. `.config/shopware-project.yml`), DH executes it.

Hidden `dump-env` loads the Symfony dotenv cascade (`.env`, `.env.local`, `.env.$APP_ENV`, compiled `.env.local.php`) and prints the parsed key/value pairs as JSON. Output is unprefixed so other tools can consume it.

## Under the hood

[Symfony Console app](src/Application.php) with its own dependency injection container. Does not boot Shopware; shells out to `bin/console` via [ProcessHelper](src/Helper/ProcessHelper.php#L15) with timeouts.

Entry: [RunCommand](src/Command/RunCommand.php) → `ShopwareState::isInstalled()` → [InstallationManager](src/Services/InstallationManager.php) or [UpgradeManager](src/Services/UpgradeManager.php).

Key services:

- `RunCommand`: entry, branches by installed state
- `InstallationManager` / `UpgradeManager`: orchestrate Shopware console commands in sequence
- `PluginManagementPlanner`: purely plans typed `ConsoleCommand` objects; `PluginHelper` executes via `ProcessHelper`
- `PostDeploy` subscribers: `ClearAlwaysCacheSubscriber`, `FastlyServiceUpdater`, `PlatformSHSubscriber`, `StagingSetupSubscriber`, `UsageDataConsentSubscriber`

## Core workflow

`pre` → install/update → PostDeploy → `post`.

`post` runs only if every preceding stage succeeds. 

A `pre` hook or PostDeploy subscriber can also abort.

**Install (fresh shop):**

1. `pre-install` hook
2. system:install → create admin user (INSTALL_ADMIN_PASSWORD optional; defaults to "shopware") → messenger:setup-transports → storefront setup (if shopware/storefront is installed)
3. plugin:refresh → install/update/deactivate/remove plugins → optional license refresh → install/update/deactivate/remove apps
4. `post-extension-on-project-install` hook — runs after all plugin and app install, update, activation, deactivation, and removal operations, but before installation indexing and the final `post-install` hook
5. `post-install` hook

**Update (live shop):**

1. `pre-update` hook
2. before one-time tasks
3. Maintenance enabled: persists per-storefront state snapshot (`system_config` key `deployment.maintenanceMode`), enables maintenance, clears cache (failure leaves maintenance on—no finally; the snapshot survives for the retry)
4. messenger:setup-transports → system:update:finish (if version changed) → optional sales-channel creation → plugin:refresh → theme:refresh (if storefront installed) → scheduled-task:register → messenger:stop-workers → plugins → optional license refresh → apps
5. theme:compile (parallel if configured; serial fallback; unless `--skip-theme-compile`)
6. after one-time tasks
7. `post-update` hook
8. Maintenance disabled: restores per-storefront prior states from the snapshot, deletes the snapshot, clears cache
9. PostDeploy dispatches conditional Fastly, Platform.sh, staging, cache-clearing, and Shopware-consent subscribers. No explicit listener priorities. If one throws, dispatch stops; later subscribers and `post` hook may not run.
10. `post` hook, only if every earlier stage succeeds.

## Config that matters

- **`deployment.extension-management.enabled`:** enables or disables DH-managed plugin and app lifecycle operations. When `false`, DH skips plugin/app lifecycle actions; plugin:refresh still runs. When `true`, per-extension overrides influence lifecycle behavior, although exact semantics differ between plugins and apps.
- **`deployment.extension-management.update-on-reference-change`:** opt-in (default `false`), plugins only. Runs `plugin:update` when a plugin's locked Composer reference in the project `composer.lock` (`packages` section: `source.reference`, falling back to `dist.reference`) differs from the one recorded for it, so plugins installed from a branch receive their migrations on every new commit. Path repositories only expose a commit when the plugin directory is its own Git repository; otherwise Composer records a hash of the plugin's `composer.json`, so code-only changes are not detected. References are merged into `system_config` under `deployment.pluginReferences`: plugins installed during the run are recorded right after the install (no follow-up update), all managed plugins after the planned updates succeeded. Plugins excluded via `ignore`/`remove` keep their previously recorded reference. The stored value is only written when it changes. Plugins required via `require-dev` (`packages-dev`) or provided through another package's `replace` are not tracked. A plugin without a recorded reference is updated once; unreadable stored references are reported and treated as none recorded. If no plugin has a locked reference (e.g. `composer.lock` not deployed), this is reported and nothing is tracked.
- **Hooks:** `pre`, `post`, `pre-install`, `post-extension-on-project-install`, `post-install`, `pre-update`, `post-update` - inject shell commands at deploy moments. `post-extension-on-project-install` is useful for custom work that depends on the project's extensions being reconciled but should run before the remaining install finalization. Untyped escape hatch.
- **One-time tasks:** update-only, stateful run-once scripts keyed by id. Marked done only after success; failures re-run on next deploy. `before`/`after` phasing. Not enforced idempotent - re-running is caller's responsibility.
- **Local config:** `.config/shopware-project.local.yml` / `.shopware-project.local.yaml` / `.shopware-project.local.yml` layers per-environment overrides. Env vars pass short-lived inputs (locale, admin user, URLs, credentials).
- **Flags:** `--skip-theme-compile`, `--skip-assets-install`. `--skip-assets-install` can also be enabled with `deployment.skip-assets-install: true` or `SHOPWARE_DEPLOYMENT_SKIP_ASSETS_INSTALL=1`. It affects plugins (receives `--skip-asset-build`); apps do not receive skip-assets option.
- **Maintenance mode:** update-only, optional. Snapshots per-storefront prior state (persisted in `system_config` under `deployment.maintenanceMode`); enables maintenance and clears cache. On exit, restores prior states, deletes the snapshot, and clears cache. Failure after enable leaves maintenance on (no finally); the next run reuses the persisted snapshot and restores the state from before the first attempt.
- **Staging:** `deployment.staging.enabled` runs `system:setup:staging --no-interaction --force` via PostDeploy subscriber (separate from maintenance).
- **Theme compilation:** `deployment.theme-compile.parallel` enables per-sales-channel parallel compile when supported; `workers` limits concurrency. Set `deployment.theme-compile.force-theme-compile-sync: true` to add `--sync` to serial compilation on Shopware 6.6.1+. Falls back to serial `theme:compile --active-only` where unsupported, inapplicable, or not beneficial.

Config parsed by `ConfigFactory` (hand-written interpreter). Ad-hoc parsing/type checks; no shared schema; unknown keys ignored (typos pass silently).

## Operational gotchas

- **DATABASE_URL:** retried at most 10 times, with retries happening one second apart. Missing URL is included in retry loop. Unknown database accepted for install.
- **Admin password:** `INSTALL_ADMIN_PASSWORD` env var optional (defaults to "shopware"); install-only.
- **Maintenance mode:** optional, update-only. No safety guard on prod. Can fail and leave enabled; the persisted snapshot lets a retry restore the original per-channel state. Fresh installs do not use it.
- **Telemetry:** direct, opt-out via `DO_NOT_TRACK` env. `UsageDataConsentSubscriber` separately configures Shopware's usage-data consent (different from DH telemetry).
- **Fastly integration:** deploys configured VCL snippets and activates service version; does not purge cache or delete removed snippets. Requires `config/fastly` directory, `FASTLY_API_TOKEN`, and `FASTLY_SERVICE_ID` env vars.
- **Asset flag:** `--skip-assets-install` (or `deployment.skip-assets-install` / `SHOPWARE_DEPLOYMENT_SKIP_ASSETS_INSTALL=1`) affects `system:install`, `system:update:finish`, and plugin operations (receive `--skip-asset-build`). App operations receive no equivalent option.
- **Version stored immediately:** after `system:update:finish` succeeds, DH stores the new Shopware version. Later deployment failures won't repeat `system:update:finish` on next run.

## Load-bearing invariants

These rules, if broken, turn an addition into a regression.

- **Config-driven execution:** CLI writes `.config/shopware-project.yml` / `.shopware-project.yaml` / `.shopware-project.yml`; DH reads and executes. No call-backs to CLI.
- **PostDeploy integrations stay at edges:** Fastly, Platform.sh, staging, always-clear-cache handling, and Shopware consent are implemented as PostDeploy subscribers. Telemetry and store-license refresh are documented exceptions used directly by command/managers.
- **Rerun safety where provided:** One-time-tasks marked done only after success (failed tasks retry). Fastly performs change detection. Maintenance restores per-storefront prior states, even across a failed run (snapshot persisted in `system_config`). Hooks and partial deployments remain caller's responsibility.

## Current limits

- Neither install nor update flow separates steps for inspection. No generic skip/preview/resume; only success/failure + order.
- Config schema defined once in CLI, re-parsed by hand in DH. Representations drift independently. DH parses fields (maintenance, theme-compile, one-time-task when) not in CLI schema. Deprecated key spellings differ (CLI: `force_updates`; DH: `forceUpdates`; both recognize `force-update`).
- Plugins use typed planner; apps use inline argument arrays. Analogous lifecycle phases, separate implementations with behavioral differences.
