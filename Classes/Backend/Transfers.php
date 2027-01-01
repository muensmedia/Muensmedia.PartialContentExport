<?php

declare(strict_types=1);

namespace Muensmedia\PartialContentExport\Backend;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Utility\Environment;
use Neos\Utility\Files;

/**
 * The temporary directories of the module. An upload is kept from its preview to its import, and only for the account
 * which uploaded it.
 */
#[Flow\Scope('singleton')]
class Transfers
{
    private const int LIFETIME = 86400;

    private const string OWNER_FILE = '.owner.json';

    #[Flow\Inject]
    protected Environment $environment;

    /**
     * @return string the token of a new, empty directory
     */
    public function create(string $account, string $format = ''): string
    {
        $this->removeOld();
        $token = bin2hex(random_bytes(16));
        Files::createDirectoryRecursively($this->path($token));
        $this->describe($token, $account, $format);
        return $token;
    }

    public function describe(string $token, string $account, string $format): void
    {
        file_put_contents($this->path($token) . '/' . self::OWNER_FILE, json_encode(['account' => $account, 'format' => $format], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{directory: string, format: string}|null NULL if there is none, or it is another account's
     */
    public function find(string $token, string $account): ?array
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $token) !== 1 || !is_file($this->path($token) . '/' . self::OWNER_FILE)) {
            return null;
        }
        $owner = json_decode((string)file_get_contents($this->path($token) . '/' . self::OWNER_FILE), true);
        return ($owner['account'] ?? null) === $account ? ['directory' => $this->path($token), 'format' => $owner['format']] : null;
    }

    public function remove(string $token): void
    {
        if (is_dir($this->path($token))) {
            Files::removeDirectoryRecursively($this->path($token));
        }
    }

    private function removeOld(): void
    {
        foreach (glob($this->root() . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
            if (filemtime($directory) < time() - self::LIFETIME) {
                Files::removeDirectoryRecursively($directory);
            }
        }
    }

    private function path(string $token): string
    {
        return $this->root() . '/' . $token;
    }

    private function root(): string
    {
        return $this->environment->getPathToTemporaryDirectory() . 'PartialContentExport';
    }
}
