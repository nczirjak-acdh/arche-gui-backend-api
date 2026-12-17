<?php

declare(strict_types=1);

namespace App\Service;

use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class ArcheConfigFile
{
    public const SOURCE = '/home/www-data/config/yaml/config-gui.yaml';

    public static function resolve(
        string $projectDir,
        string $source = self::SOURCE,
    ): string {
        $target = $projectDir . '/src/arche-config/config-gui.yaml';
        if (!is_file($source)) {
            if (!is_file($target)) {
                throw new RuntimeException("ARCHE configuration missing at both $source and $target.");
            }
            return $target;
        }

        $contents = file_get_contents($source);
        if ($contents === false || trim($contents) === '') {
            throw new RuntimeException("Cannot read a non-empty ARCHE configuration from $source.");
        }

        if (!is_file($target) || file_get_contents($target) !== $contents) {
            // Publish atomically so concurrent requests never parse a partial copy.
            (new Filesystem())->dumpFile($target, $contents);
        }

        return $target;
    }
}
