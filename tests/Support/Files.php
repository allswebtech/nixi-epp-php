<?php

declare(strict_types=1);

namespace AllsWeb\NixiEpp\Tests\Support;

final class Files
{
    public static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    public static function tempDir(string $label): string
    {
        $dir = Certs::dir() . '/' . $label . '-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        return $dir;
    }
}
