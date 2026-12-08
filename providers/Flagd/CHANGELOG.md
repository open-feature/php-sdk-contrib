# Changelog

## [2.1.0](https://github.com/open-feature/php-sdk-contrib/compare/open-feature/flagd-provider-2.0.0...open-feature/flagd-provider-2.1.0) (2026-12-08)


### Features

* Generic OFREP Provider with Bulk Eval support ([#240](https://github.com/open-feature/php-sdk-contrib/issues/240)) ([27d4d07](https://github.com/open-feature/php-sdk-contrib/commit/27d4d070f386cab72537a724cbe1099ae11fe0b0))

## [2.0.0](https://github.com/open-feature/php-sdk-contrib/compare/open-feature/flagd-provider-1.1.1...open-feature/flagd-provider-2.0.0) (2026-08-17)


### ⚠ BREAKING CHANGES

* **flagd:** migrate to `flagd.evaluation.v2` API (requires flagd `v0.16.0+`) ([#176](https://github.com/open-feature/php-sdk-contrib/issues/176))

### Features

* **flagd:** migrate to `flagd.evaluation.v2` API (requires flagd `v0.16.0+`) ([#176](https://github.com/open-feature/php-sdk-contrib/issues/176)) ([8880514](https://github.com/open-feature/php-sdk-contrib/commit/8880514707ab8c8d260ba9baceb1757170f6b260))

## [1.1.1](https://github.com/open-feature/php-sdk-contrib/compare/open-feature/flagd-provider-1.1.0...open-feature/flagd-provider-1.1.1) (2026-07-20)


### Bug Fixes

* **flagd:** fall back to caller default for DISABLED flag evaluations ([#172](https://github.com/open-feature/php-sdk-contrib/issues/172)) ([05e86bb](https://github.com/open-feature/php-sdk-contrib/commit/05e86bb3665368054d802ed0715c8ea8cbfb1aff))

## [1.1.0](https://github.com/open-feature/php-sdk-contrib/compare/open-feature/flagd-provider-1.0.0...open-feature/flagd-provider-1.1.0) (2025-12-23)


### Features

* Support trailing dot in flagd host ([#133](https://github.com/open-feature/php-sdk-contrib/issues/133)) ([2927c52](https://github.com/open-feature/php-sdk-contrib/commit/2927c528fc688a9b5e38e95130999fc398989643))

## [1.0.0](https://github.com/open-feature/php-sdk-contrib/compare/open-feature/flagd-provider-v1.0.0...open-feature/flagd-provider-1.0.0) (2024-09-04)


### ⚠ BREAKING CHANGES

* reset release-please ([#39](https://github.com/open-feature/php-sdk-contrib/issues/39))

### Features

* deprecate php 7 ([#59](https://github.com/open-feature/php-sdk-contrib/issues/59)) ([d028e6d](https://github.com/open-feature/php-sdk-contrib/commit/d028e6d7741d07b7edef21b43b249fdb2d18d8f2))
* **flagd:** support newer psr/log ([bf6f449](https://github.com/open-feature/php-sdk-contrib/commit/bf6f449ea790c0021698d33ebb59fab576e23341))
* otel hook ([#22](https://github.com/open-feature/php-sdk-contrib/issues/22)) ([be3f1e9](https://github.com/open-feature/php-sdk-contrib/commit/be3f1e9ed37dee4bbce8e3701e4693c1b949c398))
* **otel-hook:** autoload registration of otel hook ([#25](https://github.com/open-feature/php-sdk-contrib/issues/25)) ([789a95c](https://github.com/open-feature/php-sdk-contrib/commit/789a95c47bc278b333bf8b241b0e342baa27acc5))


### Bug Fixes

* declaration for provider name ([#105](https://github.com/open-feature/php-sdk-contrib/issues/105)) ([42919fd](https://github.com/open-feature/php-sdk-contrib/commit/42919fdb8a2d3992ac529ddd7e90d6b99b340732))
* **deps:** update dependency psr/http-message to v2 ([#72](https://github.com/open-feature/php-sdk-contrib/issues/72)) ([bb18c04](https://github.com/open-feature/php-sdk-contrib/commit/bb18c04af7280c71c013d5a2e11903506b815f8b))
* flagd documentation ([#83](https://github.com/open-feature/php-sdk-contrib/issues/83)) ([684367c](https://github.com/open-feature/php-sdk-contrib/commit/684367cd14b6b55cded5accdc5b92eb00986404c))


### Miscellaneous Chores

* reset release-please ([#39](https://github.com/open-feature/php-sdk-contrib/issues/39)) ([b452080](https://github.com/open-feature/php-sdk-contrib/commit/b452080443d837c66b554b1bb1a07cadba5a152a))

## [0.4.0](https://github.com/open-feature/php-sdk-contrib/compare/open-feature/flagd-provider-0.4.0...open-feature/flagd-provider-0.4.0) (2023-02-12)


### Features

* deprecate php 7 ([#59](https://github.com/open-feature/php-sdk-contrib/issues/59)) ([d028e6d](https://github.com/open-feature/php-sdk-contrib/commit/d028e6d7741d07b7edef21b43b249fdb2d18d8f2))

## 0.4.0 (2023-01-09)


### ⚠ BREAKING CHANGES

* reset release-please ([#39](https://github.com/open-feature/php-sdk-contrib/issues/39))

### Features

* otel hook ([#22](https://github.com/open-feature/php-sdk-contrib/issues/22)) ([be3f1e9](https://github.com/open-feature/php-sdk-contrib/commit/be3f1e9ed37dee4bbce8e3701e4693c1b949c398))
* **otel-hook:** autoload registration of otel hook ([#25](https://github.com/open-feature/php-sdk-contrib/issues/25)) ([789a95c](https://github.com/open-feature/php-sdk-contrib/commit/789a95c47bc278b333bf8b241b0e342baa27acc5))


### Miscellaneous Chores

* reset release-please ([#39](https://github.com/open-feature/php-sdk-contrib/issues/39)) ([b452080](https://github.com/open-feature/php-sdk-contrib/commit/b452080443d837c66b554b1bb1a07cadba5a152a))
