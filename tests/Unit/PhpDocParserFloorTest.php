<?php

declare(strict_types=1);

use Composer\InstalledVersions;

/*
 * PHPStan reads phpdoc nodes with the application's phpdoc-parser once core has loaded any of it, and a copy older
 * than the one PHPStan was built with lacks what it reads: 2.5 under PHPStan 2.4 failed every action. So the
 * engine's own floor has to reach the minor the installed PHPStan bundles. The CI legs that resolve the newest
 * PHPStan are what make a new minor's bundle fail here.
 */
it('requires a phpdoc-parser no older than the one the installed PHPStan bundles', function (): void {
    $phar = 'phar://'.InstalledVersions::getInstallPath('phpstan/phpstan').'/phpstan.phar';
    $bundled = (require $phar.'/vendor/composer/installed.php')['versions']['phpstan/phpdoc-parser']['version'];

    $require = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, 512, JSON_THROW_ON_ERROR)['require'];
    expect(preg_match('/^\^(\d+\.\d+)$/', $require['phpstan/phpdoc-parser'], $floor))->toBe(1)
        ->and($bundled)->toMatch('/^2\.\d+\./')
        ->and(version_compare($floor[1], implode('.', array_slice(explode('.', $bundled), 0, 2)), '>='))->toBeTrue(
            "PHPStan bundles phpdoc-parser {$bundled}; raise the engine's floor to match.",
        );
});
