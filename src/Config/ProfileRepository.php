<?php

declare(strict_types=1);

namespace SfDupeScan\Config;

use JsonException;
use NoDiscard;
use RuntimeException;

/**
 * Persists and reloads ScanConfig rule profiles as JSON files (and supports loading JSON or YAML paths).
 */
final readonly class ProfileRepository
{
    public function __construct(
        private string $profilesDirectory,
    ) {
    }

    /**
     * List all saved profiles in the repository directory.
     *
     * @return list<array{slug: string, name: string, description: string, object_type: string, custom_rule_count: int, config: array<string, mixed>}>
     */
    #[NoDiscard]
    public function listProfiles(): array
    {
        if (!is_dir($this->profilesDirectory)) {
            return [];
        }

        $files = glob($this->profilesDirectory . DIRECTORY_SEPARATOR . '*.json');
        if ($files === false) {
            return [];
        }

        sort($files);
        $profiles = [];

        foreach ($files as $file) {
            $slug = pathinfo($file, PATHINFO_FILENAME);
            try {
                $config = $this->loadFromPath($file);
                $profiles[] = [
                    'slug' => $slug,
                    'name' => $config->name,
                    'description' => $config->description,
                    'object_type' => $config->objectType->value,
                    'custom_rule_count' => count($config->customRules),
                    'config' => $config->toArray(),
                ];
            } catch (RuntimeException) {
                // Ignore corrupt profile files during listing
            }
        }

        return $profiles;
    }

    #[NoDiscard]
    public function loadBySlug(string $slug): ScanConfig
    {
        $safeSlug = self::sanitizeSlug($slug);
        $path = $this->profilesDirectory . DIRECTORY_SEPARATOR . $safeSlug . '.json';

        if (!is_file($path)) {
            throw new RuntimeException(sprintf('Rule profile "%s" not found.', $safeSlug));
        }

        return $this->loadFromPath($path);
    }

    #[NoDiscard]
    public function loadFromPath(string $path): ScanConfig
    {
        if (!is_file($path)) {
            throw new RuntimeException(sprintf('Profile file does not exist: %s', $path));
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException(sprintf('Failed reading profile file: %s', $path));
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === 'yaml' || $ext === 'yml') {
            $decoded = SimpleYamlParser::parse($raw);

            return ScanConfig::fromArray($decoded);
        }

        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(sprintf('Invalid JSON in profile "%s": %s', $path, $e->getMessage()), 0, $e);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException(sprintf('Profile "%s" must contain a JSON object.', $path));
        }

        /** @var array<string, mixed> $decoded */
        return ScanConfig::fromArray($decoded);
    }

    /**
     * Save a ScanConfig profile as JSON and return the sanitized slug.
     */
    #[NoDiscard]
    public function save(string $slugOrName, ScanConfig $config): string
    {
        if (!is_dir($this->profilesDirectory) && !mkdir($this->profilesDirectory, 0775, true) && !is_dir($this->profilesDirectory)) {
            throw new RuntimeException(sprintf('Unable to create profiles directory: %s', $this->profilesDirectory));
        }

        $slug = self::sanitizeSlug($slugOrName);
        $path = $this->profilesDirectory . DIRECTORY_SEPARATOR . $slug . '.json';

        try {
            $json = json_encode($config->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Failed to encode profile JSON: ' . $e->getMessage(), 0, $e);
        }

        if (file_put_contents($path, $json . "\n", LOCK_EX) === false) {
            throw new RuntimeException(sprintf('Failed to write profile file: %s', $path));
        }

        return $slug;
    }

    public function delete(string $slug): bool
    {
        $safeSlug = self::sanitizeSlug($slug);
        $path = $this->profilesDirectory . DIRECTORY_SEPARATOR . $safeSlug . '.json';

        if (!is_file($path)) {
            return false;
        }

        return unlink($path);
    }

    #[NoDiscard]
    public static function sanitizeSlug(string $input): string
    {
        $slug = $input
            |> trim(...)
            |> strtolower(...)
            |> (static fn (string $s): string => preg_replace('/[^a-z0-9_-]+/', '-', $s) ?? $s)
            |> (static fn (string $s): string => trim($s, '-_'));

        if ($slug === '') {
            throw new RuntimeException('Profile slug must contain at least one alphanumeric character.');
        }

        return substr($slug, 0, 64);
    }
}
