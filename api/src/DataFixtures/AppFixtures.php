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

use App\Artifact\ArtifactWriter;
use App\Config\InstanceConfigStore;
use App\Entity\Artifact;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\ArtifactAuthor;
use App\Enum\ArtifactType;
use App\Factory\CalendarFactory;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\FeedFactory;
use App\Factory\ProjectFactory;
use App\Factory\UserFactory;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Persistence\ObjectManager;

class AppFixtures extends Fixture implements FixtureGroupInterface
{
    public const string GROUP = 'demo';

    private const string SCRIPT = <<<'BASH'
        #!/usr/bin/env bash
        set -euo pipefail

        # keep the last seven dumps
        target="${1:-./backups}"
        mkdir -p "$target"
        pg_dump ada > "$target/ada-$(date +%F).sql"
        ls -1t "$target"/*.sql | tail -n +8 | xargs -r rm --

        BASH;

    private const string PAGE = <<<'HTML'
        <!doctype html>
        <html lang="en">
        <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <style>
        body { margin: 0; padding: 24px; font: 15px/1.5 system-ui, sans-serif; color: #1a1a1a; background: #fff; }
        h1 { margin: 0 0 4px; font-size: 22px; }
        p { margin: 0 0 16px; color: #64646a; }
        button { padding: 8px 14px; border: 0; border-radius: 8px; background: #0f766e; color: #fff; font: inherit; cursor: pointer; }
        .chart { max-width: 640px; margin-top: 16px; }
        </style>
        </head>
        <body>
        <h1>Monthly budget</h1>
        <p>Five spending categories, as bars or as a pie.</p>
        <button id="toggle">Show as a pie</button>
        <div class="chart"><canvas id="chart"></canvas></div>
        <script src="/artifact-lib/chart.js"></script>
        <script>
        const data = { labels: ['Housing', 'Food', 'Transport', 'Leisure', 'Subscriptions'], datasets: [{ data: [1200, 450, 220, 180, 75], backgroundColor: ['#0f766e', '#2dd4bf', '#f5a524', '#e5484d', '#7c6fd6'] }] };
        let type = 'bar';
        let chart;
        const draw = () => {
          chart?.destroy();
          chart = new Chart(document.getElementById('chart'), { type, data, options: { plugins: { legend: { display: type === 'pie' } } } });
          document.getElementById('toggle').textContent = type === 'bar' ? 'Show as a pie' : 'Show as bars';
        };
        document.getElementById('toggle').addEventListener('click', () => { type = type === 'bar' ? 'pie' : 'bar'; draw(); });
        draw();
        </script>
        </body>
        </html>
        HTML;

    // what a contributor fills in next, in Administration: the key of the provider is left empty on purpose
    private const array CONFIGURATION = [
        'platforms' => ['mistral' => ['base_url' => 'https://api.mistral.ai', 'api_key' => '']],
        'models' => ['small' => ['platform' => 'mistral', 'model' => 'mistral-small-latest']],
        'agents' => ['fast' => ['model' => 'small', 'label' => 'Fast', 'description' => 'Quick everyday answers', 'default' => true]],
    ];

    public function __construct(
        private readonly ArtifactWriter $artifacts,
        private readonly InstanceConfigStore $configuration,
    ) {
    }

    public static function getGroups(): array
    {
        return [self::GROUP];
    }

    public function load(ObjectManager $manager): void
    {
        $manager->clear();

        $user = UserFactory::new([
            'email' => 'demo@example.com',
            'password' => 'password',
            'firstName' => 'Demo',
            'lastName' => 'User',
            // the demo account runs the instance: the administration is where its provider's key goes
            'roles' => [User::ROLE_ADMIN],
        ])->create();

        // the purge emptied the stored configuration, which may have been read before it: a tier to chat on, minus its key
        $this->configuration->reset();
        $this->configuration->save(self::CONFIGURATION, $this->configuration->revision());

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

        $this->loadArtifacts($user);
    }

    /**
     * One artifact of each type, made in one conversation so the cards, the panel and the library all have
     * something to show; the document carries a version edited by hand.
     */
    private function loadArtifacts(User $user): void
    {
        $conversation = ConversationFactory::createOne(['owner' => $user, 'title' => 'Artifacts tour']);

        $sources = [
            [ArtifactType::DOCUMENT, 'Launch plan', "# Launch plan\n\nWhat has to happen before the release.\n\n## Steps\n\n1. Freeze the scope\n2. Test on a phone\n3. Write the release notes\n\n| Step | Owner | Days |\n| --- | --- | --- |\n| Scope | Ada | 1 |\n| Tests | Demo | 3 |\n\n> Nothing ships on a Friday.\n"],
            [ArtifactType::SLIDES, 'Kickoff', "---\ntheme: brand\n---\n\n# Kickoff\n\nWhat we build this quarter\n\n---\n\n## Goals\n\n- Ship artifacts\n- Keep the bundle small\n- Stay private by default\n\nNote:\n\nOpen with the demo.\n\n---\n\n## Timeline\n\n| Phase | Weeks |\n| --- | --- |\n| Design | 2 |\n| Build | 6 |\n"],
            [ArtifactType::HTML, 'Monthly budget', self::PAGE],
            [ArtifactType::SVG, 'Logo draft', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 240 240"><rect width="240" height="240" rx="48" fill="#0f766e"/><circle cx="120" cy="104" r="46" fill="none" stroke="#fff" stroke-width="14"/><path d="M60 188c14-30 36-44 60-44s46 14 60 44" fill="none" stroke="#b6e8e0" stroke-width="14" stroke-linecap="round"/></svg>'],
            [ArtifactType::DIAGRAM, 'Release flow', "flowchart TD\n    A[Pull request] --> B{CI green?}\n    B -- yes --> C[Review]\n    B -- no --> A\n    C --> D[Merge]\n    D --> E[Release]\n"],
            [ArtifactType::CODE, 'backup.sh', self::SCRIPT],
        ];

        $made = array_map(
            fn (array $source): Artifact => $this->artifacts->create($user, $source[0], $source[1], $source[2], ArtifactAuthor::ASSISTANT, conversation: $conversation),
            $sources,
        );
        $this->artifacts->revise($made[0], str_replace('3. Write the release notes', "3. Write the release notes\n4. Tell the team", $sources[0][2]), ArtifactAuthor::USER);

        ChatMessageFactory::new()->user()->create(['conversation' => $conversation, 'content' => 'Show me one artifact of each kind.']);
        ChatMessageFactory::new()->assistant()->create([
            'conversation' => $conversation,
            'content' => 'Here is one artifact of each kind: a document, a slide deck, an interactive page, an image, a diagram and a script.',
            'steps' => array_map(static fn (Artifact $artifact): array => [
                'tool' => 'artifact_create',
                'detail' => $artifact->getTitle(),
                'started_at' => $artifact->getCreatedAt()->format(\DATE_ATOM),
                'ended_at' => $artifact->getCreatedAt()->format(\DATE_ATOM),
                'ok' => true,
                'artifact' => ['id' => $artifact->getUuid()->toRfc4122(), 'version' => $artifact->getCurrentVersion(), 'type' => $artifact->getType()->value, 'title' => $artifact->getTitle()],
            ], $made),
        ]);
    }
}
