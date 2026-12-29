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
use App\Artifact\UploadedFileStorage;
use App\Config\InstanceConfigStore;
use App\Entity\Artifact;
use App\Entity\Conversation;
use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\Notification;
use App\Entity\Project;
use App\Entity\ScheduledTask;
use App\Entity\TotpCredential;
use App\Entity\UsageRecord;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Entity\UserTokenUsage;
use App\Enum\ApprovalStatus;
use App\Enum\ArtifactAuthor;
use App\Enum\ArtifactType;
use App\Enum\ConversationSurface;
use App\Enum\McpTrustLevel;
use App\Enum\NotificationImportance;
use App\Enum\NotificationKind;
use App\Enum\PrivacyLevel;
use App\Enum\ScheduledTaskRunStatus;
use App\Enum\TaskNotifyMode;
use App\Enum\TaskTrigger;
use App\Enum\UsageSource;
use App\Factory\CalendarFactory;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\FeedFactory;
use App\Factory\McpConnectorFactory;
use App\Factory\ProjectFactory;
use App\Factory\ScheduledTaskFactory;
use App\Factory\ScheduledTaskRunFactory;
use App\Factory\ToolApprovalRequestFactory;
use App\Factory\UserFactory;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\Uid\Uuid;

/**
 * What the Playwright suite of e2e/ runs on (`--group=e2e`): nothing here is random, and every date is counted from
 * one instant, which the suite also gives the browser as its clock. A screenshot is then the same on any day.
 */
class E2eFixtures extends Fixture implements FixtureGroupInterface
{
    public const string GROUP = 'e2e';
    // the "now" of the data: e2e/support/clock.ts holds the same instant
    public const string NOW = '2026-03-12T09:30:00+00:00';
    public const string PASSWORD = 'Password-e2e-12345';
    // the base32 secret of totp@example.com: e2e/support/totp.ts computes its codes
    public const string TOTP_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    public const int WRITERS = 6;

    public const string CONVERSATION_RICH = '0195f000-0000-7000-8000-000000000001';
    public const string CONVERSATION_ARTIFACTS = '0195f000-0000-7000-8000-000000000002';
    public const string CONVERSATION_CLI = '0195f000-0000-7000-8000-000000000003';
    public const string CONVERSATION_APPROVAL = '0195f000-0000-7000-8000-000000000004';
    public const string CONVERSATION_ERROR = '0195f000-0000-7000-8000-000000000005';
    public const string CONVERSATION_UNREAD = '0195f000-0000-7000-8000-000000000006';

    // the artifacts, in the order they are made: document, slides, page, image, diagram, then an imported document
    public const string ARTIFACT = '0195f000-0000-7000-8000-00000000010%d';

    // every tier answers from the scripted server of e2e/llm-mock
    private const array CONFIGURATION = [
        'platforms' => ['mock' => ['base_url' => 'http://llm-mock:8080', 'api_key' => '']],
        'models' => [
            'small' => ['platform' => 'mock', 'model' => 'mock-small', 'privacy' => 'public', 'tool_disclosure' => 'static'],
            'large' => [
                'platform' => 'mock',
                'model' => 'mock-large',
                'privacy' => 'public',
                'tool_disclosure' => 'static',
                'modalities' => ['input' => ['text', 'image']],
                'reasoning' => [
                    'off' => ['label' => 'Off', 'options' => ['reasoning_effort' => 'none']],
                    'balanced' => ['label' => 'Balanced', 'description' => 'A bit of thinking', 'options' => ['reasoning_effort' => 'medium']],
                    'deep' => ['label' => 'Deep', 'options' => ['reasoning_effort' => 'high']],
                ],
            ],
            'selfhosted' => ['platform' => 'mock', 'model' => 'mock-private', 'privacy' => 'private', 'tool_disclosure' => 'static'],
        ],
        'agents' => [
            'fast' => ['model' => 'small', 'label' => 'Fast', 'description' => 'Quick everyday answers', 'quota_multiplier' => 1, 'default' => true],
            'smart' => ['model' => 'large', 'label' => 'Smart', 'description' => 'Balanced speed and depth', 'quota_multiplier' => 2],
            'private' => ['model' => 'selfhosted', 'label' => 'Private', 'description' => 'Self-hosted, nothing leaves this install', 'quota_multiplier' => 0],
        ],
    ];

    private const string RICH_ANSWER = <<<'MD'
        ## Sourdough in three steps

        A loaf needs **time** more than work [1]. The schedule below fits a weekend.

        1. Feed the starter the evening before
        2. Mix, then fold every 30 minutes
        3. Shape, proof overnight and bake

        | Step | Duration | Temperature |
        | --- | --- | --- |
        | Bulk rise | 5 h | 24 °C |
        | Cold proof | 12 h | 4 °C |
        | Bake | 45 min | 240 °C |

        ```python
        def hydration(water: float, flour: float) -> float:
            return round(water / flour * 100, 1)
        ```

        > A wetter dough gives a more open crumb [2].
        MD;

    public function __construct(
        private readonly ArtifactWriter $artifacts,
        private readonly UploadedFileStorage $uploads,
        private readonly InstanceConfigStore $configuration,
    ) {
    }

    public static function getGroups(): array
    {
        return [self::GROUP];
    }

    public function load(ObjectManager $manager): void
    {
        \assert($manager instanceof EntityManagerInterface);
        $manager->clear();

        $this->restartSequences($manager);

        $this->configuration->reset();
        $this->configuration->save(self::CONFIGURATION, $this->configuration->revision());

        $admin = $this->user($manager, 'admin@example.com', 'Alice', 'Admin', [User::ROLE_ADMIN]);
        $user = $this->user($manager, 'user@example.com', 'Uma', 'User');
        $totp = $this->user($manager, 'totp@example.com', 'Tom', 'Totp');
        $this->user($manager, 'blocked@example.com', 'Bob', 'Blocked', blocked: true);
        // an account with nothing in it: the empty state of every page
        $this->user($manager, 'empty@example.com', 'Emma', 'Empty');
        // accounts a test may change for good (password, preferences, deletion) without touching the others
        $this->user($manager, 'password@example.com', 'Paul', 'Password');
        $this->user($manager, 'preferences@example.com', 'Prue', 'Preferences');
        $this->user($manager, 'delete@example.com', 'Dan', 'Delete');
        $this->user($manager, 'managed@example.com', 'Mia', 'Managed');
        // the tests that send messages share these: one account alone would meet the limit of messages per minute
        for ($n = 1; $n <= self::WRITERS; ++$n) {
            $this->user($manager, \sprintf('writer%d@example.com', $n), 'Wendy', 'Writer '.$n);
        }

        $credential = new TotpCredential($totp, self::TOTP_SECRET);
        $credential->setEnabledAt($this->ago('-10 days'));
        $manager->persist($credential);

        $projects = $this->projects($manager, $user);
        $this->conversations($manager, $user, $projects);
        $this->artifacts($manager, $user);
        $this->upload($manager, $user, $projects['cooking']);
        $this->tasks($manager, $user);
        $this->notifications($manager, $user);
        $this->memory($manager, $user);
        $this->sources($manager, $user);
        $this->device($manager, $user);
        $this->usage($manager, $user, $admin);

        // the administrator's own account is not empty either
        $this->conversation($manager, $admin, 'Instance checklist', '-1 day', [['user', 'What should I check after an update?'], ['assistant', 'The status page, the workers and one test message.']]);

        $manager->flush();
    }

    /**
     * @param list<string> $roles
     */
    private function user(EntityManagerInterface $manager, string $email, string $firstName, string $lastName, array $roles = ['ROLE_USER'], bool $blocked = false): User
    {
        $user = UserFactory::createOne([
            'email' => $email,
            'password' => self::PASSWORD,
            'firstName' => $firstName,
            'lastName' => $lastName,
            'roles' => $roles,
            'isBlocked' => $blocked,
            'locale' => 'en',
            'timezone' => 'UTC',
        ]);
        $this->stamp($manager, $user, ['createdAt' => $this->ago('-90 days'), 'updatedAt' => $this->ago('-90 days')]);

        return $user;
    }

    /**
     * @return array<string, Project>
     */
    private function projects(EntityManagerInterface $manager, User $user): array
    {
        $rows = [
            'cooking' => ['Home cooking', 'Recipes, shopping lists and weekly menus.', 'Everyday cooking, mostly vegetarian.', null],
            'side' => ['Side project', 'A small open source tool written in Symfony.', 'A small open source tool written in Symfony, the project we are working on.', 'Keep answers short.'],
            'watch' => ['Tech watch', 'Follow the news and releases of the tools in use.', null, null],
        ];

        $projects = array_map(static fn (array $row): Project => ProjectFactory::createOne([
            'owner' => $user,
            'name' => $row[0],
            'description' => $row[1],
            'context' => $row[2],
            'instructions' => $row[3],
        ]), $rows);
        foreach ($projects as $project) {
            $this->stamp($manager, $project, ['createdAt' => $this->ago('-45 days'), 'updatedAt' => $this->ago('-45 days')]);
        }

        return $projects;
    }

    /**
     * @param array<string, Project> $projects
     */
    private function conversations(EntityManagerInterface $manager, User $user, array $projects): void
    {
        $rich = $this->conversation($manager, $user, 'Sourdough schedule', '-20 minutes', [['user', 'How do I plan a sourdough loaf over a weekend?']], self::CONVERSATION_RICH);
        $this->message($manager, $rich, 'assistant', self::RICH_ANSWER, '-19 minutes', [
            'model' => 'smart',
            'reasoningMode' => 'balanced',
            'durationMs' => 8400,
            'sources' => [
                ['name' => 'The Perfect Loaf', 'reference' => 'https://www.theperfectloaf.com/guides/sourdough-schedule', 'snippet' => 'A weekend baking schedule.', 'index' => 1, 'host' => 'theperfectloaf.com'],
                ['name' => 'King Arthur Baking', 'reference' => 'https://www.kingarthurbaking.com/blog/hydration', 'snippet' => 'What hydration changes.', 'index' => 2, 'host' => 'kingarthurbaking.com'],
            ],
            'steps' => [
                ['detail' => null] + $this->step('reasoning', '', '-20 minutes'),
                $this->step('web_search', 'sourdough weekend schedule', '-20 minutes'),
                $this->step('web_fetch', 'theperfectloaf.com', '-20 minutes'),
            ],
        ]);
        $this->message($manager, $rich, 'user', 'And if my kitchen is colder?', '-18 minutes');
        $this->message($manager, $rich, 'assistant', 'Then the bulk rise takes longer: count about **7 hours at 20 °C**, and judge by volume rather than by the clock.', '-18 minutes', ['model' => 'smart', 'durationMs' => 2100]);

        $favorite = $this->conversation($manager, $user, 'Weekly meal plan', '-3 hours', [['user', 'Plan five vegetarian dinners.'], ['assistant', 'Monday: dal. Tuesday: shakshuka. Wednesday: ramen. Thursday: risotto. Friday: tacos.']]);
        $favorite->setFavorite(true)->setProject($projects['cooking']);

        $this->conversation($manager, $user, 'Shopping list for Saturday', '-1 day', [['user', 'Turn the meal plan into a shopping list.'], ['assistant', "- Lentils\n- Eggs\n- Noodles\n- Rice\n- Tortillas"]])->setProject($projects['cooking']);
        $this->conversation($manager, $user, 'Naming the command bus', '-2 days', [['user', 'Is "dispatcher" a better name than "bus"?'], ['assistant', 'Keep "bus": it is the name Symfony Messenger uses.']])->setProject($projects['side']);

        $unread = $this->conversation($manager, $user, 'Train to Lyon', '-45 minutes', [['user', 'When is the first train to Lyon tomorrow?'], ['assistant', 'The first direct train leaves at 06:04 and arrives at 08:02.']], self::CONVERSATION_UNREAD, read: false);
        $unread->setFavorite(true);

        $approval = $this->conversation($manager, $user, 'Morning briefing', '-150 minutes', [['user', 'Send me a briefing every morning at 8.']], self::CONVERSATION_APPROVAL);
        ToolApprovalRequestFactory::createOne([
            'conversation' => $approval,
            'toolName' => 'schedule_create',
            'toolLabel' => 'Schedule a task',
            'status' => ApprovalStatus::PENDING,
            'argumentsSummary' => 'Morning briefing, every day at 08:00',
            'arguments' => ['title' => 'Morning briefing', 'prompt' => 'Give me the weather and my agenda.', 'cron' => '0 8 * * *'],
        ]);

        $failed = $this->conversation($manager, $user, 'Translate the changelog', '-4 hours', [['user', 'Translate the changelog to French.']], self::CONVERSATION_ERROR);
        $this->message($manager, $failed, 'assistant', 'The provider did not answer. Try again in a moment.', '-4 hours', ['error' => true]);

        $cli = $this->conversation($manager, $user, 'Refactor the parser', '-5 hours', [['user', 'Split the tokenizer out of Parser.php.'], ['assistant', 'Done: `Tokenizer.php` holds the scanning, `Parser.php` keeps the grammar.']], self::CONVERSATION_CLI);
        // shared with the web app from its terminal: one that is not would be in no page
        $cli->setSurface(ConversationSurface::CLI)->setWebVisible(true);

        $this->conversation($manager, $user, 'Old tax questions', '-40 days', [['user', 'Which receipts should I keep?'], ['assistant', 'Keep them for three years.']])->setArchivedAt($this->ago('-30 days'));

        $older = [
            // no two conversations share an instant: the listing sorts on it, and a tie has no order
            ['Gift ideas for a gardener', '-4 days'],
            ['Explain OAuth device flow', '-5 days'],
            ['Packing list for the mountains', '-6 days'],
            ['Regex for French postcodes', '-8 days'],
            ['Compare two phone plans', '-12 days'],
            ['Summary of the board meeting', '-16 days'],
            ['Birthday speech draft', '-25 days'],
            ['Fix a leaking tap', '-33 days'],
        ];
        foreach ($older as [$title, $when]) {
            $this->conversation($manager, $user, $title, $when, [['user', $title.'?'], ['assistant', 'Here is a short answer about "'.$title.'".']]);
        }
    }

    /**
     * One artifact of each type, made in one conversation: the cards, the panel and the library all have something to show.
     */
    private function artifacts(EntityManagerInterface $manager, User $user): void
    {
        $conversation = $this->conversation($manager, $user, 'Artifacts tour', '-90 minutes', [['user', 'Show me one artifact of each kind.']], self::CONVERSATION_ARTIFACTS);

        $sources = [
            [ArtifactType::DOCUMENT, 'Launch plan', "# Launch plan\n\nWhat has to happen before the release.\n\n## Steps\n\n1. Freeze the scope\n2. Test on a phone\n3. Write the release notes\n\n| Step | Owner | Days |\n| --- | --- | --- |\n| Scope | Ada | 1 |\n| Tests | Uma | 3 |\n\n> Nothing ships on a Friday.\n"],
            [ArtifactType::SLIDES, 'Kickoff', "---\ntheme: brand\n---\n\n# Kickoff\n\nWhat we build this quarter\n\n---\n\n## Goals\n\n- Ship artifacts\n- Keep the bundle small\n- Stay private by default\n"],
            [ArtifactType::HTML, 'Monthly budget', '<!doctype html><html lang="en"><head><meta charset="utf-8"><style>body{margin:0;padding:24px;font:15px/1.5 system-ui,sans-serif}h1{margin:0 0 8px;font-size:22px}td{padding:4px 16px 4px 0}</style></head><body><h1>Monthly budget</h1><table><tr><td>Housing</td><td>1200</td></tr><tr><td>Food</td><td>450</td></tr><tr><td>Transport</td><td>220</td></tr></table></body></html>'],
            [ArtifactType::SVG, 'Logo draft', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 240 240"><rect width="240" height="240" rx="48" fill="#0f766e"/><circle cx="120" cy="104" r="46" fill="none" stroke="#fff" stroke-width="14"/><path d="M60 188c14-30 36-44 60-44s46 14 60 44" fill="none" stroke="#b6e8e0" stroke-width="14" stroke-linecap="round"/></svg>'],
            [ArtifactType::DIAGRAM, 'Release flow', "flowchart TD\n    A[Pull request] --> B{CI green?}\n    B -- yes --> C[Review]\n    B -- no --> A\n    C --> D[Merge]\n"],
        ];

        $made = [];
        foreach ($sources as $index => [$type, $title, $content]) {
            $artifact = $this->artifacts->create($user, $type, $title, $content, ArtifactAuthor::ASSISTANT, conversation: $conversation);
            $this->force($artifact, ['uuid' => Uuid::fromString(\sprintf(self::ARTIFACT, $index + 1))]);
            // the library sorts on these: one minute apart, in the order above
            $this->stamp($manager, $artifact, ['createdAt' => $this->ago(\sprintf('-%d minutes', 89 - $index)), 'updatedAt' => $this->ago(\sprintf('-%d minutes', 89 - $index))]);
            $made[] = $artifact;
        }
        $this->artifacts->revise($made[0], str_replace('3. Write the release notes', "3. Write the release notes\n4. Tell the team", $sources[0][2]), ArtifactAuthor::USER);
        $this->stamp($manager, $made[0], ['updatedAt' => $this->ago('-60 minutes')]);

        $this->message($manager, $conversation, 'assistant', 'Here is one artifact of each kind: a document, a slide deck, an interactive page, an image and a diagram.', '-85 minutes', [
            'steps' => array_map(fn (Artifact $artifact): array => $this->step('artifact_create', $artifact->getTitle(), '-88 minutes') + [
                'artifact' => ['id' => $artifact->getUuid()->toRfc4122(), 'version' => 1, 'type' => $artifact->getType()->value, 'title' => $artifact->getTitle()],
            ], $made),
        ]);
    }

    /**
     * A document the user imported into a project: the library and the project both have it to list.
     */
    private function upload(EntityManagerInterface $manager, User $user, Project $project): void
    {
        $text = "Sourdough notes\n\nFeed the starter twice a day with equal weights of flour and water.\nThe dough proofs for four hours at 26 degrees, then overnight in the fridge.\n";
        $artifact = $this->artifacts->import($user, 'Sourdough notes.txt', $text, 'text/plain', \strlen($text), false, $project);
        $this->force($artifact, ['uuid' => Uuid::fromString(\sprintf(self::ARTIFACT, 6))]);
        // the default tier of the suite is a public one: it would not be allowed to search a private document
        $artifact->setPrivacy(PrivacyLevel::PUBLIC);

        $source = (string) tempnam(sys_get_temp_dir(), 'ada-fixture-');
        file_put_contents($source, $text);
        $this->uploads->write($artifact, $source);
        unlink($source);

        $manager->persist($artifact);
        $this->stamp($manager, $artifact, ['createdAt' => $this->ago('-3 days'), 'updatedAt' => $this->ago('-3 days')]);
    }

    private function tasks(EntityManagerInterface $manager, User $user): void
    {
        $daily = ScheduledTaskFactory::new()->daily('07:30')->create([
            'owner' => $user,
            'title' => 'Morning weather',
            'description' => 'The weather of the day, every morning.',
            'prompt' => 'Give the weather forecast of the day for Lyon, in three lines.',
            'timezone' => 'UTC',
            'nextRunAt' => $this->ago('+22 hours'),
            'lastRunAt' => $this->ago('-2 hours'),
        ]);
        $weekly = ScheduledTaskFactory::new()->weekly(1, '09:00')->create([
            'owner' => $user,
            'title' => 'Weekly tech digest',
            'description' => 'What changed in the tools I follow.',
            'prompt' => 'Summarise the releases of the week for Symfony and Vue.',
            'timezone' => 'UTC',
            'notifyMode' => TaskNotifyMode::WHEN_RELEVANT,
            'remember' => true,
            'nextRunAt' => new \DateTimeImmutable('2026-03-16T09:00:00+00:00')->setTimezone($this->now()->getTimezone()),
            'lastRunAt' => $this->ago('-3 days'),
        ]);
        $once = ScheduledTaskFactory::createOne([
            'owner' => $user,
            'title' => 'Renew the passport',
            'description' => 'A one-off reminder.',
            'prompt' => 'Remind me to renew my passport and list the documents to bring.',
            'timezone' => 'UTC',
            'runAt' => $this->ago('+20 days'),
            'nextRunAt' => $this->ago('+20 days'),
        ]);
        $paused = ScheduledTaskFactory::new()->daily('18:00')->create([
            'owner' => $user,
            'title' => 'Evening recap (paused)',
            'description' => 'Paused for the holidays.',
            'prompt' => 'Sum up my day.',
            'timezone' => 'UTC',
            'active' => false,
            'nextRunAt' => null,
        ]);

        foreach ([$daily, $weekly, $once, $paused] as $task) {
            $this->stamp($manager, $task, ['createdAt' => $this->ago('-30 days'), 'updatedAt' => $this->ago('-30 days')]);
        }

        // a task answers in one conversation of its own, run after run (oldest first)
        $this->runs($manager, $daily, [
            ['-50 hours', ScheduledTaskRunStatus::FAILURE, null, 'The provider did not answer in time.'],
            ['-26 hours', ScheduledTaskRunStatus::SUCCESS, 'Cloudy, 11 °C, showers in the evening.', null],
            ['-2 hours', ScheduledTaskRunStatus::SUCCESS, "**Lyon, today**\n\nSunny, 14 °C in the afternoon.\nLight wind from the north.\nNo rain expected.", null],
        ]);
        $this->runs($manager, $weekly, [
            ['-3 days', ScheduledTaskRunStatus::SUCCESS, "- Symfony 8.2.3: security fixes\n- Vue 3.5.47: a hydration fix", null],
        ]);
    }

    /**
     * @param list<array{0: string, 1: ScheduledTaskRunStatus, 2: string|null, 3: string|null}> $runs
     */
    private function runs(EntityManagerInterface $manager, ScheduledTask $task, array $runs): void
    {
        $conversation = ConversationFactory::new()->scheduled()->create(['owner' => $task->getOwner(), 'title' => $task->getTitle()]);
        $this->force($conversation, ['uuid' => Uuid::fromString($this->uuidFor('task '.$task->getTitle()))]);
        $task->setConversation($conversation);

        $last = null;
        foreach ($runs as [$when, $status, $output, $error]) {
            $startedAt = $this->ago($when);
            if (null !== $output) {
                $this->message($manager, $conversation, 'user', (string) $task->getPrompt(), $when);
                $this->message($manager, $conversation, 'assistant', $output, $when);
                $last = $startedAt;
            }

            ScheduledTaskRunFactory::createOne([
                'task' => $task,
                'status' => $status,
                'startedAt' => $startedAt,
                'finishedAt' => $startedAt->modify('+12 seconds'),
                'scheduledFor' => $startedAt,
                'triggerType' => TaskTrigger::SCHEDULE,
                'output' => $output,
                'errorMessage' => $error,
                'conversation' => $conversation,
            ]);
        }

        $last ??= $this->ago($runs[0][0]);
        $this->stamp($manager, $conversation, ['createdAt' => $this->ago($runs[0][0]), 'updatedAt' => $last, 'lastActivityAt' => $last, 'lastReadAt' => $last]);
    }

    private function notifications(EntityManagerInterface $manager, User $user): void
    {
        $rows = [
            [NotificationKind::TASK_RESULT, 'Morning weather', 'Sunny, 14 °C in the afternoon.', '/scheduled-tasks', NotificationImportance::MEDIUM, '-2 hours', false],
            [NotificationKind::TASK_FAILURE, 'Morning weather failed', 'The provider did not answer in time.', '/scheduled-tasks', NotificationImportance::HIGH, '-50 hours', false],
            [NotificationKind::SECURITY, 'A terminal was linked to your account', 'laptop, from the profile page.', '/profile/devices', NotificationImportance::HIGH, '-5 days', true],
            [NotificationKind::AGENT_NOTICE, 'Your train leaves in one hour', null, '/chat/'.self::CONVERSATION_UNREAD, NotificationImportance::MEDIUM, '-6 days', true],
            [NotificationKind::SYSTEM, 'Your monthly quota is at 80%', 'It resets on the first of the month.', '/profile/usage', NotificationImportance::LOW, '-9 days', true],
        ];

        foreach ($rows as [$kind, $title, $body, $url, $importance, $when, $read]) {
            $notification = new Notification($user, $kind, $title, $body, $url, $importance);
            $manager->persist($notification);
            $manager->flush();
            $this->stamp($manager, $notification, ['createdAt' => $this->ago($when), 'readAt' => $read ? $this->ago($when)->modify('+1 hour') : null]);
        }
    }

    private function memory(EntityManagerInterface $manager, User $user): void
    {
        $themes = [
            ['Food', 'Vegetarian at home, cooks most evenings, allergic to peanuts.', 'Vegetarian at home, bakes sourdough on weekends.', [
                ['Is vegetarian at home', PrivacyLevel::PUBLIC, '-40 days'],
                ['Is allergic to peanuts', PrivacyLevel::PRIVATE, '-38 days'],
                ['Bakes sourdough on weekends', PrivacyLevel::PUBLIC, '-6 days'],
            ]],
            ['Work', 'Backend developer, works with Symfony, team of five.', 'Backend developer, works with Symfony.', [
                ['Works as a backend developer', PrivacyLevel::PUBLIC, '-60 days'],
                ['Uses Symfony and PostgreSQL daily', PrivacyLevel::PUBLIC, '-55 days'],
                ['Leads a team of five', PrivacyLevel::PRIVATE, '-20 days'],
            ]],
            ['Travel', 'Prefers the train, goes to Lyon often.', 'Prefers the train to the plane.', [
                ['Prefers the train to the plane', PrivacyLevel::PUBLIC, '-30 days'],
                ['Visits family in Lyon every month', PrivacyLevel::PRIVATE, '-12 days'],
            ]],
        ];

        foreach ($themes as [$name, $summary, $publicSummary, $facts]) {
            $theme = (new MemoryTheme())->setOwner($user)->setName($name);
            foreach ($facts as [$content, $privacy, $when]) {
                $theme->addFact((new MemoryFact())->setContent($content)->setPrivacy($privacy)->setObservedAt($this->ago($when)));
            }
            $theme->factsChanged();
            $theme->writeSummaries($summary, $publicSummary);
            $theme->writeSynthesis($summary, $publicSummary);
            $manager->persist($theme);
            $manager->flush();
            $updatedAt = $this->ago($facts[\count($facts) - 1][2]);
            $this->stamp($manager, $theme, ['contentUpdatedAt' => $updatedAt, 'synthesisUpdatedAt' => $updatedAt]);
        }
    }

    private function sources(EntityManagerInterface $manager, User $user): void
    {
        $feed = FeedFactory::createOne(['owner' => $user, 'label' => 'Symfony blog', 'url' => 'https://feeds.example.com/symfony.xml']);
        $feed->recordSync($this->ago('-1 hour'), null, 12);
        $broken = FeedFactory::createOne(['owner' => $user, 'label' => 'Hacker News', 'url' => 'https://feeds.example.com/hn.xml']);
        $broken->recordSync($this->ago('-1 hour'), 'The feed could not be read.', null);

        $calendar = CalendarFactory::createOne(['owner' => $user, 'label' => 'Personal', 'url' => 'https://calendar.example.com/personal.ics']);
        $calendar->recordSync($this->ago('-30 minutes'), null, 8);
        $team = CalendarFactory::createOne(['owner' => $user, 'label' => 'Team', 'url' => 'https://calendar.example.com/team.ics']);

        McpConnectorFactory::createOne([
            'owner' => $user,
            'label' => 'Issue tracker',
            'slug' => 'tracker',
            'url' => 'https://mcp.example.com/tracker',
            'instructions' => 'Read and file issues of the team tracker.',
            'toolsSnapshot' => [
                ['name' => 'create_issue', 'title' => 'Create an issue', 'description' => 'File a new issue.', 'input_schema' => ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]], 'read_only' => false],
                ['name' => 'search_issues', 'title' => 'Search issues', 'description' => 'Search the issues of a project.', 'input_schema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]], 'read_only' => true],
            ],
        ]);

        // one day apart: a listing sorted on the date never has to choose between two of them
        foreach ([$feed, $broken, $calendar, $team] as $index => $source) {
            $addedAt = $this->ago(\sprintf('-%d days', 20 - $index));
            $this->stamp($manager, $source, ['createdAt' => $addedAt, 'updatedAt' => $addedAt]);
        }
    }

    private function device(EntityManagerInterface $manager, User $user): void
    {
        $device = (new UserDevice())
            ->setUser($user)
            ->setName('laptop')
            ->setSlug('laptop')
            ->setPlatform('darwin')
            ->setCliVersion('0.6.0')
            ->setTokenHash(hash('sha256', 'e2e-device-token'))
            ->setLastSeenAt($this->ago('-5 hours'))
            ->setLastIp('192.0.2.10')
            ->setTrust(McpTrustLevel::READ_ONLY);
        $manager->persist($device);
    }

    private function usage(EntityManagerInterface $manager, User ...$users): void
    {
        // counted from the real day, not from NOW: the server sums the current month
        $today = new \DateTimeImmutable('today');
        foreach ($users as $index => $user) {
            $quota = new UserTokenUsage($user, $today->format('Y-m'));
            $this->force($quota, ['inputTokens' => 1_240_000 * ($index + 1), 'outputTokens' => 310_000 * ($index + 1)]);
            $manager->persist($quota);
            foreach ([0, 1, 2, 3, 5, 8] as $daysAgo) {
                foreach ([[UsageSource::CHAT, 'fast', 'mock-small', 42_000, 6_000], [UsageSource::SCHEDULED, 'smart', 'mock-large', 18_000, 2_500]] as [$source, $tier, $model, $input, $output]) {
                    $record = new UsageRecord($today->modify(\sprintf('-%d days', $daysAgo)), $source);
                    $this->force($record, [
                        'user' => $user,
                        'tier' => $tier,
                        'model' => $model,
                        'inputTokens' => $input * ($index + 1),
                        'outputTokens' => $output * ($index + 1),
                        'weightedInputTokens' => $input * ($index + 1),
                        'weightedOutputTokens' => $output * ($index + 1),
                        'units' => 3,
                    ]);
                    $manager->persist($record);
                }
            }
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $exchange role and content, one minute apart
     */
    private function conversation(EntityManagerInterface $manager, User $owner, string $title, string $when, array $exchange, ?string $uuid = null, bool $read = true): Conversation
    {
        $conversation = ConversationFactory::createOne(['owner' => $owner, 'title' => $title]);
        $this->force($conversation, ['uuid' => Uuid::fromString($uuid ?? $this->uuidFor($owner->getEmail().$title))]);
        $manager->flush();

        $at = $this->ago($when);
        foreach ($exchange as [$role, $content]) {
            $this->message($manager, $conversation, $role, $content, $when);
        }
        $this->stamp($manager, $conversation, ['createdAt' => $at, 'updatedAt' => $at, 'lastActivityAt' => $at, 'lastReadAt' => $read ? $at : $at->modify('-1 hour')]);

        return $conversation;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function message(EntityManagerInterface $manager, Conversation $conversation, string $role, string $content, string $when, array $attributes = []): void
    {
        $message = ChatMessageFactory::createOne(['conversation' => $conversation, 'role' => $role, 'content' => $content] + $attributes);
        $this->stamp($manager, $message, ['createdAt' => $this->ago($when)]);
    }

    /**
     * @return array{tool: string, detail: string, started_at: string, ended_at: string, ok: bool}
     */
    private function step(string $tool, string $detail, string $when): array
    {
        $at = $this->ago($when);

        return ['tool' => $tool, 'detail' => $detail, 'started_at' => $at->format(\DATE_ATOM), 'ended_at' => $at->modify('+2 seconds')->format(\DATE_ATOM), 'ok' => true];
    }

    /**
     * The purge empties the tables and leaves their counters where they were: an id is part of an address
     * (/projects/1), and of a screenshot.
     */
    private function restartSequences(EntityManagerInterface $manager): void
    {
        $connection = $manager->getConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return;
        }

        foreach ($connection->fetchFirstColumn('SELECT sequencename FROM pg_sequences WHERE schemaname = current_schema()') as $sequence) {
            $connection->executeStatement(\sprintf('ALTER SEQUENCE %s RESTART WITH 1', $connection->quoteSingleIdentifier($sequence)));
        }
    }

    /**
     * An address that is the same at every load: a v7-shaped id made from what names the conversation.
     */
    private function uuidFor(string $name): string
    {
        return \sprintf('0195f000-0000-7000-8000-%012d', crc32($name));
    }

    private function ago(string $offset): \DateTimeImmutable
    {
        return $this->now()->modify($offset);
    }

    private function now(): \DateTimeImmutable
    {
        // the columns hold local times: the instant is the same, written in the server's zone
        return new \DateTimeImmutable(self::NOW)->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    /**
     * Dates the entity gives itself when it is written (lifecycle callbacks, constructors): only a query moves them.
     *
     * @param array<string, \DateTimeImmutable|null> $fields
     */
    private function stamp(EntityManagerInterface $manager, object $entity, array $fields): void
    {
        $manager->flush();
        $metadata = $manager->getClassMetadata($entity::class);
        $columns = [];
        foreach ($fields as $field => $value) {
            $columns[$metadata->getColumnName($field)] = $value;
        }
        $types = array_fill_keys(array_keys($columns), Types::DATETIME_IMMUTABLE);

        $connection = $manager->getConnection();
        // `user` is a reserved word: the table is named as the mapping quotes it
        $table = $manager->getConfiguration()->getQuoteStrategy()->getTableName($metadata, $connection->getDatabasePlatform());
        $connection->update($table, $columns, ['id' => $metadata->getIdentifierValues($entity)['id']], $types);
        $manager->refresh($entity);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function force(object $entity, array $values): void
    {
        foreach ($values as $property => $value) {
            new \ReflectionProperty($entity, $property)->setValue($entity, $value);
        }
    }
}
