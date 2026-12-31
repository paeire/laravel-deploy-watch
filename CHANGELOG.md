# Changelog

All notable changes to `paeire/laravel-deploy-watch` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.2.0] - 2026-12-31

### Added

- `deploy-watch:queue` checks the jobs that are already waiting, before you deploy. It fails when the
  new code cannot load one of them, such as after renaming a class, a property or an enum case, and
  explains the cause. It never runs a job, and it reads database and Redis queues.

## [0.1.0] - 2026-12-29

### Added

- Queue workers and Horizon workers report the version they loaded, without changes to the
  application code.
- `deploy-watch:start` and `deploy-watch:finish` record each deployment, with a result per server,
  rollbacks and changes that do not affect the workers.
- `deploy-watch:check` fails when a worker does not run the deployed version and explains the cause.
  It can require a version, wait, expect a number of workers per queue and print JSON.
- `deploy-watch:prune` deletes old deployments.
- Custom checks and custom version resolvers.
- Support for Laravel 12.18 or later and Laravel 13 with MySQL, PostgreSQL and SQLite.

[Unreleased]: https://github.com/paeire/laravel-deploy-watch/compare/v0.2.0...HEAD
[0.2.0]: https://github.com/paeire/laravel-deploy-watch/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/paeire/laravel-deploy-watch/releases/tag/v0.1.0
