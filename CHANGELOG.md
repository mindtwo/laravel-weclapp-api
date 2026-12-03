# Changelog

All notable changes to `laravel-weclapp-api` will be documented in this file.

## [1.0.1](https://github.com/mindtwo/laravel-weclapp-api/compare/v1.0.0...v1.0.1) (2026-12-03)

### Bug Fixes

* **client:** type the decoded records as stdClass ([#46](https://github.com/mindtwo/laravel-weclapp-api/issues/46)) ([7db96b8](https://github.com/mindtwo/laravel-weclapp-api/commit/7db96b870e0d57a4e89cc1661194f4f6f1e8656d))

### Build System

* **release:** local release recipes and the 1.0.0 changelog entry ([#45](https://github.com/mindtwo/laravel-weclapp-api/issues/45)) ([494f455](https://github.com/mindtwo/laravel-weclapp-api/commit/494f455bc1678e20887e1559fb2a88b6ec3c96ec))

## 1.0.0 (2026-12-02)

### ⚠ BREAKING CHANGES

Applications on a pre-release build must follow
[Upgrading from a pre-release build](README.md#upgrading-from-a-pre-release-build):

* The environment variables are `MINDTWO_WECLAPP_*`; `WECLAPP_TOKEN` becomes
  `MINDTWO_WECLAPP_API_KEY`. A non-boolean `MINDTWO_WECLAPP_WRITES_ENABLED` stops the
  config from loading.
* Migrations are published, not loaded, and the mirror tables changed in place.
  `Quotation::$version` now holds the lock counter; the revision moved to
  `quotation_version`.
* `weclapp:sync customers` and `weclapp:sync suppliers` are one `weclapp:sync parties`.
* `weclapp:sync` and `weclapp:update` no longer accept `--isolated` and need a cache
  store that supports locks.
* A typed `update()` changes only the given fields unless `partial` is `false`.
* The raw `client()` refuses writes while writes are suppressed.

### Features

* Typed Weclapp client with mirror tables, sync and push
  ([#40](https://github.com/mindtwo/laravel-weclapp-api/pull/40)).
* Lazy collection reads one page at a time, single-page reads on request, and a dry
  run on delete.
* Partial `PUT` updates as the API spec documents them.

### Bug Fixes

* Retries resend only what is safe: a `POST` is never resent after a connection error
  or a `5xx`, while `GET`, `HEAD`, `PUT` and `DELETE` are; every method backs off
  exponentially on `429`.
* A response proxy never sends its request twice: it rethrows a failed send on every
  later access and refuses array-key writes.
* Collections page by id cursor and stop on an empty or bad page instead of returning
  a partial result.
* The sync streams records, keeps going when one entity fails, locks each entity per
  database across `weclapp:sync` and `weclapp:update`, and releases the lock when a
  run is stopped.
* Mirror columns are sized from the API spec, with relation keys indexed and
  amounts stored as `decimal(18,5)`.
