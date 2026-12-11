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

namespace App\DataFixtures;

use App\Factory\CalendarFactory;
use App\Factory\ConversationFactory;
use App\Factory\FeedFactory;
use App\Factory\ProjectFactory;
use App\Factory\UserFactory;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

class AppFixtures extends Fixture
{
    public function load(ObjectManager $manager): void
    {
        $manager->clear();

        $user = UserFactory::new([
            'email' => 'demo@example.com',
            'password' => 'password',
            'firstName' => 'Demo',
            'lastName' => 'User',
        ])->create();

        // one resource of each kind, so every listing has something to render locally
        $projects = [
            ['Home cooking', 'Recipes, shopping lists and weekly menus.', 'Everyday cooking, mostly vegetarian.', null, 4],
            ['Side project', 'A small open source tool written in Symfony.', 'A small open source tool written in Symfony, the project we are working on.', 'Keep answers short.', 2],
            ['Tech watch', 'Follow the news and releases of the tools in use.', null, null, 0],
        ];

        foreach ($projects as [$name, $description, $context, $instructions, $conversations]) {
            $project = ProjectFactory::createOne([
                'owner' => $user,
                'name' => $name,
                'description' => $description,
                'context' => $context,
                'instructions' => $instructions,
            ]);

            if ($conversations > 0) {
                ConversationFactory::createMany($conversations, [
                    'owner' => $user,
                    'project' => $project,
                ]);
            }
        }

        FeedFactory::createOne(['owner' => $user, 'label' => 'Symfony blog', 'url' => 'https://symfony.com/blog/feed.xml']);
        FeedFactory::createOne(['owner' => $user, 'label' => 'Hacker News', 'url' => 'https://news.ycombinator.com/rss']);

        CalendarFactory::createOne(['owner' => $user, 'label' => 'Personal', 'url' => 'https://calendar.example.com/ical/personal/basic.ics']);
        CalendarFactory::createOne(['owner' => $user, 'label' => 'Team', 'url' => 'https://cloud.example.com/remote.php/dav/public-calendars/team.ics']);
    }
}
