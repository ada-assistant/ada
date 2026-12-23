<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Ai\Platform;

use App\Ai\Platform\PermissiveModelCatalog;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Anthropic\Claude;
use Symfony\AI\Platform\Bridge\Anthropic\ModelCatalog;
use Symfony\AI\Platform\Capability;

final class PermissiveModelCatalogTest extends TestCase
{
    public function testAKnownModelIsTheBridgesOwn(): void
    {
        $known = new ModelCatalog();
        $catalog = new PermissiveModelCatalog($known, Claude::class);

        self::assertEquals($known->getModel('claude-haiku-4-5'), $catalog->getModel('claude-haiku-4-5'));
        self::assertSame($known->getModels(), $catalog->getModels());
    }

    public function testAModelReleasedSinceIsAChatModelOfTheBridge(): void
    {
        $model = (new PermissiveModelCatalog(new ModelCatalog(), Claude::class))->getModel('claude-opus-9');

        // the class is what the bridge's client and converter recognise their own by
        self::assertInstanceOf(Claude::class, $model);
        self::assertSame('claude-opus-9', $model->getName());
        self::assertTrue($model->supports(Capability::TOOL_CALLING));
        self::assertTrue($model->supports(Capability::INPUT_IMAGE));
        // suggestions stay what the bridge lists
        self::assertArrayNotHasKey('claude-opus-9', (new PermissiveModelCatalog(new ModelCatalog(), Claude::class))->getModels());
    }
}
