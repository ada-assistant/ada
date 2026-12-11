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

namespace App\Tests\Mercure;

use App\Api\Presenter\ApprovalPresenter;
use App\Mercure\ConversationEventPublisher;
use App\Repository\ConversationRepository;
use App\Tool\Support\ToolMetadataRegistry;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EventPublisherFactory
{
    public static function create(HubInterface $hub, ConversationRepository $conversationRepository, TranslatorInterface $translator): ConversationEventPublisher
    {
        $registry = new ToolMetadataRegistry();
        $metadata = new ClassMetadataFactory(new AttributeLoader());

        return new ConversationEventPublisher(
            $hub,
            $conversationRepository,
            $registry,
            $translator,
            new ApprovalPresenter($registry, $translator),
            new Serializer([new ObjectNormalizer($metadata, new MetadataAwareNameConverter($metadata))]),
        );
    }
}
