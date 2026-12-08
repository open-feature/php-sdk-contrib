# OpenFeature OFREP Provider for PHP

An [OpenFeature](https://openfeature.dev) provider for feature flag services that implement the
[OpenFeature Remote Evaluation Protocol (OFREP)](https://github.com/open-feature/protocol), such as
[flagd](https://flagd.dev), [GO Feature Flag](https://gofeatureflag.org) and [Flipt](https://www.flipt.io).

> [!IMPORTANT]
> Server-Sent Events (SSE) and polling are not supported. PHP is stateless: each request starts with a new provider,
> so there is no long-lived cache to keep up to date.

## Installation

```shell
composer require open-feature/ofrep-provider
```

## Usage

```php
use OpenFeature\OpenFeatureAPI;
use OpenFeature\Providers\Ofrep\OfrepConfig;
use OpenFeature\Providers\Ofrep\OfrepProvider;
use OpenFeature\implementation\flags\Attributes;
use OpenFeature\implementation\flags\EvaluationContext;

$api = OpenFeatureAPI::getInstance();
$api->setProvider(new OfrepProvider(new OfrepConfig(
    'https://flags.example.com',
    bearerToken: getenv('FLAGS_TOKEN') ?: null,
)));

$client = $api->getClient();
$enabled = $client->getBooleanValue(
    'new-checkout',
    false,
    new EvaluationContext('user-123', new Attributes(['email' => 'user@example.com'])),
);
```

## Evaluation modes

### Bulk (default)

The first evaluation for a context calls `POST /ofrep/v1/evaluate/flags`, which returns every flag. The provider caches
the result, and later evaluations with the same context use the cache. A page that checks ten flags for one user makes
one request. Each distinct context gets its own cache entry.

The cache lasts as long as the provider. Under PHP-FPM that is one request. In long-running workers such as Swoole or
RoadRunner, either call `$provider->clearCache()` at the start of each request, or set `cacheTtl`. When an entry expires,
the provider sends its `ETag` in `If-None-Match`, and a `304` keeps the cached flags.

### Single flag

With `bulkEvaluation: false`, each evaluation calls `POST /ofrep/v1/evaluate/flags/{key}` and nothing is cached. Use this
if the service has no bulk endpoint, or if evaluating every flag is expensive.

## Configuration

`OfrepConfig` takes named arguments. Invalid values throw `OpenFeature\Providers\Ofrep\exception\InvalidConfigException`.

| Option                | Type                               | Default  | Description                                                                             |
|-----------------------|------------------------------------|----------|-----------------------------------------------------------------------------------------|
| `baseUrl`             | `string`                           | required | URL of the service, without `/ofrep`. `http` or `https`, no query string or fragment.   |
| `headers`             | `array<string, string>`            | `[]`     | Headers sent with every request.                                                        |
| `headersFactory`      | `callable(): array<string,string>` | `null`   | Called before each request. Its headers override `headers`. Use it for rotating tokens. |
| `timeout`             | `float` (seconds)                  | `10.0`   | Request and connect timeout. Only applies to the default Guzzle client.                 |
| `bearerToken`         | `string`                           | `null`   | Sent as `Authorization: Bearer <token>`.                                                |
| `apiKey`              | `string`                           | `null`   | Sent as `X-API-Key: <key>`.                                                             |
| `httpClient`          | PSR-18 `ClientInterface`           | Guzzle   | Custom HTTP client. Set its timeout yourself.                                           |
| `requestFactory`      | PSR-17 `RequestFactoryInterface`   | Guzzle   | Custom request factory.                                                                 |
| `streamFactory`       | PSR-17 `StreamFactoryInterface`    | Guzzle   | Custom stream factory.                                                                  |
| `networkErrorBackoff` | `int` (seconds)                    | `5`      | How long to skip requests after a network failure. `0` turns it off.                    |
| `bulkEvaluation`      | `bool`                             | `true`   | Use the bulk endpoint and cache the results.                                            |
| `cacheTtl`            | `int` (seconds)                    | `0`      | How long a bulk result is cached. `0` means until the provider goes away.               |

The 10 second default timeout comes from the OFREP spec. A hanging service can hold up a page for that long, so consider
a lower value.

## Behavior

### Evaluation context

The request body contains the context attributes and the `targetingKey`. `DateTime` values are sent as RFC 3339 strings.
The targeting key is optional and is sent as given, even when empty. If the service needs one, it returns
`TARGETING_KEY_MISSING`.

### Types

Values are checked against the types in the OFREP spec. A value of the wrong type returns `TYPE_MISMATCH` and the default.

- Integer flags accept `3.0` but not `3.5`.
- Float flags accept whole numbers.
- Object flags accept JSON objects, not arrays such as `[1, 2]`. An empty `[]` counts as an empty object.

A flag with no `value` returns the default value with the service's reason and no error.

### Errors

Errors return the default value with reason `ERROR`.

| Response                                | Error code                              |
|-----------------------------------------|-----------------------------------------|
| `400`                                   | `errorCode` from the body, or `GENERAL` |
| bulk item with an `errorCode`           | `errorCode` from the item, or `GENERAL` |
| flag missing from a bulk response       | `FLAG_NOT_FOUND`                        |
| `404`, single flag                      | `FLAG_NOT_FOUND`                        |
| `404`, bulk (no bulk endpoint)          | `GENERAL`                               |
| `401`, `403`, `429`, other statuses     | `GENERAL`                               |
| network failure                         | `GENERAL`                               |
| flag without a string `key` or `reason` | `PARSE_ERROR`                           |
| single-flag response for another `key`  | `PARSE_ERROR`                           |

`errorDetails` and `metadata` from an error body are kept. A bad item in a bulk response only affects its own flag.

A context that can't be sent returns `INVALID_CONTEXT` without a request. Examples are values JSON can't encode, such as
`NAN`, arrays that reference themselves, and a `targetingKey` attribute that isn't a string when there is no targeting
key.

A failed bulk request is cached, so the other flags for that context fail without another request. Rate limits and
network failures are not cached.

### Rate limiting

After a `429`, the provider skips requests until the `Retry-After` time and returns the default value. The header can be
seconds, an RFC 3339 date or an HTTP date. Other values are ignored.

### Network failures

After a timeout or connection error, the provider skips requests for `networkErrorBackoff` seconds and returns the
default value straight away. A service that is down costs one timeout, not one per flag. This is not part of the OFREP
spec.

Neither back-off waits or retries, and both last only as long as the provider.

## Development

```shell
composer install
composer run test   # lint, static analysis, unit and integration tests
```
