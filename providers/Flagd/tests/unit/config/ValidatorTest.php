<?php

declare(strict_types=1);

namespace OpenFeature\Providers\Flagd\Test\unit\config;

use OpenFeature\Providers\Flagd\Test\TestCase;
use OpenFeature\Providers\Flagd\config\Validator;
use OpenFeature\Providers\Flagd\errors\InvalidConfigException;

class ValidatorTest extends TestCase
{
    public function testAcceptsRootedFqdnHostAsIs(): void
    {
        $config = Validator::validate(['host' => 'flagd.flagd.svc.cluster.local.']);

        $this->assertSame('flagd.flagd.svc.cluster.local.', $config->getHost());
    }

    public function testDefaultsHostWhenNotConfigured(): void
    {
        $config = Validator::validate([]);

        $this->assertSame('localhost', $config->getHost());
    }

    public function testThrowsOnInvalidHostInsteadOfDefaultingToLocalhost(): void
    {
        $this->expectException(InvalidConfigException::class);

        Validator::validate(['host' => 'not a host']);
    }

    public function testThrowsOnNonStringHost(): void
    {
        $this->expectException(InvalidConfigException::class);

        Validator::validate(['host' => 8013]);
    }
}
