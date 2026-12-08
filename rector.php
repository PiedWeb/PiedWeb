<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Core\Configuration\Option;
use Rector\Core\ValueObject\PhpVersion;
use Rector\Set\ValueObject\LevelSetList;
use Rector\Set\ValueObject\SetList;

return static function (RectorConfig $rectorConfig): void {
    $rectorConfig->parallel();

    $composerConfig = \Safe\json_decode(\Safe\file_get_contents('composer.json'), true);
    /** @var list<string> */
    $paths = array_merge(
        array_values($composerConfig['autoload']['psr-4']), // @phpstan-ignore-line
        array_values($composerConfig['autoload-dev']['psr-4']) // @phpstan-ignore-line
    );
    $rectorConfig->paths(array_map(
        static function (string $path) { return __DIR__.'/'.$path; },
        $paths
    ));

    $skip = [__DIR__.'packages/*/var/*'];
    $flipTypeRule = 'Rector\\CodeQuality\\Rector\\Identical\\FlipTypeControlToUseExclusiveTypeRector';
    if (class_exists($flipTypeRule)) {
        $skip[] = $flipTypeRule;
    }
    $rectorConfig->skip($skip);

    // $parameters->rule(Option::PHP_VERSION_FEATURES, PhpVersion::PHP_80);
    // $containerConfigurator->import(SetList::PHP_80);
    $rectorConfig->sets([
        SetList::CODE_QUALITY,
        LevelSetList::UP_TO_PHP_80,
        LevelSetList::UP_TO_PHP_81,
        SetList::CODING_STYLE,
        SetList::TYPE_DECLARATION,
        // SetList::DEAD_CODE,
        /*
        SetList::NAMING,
        SetList::PRIVATIZATION,
        */
    ]);

    // Recent Rector releases include these rules in CODE_QUALITY.
    $earlyReturnSet = SetList::class.'::EARLY_RETURN';
    $earlyReturnSetPath = defined($earlyReturnSet) ? constant($earlyReturnSet) : null;
    if (is_string($earlyReturnSetPath)) {
        $rectorConfig->sets([$earlyReturnSetPath]);
    }
};
