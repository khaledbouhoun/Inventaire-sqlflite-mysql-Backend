<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Production error 2: app/Http/Controllers/PointageController.php declared
 * "class ProductController" on the server (the file in Git is correct).
 * PSR-4 autoloading then loads the wrong class, or declares ProductController
 * twice. This test fails if any file under app/ declares a class, interface,
 * trait or enum whose name or namespace does not match its path.
 */
class ClassFileConsistencyTest extends TestCase
{
    public function test_every_class_matches_its_file_name_and_namespace(): void
    {
        $root = dirname(__DIR__, 2) . '/app';
        $problems = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($root) + 1);
            $expectedClass = $file->getBasename('.php');
            $expectedNs = 'App' . (dirname($relative) === '.' ? '' : '\\' . str_replace('/', '\\', dirname($relative)));

            $tokens = \PhpToken::tokenize(file_get_contents($file->getPathname()));
            $namespace = null;
            $declared = [];
            foreach ($tokens as $i => $t) {
                if ($t->is(T_NAMESPACE)) {
                    $namespace = '';
                    for ($j = $i + 1; isset($tokens[$j]) && $tokens[$j]->text !== ';' && $tokens[$j]->text !== '{'; $j++) {
                        $namespace .= trim($tokens[$j]->text);
                    }
                }
                if ($t->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                    $prev = $i - 1;
                    while ($prev >= 0 && $tokens[$prev]->is(T_WHITESPACE)) {
                        $prev--;
                    }
                    if ($prev >= 0 && ($tokens[$prev]->is(T_DOUBLE_COLON) || $tokens[$prev]->is(T_NEW))) {
                        continue; // Foo::class, new class
                    }
                    for ($j = $i + 1; isset($tokens[$j]); $j++) {
                        if ($tokens[$j]->is(T_STRING)) {
                            $declared[] = $tokens[$j]->text;
                            break;
                        }
                        if (!$tokens[$j]->is(T_WHITESPACE)) {
                            break;
                        }
                    }
                }
            }
            if ($declared !== [$expectedClass]) {
                $problems[] = "{$relative}: declares [" . implode(', ', $declared) . "], expected {$expectedClass}";
            }
            if ($namespace !== $expectedNs) {
                $problems[] = "{$relative}: namespace {$namespace}, expected {$expectedNs}";
            }
        }

        $this->assertSame([], $problems);
    }
}
