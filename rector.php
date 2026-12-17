<?php

use Rector\Config\RectorConfig;
use Rector\ValueObject\PhpVersion;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/src', __DIR__.'/tests', __DIR__.'/database', __DIR__.'/routes', __DIR__.'/config'])
    ->withPhpVersion(PhpVersion::PHP_84)
    ->withPhpSets(php84: true);
