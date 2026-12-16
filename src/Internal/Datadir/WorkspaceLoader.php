<?php

declare(strict_types=1);

namespace Quonfig\Internal\Datadir;

use Psr\Log\LoggerInterface;
use Quonfig\Exception\InvalidEnvironmentError;
use Quonfig\Exception\MissingEnvironmentError;
use Quonfig\Exception\QuonfigException;
use Quonfig\Internal\Envelope\Config;
use Quonfig\Internal\Envelope\ConfigEnvelope;
use Quonfig\Internal\Envelope\InvalidEnvelope;
use Quonfig\Internal\Envelope\Meta;

/**
 * Builds an envelope from a workspace directory (QUONFIG_DIR, `qfg pull
 * --dir`), a port of sdk-go workspace_loader.go.
 *
 * @internal
 */
final class WorkspaceLoader
{
    /**
     * Subdirectories whose JSON files are configs. schemas/ is left out: it
     * holds raw JSON Schema documents. secrets/ MUST stay last: the last
     * document per key wins, so a secret shadows a same-key document left in
     * configs/ during the move to qf1 (qf1 spec 13.7).
     */
    private const SUBDIRECTORIES = ['configs', 'feature-flags', 'segments', 'log-levels', 'secrets'];

    private const SECRETS = 'secrets';

    private function __construct() {}

    /**
     * @param string|null $environment the environment option or QUONFIG_ENVIRONMENT
     *
     * @throws MissingEnvironmentError when no environment is given
     * @throws InvalidEnvironmentError when the workspace does not declare it
     * @throws QuonfigException   when no document loads at all
     */
    public static function load(string $dir, ?string $environment, LoggerInterface $logger): ConfigEnvelope
    {
        [$documents, $errors] = self::readDocuments($dir);
        if ($documents === [] && $errors !== []) {
            throw new QuonfigException('failed to load any workspace configs from ' . $dir . ': ' . implode('; ', $errors));
        }

        $env = self::resolveEnvironment($dir, $environment, array_map(static fn(array $d): mixed => $d[1], $documents));

        $configs = [];
        foreach ($documents as [$path, $raw, $isSecret]) {
            try {
                $cfg = Config::decodeWorkspaceDocument($raw, $env, $isSecret);
            } catch (InvalidEnvelope $e) {
                // Never the value: only the decoder's reason, which never quotes one.
                $errors[] = "parse {$path}: {$e->getMessage()}";
                continue;
            }
            $configs[$cfg->key] = $cfg;
        }
        if ($configs === [] && $errors !== []) {
            throw new QuonfigException('failed to load any workspace configs from ' . $dir . ': ' . implode('; ', $errors));
        }
        if ($errors !== []) {
            $logger->warning('[quonfig] skipped workspace files that failed to load; other configs are unaffected: ' . implode('; ', $errors));
        }

        return new ConfigEnvelope($configs, new Meta('local', $env, basename(rtrim($dir, '/')), 0));
    }

    /**
     * Every candidate document in load order, decoded to a json_decode
     * tree, plus the files that did not read or parse.
     *
     * @return array{list<array{string, mixed, bool}>, list<string>}
     */
    private static function readDocuments(string $dir): array
    {
        $documents = [];
        $errors = [];
        foreach (self::SUBDIRECTORIES as $sub) {
            $path = rtrim($dir, '/') . '/' . $sub;
            if (!is_dir($path)) {
                continue;
            }
            foreach (self::jsonFiles($path) as $file) {
                $text = @file_get_contents($file);
                if ($text === false) {
                    $errors[] = "read {$file}: unreadable";
                    continue;
                }
                try {
                    $raw = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    $errors[] = "parse {$file}: not valid JSON";
                    continue;
                }
                if (!$raw instanceof \stdClass || !property_exists($raw, 'key') || !\is_string($raw->key) || $raw->key === '') {
                    $errors[] = "parse {$file}: config has an empty key; the file is not a Quonfig config";
                    continue;
                }
                $documents[] = [$file, $raw, $sub === self::SECRETS];
            }
        }

        return [$documents, $errors];
    }

    /**
     * Every file a load reads (quonfig.json and the *.json documents), in
     * load order: what a content hash of the workspace covers.
     *
     * @return list<string>
     */
    public static function sourceFiles(string $dir): array
    {
        $files = [];
        $manifest = rtrim($dir, '/') . '/quonfig.json';
        if (is_file($manifest)) {
            $files[] = $manifest;
        }
        foreach (self::SUBDIRECTORIES as $sub) {
            $path = rtrim($dir, '/') . '/' . $sub;
            if (is_dir($path)) {
                array_push($files, ...self::jsonFiles($path));
            }
        }

        return $files;
    }

    /**
     * *.json files under $dir in lexical walk order (filepath.Walk), skipping
     * dotfiles and dot-directories.
     *
     * @return list<string>
     */
    private static function jsonFiles(string $dir): array
    {
        $entries = scandir($dir);
        if ($entries === false) {
            return [];
        }
        sort($entries, SORT_STRING);
        $files = [];
        foreach ($entries as $name) {
            if ($name === '' || $name[0] === '.') {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_dir($path)) {
                array_push($files, ...self::jsonFiles($path));
            } elseif (str_ends_with($name, '.json')) {
                $files[] = $path;
            }
        }

        return $files;
    }

    /**
     * @param list<mixed> $documents
     *
     * @throws MissingEnvironmentError
     * @throws InvalidEnvironmentError
     */
    private static function resolveEnvironment(string $dir, ?string $override, array $documents): string
    {
        $available = self::environmentNames($dir, $documents);
        if ($override !== null && $override !== '') {
            if ($available === [] || \in_array($override, $available, true)) {
                return $override;
            }

            throw new InvalidEnvironmentError(\sprintf('environment "%s" not found in workspace; available environments: %s', $override, implode(', ', $available)));
        }
        // No auto-selection: datadir mode always needs an explicit environment.
        if ($available === []) {
            throw new MissingEnvironmentError('environment required for datadir mode; set the environment option or the QUONFIG_ENVIRONMENT env var');
        }

        throw new MissingEnvironmentError(\sprintf('environment required for datadir mode (available: %s); set the environment option or the QUONFIG_ENVIRONMENT env var', implode(', ', $available)));
    }

    /**
     * quonfig.json's environments, else every environment id the documents
     * declare.
     *
     * @param list<mixed> $documents
     *
     * @return list<string>
     */
    private static function environmentNames(string $dir, array $documents): array
    {
        $text = @file_get_contents(rtrim($dir, '/') . '/quonfig.json');
        if ($text !== false) {
            $manifest = json_decode($text, true);
            if (\is_array($manifest) && isset($manifest['environments']) && \is_array($manifest['environments'])) {
                $names = array_values(array_filter($manifest['environments'], 'is_string'));
                if ($names !== []) {
                    sort($names, SORT_STRING);

                    return $names;
                }
            }
        }

        $names = [];
        foreach ($documents as $raw) {
            foreach (Config::environmentIds($raw) as $id) {
                $id = trim($id);
                if ($id !== '') {
                    $names[$id] = true;
                }
            }
        }
        $names = array_map('strval', array_keys($names));
        sort($names, SORT_STRING);

        return $names;
    }
}
