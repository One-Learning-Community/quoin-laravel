<?php

declare(strict_types=1);

namespace Quoin\Laravel\Tests\Feature;

use Quoin\Laravel\Tests\Support\ReadsStructure;
use Quoin\Laravel\Tests\TestCase;

/** The tagged config key's cases that need no tagging support in php-pdf, so they run with any release. */
final class TaggedConfigTest extends TestCase
{
    use ReadsStructure;

    public function test_untagged_by_default(): void
    {
        $this->assertFalse(self::isTagged($this->document()->pdf()->toString()));
    }

    public function test_an_invalid_config_value_is_rejected(): void
    {
        config(['quoin.tagged' => 'yes']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid quoin.tagged');
        $this->document()->pdf()->toString();
    }
}
