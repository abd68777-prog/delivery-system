<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * SRS §7: all user-facing text lives in lang/ar, never inside the code.
 */
class NoArabicInCodeTest extends TestCase
{
    private const DIRECTORIES = ['app', 'bootstrap', 'config', 'routes'];

    #[Test]
    public function the_code_contains_no_arabic_text(): void
    {
        $root = dirname(__DIR__, 2);
        $offenders = [];

        foreach (self::DIRECTORIES as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$directory}"));

            foreach ($files as $file) {
                if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), 'bootstrap'.DIRECTORY_SEPARATOR.'cache')) {
                    continue;
                }

                foreach (file($file->getPathname()) ?: [] as $number => $line) {
                    if (preg_match('/\p{Arabic}/u', $line)) {
                        $offenders[] = substr($file->getPathname(), strlen($root) + 1).':'.($number + 1);
                    }
                }
            }
        }

        $this->assertSame([], $offenders, 'Move these texts to lang/ar: '.implode(', ', $offenders));
    }
}
