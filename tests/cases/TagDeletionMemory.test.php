<?php

/**
 * This file is part of Phpfastcache.
 * @license MIT License (MIT)
 */

declare(strict_types=1);

use Phpfastcache\CacheManager;
use Phpfastcache\Core\Pool\TaggableCacheItemPoolInterface;
use Phpfastcache\Drivers\Files\Config;
use Phpfastcache\Tests\Helper\TestHelper;

require_once __DIR__ . '/../../vendor/autoload.php';

/** Count live deserialized payloads without depending on a machine-specific memory limit. */
class TagDeletionPayload
{
    public static int $live = 0;
    public static int $peak = 0;

    public string $value;

    public function __construct()
    {
        $this->value = \str_repeat('x', 65536);
        $this->__wakeup();
    }

    public function __wakeup(): void
    {
        self::$live++;
        self::$peak = \max(self::$peak, self::$live);
    }

    public function __destruct()
    {
        self::$live--;
    }
}

$testHelper = new TestHelper('Tag deletion keeps a bounded number of payloads in memory');
$assert = static function (bool $condition, string $message) use ($testHelper): void {
    if ($condition) {
        $testHelper->assertPass($message);
    } else {
        $testHelper->assertFail($message);
    }
};
$config = new Config([
    'path' => __DIR__ . '/../../cache',
    'securityKey' => 'tag-memory-' . \bin2hex(\random_bytes(8)),
]);
$writer = CacheManager::getInstance('Files', $config, 'tag-memory-writer');

try {
    for ($i = 0; $i < 32; $i++) {
        $item = $writer->getItem('payload-' . $i);
        $writer->save($item->set(new TagDeletionPayload())->expiresAfter(600)->addTag('large'));
        $writer->detachAllItems();
        unset($item);
    }
    $assert(TagDeletionPayload::$live === 0, 'Seeding does not retain payload objects');
    TagDeletionPayload::$peak = 0;

    $reader = CacheManager::getInstance('Files', new Config($config->toArray()), 'tag-memory-reader');
    $assert($reader->deleteItemsByTag('large'), 'Deleting a populated tag succeeds');
    $assert(
        TagDeletionPayload::$peak <= 2,
        'Deletion does not deserialize the whole tag at once (peak: ' . TagDeletionPayload::$peak . ')'
    );
    $assert($reader->getItemsByTag('large') === [], 'Deleted payloads are removed from the tag index');
    $assert($reader->deleteItemsByTag('unknown'), 'Deleting an unknown tag succeeds');

    $reader->save($reader->getItem('single')->set('one tag')->expiresAfter(600)->addTag('shared'));
    $reader->save($reader->getItem('multiple')->set('two tags')->expiresAfter(600)->addTag('shared')->addTag('other'));
    $reader->save($reader->getItem('unrelated')->set('untagged')->expiresAfter(600));
    $assert(
        $reader->deleteItemsByTag('shared', TaggableCacheItemPoolInterface::TAG_STRATEGY_ONLY),
        'Deleting with TAG_STRATEGY_ONLY succeeds'
    );
    $assert(!$reader->getItem('single')->isHit(), 'Items with only the requested tag are deleted');
    $assert($reader->getItem('multiple')->isHit(), 'TAG_STRATEGY_ONLY retains items with additional tags');
    $assert($reader->deleteItemsByTag('shared'), 'TAG_STRATEGY_ONE deletes the remaining tagged item');
    $assert(!$reader->getItem('multiple')->isHit(), 'The remaining payload is deleted');
    $assert($reader->getItemsByTag('other') === [], 'Other tag indexes are cleaned by deleteItem');
    $assert($reader->getItem('unrelated')->isHit(), 'Unrelated items remain cached');

    $reader->save($reader->getItem('expired')->set('expired')->expiresAfter(-1)->addTag('expiration'));
    $reader->save($reader->getItem('live')->set('live')->expiresAfter(600)->addTag('expiration'));
    $reader->detachAllItems();
    $assert($reader->deleteItemsByTag('expiration'), 'Expired payloads do not make tag deletion fail');
    $assert(!$reader->getItem('live')->isHit(), 'Live items are still removed when the index includes expired payloads');
} finally {
    $writer->clear();
}

$testHelper->terminateTest();
