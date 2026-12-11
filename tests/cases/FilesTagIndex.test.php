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

$testHelper = new TestHelper('Files tag indexes are refreshed across independent pools');
$assert = static function (bool $condition, string $message) use ($testHelper): void {
    if ($condition) {
        $testHelper->assertPass($message);
    } else {
        $testHelper->assertFail($message);
    }
};
$config = new Config([
    'path' => __DIR__ . '/../../cache',
    'securityKey' => 'tag-index-' . \bin2hex(\random_bytes(8)),
]);
$pool = static fn (string $name) => CacheManager::getInstance('Files', new Config($config->toArray()), $name);
$first = $pool('tag-index-first');
$second = $pool('tag-index-second');
$tagKey = TaggableCacheItemPoolInterface::DRIVER_TAGS_KEY_PREFIX . 'shared';

try {
    // Both workers cache the old index before either one writes its own item.
    $first->getItem($tagKey);
    $second->getItem($tagKey);
    $first->save($first->getItem('first')->set('first')->expiresAfter(600)->addTag('shared'));
    $second->save($second->getItem('second')->set('second')->expiresAfter(600)->addTag('shared'));

    $observer = $pool('tag-index-observer');
    $keys = \array_keys($observer->getItemsByTag('shared'));
    \sort($keys);
    $assert($keys === ['first', 'second'], 'Writing through a second pool retains both tag associations');

    // The first worker still has an index snapshot from before the second write.
    $assert($first->deleteItemsByTag('shared'), 'Invalidation through a previously used pool succeeds');
    $fresh = $pool('tag-index-fresh');
    $assert(!$fresh->getItem('first')->isHit(), 'Invalidation deletes the first worker item');
    $assert(!$fresh->getItem('second')->isHit(), 'Invalidation refreshes the index and deletes the second worker item');

    $first->clear();
    $left = $pool('tag-index-left');
    $right = $pool('tag-index-right');
    $left->getItem($tagKey);
    $right->getItem($tagKey);
    $item = $left->getItem('removed')->set('retained payload')->expiresAfter(600)->addTag('shared')->addTag('other');
    $left->save($item);
    $right->save($right->getItem('retained')->set('retained association')->expiresAfter(600)->addTag('shared'));
    $left->save($item->removeTag('shared'));

    $afterRemoval = $pool('tag-index-after-removal');
    $assert(
        \array_keys($afterRemoval->getItemsByTag('shared')) === ['retained'],
        'Removing a tag does not drop an association added by another pool'
    );
    $assert($afterRemoval->getItem('removed')->isHit(), 'Removing a tag preserves its payload');
    $assert($afterRemoval->deleteItemsByTag('other'), 'Nested tag cleanup does not deadlock');
    $assert(!$afterRemoval->getItem('removed')->isHit(), 'Nested tag cleanup deletes the requested item');
    $assert($afterRemoval->getItem('retained')->isHit(), 'Unrelated tagged items remain cached');
} finally {
    $first->clear();
}

$testHelper->terminateTest();
