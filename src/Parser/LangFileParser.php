<?php

declare(strict_types=1);

namespace Kalimeraa\GrumPHPTranslationChecker\Parser;

class LangFileParser
{
    /**
     * Get all locale directories in the lang path.
     *
     * @return string[]
     */
    public function getLocales(string $langPath): array
    {
        if (!is_dir($langPath)) {
            return [];
        }

        $locales = [];

        foreach (scandir($langPath) as $dir) {
            if ($dir === '.' || $dir === '..') {
                continue;
            }

            if (is_dir($langPath . '/' . $dir)) {
                $locales[] = $dir;
            }
        }

        sort($locales);

        return $locales;
    }

    /**
     * Get all PHP language files for a given locale.
     *
     * @return string[]
     */
    public function getLangFiles(string $langPath, string $locale): array
    {
        $dir = $langPath . '/' . $locale;

        if (!is_dir($dir)) {
            return [];
        }

        $files = [];

        foreach (scandir($dir) as $file) {
            if (pathinfo($file, PATHINFO_EXTENSION) === 'php') {
                $files[] = pathinfo($file, PATHINFO_FILENAME);
            }
        }

        sort($files);

        return $files;
    }

    /**
     * Get all keys from a language file as a flat list using dot notation.
     *
     * @return string[]
     */
    public function getKeysFromFile(string $filePath): array
    {
        if (!file_exists($filePath)) {
            return [];
        }

        $data = require $filePath;

        if (!is_array($data)) {
            return [];
        }

        return $this->flattenKeys($data);
    }

    /**
     * Find duplicate keys in a language file by parsing raw text.
     * PHP's require silently overwrites duplicate keys, so raw text parsing is needed.
     *
     * @return array<string, int> key => occurrence count (only keys with count > 1)
     */
    public function findDuplicateKeys(string $filePath): array
    {
        if (!file_exists($filePath)) {
            return [];
        }

        $content = file_get_contents($filePath);

        preg_match_all("/^\s*'([^']+)'\s*=>/m", $content, $matches);

        if (empty($matches[1])) {
            return [];
        }

        $keyCounts = array_count_values($matches[1]);

        return array_filter($keyCounts, fn (int $count) => $count > 1);
    }

    /**
     * Find all missing keys across all locales compared to the base language.
     *
     * @param string[] $ignoreKeys Keys to skip during comparison
     * @return array<string, array<string, string[]>> [locale => [file => [missing keys]]]
     */
    public function findMissingKeys(string $langPath, string $baseLang, array $ignoreKeys = []): array
    {
        $locales = $this->getLocales($langPath);
        $baseFiles = $this->getLangFiles($langPath, $baseLang);
        $missing = [];

        foreach ($baseFiles as $fileName) {
            $baseKeys = $this->getKeysFromFile($langPath . '/' . $baseLang . '/' . $fileName . '.php');

            if (!empty($ignoreKeys)) {
                $baseKeys = array_diff($baseKeys, $ignoreKeys);
            }

            if (empty($baseKeys)) {
                continue;
            }

            foreach ($locales as $locale) {
                if ($locale === $baseLang) {
                    continue;
                }

                $localeFile = $langPath . '/' . $locale . '/' . $fileName . '.php';

                if (!file_exists($localeFile)) {
                    $missing[$locale][$fileName] = $baseKeys;
                    continue;
                }

                $localeKeys = $this->getKeysFromFile($localeFile);
                $missingKeys = array_diff($baseKeys, $localeKeys);

                if (!empty($missingKeys)) {
                    $missing[$locale][$fileName] = array_values($missingKeys);
                }
            }
        }

        return $missing;
    }

    /**
     * Find all duplicate keys across all locales.
     *
     * @return array<string, array<string, array<string, int>>> [locale => [file => [key => count]]]
     */
    public function findAllDuplicateKeys(string $langPath): array
    {
        $locales = $this->getLocales($langPath);
        $duplicates = [];

        foreach ($locales as $locale) {
            $files = $this->getLangFiles($langPath, $locale);

            foreach ($files as $fileName) {
                $filePath = $langPath . '/' . $locale . '/' . $fileName . '.php';
                $fileDuplicates = $this->findDuplicateKeys($filePath);

                if (!empty($fileDuplicates)) {
                    $duplicates[$locale][$fileName] = $fileDuplicates;
                }
            }
        }

        return $duplicates;
    }

    /**
     * Sync missing keys from base language to all other locales.
     * Existing translations are not modified.
     *
     * @return int Number of keys added
     */
    public function syncMissingKeys(string $langPath, string $baseLang): int
    {
        $locales = $this->getLocales($langPath);
        $baseFiles = $this->getLangFiles($langPath, $baseLang);
        $totalAdded = 0;

        foreach ($baseFiles as $fileName) {
            $baseFilePath = $langPath . '/' . $baseLang . '/' . $fileName . '.php';
            $baseData = $this->loadFileData($baseFilePath);

            if (empty($baseData)) {
                continue;
            }

            foreach ($locales as $locale) {
                if ($locale === $baseLang) {
                    continue;
                }

                $localeFilePath = $langPath . '/' . $locale . '/' . $fileName . '.php';

                if (!file_exists($localeFilePath)) {
                    $this->writeFile($localeFilePath, $baseData);
                    $totalAdded += count($baseData, COUNT_RECURSIVE);
                    continue;
                }

                $localeData = $this->loadFileData($localeFilePath);
                $merged = $this->recursiveMerge($baseData, $localeData);
                $addedCount = $this->countDiff($baseData, $localeData);

                if ($addedCount > 0) {
                    $this->writeFile($localeFilePath, $merged);
                    $totalAdded += $addedCount;
                }
            }
        }

        return $totalAdded;
    }

    /**
     * Load a PHP language file and return its array data.
     */
    public function loadFileData(string $filePath): array
    {
        if (!file_exists($filePath)) {
            return [];
        }

        $data = require $filePath;

        return is_array($data) ? $data : [];
    }

    /**
     * Recursively merge base array into locale array.
     * Only adds missing keys — existing translations are preserved.
     */
    public function recursiveMerge(array $base, array $locale): array
    {
        foreach ($base as $key => $value) {
            if (!array_key_exists($key, $locale)) {
                $locale[$key] = $value;
            } elseif (is_array($value) && is_array($locale[$key])) {
                $locale[$key] = $this->recursiveMerge($value, $locale[$key]);
            }
        }

        return $locale;
    }

    /**
     * Count the number of missing keys between base and locale arrays (recursive).
     */
    public function countDiff(array $base, array $locale): int
    {
        $count = 0;

        foreach ($base as $key => $value) {
            if (!array_key_exists($key, $locale)) {
                $count += is_array($value) ? count($value, COUNT_RECURSIVE) : 1;
            } elseif (is_array($value) && is_array($locale[$key])) {
                $count += $this->countDiff($value, $locale[$key]);
            }
        }

        return $count;
    }

    /**
     * Write an array as a PHP language file.
     */
    public function writeFile(string $path, array $data): void
    {
        $dir = dirname($path);

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $content = "<?php\n\nreturn " . $this->arrayToString($data) . ";\n";
        file_put_contents($path, $content);
    }

    /**
     * Flatten a nested array into dot-notation keys.
     *
     * @return string[]
     */
    private function flattenKeys(array $array, string $prefix = ''): array
    {
        $keys = [];

        foreach ($array as $key => $value) {
            $fullKey = $prefix ? "{$prefix}.{$key}" : (string) $key;

            if (is_array($value)) {
                $keys = array_merge($keys, $this->flattenKeys($value, $fullKey));
            } else {
                $keys[] = $fullKey;
            }
        }

        return $keys;
    }

    /**
     * Convert an array to a readable PHP string representation.
     */
    private function arrayToString(array $array, int $indent = 1): string
    {
        $lines = ["[\n"];
        $pad = str_repeat('    ', $indent);

        foreach ($array as $key => $value) {
            $exportedKey = var_export($key, true);

            if (is_array($value)) {
                $lines[] = "{$pad}{$exportedKey} => " . $this->arrayToString($value, $indent + 1) . ",\n";
            } else {
                $exportedValue = var_export($value, true);
                $lines[] = "{$pad}{$exportedKey} => {$exportedValue},\n";
            }
        }

        $closePad = str_repeat('    ', $indent - 1);
        $lines[] = "{$closePad}]";

        return implode('', $lines);
    }
}
