<?php

declare(strict_types=1);

use PhpCsFixer\Fixer\ClassNotation\FinalClassFixer;
use PhpCsFixer\Fixer\FunctionNotation\NoUnreachableDefaultArgumentValueFixer;
use PhpCsFixer\Fixer\Strict\DeclareStrictTypesFixer;
use PhpCsFixer\Fixer\Strict\StrictComparisonFixer;
use PhpCsFixer\Fixer\Strict\StrictParamFixer;
use PhpCsFixer\Fixer\StringNotation\NoTrailingWhitespaceInStringFixer;
use Symplify\EasyCodingStandard\Config\ECSConfig;

return ECSConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/app',
        __DIR__ . '/tests',
        __DIR__ . '/database/migrations',
        __DIR__ . '/tools',
        __DIR__ . '/bootstrap/app.php',
        __DIR__ . '/bootstrap/providers.php',
        __DIR__ . '/config',
        __DIR__ . '/routes',
        __DIR__ . '/ecs.php',
    ])
    ->withPreparedSets(
        psr12: true,
        perCs: true,
        common: true,
        cleanCode: true,
        standaloneLine: true,
    )
    // Risky fixers of PER-CS 3.0 (PERCS30RiskySet proxies to PSR-12 risky) are not exposed by ECS.
    ->withRules([
        NoTrailingWhitespaceInStringFixer::class,
        NoUnreachableDefaultArgumentValueFixer::class,
        DeclareStrictTypesFixer::class,
        StrictComparisonFixer::class,
        StrictParamFixer::class,
        FinalClassFixer::class,
    ]);
