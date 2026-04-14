<?php

declare(strict_types=1);

namespace Kalimeraa\GrumPHPTranslationChecker\Tests;

use Kalimeraa\GrumPHPTranslationChecker\Parser\LangFileParser;
use PHPUnit\Framework\TestCase;

class LangFileParserTest extends TestCase
{
    private LangFileParser $parser;
    private string $fixturesPath;

    protected function setUp(): void
    {
        $this->parser = new LangFileParser();
        $this->fixturesPath = __DIR__ . '/fixtures/lang';
    }

    public function test_get_locales(): void
    {
        $locales = $this->parser->getLocales($this->fixturesPath);

        $this->assertContains('en', $locales);
        $this->assertContains('tr', $locales);
        $this->assertContains('de', $locales);
    }

    public function test_get_locales_returns_empty_for_invalid_path(): void
    {
        $locales = $this->parser->getLocales('/nonexistent/path');

        $this->assertEmpty($locales);
    }

    public function test_get_lang_files(): void
    {
        $files = $this->parser->getLangFiles($this->fixturesPath, 'en');

        $this->assertContains('general', $files);
        $this->assertContains('duplicates', $files);
    }

    public function test_get_keys_from_file(): void
    {
        $keys = $this->parser->getKeysFromFile($this->fixturesPath . '/en/general.php');

        $this->assertContains('welcome', $keys);
        $this->assertContains('login', $keys);
        $this->assertContains('password.reset', $keys);
        $this->assertContains('password.confirm', $keys);
    }

    public function test_get_keys_from_nonexistent_file(): void
    {
        $keys = $this->parser->getKeysFromFile('/nonexistent/file.php');

        $this->assertEmpty($keys);
    }

    public function test_find_duplicate_keys(): void
    {
        $duplicates = $this->parser->findDuplicateKeys($this->fixturesPath . '/en/duplicates.php');

        $this->assertArrayHasKey('name', $duplicates);
        $this->assertArrayHasKey('email', $duplicates);
        $this->assertEquals(2, $duplicates['name']);
        $this->assertEquals(2, $duplicates['email']);
        $this->assertArrayNotHasKey('phone', $duplicates);
    }

    public function test_find_duplicate_keys_returns_empty_for_clean_file(): void
    {
        $duplicates = $this->parser->findDuplicateKeys($this->fixturesPath . '/en/general.php');

        $this->assertEmpty($duplicates);
    }

    public function test_find_missing_keys(): void
    {
        $missing = $this->parser->findMissingKeys($this->fixturesPath, 'en');

        // TR is missing settings, profile, password.reset, password.confirm
        $this->assertArrayHasKey('tr', $missing);
        $this->assertArrayHasKey('general', $missing['tr']);
        $this->assertContains('settings', $missing['tr']['general']);
        $this->assertContains('profile', $missing['tr']['general']);
        $this->assertContains('password.reset', $missing['tr']['general']);
        $this->assertContains('password.confirm', $missing['tr']['general']);

        // DE has all general.php keys
        $this->assertFalse(isset($missing['de']['general']));
    }

    public function test_find_missing_keys_with_ignore(): void
    {
        $missing = $this->parser->findMissingKeys($this->fixturesPath, 'en', ['settings', 'profile']);

        $this->assertArrayHasKey('tr', $missing);
        $this->assertNotContains('settings', $missing['tr']['general']);
        $this->assertNotContains('profile', $missing['tr']['general']);
        // password keys should still be missing
        $this->assertContains('password.reset', $missing['tr']['general']);
    }

    public function test_find_all_duplicate_keys(): void
    {
        $duplicates = $this->parser->findAllDuplicateKeys($this->fixturesPath);

        $this->assertArrayHasKey('en', $duplicates);
        $this->assertArrayHasKey('duplicates', $duplicates['en']);
    }

    public function test_recursive_merge(): void
    {
        $base = [
            'a' => 'A',
            'b' => 'B',
            'nested' => [
                'x' => 'X',
                'y' => 'Y',
            ],
        ];

        $locale = [
            'a' => 'Translated A',
            'nested' => [
                'x' => 'Translated X',
            ],
        ];

        $merged = $this->parser->recursiveMerge($base, $locale);

        $this->assertEquals('Translated A', $merged['a']);
        $this->assertEquals('B', $merged['b']); // Added from base
        $this->assertEquals('Translated X', $merged['nested']['x']);
        $this->assertEquals('Y', $merged['nested']['y']); // Added from base
    }

    public function test_count_diff(): void
    {
        $base = ['a' => '1', 'b' => '2', 'c' => ['x' => '3', 'y' => '4']];
        $locale = ['a' => '1'];

        $count = $this->parser->countDiff($base, $locale);

        $this->assertEquals(3, $count); // b, c.x, c.y
    }

    public function test_sync_missing_keys(): void
    {
        // Copy fixtures to temp dir for sync test
        $tempDir = sys_get_temp_dir() . '/lang_test_' . uniqid();
        $this->copyDir($this->fixturesPath, $tempDir);

        $parser = new LangFileParser();
        $added = $parser->syncMissingKeys($tempDir, 'en');

        $this->assertGreaterThan(0, $added);

        // Verify TR now has all keys
        $missing = $parser->findMissingKeys($tempDir, 'en');
        $this->assertEmpty($missing['tr']['general'] ?? []);

        // Cleanup
        $this->removeDir($tempDir);
    }

    public function test_write_and_read_file(): void
    {
        $tempFile = sys_get_temp_dir() . '/lang_write_test_' . uniqid() . '.php';

        $data = [
            'hello' => 'world',
            'nested' => ['a' => 'b'],
        ];

        $this->parser->writeFile($tempFile, $data);

        $this->assertFileExists($tempFile);

        $loaded = $this->parser->loadFileData($tempFile);
        $this->assertEquals('world', $loaded['hello']);
        $this->assertEquals('b', $loaded['nested']['a']);

        unlink($tempFile);
    }

    private function copyDir(string $src, string $dst): void
    {
        mkdir($dst, 0755, true);

        foreach (scandir($src) as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }

            $srcPath = $src . '/' . $file;
            $dstPath = $dst . '/' . $file;

            if (is_dir($srcPath)) {
                $this->copyDir($srcPath, $dstPath);
            } else {
                copy($srcPath, $dstPath);
            }
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }

            $path = $dir . '/' . $file;

            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
