<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Php82\Rector\Class_\ReadOnlyClassRector;
use Rector\Set\ValueObject\SetList;
use Rector\ValueObject\PhpVersion;

return RectorConfig::configure()
    // the first-party surface only — the protoc Generated stubs are excluded
    // everywhere else (lint, PHPStan) and are never rewritten by tooling
    ->withPaths([
        __DIR__ . '/packages/contracts/src',
        __DIR__ . '/packages/client/src',
        __DIR__ . '/examples',
    ])
    ->withPhpVersion(PhpVersion::PHP_84)
    ->withSets([
        // the validator's core: dead code is architecture rot — unused
        // private members, unreachable branches, dead parameters
        SetList::DEAD_CODE,
        // type declarations the language could carry but don't — the same
        // strictness bar PHPStan max enforces, applied at the grammar level
        SetList::TYPE_DECLARATION,
        // language-level modernization up to the 8.4 floor (product spec):
        // one version-driven set (PHP 8.0→8.4 rules selected by the version)
        SetList::PHP_VERSION_BASED_SET,
    ])
    ->withSkip([
        // REJECTED by repo standard (CODING_STANDARDS rule 4, the 0009-gate
        // wording): value objects keep PER-PROPERTY readonly promotion — a
        // class-level `readonly` would churn the frozen contracts VOs and
        // contradicts the documented constructor style everywhere else
        ReadOnlyClassRector::class,
        // protoc-generated stubs — excluded everywhere else (lint, PHPStan)
        // and never rewritten by tooling
        __DIR__ . '/packages/client/src/Kurrent/Db/Generated',
        // frozen surface (ADR-0005): docblocks and signatures ship as-is;
        // grammar rewrites inside the frozen interface would churn the
        // published artifact for no behavior gain
        __DIR__ . '/packages/contracts/src/Kurrent/KurrentClientInterface.php',
    ]);
