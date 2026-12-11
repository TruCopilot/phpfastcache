<?php

/**
 *
 * This file is part of Phpfastcache.
 *
 * @license MIT License (MIT)
 *
 * For full copyright and license information, please see the docs/CREDITS.txt and LICENCE files.
 *
 * @author Georges.L (Geolim4)  <contact@geolim4.com>
 * @author Contributors  https://github.com/PHPSocialNetwork/phpfastcache/graphs/contributors
 */

declare(strict_types=1);

namespace Phpfastcache\Drivers\Files;

use Exception;
use FilesystemIterator;
use Phpfastcache\Cluster\AggregatablePoolInterface;
use Phpfastcache\Core\Pool\ExtendedCacheItemPoolInterface;
use Phpfastcache\Core\Pool\IO\IOHelperTrait;
use Phpfastcache\Core\Pool\TaggableCacheItemPoolInterface;
use Phpfastcache\Core\Item\ExtendedCacheItemInterface;
use Phpfastcache\Exceptions\PhpfastcacheInvalidArgumentException;
use Phpfastcache\Exceptions\PhpfastcacheIOException;
use Phpfastcache\Exceptions\PhpfastcacheLogicException;
use Phpfastcache\Util\Directory;

/**
 * @method Config getConfig()
 *
 * Important NOTE:
 * We are using getKey instead of getEncodedKey since this backend create filename that are
 * managed by defaultFileNameHashFunction and not defaultKeyHashFunction
 */
class Driver implements AggregatablePoolInterface
{
    use IOHelperTrait {
        driverWriteTags as private writeTagsWithoutLock;
        deleteItemsByTag as private deleteTagWithoutLock;
    }

    private bool $tagIndexLocked = false;

    /** Serialize tag read/modify/write across independent pools and PHP workers. */
    private function withTagIndexLock(callable $operation): bool
    {
        if ($this->tagIndexLocked) {
            return $operation();
        }

        $handle = @\fopen($this->getPath() . \DIRECTORY_SEPARATOR . 'tag-index.lock', 'c');
        if ($handle === false) {
            throw new PhpfastcacheIOException('Cannot open cache tag index lock.');
        }

        try {
            if (!\flock($handle, \LOCK_EX)) {
                throw new PhpfastcacheIOException('Cannot lock cache tag index.');
            }
            $this->tagIndexLocked = true;

            return $operation();
        } finally {
            $this->tagIndexLocked = false;
            \flock($handle, \LOCK_UN);
            \fclose($handle);
        }
    }

    protected function driverWriteTags(ExtendedCacheItemInterface $item): bool
    {
        if (!$item->getTags() && !$item->getRemovedTags()) {
            return $this->writeTagsWithoutLock($item);
        }

        return $this->withTagIndexLock(function () use ($item): bool {
            foreach (\array_unique(\array_merge($item->getTags(), $item->getRemovedTags())) as $name) {
                $this->deregisterItem($this->getTagKey($name));
            }

            return $this->writeTagsWithoutLock($item);
        });
    }

    public function deleteItemsByTag(string $tagName, int $strategy = TaggableCacheItemPoolInterface::TAG_STRATEGY_ONE): bool
    {
        return $this->withTagIndexLock(function () use ($tagName, $strategy): bool {
            $this->deregisterItem($this->getTagKey($tagName));

            return $this->deleteTagWithoutLock($tagName, $strategy);
        });
    }

    /**
     * @return bool
     * @throws PhpfastcacheIOException
     * @throws PhpfastcacheInvalidArgumentException
     */
    public function driverCheck(): bool
    {
        return is_writable($this->getPath()) || mkdir($concurrentDirectory = $this->getPath(), $this->getDefaultChmod(), true) || is_dir($concurrentDirectory);
    }

    /**
     * @return bool
     */
    protected function driverConnect(): bool
    {
        return true;
    }

    /**
     * @param ExtendedCacheItemInterface $item
     * @return ?array<string, mixed>
     * @throws PhpfastcacheIOException
     */
    protected function driverRead(ExtendedCacheItemInterface $item): ?array
    {
        $filePath = $this->getFilePath($item->getKey(), true);

        try {
            $content = $this->readFile($filePath);
        } catch (PhpfastcacheIOException) {
            return null;
        }

        return $this->decode($content);
    }

    /**
     * @param ExtendedCacheItemInterface $item
     * @return bool
     * @throws PhpfastcacheIOException
     * @throws PhpfastcacheInvalidArgumentException
     * @throws PhpfastcacheLogicException
     */
    protected function driverWrite(ExtendedCacheItemInterface $item): bool
    {

        $filePath = $this->getFilePath($item->getKey());
        $data = $this->encode($this->driverPreWrap($item));

        try {
            return $this->writeFile($filePath, $data, $this->getConfig()->isSecureFileManipulation());
        } catch (Exception) {
            return false;
        }
    }

    /**
     * @param string $key
     * @param string $encodedKey
     * @return bool
     * @throws PhpfastcacheIOException
     * @throws PhpfastcacheInvalidArgumentException
     */
    protected function driverDelete(string $key, string $encodedKey): bool
    {

        $filePath = $this->getFilePath($key, true);
        if (\file_exists($filePath) && @\unlink($filePath)) {
            \clearstatcache(true, $filePath);
            $dir = \dirname($filePath);
            if (!(new FilesystemIterator($dir))->valid()) {
                \rmdir($dir);
            }
            return true;
        }

        return false;
    }

    /**
     * @return bool
     * @throws \Phpfastcache\Exceptions\PhpfastcacheIOException
     * @throws PhpfastcacheInvalidArgumentException
     */
    protected function driverClear(): bool
    {
        return Directory::rrmdir($this->getPath(true));
    }
}
