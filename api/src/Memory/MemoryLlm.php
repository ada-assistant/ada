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

namespace App\Memory;

use App\Ai\Tier\UtilityLlm;
use App\Entity\ChatMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

readonly class MemoryLlm
{
    /** must match MemoryTheme::$name's column width — a longer name throws mid-flush */
    private const int MAX_THEME_NAME_CHARS = 100;

    private const int MAX_SUMMARY_CHARS = 500;

    /** stated in the prompt to force selection over enumeration, sliced below because a model overruns it anyway */
    private const int MAX_FACTS_PER_EXTRACTION = 8;

    /** eight sentences of up to sixty words, as JSON, with room to spare */
    private const int EXTRACTION_MAX_TOKENS = 2000;

    /** a fact is a sentence or two: anything longer is the model copying the conversation */
    private const int MAX_FACT_CHARS = 600;

    /** themes the extraction prompt lists so the model reuses their names */
    private const int MAX_THEMES_IN_PROMPT = 30;

    private const int THEME_GIST_CHARS = 160;

    private const int MAX_REASON_CHARS = 300;

    /**
     * The extraction examples, in the language the facts must come out in: an example outweighs any
     * rule, and English examples pulled a French user's memory into English however firmly the
     * rules said otherwise. The English set is the fallback for any other locale.
     */
    private const array EXTRACTION_EXAMPLES = [
        'fr' => [
            'Demande quel casque acheter pour le vélo de sa fille -> {"topic": "Famille", "request": "quel casque acheter", "fact": "Fait du vélo avec sa fille, qui a son propre vélo et roule avec lui"}',
            'Son chat a uriné sur ses chaussures et demande comment enlever l\'odeur -> {"topic": "Animaux", "request": "comment enlever l\'odeur d\'urine de ses chaussures", "fact": "A un chat qui vit dans la maison"}',
            'Cherche à renouveler son équipement d\'équitation après trois ans de pause -> {"topic": "Loisirs", "request": "quel équipement d\'équitation racheter", "fact": "Pratique l\'équitation, qu\'il reprend après trois ans de pause"}',
            'Explique qu\'il apprend le japonais avec Anki puis des cours du soir pour préparer un séjour d\'un an à Osaka -> {"topic": "Langues", "request": "", "fact": "Apprend le japonais, d\'abord avec Anki puis en cours du soir, dans le but de passer un an à Osaka"}',
            'Dit qu\'il refuse d\'héberger le site de son association sur un cloud américain, par principe -> {"topic": "Associatif", "request": "", "fact": "Développe le site d\'une association dont l\'hébergement doit rester en Europe, les clouds américains étant écartés par principe"}',
            'Demande comment régler le frein à main de sa Golf 2017, qui a 120 000 km -> {"topic": "Voiture", "request": "comment régler le frein à main", "fact": "Possède une Golf de 2017 qui a 120 000 km"} (rien n\'est déduit de plus)',
            'Demande comment paralléliser des workers Symfony Messenger sur RabbitMQ -> {"topic": "Informatique", "request": "comment paralléliser les workers", "fact": "Développe une application Symfony dont les tâches asynchrones passent par Messenger et RabbitMQ"}',
            'Explore la faisabilité d\'une application de planning pour des clubs d\'escalade, dont celui que préside son frère -> {"topic": "Projets", "request": "", "fact": "Explore la faisabilité d\'une application de planning pour des clubs d\'escalade, son frère en présidant un"}',
            'Dit que sa fille de 4 ans refuse qu\'on lui coupe les ongles -> {"topic": "Famille", "request": "sa fille refuse qu\'on lui coupe les ongles", "fact": "A une fille de 4 ans"}',
            'Cherche un clavier gaming blanc à acheter -> (rien : un achat en cours)',
            'Demande un train de Nantes à Rennes lundi -> (rien : un trajet ne montre rien)',
            'Colle des résultats d\'analyse de sang et demande ce qu\'ils signifient -> (rien : une mesure ponctuelle)',
        ],
        'en' => [
            'Asks which helmet to buy for his daughter\'s bike -> {"topic": "Family", "request": "which helmet to buy", "fact": "Cycles with his daughter, who has her own bike and rides along with him"}',
            'His cat urinated on his shoes and asks how to remove the smell -> {"topic": "Pets", "request": "how to remove the urine smell from his shoes", "fact": "Has a cat that lives in the house"}',
            'Wants to renew his horse-riding gear after a three-year break -> {"topic": "Hobbies", "request": "which riding gear to buy again", "fact": "Rides horses, a hobby taken up again after a three-year break"}',
            'Explains he is learning Japanese with Anki then evening classes to prepare a year in Osaka -> {"topic": "Languages", "request": "", "fact": "Is learning Japanese, first with Anki then in evening classes, in order to spend a year in Osaka"}',
            'Says he refuses to host his association\'s website on an American cloud, on principle -> {"topic": "Volunteering", "request": "", "fact": "Builds the website of an association whose hosting must stay in Europe, American clouds being ruled out on principle"}',
            'Asks how to adjust the handbrake of his 2017 Golf, which has 120,000 km -> {"topic": "Car", "request": "how to adjust the handbrake", "fact": "Owns a 2017 Golf with 120,000 km"} (nothing more is deduced)',
            'Asks how to parallelise Symfony Messenger workers on RabbitMQ -> {"topic": "Computing", "request": "how to parallelise the workers", "fact": "Builds a Symfony application whose asynchronous jobs go through Messenger and RabbitMQ"}',
            'Explores the feasibility of a scheduling app for climbing clubs, his brother chairing one -> {"topic": "Projects", "request": "", "fact": "Explores the feasibility of a scheduling app for climbing clubs, his brother chairing one of them"}',
            'Says his 4-year-old daughter refuses to have her nails cut -> {"topic": "Family", "request": "his daughter refuses to have her nails cut", "fact": "Has a 4-year-old daughter"}',
            'Is looking for a white gaming keyboard to buy -> (nothing: a purchase in progress)',
            'Asks for a train from Nantes to Rennes on Monday -> (nothing: one trip shows nothing)',
            'Pastes blood test results and asks what they mean -> (nothing: a one-off measurement)',
        ],
    ];

    /**
     * Subjects offered to the model, a fixed list that never depends on what is already stored: a
     * list of the user's own themes made it force every fact into the closest one. It keeps the
     * labels from drifting ("Home" / "Logement" / "Maison") and leaves room for any other subject.
     */
    private const string TOPIC_HINTS = 'Famille, Santé, Alimentation, Voiture, Logement, Équipement, Informatique, Photographie, Animaux, Jardin, Travail, Loisirs, Voyages';

    /** spelled-out numbers a fact may use for a digit the user wrote in letters, and the other way round */
    private const array NUMBER_WORDS = [
        1 => ['un', 'une', 'one'], 2 => ['deux', 'two'], 3 => ['trois', 'three'], 4 => ['quatre', 'four'],
        5 => ['cinq', 'five'], 6 => ['six'], 7 => ['sept', 'seven'], 8 => ['huit', 'eight'],
        9 => ['neuf', 'nine'], 10 => ['dix', 'ten'], 11 => ['onze', 'eleven'], 12 => ['douze', 'twelve'],
    ];

    /**
     * What a fact never starts with: a purchase or a search in progress is not a lasting state, and
     * the model writes them anyway. A plan verb only counts in front of a purchase ("Veut acheter"):
     * a stated project or position ("Veut comprendre l'entraînement de modèles") is a fact.
     */
    private const string TRANSIENT_START = '/^(?:cherche|recherche|compare|ach[eè]te|looking for|is looking|is buying|compares?|(?:veut|souhaite|voudrait|wants? to|plans? to|is planning to)\s+(?:acheter|trouver|buy|find))\b/iu';

    public function __construct(
        private UtilityLlm $utilityLlm,
        private TranscriptRenderer $transcriptRenderer,
        #[Autowire('%kernel.default_locale%')]
        private string $locale = 'en',
        private ?LoggerInterface $logger = null,
        /** @var array<string, mixed> advanced.memory.options: sampling for every memory call, over the model's own */
        #[Autowire('%env(json:ADA_MEMORY_OPTIONS)%')]
        private array $options = ['temperature' => 0.1],
    ) {
    }

    /**
     * Everything these prompts produce ends up in the system prompt, which assistant.md says is
     * English "for documentation only" — the headings around the block, not the facts inside it.
     * Those are read back to the user and must be in their language, or the assistant either quotes
     * English at them or spends tokens translating its own memory on every turn. The language is the
     * owner's (User::getLocale()), the installation's only when they never chose one.
     */
    private function language(?string $locale): string
    {
        $locale = $locale ?? $this->locale;

        return \Locale::getDisplayLanguage($locale, 'en') ?: $locale;
    }

    /**
     * @param list<ChatMessage> $newMessages
     * @param string|null       $locale      the owner's locale, null for the installation's
     */
    public function foldWorkingSummary(?string $existing, array $newMessages, ?string $locale = null): string
    {
        $transcript = mb_substr($this->transcriptRenderer->render($newMessages, 500), 0, 5000);

        $currentSummary = (null !== $existing && '' !== trim($existing))
            ? trim($existing)
            : '(no summary yet)';
        $language = $this->language($locale);

        $prompt = <<<PROMPT
            You maintain a rolling summary of a conversation used as context for an AI assistant.
            Update the summary by integrating the new exchanges below into the current one.

            Rules (strictly enforced):
            - WRITE IN {$language}, whatever language these instructions are in.
            - FACTUAL ONLY: record only what the user explicitly states. Never infer, extrapolate, or assume.
              Example: if the user says "I'm testing Ollama's API", write "Is testing Ollama's API" — not "Is an Ollama expert".
            - SKIP EPHEMERAL content: ignore small talk, greetings, thanks, and anything with no lasting value
              (e.g. "Thanks!", "Great!", "I'm tired", "It's raining today").
            - PROPORTIONAL length: if the new exchanges add little, keep the summary short. Do NOT pad, repeat,
              or rephrase existing content to make it longer.
            - Do NOT describe the assistant's behaviour, personality, or actions — focus on the user only.
            - CONFLICT RESOLUTION: if a new exchange contradicts or corrects something in the current summary,
              replace the old information with the new one. Never keep both versions.
            - Capture: user requests, decisions, current task, technical context, stated preferences.
            - Return only the updated summary text, no preamble.

            Current summary:
            {$currentSummary}

            New exchanges to integrate:
            {$transcript}
            PROMPT;

        return $this->utilityLlm->invoke($prompt, 400);
    }

    /**
     * @param string                                     $document one conversation's raw excerpt
     * @param string|null                                $locale   the owner's locale, null for the installation's
     * @param list<array{name: string, summary: string}> $themes   the owner's existing themes, so a fact reuses their names
     *
     * @return Extraction|null null when the call broke down or its answer could not be read —
     *                         distinct from an empty extraction ("nothing new worth remembering"),
     *                         because the caller advances a watermark on the second and must not on
     *                         the first
     */
    public function extractMemories(string $document, ?string $locale = null, array $themes = []): ?Extraction
    {
        $prompt = <<<PROMPT
            CONVERSATION (raw transcript):
            {$document}
            PROMPT;

        // sampling comes from config.json (advanced.memory.options): extraction is selection, not
        // writing, and a quantized model loops at temperature 0
        $response = $this->utilityLlm->invoke($prompt, self::EXTRACTION_MAX_TOKENS, $this->extractionRules($locale, $themes), $this->options);

        $trimmed = trim($response);

        // UtilityLlm swallows platform errors and returns '', which is otherwise indistinguishable
        // from a legitimate "nothing new" — the exact blind spot that hid a weeks-long outage.
        if ('' === $trimmed) {
            $this->logger?->warning('Memory extraction returned nothing; the internal LLM call may have failed.', [
                'chars' => mb_strlen($document),
            ]);

            return null;
        }

        $decoded = self::decodeFacts($trimmed);

        // an answer that is not the JSON we asked for is a breakdown, not "nothing new": the
        // conversation keeps its place and comes back
        if (null === $decoded) {
            $this->logger?->warning('Memory extraction returned an answer that is not the expected JSON.', [
                'chars' => mb_strlen($document),
                'answer_chars' => mb_strlen($trimmed),
            ]);

            return null;
        }

        if ([] === $decoded['facts'] && [] === $decoded['dropped']) {
            $this->logger?->info('Memory extraction found no new fact: the model listed none.', ['chars' => mb_strlen($document)]);

            return new Extraction([], [], $trimmed, true, $decoded['reason']);
        }

        $userText = self::userText($document);
        $facts = [];
        $dropped = $decoded['dropped'];

        foreach ($decoded['facts'] as $fact) {
            if (self::numbersAreGrounded($fact->content, $userText)) {
                $facts[] = $fact;
            } else {
                $dropped[] = ['fact' => $fact, 'reason' => Extraction::UNGROUNDED_NUMBER];
            }
        }

        if (\count($facts) > self::MAX_FACTS_PER_EXTRACTION) {
            // the signal that the prompt stopped being obeyed: "the model selects" versus "the model
            // enumerates" is the whole difference between a memory box and a transcript
            $this->logger?->warning('Memory extraction overran its fact cap; keeping the first ones.', [
                'returned' => \count($facts),
                'cap' => self::MAX_FACTS_PER_EXTRACTION,
            ]);

            $facts = \array_slice($facts, 0, self::MAX_FACTS_PER_EXTRACTION);
        }

        if ([] === $facts && [] !== $dropped) {
            // the model did answer: this is the difference between "nothing to remember" and a filter
            // that is too strict. Counts only — a dropped fact is the user's data.
            $this->logger?->warning('Memory extraction dropped every fact the model returned.', [
                'chars' => mb_strlen($document),
                'ungrounded_number' => \count(array_filter($dropped, static fn (array $d): bool => Extraction::UNGROUNDED_NUMBER === $d['reason'])),
                'transient' => \count(array_filter($dropped, static fn (array $d): bool => Extraction::TRANSIENT === $d['reason'])),
            ]);
        }

        return new Extraction($facts, $dropped, $trimmed);
    }

    /**
     * The rules half of the extraction prompt, a real system message so an instruction never reads as
     * one more piece of the transcript.
     *
     * Written for a capable model, which is asked for what a small one could not do: a fact that
     * carries its context (since when, what for, who, why), a subject that reuses the name of a theme
     * the user already has, and a judgement of what is lasting. Two things the earlier small-model
     * prompt learned stay, because a larger model still does them: examples outweigh rules, and
     * the problem of the day (a purchase, an errand, an incident) leaks into the sentence unless it is
     * ruled out by name.
     *
     * @param list<array{name: string, summary: string}> $themes
     */
    private function extractionRules(?string $locale, array $themes): string
    {
        $language = $this->language($locale);
        $maxFacts = self::MAX_FACTS_PER_EXTRACTION;
        $hints = self::TOPIC_HINTS;
        $examples = implode("\n", array_map(
            static fn (string $example): string => '- '.$example,
            self::EXTRACTION_EXAMPLES[substr($locale ?? $this->locale, 0, 2)] ?? self::EXTRACTION_EXAMPLES['en'],
        ));

        $known = '';

        if ([] !== $themes) {
            $lines = array_map(
                static function (array $theme): string {
                    $name = trim((string) preg_replace('/\s+/u', ' ', $theme['name']));
                    $gist = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $theme['summary'])), 0, self::THEME_GIST_CHARS);

                    return '' === $gist ? '- '.$name : \sprintf('- %s: %s', $name, $gist);
                },
                \array_slice($themes, 0, self::MAX_THEMES_IN_PROMPT),
            );

            $known = "\nThemes this user's memory already has (name: what it covers):\n".implode("\n", $lines)."\n"
                ."When a fact belongs to one of them, use its exact name as the topic. When a fact is about something\n"
                ."more specific that none of them covers (a particular car, project, tool or person), name that subject\n"
                ."instead. Never force a fact into a theme it does not fit.\n";
        }

        return <<<PROMPT
            You keep a personal memory for one human user. Read the conversation and extract the lasting
            facts it shows about that user.

            Answer with JSON only, no text around it, in this shape:
            {"facts": [{"topic": "...", "request": "...", "fact": "..."}], "reason": ""}
            - topic: one or two words in {$language} naming the subject the fact is about. For a brand-new
              subject pick the closest of: {$hints}, or write another precise one.
            - request: what the user was asking or doing, in a few words (the question, the task, the
              problem, the purchase), or empty. Write it BEFORE the fact: this is where the problem of the
              day goes, so that it stays out of the fact.
            - fact: one or two sentences in {$language}, at most 60 words, starting with a verb and never
              with "The user", "He" or "She". It never repeats the request. It carries its context: since when, what for, who is
              concerned, the reason behind a choice. "Owns a car" is too thin to be worth keeping; say
              which one, since when, what it is used for, when the conversation says it. When it is about
              someone else, say who ("His wife...", "Her daughter...").
            - One fact per subject: gather everything lasting the conversation shows about it.
            - reason: leave it empty when you list facts. When you list none, one short sentence in {$language}
              saying why (for instance a general question that shows nothing about their own situation).
              A theme above that already covers the subject is never a reason: duplicates are handled later.
            {$known}
            Read what the conversation REVEALS about the user, not what they asked. A question is almost
            always about something in their life: a car they own, a codebase they maintain, a tool they run,
            a person they live with, a project they build. That situation is the fact; the question, the
            repair, the bug or the purchase is not. Keep a fact when it will still be true in six months
            and would change how you answer them later: what they own or use, where and with whom they
            live, their job, their health, a stated position or preference, a project or learning path they
            are on with its milestones, a project they are exploring and what they want from it (an idea
            the conversation is really about counts, you need not wait for a decision; a passing curiosity
            does not), a technical stack they work with, a hard constraint they named, or
            the central ideas of an in-depth conversation (what they build, why, which decisions they made
            and for what reason).

            Not facts: the question or task itself, a purchase or a search in progress, a one-off errand,
            trip or incident, a measurement or test result, a general question that shows nothing about the
            user's own situation. Never invent anything: only what the user says or plainly shows about
            their own life counts (asking how to adjust a Golf 2017's handbrake shows they own that car).

            Examples (conversation -> what to keep):
            {$examples}

            Rules:
            - Write every topic and every fact in {$language}, even if the conversation or these
              instructions are in another language. Never write English unless {$language} is English.
            - Numbers, dates and names are welcome when the user wrote them; copy them exactly. Never add
              one the user did not write, and never read a size such as 90x190 as an age.
            - A fact states the lasting situation and nothing else: never the question, the task, the bug or
              the problem of the day, never how you know it ("as shown by...", "according to the
              conversation"), and never a detail the user did not state (who does a repair, why, how
              often). A fact that needs "because he asked" to be true is not a fact.
            - Facts about the user only. Lines starting with "Assistant : " are the assistant's words,
              never a source of facts. A company, tool or place the user merely mentions is not where
              they live or what they own.
            - At most {$maxFacts} facts. A conversation that only shows a one-off errand or an idle question
              gives none; one where the user talks about their own car, home, family, work, code or tools
              gives at least one.
            - If there is nothing to keep, answer {"facts": [], "reason": "..."} with the reason.
            PROMPT;
    }

    /**
     * The user's own lines of the transcript, the only place a fact about them can come from. A
     * message keeps its own line breaks when rendered, so a block is read from its "User : " opener
     * up to the next "Assistant : " one: keeping only the prefixed lines lost every number a pasted
     * list or a second paragraph carried, and the facts built on them with it.
     */
    private static function userText(string $document): string
    {
        $kept = [];
        $user = false;

        foreach (explode("\n", $document) as $line) {
            if (str_starts_with($line, 'User : ')) {
                $user = true;
            } elseif (str_starts_with($line, 'Assistant : ')) {
                $user = false;
            }

            if ($user) {
                $kept[] = $line;
            }
        }

        return mb_strtolower(implode("\n", $kept));
    }

    /**
     * A small model reads "(90x190)" as a nine-year-old. Every number in a fact has to be one the
     * user wrote, as digits or as a word; a fact with an invented one is dropped rather than
     * corrected, since the rest of it is probably as unreliable.
     */
    private static function numbersAreGrounded(string $fact, string $userText): bool
    {
        preg_match_all('/\d+/', $fact, $m);

        if ([] === $m[0]) {
            return true;
        }

        preg_match_all('/\d+/', $userText, $written);
        $written = array_map('intval', $written[0]);

        foreach ($m[0] as $number) {
            $number = (int) $number;

            if (\in_array($number, $written, true)) {
                continue;
            }

            $words = self::NUMBER_WORDS[$number] ?? [];

            if ([] !== $words && 1 === preg_match('/\b(?:'.implode('|', $words).')\b/u', $userText)) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * "NONE", "none", "NONE.", "**NONE**", "- NONE" — the sentinel survives whatever decoration the
     * model wraps it in. Only letters are compared, so a real answer that merely starts with the
     * word keeps its other letters and never matches. Used by the per-line subject labelling.
     */
    private static function isNoneSentinel(string $text): bool
    {
        return 'none' === mb_strtolower((string) preg_replace('/[^\p{L}]+/u', '', $text));
    }

    /**
     * The JSON a model answered, found whatever surrounds it (a code fence, a lead-in sentence, a
     * closing remark): cut from the first brace or bracket to the last matching one. Null when there
     * is none, or when what is there does not decode to an array — which is not "an empty answer".
     *
     * @return array<mixed>|null
     */
    private static function decodeJson(string $response): ?array
    {
        $object = strpos($response, '{');
        $list = strpos($response, '[');
        $start = false === $object ? $list : (false === $list ? $object : min($object, $list));

        if (false === $start) {
            return null;
        }

        $end = strrpos($response, '{' === $response[$start] ? '}' : ']');

        if (false === $end || $end < $start) {
            return null;
        }

        $data = json_decode(substr($response, $start, $end - $start + 1), true);

        return \is_array($data) ? $data : null;
    }

    /**
     * The JSON object the model was asked for. Models wrap it in a code fence or a lead-in sentence,
     * so the JSON is cut from its first brace (or bracket) to the last one, and a bare list of facts
     * is accepted too. A fact may be a plain string, but one without text is skipped. A fact that
     * opens like a search or a plan is dropped (and reported).
     *
     * @return array{facts: list<LabelledFact>, dropped: list<array{fact: LabelledFact, reason: string}>, reason: string|null}|null
     *                                                                                                                              null when there is no readable JSON — which is not "no fact"
     */
    private static function decodeFacts(string $response): ?array
    {
        $data = self::decodeJson($response);

        if (null === $data) {
            return null;
        }

        $items = array_is_list($data) ? $data : ($data['facts'] ?? null);

        if (!\is_array($items)) {
            return null;
        }

        $facts = [];
        $dropped = [];

        foreach ($items as $item) {
            $text = \is_string($item) ? $item : (\is_array($item) && \is_string($item['fact'] ?? null) ? $item['fact'] : null);

            if (null === $text) {
                continue;
            }

            $text = trim((string) preg_replace('/\s+/u', ' ', $text));

            if ('' === $text) {
                continue;
            }

            $topic = \is_array($item) && \is_string($item['topic'] ?? null)
                ? trim((string) preg_replace('/\s+/u', ' ', $item['topic']))
                : '';
            $fact = new LabelledFact(
                mb_substr($text, 0, self::MAX_FACT_CHARS),
                '' === $topic ? null : mb_substr($topic, 0, self::MAX_THEME_NAME_CHARS),
            );

            if (1 === preg_match(self::TRANSIENT_START, $text)) {
                $dropped[] = ['fact' => $fact, 'reason' => Extraction::TRANSIENT];
            } else {
                $facts[] = $fact;
            }
        }

        return ['facts' => $facts, 'dropped' => $dropped, 'reason' => self::reasonOf($data)];
    }

    /**
     * Why the model kept nothing, one line in its own words. Read from any answer, used only when no
     * fact came out of it.
     *
     * @param array<mixed> $data
     */
    private static function reasonOf(array $data): ?string
    {
        if (!\is_string($data['reason'] ?? null)) {
            return null;
        }

        $reason = trim((string) preg_replace('/\s+/u', ' ', $data['reason']));

        return '' === $reason ? null : mb_substr($reason, 0, self::MAX_REASON_CHARS);
    }

    /**
     * What the model decides about each new fact of a theme that already holds some: nothing to add
     * (the theme already says it), a more precise or more recent version of existing facts (which it
     * replaces), or a plain addition. Only what a word comparison could not settle gets here. The
     * ids come back as the model wrote them and are validated by the caller, who owns what is
     * deleted: an answer naming a fact the theme does not hold simply adds.
     *
     * @param array<int, string> $existing the theme's facts, id => content
     * @param list<string>       $new
     *
     * @return array<int, array{action: string, ids: list<int>}>|null by 0-based index of the new fact (a garbled
     *                                                                entry is absent); null when the call broke down
     */
    public function reconcileFacts(string $theme, array $existing, array $new): ?array
    {
        $known = [];
        foreach ($existing as $id => $content) {
            $known[] = \sprintf('[%d] %s', $id, $content);
        }

        $numbered = [];
        foreach ($new as $i => $content) {
            $numbered[] = ($i + 1).'. '.$content;
        }

        $system = <<<PROMPT
            You keep a user's personal memory. A theme already holds some facts, each with an id.
            Decide what to do with each new numbered fact:
            - "skip": an existing fact already says the same thing, the new one adds nothing.
            - "replace": the new fact says the same thing as one or several existing facts but is more
              precise, more complete or more recent (an update, a correction). List their ids.
            - "add": anything else, including a fact that merely belongs to the same subject.
            When in doubt, answer "add": a duplicate is harmless, a lost fact is not. Never replace a fact
            that says something the new one does not.

            Answer with JSON only:
            {"decisions": [{"n": 1, "action": "add"}, {"n": 2, "action": "skip"}, {"n": 3, "action": "replace", "ids": [12]}]}
            PROMPT;

        $prompt = "THEME: {$theme}\n\nEXISTING FACTS:\n".implode("\n", $known)."\n\nNEW FACTS:\n".implode("\n", $numbered);

        $response = trim($this->utilityLlm->invoke($prompt, 60 * \count($new) + 100, $system, $this->options));
        $data = '' === $response ? null : self::decodeJson($response);
        $items = null === $data ? null : ($data['decisions'] ?? (array_is_list($data) ? $data : null));

        if (!\is_array($items)) {
            $this->logger?->warning('Memory reconciliation returned nothing usable; the new facts are added as they are.', ['facts' => \count($new), 'answer_chars' => mb_strlen($response)]);

            return null;
        }

        $decisions = [];

        foreach ($items as $item) {
            if (!\is_array($item) || !\is_int($item['n'] ?? null) || !\is_string($item['action'] ?? null)) {
                continue;
            }

            $index = $item['n'] - 1;
            $action = strtolower(trim($item['action']));

            if ($index < 0 || $index >= \count($new) || isset($decisions[$index]) || !\in_array($action, ['add', 'skip', 'replace'], true)) {
                continue;
            }

            $ids = \is_array($item['ids'] ?? null) ? array_values(array_filter($item['ids'], \is_int(...))) : [];
            $decisions[$index] = ['action' => $action, 'ids' => $ids];
        }

        return $decisions;
    }

    /**
     * The theme each fact parked in the catch-all belongs to: one the user already has (by its exact
     * name) or a new one that at least two of these facts share. Facts that fit nothing are left out
     * and stay where they are. The caller checks every name: this only proposes.
     *
     * @param list<string>                               $facts
     * @param list<array{name: string, summary: string}> $themes
     *
     * @return array<int, string>|null fact index (0-based) => theme name; a fact left in "Other" or a
     *                                 garbled entry is absent; null when the call broke down
     */
    public function assignThemes(array $facts, array $themes, ?string $locale = null): ?array
    {
        $language = $this->language($locale);

        $numbered = [];
        foreach ($facts as $i => $fact) {
            $numbered[] = ($i + 1).'. '.$fact;
        }

        $known = array_map(
            static function (array $theme): string {
                $name = trim((string) preg_replace('/\s+/u', ' ', $theme['name']));
                $gist = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $theme['summary'])), 0, self::THEME_GIST_CHARS);

                return '' === $gist ? '- '.$name : \sprintf('- %s: %s', $name, $gist);
            },
            \array_slice($themes, 0, self::MAX_THEMES_IN_PROMPT),
        );

        $system = <<<PROMPT
            You tidy a user's personal memory. These numbered facts were left in a catch-all theme.
            For each one, say which theme it belongs to:
            - the exact name of one of the existing themes below, when it fits; or
            - a new theme name (one to three words in {$language}) when at least two of these facts are
              about the same subject that no existing theme covers: give those facts the same new name; or
            - nothing: leave the fact out of your answer when it fits no theme.
            Never force a fact into a theme it does not fit.

            Answer with JSON only:
            {"assignments": [{"n": 1, "theme": "Voiture"}, {"n": 2, "theme": "Jardinage"}]}
            PROMPT;

        $prompt = "EXISTING THEMES:\n".([] === $known ? '(none)' : implode("\n", $known))."\n\nFACTS:\n".implode("\n", $numbered);

        $response = trim($this->utilityLlm->invoke($prompt, 40 * \count($facts) + 100, $system, $this->options));
        $data = '' === $response ? null : self::decodeJson($response);
        $items = null === $data ? null : ($data['assignments'] ?? (array_is_list($data) ? $data : null));

        if (!\is_array($items)) {
            $this->logger?->warning('Memory tidy-up returned nothing usable; the facts stay where they are.', ['facts' => \count($facts), 'answer_chars' => mb_strlen($response)]);

            return null;
        }

        $assigned = [];

        foreach ($items as $item) {
            if (!\is_array($item) || !\is_int($item['n'] ?? null) || !\is_string($item['theme'] ?? null)) {
                continue;
            }

            $index = $item['n'] - 1;
            $theme = trim((string) preg_replace('/\s+/u', ' ', $item['theme']), " \t\"'*`[]");

            if ($index < 0 || $index >= \count($facts) || '' === $theme || isset($assigned[$index])) {
                continue;
            }

            $assigned[$index] = mb_substr($theme, 0, self::MAX_THEME_NAME_CHARS);
        }

        return $assigned;
    }

    /**
     * Gives a subject to facts that arrived without one (memory_save), one numbered line each. Same
     * fixed hints as the extraction and never the user's own themes: the model must not be asked to
     * pick from a short closed list, it forces every fact into the nearest entry. A line the model
     * garbles is simply absent from the result and that fact is filed under "Other".
     *
     * @param list<string> $facts
     * @param string|null  $locale the owner's locale, null for the installation's
     *
     * @return array<int, string>|null fact index (0-based) => subject; null when the call broke down
     */
    public function labelFacts(array $facts, ?string $locale = null): ?array
    {
        $language = $this->language($locale);
        $hints = self::TOPIC_HINTS;

        $numbered = [];
        foreach ($facts as $i => $fact) {
            $numbered[] = ($i + 1).'. '.$fact;
        }

        $system = <<<PROMPT
            You give a subject to short facts about a user.

            For each numbered fact, answer one line: the number, a colon, the subject.
            Example:
            1: Famille
            2: Travail

            Rules:
            - The subject is one or two words in {$language}. Pick the one that fits best among: {$hints}.
              Only if none fits, write another precise subject.
            - Answer only the lines, nothing else.
            PROMPT;

        $response = trim($this->utilityLlm->invoke("FACTS:\n".implode("\n", $numbered), 15 * \count($facts) + 40, $system, $this->options));

        if ('' === $response) {
            $this->logger?->warning('Memory labelling returned nothing; the internal LLM call may have failed.', ['facts' => \count($facts)]);

            return null;
        }

        $labels = [];

        foreach (explode("\n", $response) as $line) {
            if (1 !== preg_match('/^\s*(\d+)\s*[:.)\-]\s*(.+?)\s*$/u', $line, $m)) {
                continue;
            }

            $index = (int) $m[1] - 1;
            $topic = trim($m[2], " \t\"'*`[]");

            if ($index < 0 || $index >= \count($facts) || '' === $topic || isset($labels[$index])) {
                continue;
            }

            $labels[$index] = mb_substr((string) preg_replace('/\s+/u', ' ', $topic), 0, self::MAX_THEME_NAME_CHARS);
        }

        return $labels;
    }

    /**
     * The precise thing each fact is about — a product, a vehicle, a project, a person — or nothing.
     * One numbered line per fact, the only shape the small model answers reliably; measured on real
     * facts it names "Seat Ateca", "Symfony", "lavande" and says NONE for "A une fille". A subject
     * that keeps coming back across conversations earns its own theme (SubjectSplitter).
     *
     * @param list<string> $facts
     * @param list<string> $known subjects already given to the owner's other facts, so "VW Golf" and
     *                            "Volkswagen Golf" do not become two subjects (and never reach the three facts a theme needs)
     *
     * @return array<int, string|null>|null fact index (0-based) => subject, null for "nothing
     *                                      specific"; a garbled line is absent; null when the call broke down
     */
    public function subjectsOf(array $facts, array $known = []): ?array
    {
        $numbered = [];
        foreach ($facts as $i => $fact) {
            $numbered[] = ($i + 1).'. '.$fact;
        }

        $system = <<<PROMPT
            Each numbered line is a fact about a user. For each one, name the specific thing it is
            about: a named product, vehicle, project, software, person, animal, plant or place, as
            written in the fact.

            Name the same thing the same way everywhere, in its fullest form ("Volkswagen Golf",
            never "VW Golf" or "Golf" on another line). When a list of known subjects is given and the
            fact is about one of them, answer that exact spelling.

            Answer one line per fact: the number, a colon, the name. If the fact names nothing
            specific, answer NONE.
            Example:
            1: Seat Ateca
            2: NONE
            3: Lightroom
            Answer only the lines.
            PROMPT;

        $prompt = ([] === $known ? '' : "KNOWN SUBJECTS:\n".implode("\n", array_map(static fn (string $s): string => '- '.$s, $known))."\n\n")
            ."FACTS:\n".implode("\n", $numbered);

        $response = trim($this->utilityLlm->invoke($prompt, 15 * \count($facts) + 40, $system, $this->options));

        if ('' === $response) {
            $this->logger?->warning('Memory subject labelling returned nothing; the internal LLM call may have failed.', ['facts' => \count($facts)]);

            return null;
        }

        $subjects = [];

        foreach (explode("\n", $response) as $line) {
            if (1 !== preg_match('/^\s*(\d+)\s*[:.)\-]\s*(.+?)\s*$/u', $line, $m)) {
                continue;
            }

            $index = (int) $m[1] - 1;
            $subject = trim($m[2], " \t\"'*`[]");

            if ($index < 0 || $index >= \count($facts) || '' === $subject || \array_key_exists($index, $subjects)) {
                continue;
            }

            $subjects[$index] = self::isNoneSentinel($subject)
                ? null
                : mb_substr((string) preg_replace('/\s+/u', ' ', $subject), 0, self::MAX_THEME_NAME_CHARS);
        }

        return $subjects;
    }

    /**
     * Rewrites the facts about one subject into as few as say the same, without the repetition: six
     * conversations about a car each restated "owns a 2017 Golf" with one more detail. Every fact it
     * returns names the numbers of the facts it replaces; the caller checks them (the numbers in the
     * text, what is replaced, the privacy level) and keeps whatever is not covered. Facts of this
     * shape only, like the extraction: one or two sentences, opening on a verb.
     *
     * @param list<string> $facts
     * @param string|null  $locale the owner's locale, null for the installation's
     *
     * @return list<array{text: string, from: list<int>}>|null `from` holds 0-based fact indexes, at least two of them; null when the call broke down or the answer is unreadable
     */
    public function condenseFacts(string $subject, array $facts, ?string $locale = null): ?array
    {
        $language = $this->language($locale);

        $numbered = [];
        foreach ($facts as $i => $fact) {
            $numbered[] = ($i + 1).'. '.$fact;
        }

        $system = <<<PROMPT
            You tidy a user's personal memory. These numbered facts are all about the same subject and
            several of them repeat each other. Rewrite them into as few facts as possible, in {$language}:
            - no repetition: say each thing once;
            - keep every distinct detail (names, numbers, dates, causes, what was tried), never add one;
            - one or two sentences a fact, opening on a verb and without a grammatical subject;
            - two facts about different matters (a defect and a plan) stay two facts.
            Each fact you write lists the numbers of the facts it replaces, at least two. A fact that
            repeats nothing is left out of your answer and stays as it is.

            Answer with JSON only:
            {"facts": [{"text": "Possède une Volkswagen Golf de 2017 …", "from": [1, 3, 4]}]}
            PROMPT;

        $prompt = "SUBJECT: {$subject}\n\nFACTS:\n".implode("\n", $numbered);

        $response = trim($this->utilityLlm->invoke($prompt, 250 * \count($facts) + 100, $system, $this->options));
        $data = '' === $response ? null : self::decodeJson($response);
        $items = null === $data ? null : ($data['facts'] ?? (array_is_list($data) ? $data : null));

        if (!\is_array($items)) {
            $this->logger?->warning('Memory condensing returned nothing usable; the facts stay as they are.', ['facts' => \count($facts), 'answer_chars' => mb_strlen($response)]);

            return null;
        }

        $condensed = [];

        foreach ($items as $item) {
            if (!\is_array($item) || !\is_string($item['text'] ?? null) || !\is_array($item['from'] ?? null)) {
                continue;
            }

            $text = trim((string) preg_replace('/\s+/u', ' ', $item['text']));
            $from = [];

            foreach ($item['from'] as $n) {
                if (\is_int($n) && $n >= 1 && $n <= \count($facts)) {
                    $from[$n - 1] = $n - 1;
                }
            }

            if ('' === $text || mb_strlen($text) > self::MAX_FACT_CHARS || \count($from) < 2) {
                continue;
            }

            $condensed[] = ['text' => $text, 'from' => array_values($from)];
        }

        return $condensed;
    }

    /**
     * The index entry of a theme — what the system prompt carries instead of the facts, which
     * memory_read serves. It says what the theme covers and its notable specifics ("Les voitures de
     * Chloé : une Seat Ateca au quotidien et un projet de passage à l'électrique"), and never restates
     * the facts one by one: a condensed list grew with the theme until a theme of seventeen facts had
     * seventeen facts for a summary. Names, numbers and dates are copied, never computed. Plain text,
     * capped here because a model overruns the limits it is told about.
     *
     * @param list<string> $facts
     * @param string|null  $locale    the owner's locale, null for the installation's
     * @param string|null  $firstName how the sentence names the user, null to leave them unnamed
     */
    public function summarizeTheme(string $name, array $facts, ?string $locale = null, ?string $firstName = null): ?string
    {
        $language = $this->language($locale);
        $firstName = null !== $firstName && '' !== trim($firstName) ? trim($firstName) : null;

        $naming = null !== $firstName
            ? "Name the user as \"{$firstName}\".\nExample: {$firstName}'s woodworking: furniture built from reclaimed oak in a garage workshop, and a preference for hand tools over machines"
            : "Do not name the user.\nExample: Woodworking: furniture built from reclaimed oak in a garage workshop, and a preference for hand tools over machines";

        $system = <<<PROMPT
            You write the index entry of a theme in a user's memory.

            Write one or two sentences in {$language}, at most 40 words in total, saying what this theme
            covers about the user: the subjects and situations the facts are about, with their notable
            specifics (a name, a model, a project, a date). {$naming}

            Rules:
            - Bring the facts together; do not list them one by one or copy them.
            - Copy a name, a number or a date exactly as written in the facts; never compute one (no
              counting, no totals).
            - Output only the sentences.
            PROMPT;

        $user = "TOPIC: {$name}\n\nFACTS:\n".implode("\n", array_map(static fn (string $f): string => '- '.$f, $facts));

        $response = trim($this->utilityLlm->invoke($user, 250, $system, $this->options));

        if ('' === $response) {
            $this->logger?->warning('Theme summary returned nothing; the internal LLM call may have failed.', ['facts' => \count($facts)]);

            return null;
        }

        $response = trim((string) preg_replace('/\s+/u', ' ', $response));

        return mb_strlen($response) > self::MAX_SUMMARY_CHARS
            ? rtrim(mb_substr($response, 0, self::MAX_SUMMARY_CHARS), ' ,;:-').'…'
            : $response;
    }
}
