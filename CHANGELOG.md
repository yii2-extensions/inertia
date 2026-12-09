# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Conventional Commits](https://www.conventionalcommits.org/en/v1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 0.6.4 Under development

- fix: read flashes only when the session is active or the request carries its ID, so `Inertia::render()` starts no session for a guest.

## 0.6.3 December 1, 2026

- docs: align `README.md` badges and Security section with the standard, add skill prompts and contracts, and add Scorecard.
- feat: support Yii `2.0.55`, verify both Yii lines and PHP `8.6` with shared workflows `v2.0.8`, and add a billing example to `README.md`.

## 0.6.2 October 23, 2026

- docs/ci: declare bundled skill source, auto-sync trusted skills via Composer, and pin workflows to `yii2-framework/actions` `v2.0.1` release commit.
- chore: standardize Composer scripts, linter configurations and testing guide with the template, and remove the scaffold setup.
- docs: align Yii2 `22.0` integration guidance with adapter behavior, clarify view and flash contracts, and update package metadata and formatting.
- chore: add `.prettierignore` and `.prettierrc.json` to `export-ignore` list in `.gitattributes`.

## 0.6.1 October 18, 2026

- fix: improve Yii `22.0` docs and release hygiene; fix Inertia `v3` responses, flash/header handling, and redirects; test public examples.
- docs(skills): resolve documentation against the installed package reference and preserve local fallbacks.
- fix: Yii redirects/responses, JSON forms, HTTP 400/core validation exception, CSRF header/error docs, dev-file archive exclusions.

## 0.6.0 September 19, 2026

- feat: add `Inertia::scrollMetadata()` and `Manager::$eventDispatcher`, the PSR-14 dispatcher of the default protocol.

## 0.5.0 September 18, 2026

- build!: require `php-forge/inertia` `^0.5`.

## 0.4.0 September 11, 2026

- feat!: require `php-forge/inertia` `^0.3`, use `Header`, and support portable resolved-page observers.

## 0.3.0 August 25, 2026

- feat!: require `php-forge/inertia` `0.2` and use its concise `PageInput::create()` factory with immutable modifiers.

## 0.2.0 August 24, 2026

- chore: integrate scaffold-managed development metadata and apply its PHP 8.3 coding-standard cleanups.
- ci: migrate GitHub workflows to pinned reusable quality and security checks.
- chore: centralize author metadata in `composer.json` and remove `@author` and `@since` PHPDoc tags from all `src/` and `tests/` files.
- chore: add configuration for Coderabbit and update Dependabot settings.
- docs: update `CHANGELOG.md` format to reference conventional commits.
- chore: add social media links to `README.md`.
- feat!: convert the package into the Yii2 adapter for the framework-agnostic `php-forge/inertia` protocol core.

## 0.1.0 April 16, 2026

- feat: initial `yii2-extensions/inertia` package structure.
- docs: standardize documentation style, feature SVGs, cross-navigation, and `testing.md` to match `yii2-extensions/jquery` conventions.
- chore: Raise code coverage to `100%` and ensure all tests pass successfully.
- fix: update `README.md` to reference correct Yii2 framework repository.
- docs: update installation instructions and correct Yii2 capitalization in `README.md`.
- fix: update `composer.json` to require the correct Yii2 framework package.
- refactor: move `flash` and `errors` injection into `resolveProps()` and fix `consumeFlashes()` session initialization so flash data reaches Vue components reliably.
- feat: add Inertia `v3` protocol support with prop wrappers, new page object fields, and partial-reload header handling.
- feat: add `web\Request` with `cookie-to-header` CSRF protection compatible with Inertia's built-in HTTP client.
- fix: mask raw token in `web\Request::getCsrfTokenFromHeader()` so `validateCsrfToken()` comparison succeeds.
- docs: document `web\Request` cookie-to-header CSRF protection in `README.md`, `configuration.md`, and `examples.md`.
- feat: add `Vite` component for manifest parsing, dev-server tag rendering, and module preload; framework adapters inject preamble scripts via `preambleProvider` closure.
- chore: rename package and documentation references from `yii2-framework` to `yii2-extensions` after organization move.
- docs: update PHP version requirement to `8.3` in installation docs and align related `README.md` links.
- chore: update PHP version to `8.3` in `.styleci.yml`; enhance SVG features documentation for clarity and consistency and adjust logo source in `README.md`.
- docs: document the `\yii\inertia\Vite` dev server / HMR behavior in `README.md`, with pointers to the React and Vue adapter packages for framework-specific setup.
