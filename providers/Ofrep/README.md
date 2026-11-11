# OpenFeature OFREP Provider for PHP

An [OpenFeature](https://openfeature.dev) provider for any feature flag service that implements the
[OpenFeature Remote Evaluation Protocol (OFREP)](https://github.com/open-feature/protocol), such as
[flagd](https://flagd.dev), [GO Feature Flag](https://gofeatureflag.org) or [Flipt](https://www.flipt.io).

PHP is a server-side SDK, so this provider follows the OFREP
[server-side (dynamic context) provider guideline](https://github.com/open-feature/protocol/blob/main/guideline/dynamic-context-provider.md).
Every flag evaluation is a single `POST {baseUrl}/ofrep/v1/evaluate/flags/{key}` request that carries the evaluation context. Nothing is cached.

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

## Configuration

All options are named constructor arguments of `OfrepConfig`. An invalid configuration throws
`OpenFeature\Providers\Ofrep\exception\InvalidConfigException`.

| Option           | Type                               | Default          | Description                                                                                                                 |
|------------------|------------------------------------|------------------|-----------------------------------------------------------------------------------------------------------------------------|
| `baseUrl`        | `string`                           | required         | Base URL of the OFREP service, without `/ofrep`. Must be `http` or `https`. It may include a path prefix.                     |
| `headers`        | `array<string, string>`            | `[]`             | Static headers sent with every request.                                                                                     |
| `headersFactory` | `callable(): array<string,string>` | `null`           | Called before every request. The headers it returns override static headers of the same name. Use it for rotating tokens.  |
| `timeout`        | `float` (seconds)                  | `10.0`           | Request and connect timeout for the default Guzzle client.                                                                  |
| `bearerToken`    | `string`                           | `null`           | Sent as `Authorization: Bearer <token>`.                                                                                    |
| `apiKey`         | `string`                           | `null`           | Sent as `X-API-Key: <key>`.                                                                                                 |
| `httpClient`     | PSR-18 `ClientInterface`           | Guzzle           | Custom HTTP client. **The `timeout` option does not apply to a custom client**, so configure the timeout on the client itself. |
| `requestFactory` | PSR-17 `RequestFactoryInterface`   | Guzzle           | Custom request factory.                                                                                                     |
| `streamFactory`  | PSR-17 `StreamFactoryInterface`    | Guzzle           | Custom stream factory.                                                                                                      |

## Behavior

- **Evaluation context:** the request body contains the context attributes and the `targetingKey`. `DateTime` values are sent
  as RFC 3339 strings. The provider does not require a targeting key; when one is needed, the service reports `TARGETING_KEY_MISSING`.
- **Types:** if the value's type does not match the requested flag type, the result is `TYPE_MISMATCH` and the default value.
  Integer flags reject fractional numbers. Float flags accept whole numbers.
- **Code defaults:** if a successful response has no `value`, the default value is returned with the service's reason, and no error is set.
- **Flag metadata:** boolean, string and number metadata from the response is exposed on the evaluation details.
- **Errors:** every error returns the default value with reason `ERROR`:

  | Response                         | Error code                                        |
  |----------------------------------|---------------------------------------------------|
  | `400`                            | the `errorCode` from the body (`GENERAL` if unknown) |
  | `401`, `403`                     | `GENERAL`                                         |
  | `404`                            | `FLAG_NOT_FOUND`                                  |
  | `429`                            | `GENERAL` (see rate limiting)                     |
  | other status, network failure    | `GENERAL`                                         |
  | malformed `200` body             | `PARSE_ERROR`                                     |

- **Rate limiting:** after a `429` with a `Retry-After` header, in seconds or as an HTTP date, the provider sends no
  requests until that time. Evaluations made in the meantime return the default value. This state belongs to the provider instance.
  Under PHP-FPM and similar runtimes, where each request builds a new provider, the state does not carry over between requests.

## Development

```shell
composer install
composer run test   # lint, static analysis, unit and integration tests
```
