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

use App\Ai\Tier\OneShotLlm;
use App\Entity\ChatMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

readonly class MemoryLlm
{
    /** must match MemoryTheme::$name's column width — a longer name throws mid-flush */
    // what one fold call reads by default: sized for a small memory model, raised by advanced.memory.fold_chars
    public const int FOLD_CHARS = 5_000;
    public const int FOLD_CHARS_PER_MESSAGE = 500;
    // what the summary may say; UserMemoryProvider's reader shows as much
    public const int SUMMARY_WORDS = 600;
    private const int SUMMARY_MAX_TOKENS = 1_200;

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

    public function __construct(
        #[Autowire(service: 'app.memory_llm')]
        private OneShotLlm $oneShotLlm,
        private TranscriptRenderer $transcriptRenderer,
        #[Autowire('%kernel.default_locale%')]
        private string $locale = 'en',
        private ?LoggerInterface $logger = null,
        /** @var array<string, mixed> advanced.memory.options: sampling for every memory call, over the model's own */
        #[Autowire('%env(json:ada:ADA_MEMORY_OPTIONS)%')]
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
     * The summary stands for the messages the assistant no longer reads, so it keeps both sides of
     * the conversation: what was asked and what was answered, decided or produced.
     *
     * @param list<ChatMessage> $newMessages
     * @param string|null       $locale             the owner's locale, null for the installation's
     * @param int               $maxChars           what one call reads of the exchanges; the caller sizes its batch on it
     * @param int               $maxCharsPerMessage what it reads of one message
     */
    public function foldWorkingSummary(?string $existing, array $newMessages, ?string $locale = null, int $maxChars = self::FOLD_CHARS, int $maxCharsPerMessage = self::FOLD_CHARS_PER_MESSAGE): string
    {
        $transcript = mb_substr($this->transcriptRenderer->render($newMessages, $maxCharsPerMessage), 0, $maxChars);

        $currentSummary = (null !== $existing && '' !== trim($existing))
            ? trim($existing)
            : '(no summary yet)';
        $language = $this->language($locale);
        $words = self::SUMMARY_WORDS;

        $prompt = <<<PROMPT
            You maintain the running summary of a conversation between a user and an AI assistant.
            The assistant reads it in place of the older messages, which it no longer sees: whatever
            the summary leaves out is lost to it. Update the summary by integrating the new exchanges
            below into the current one.

            Rules (strictly enforced):
            - WRITE IN {$language}, whatever language these instructions are in.
            - KEEP WHAT THE CONVERSATION NEEDS TO GO ON: what the user wants and why, what was decided,
              what the assistant answered or produced (its conclusions, the key facts, figures, names,
              file names and commands), what was tried and did not work, the constraints and preferences
              the user stated, and what is still open.
            - FACTUAL ONLY: record what was said or done. Never infer, extrapolate, or assume.
              Example: if the user says "I'm testing Ollama's API", write "Is testing Ollama's API" — not "Is an Ollama expert".
            - SKIP EPHEMERAL content: small talk, greetings, thanks, and anything with no lasting value.
            - CONFLICT RESOLUTION: if a new exchange contradicts or corrects something in the current summary,
              replace the old information with the new one. Never keep both versions.
            - DENSE: short sentences, under plain labels when it helps (Goal, Done, Decisions, Open).
              At most {$words} words. If the new exchanges add little, change little: do NOT pad or rephrase.
            - Return only the updated summary text, no preamble.

            Current summary:
            {$currentSummary}

            New exchanges to integrate:
            {$transcript}
            PROMPT;

        return $this->oneShotLlm->invoke($prompt, self::SUMMARY_MAX_TOKENS);
    }

    /**
     * @param string                                     $document one conversation's raw excerpt
     * @param string|null                                $locale   the owner's locale, null for the installation's
     * @param list<array{name: string, summary: string}> $themes   the owner's existing themes, so a fact reuses their names
     * @param list<string>                               $noted    what memory_save already recorded from this conversation, which is not to be said again
     *
     * @return Extraction|null null when the call broke down or its answer could not be read —
     *                         distinct from an empty extraction ("nothing new worth remembering"),
     *                         because the caller advances a watermark on the second and must not on
     *                         the first
     */
    public function extractMemories(string $document, ?string $locale = null, array $themes = [], array $noted = []): ?Extraction
    {
        $already = [] === $noted ? '' : "ALREADY NOTED during this conversation (do not repeat these):\n".implode("\n", array_map(static fn (string $n): string => '- '.$n, $noted))."\n\n";
        $prompt = <<<PROMPT
            {$already}CONVERSATION (raw transcript):
            {$document}
            PROMPT;

        // sampling comes from the configuration (advanced.memory.options): extraction is selection, not
        // writing, and a quantized model loops at temperature 0
        $response = $this->oneShotLlm->invoke($prompt, self::EXTRACTION_MAX_TOKENS, $this->extractionRules($locale, $themes), $this->options);

        $trimmed = trim($response);

        // OneShotLlm swallows platform errors and returns '', which is otherwise indistinguishable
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

        $userText = Grounding::userText($document);
        $facts = [];
        $dropped = $decoded['dropped'];

        foreach ($decoded['facts'] as $fact) {
            if (Grounding::numbersAreGrounded($fact->content, $userText)) {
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
                    // the whole index entry, not its first words: the model decides from it whether a
                    // fact is already covered, and a cut sentence covers nothing
                    $gist = trim((string) preg_replace('/\s+/u', ' ', $theme['summary']));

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
            - fact: one to three sentences in {$language}, at most 90 words, starting with a verb and never
              with "The user", "He" or "She". It never repeats the request. It carries its context: since when, what for, who is
              concerned, the reason behind a choice, where a project stands. "Owns a car" is too thin to be
              worth keeping; say which one, since when, what it is used for, when the conversation says it.
              When it is about someone else, say who ("His wife...", "Her daughter...").
            - One fact per subject: gather everything lasting the conversation shows about it. When it shows
              that something changed (a move, a new car, a new job), write it as a change ("Est passé de X à
              Y"), not only as the new state.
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

            if (1 === preg_match(Grounding::TRANSIENT_START, $text)) {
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
     * The plan for tidying one theme: which new facts only repeat what the theme already says, and
     * which facts (stored or new) say the same thing together and should become one. Existing facts
     * come with their id and month, new ones are numbered n1, n2… . The plan only proposes: every
     * operation names its sources and the caller checks each against the words of the facts before
     * applying it (and keeps what it refuses), so an unreadable or wrong answer changes nothing.
     *
     * @param array<int, string>    $existing the theme's facts, id => "(YYYY-MM) content"
     * @param array<string, string> $new      the facts waiting to enter it, "n1" => content
     *
     * @return list<array{op: 'drop', target: int|string, same_as: list<int|string>}|array{op: 'merge', from: list<int|string>, text: string}>|null
     *                                                                                                                                              null when the call broke down or the answer could not be read; an empty list is a valid
     *                                                                                                                                              plan ("nothing to change")
     */
    public function integrateTheme(string $theme, array $existing, array $new, ?string $locale = null): ?array
    {
        $language = $this->language($locale);

        $known = [];
        foreach ($existing as $id => $content) {
            $known[] = \sprintf('[%d] %s', $id, $content);
        }

        $waiting = [];
        foreach ($new as $token => $content) {
            $waiting[] = \sprintf('[%s] %s', $token, $content);
        }

        $system = <<<PROMPT
            You tidy one theme of a user's personal memory. The theme holds facts, each with an id in
            brackets; new facts, numbered n1, n2…, may be waiting to enter it. Facts can say the same
            thing in other words, or repeat each other with more or less detail.

            Answer with a plan, one operation per fact you change. A fact you do not mention is kept as
            it is.
            - {"drop": "n2", "same_as": [12]}: this fact says nothing that the facts of same_as (ids or
              n-numbers of facts that stay) do not already say.
            - {"merge": [12, 15, "n3"], "text": "…"}: these facts repeat each other. Replace them with ONE
              fact in {$language}: one or two sentences opening on a verb, without a grammatical subject,
              that says everything they say (every name, number, date and reason) and nothing else.

            Rules:
            - Never drop or merge a fact that says something the others do not. When in doubt, change
              nothing: a duplicate is harmless, a lost fact is not.
            - Facts about different matters stay different facts.
            - Copy names and numbers exactly; never add, compute or convert one.
            - A fact appears in at most one operation.

            Answer with JSON only: {"ops": [{"drop": "n2", "same_as": [12]}, {"merge": [13, "n1"], "text": "…"}]}
            PROMPT;

        $prompt = "THEME: {$theme}\n\nFACTS:\n".([] === $known ? '(none)' : implode("\n", $known))
            .([] === $waiting ? '' : "\n\nNEW FACTS:\n".implode("\n", $waiting));

        $response = trim($this->oneShotLlm->invoke($prompt, min(3000, 100 * (\count($existing) + \count($new)) + 300), $system, $this->options));
        $data = '' === $response ? null : self::decodeJson($response);
        $items = null === $data ? null : ($data['ops'] ?? (array_is_list($data) ? $data : null));

        if (!\is_array($items)) {
            $this->logger?->warning('Memory integration returned nothing usable; the theme is left as it is.', ['facts' => \count($existing), 'new' => \count($new), 'answer_chars' => mb_strlen($response)]);

            return null;
        }

        $plan = [];

        foreach ($items as $item) {
            if (!\is_array($item)) {
                continue;
            }

            if (isset($item['drop']) && \is_array($item['same_as'] ?? null)) {
                $target = self::factToken($item['drop']);
                $sources = array_values(array_filter(array_map(self::factToken(...), $item['same_as']), static fn (int|string|null $t): bool => null !== $t));

                if (null !== $target && [] !== $sources) {
                    $plan[] = ['op' => 'drop', 'target' => $target, 'same_as' => $sources];
                }

                continue;
            }

            if (\is_array($item['merge'] ?? null) && \is_string($item['text'] ?? null)) {
                $from = array_values(array_unique(array_filter(array_map(self::factToken(...), $item['merge']), static fn (int|string|null $t): bool => null !== $t), \SORT_REGULAR));
                $text = trim((string) preg_replace('/\s+/u', ' ', $item['text']));

                if (\count($from) >= 2 && '' !== $text && mb_strlen($text) <= self::MAX_FACT_CHARS) {
                    $plan[] = ['op' => 'merge', 'from' => $from, 'text' => $text];
                }
            }
        }

        return $plan;
    }

    /**
     * The reflection: read several recent conversations together with what the memory already holds,
     * and say what is new, what changed and what keeps coming back. The model only proposes — every
     * operation names its sources, and the caller checks each against the user's own words and the
     * stored facts before writing anything.
     *
     * @param array<string, string> $conversations "c1" => the rendered end of one conversation
     * @param array<int, string>    $facts         the facts the memory holds, id => "Theme — (YYYY-MM) content"
     *
     * @return list<array{op: 'add', text: string, from: string}|array{op: 'correct', id: int, text: string, from: string}|array{op: 'pattern', text: string, ids: list<int>}>|null null when the call broke down or the answer could not be read
     */
    public function dream(array $conversations, array $facts, ?string $locale = null): ?array
    {
        $language = $this->language($locale);

        $system = <<<PROMPT
            You reflect on what a personal memory holds about one user, the way a person sorts their
            memories after a while. You are given the facts already kept (each with an id) and several
            recent conversations (c1, c2…). Look at them together and propose, only when the user's own
            words establish it:
            - "add": a lasting fact about the user that the conversations show and the known facts do not
              hold. Give the conversation it comes from.
            - "correct": a known fact that a conversation now contradicts or has moved on from (a new car,
              a move, a change of job). Give its id, the new fact, and the conversation.
            - "pattern": something that keeps coming back across the known facts, stated as a careful
              observation. Cite at least three of the facts, by id.

            A fact is one or two sentences in {$language}, at most 60 words, opening on a verb, with its
            context (since when, what for, who). Write a change as a change ("Est passé de X à Y").

            Rules:
            - Only what the user said or the known facts hold. Never invent, never guess a number.
            - Never a search, a purchase or a task in progress; never what only the assistant said.
            - When in doubt, leave it out: most reflections find little, and nothing is a good answer.
            - Do not repeat a known fact.

            Answer with JSON only:
            {"ops": [{"add": "…", "from": "c2"}, {"correct": 12, "text": "…", "from": "c1"}, {"pattern": "…", "from": [12, 15, 18]}]}
            PROMPT;

        $known = [];
        foreach ($facts as $id => $line) {
            $known[] = \sprintf('[%d] %s', $id, $line);
        }

        $blocks = [];
        foreach ($conversations as $token => $transcript) {
            $blocks[] = "=== {$token} ===\n{$transcript}";
        }

        $prompt = "KNOWN FACTS:\n".([] === $known ? '(none)' : implode("\n", $known))."\n\nCONVERSATIONS:\n".implode("\n\n", $blocks);

        $response = trim($this->oneShotLlm->invoke($prompt, 1500, $system, $this->options));
        $data = '' === $response ? null : self::decodeJson($response);
        $items = null === $data ? null : ($data['ops'] ?? (array_is_list($data) ? $data : null));

        if (!\is_array($items)) {
            $this->logger?->warning('The memory reflection returned nothing usable; nothing is written.', ['conversations' => \count($conversations), 'answer_chars' => mb_strlen($response)]);

            return null;
        }

        $ops = [];

        foreach ($items as $item) {
            if (!\is_array($item)) {
                continue;
            }

            $clean = static fn (mixed $text): string => \is_string($text) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, self::MAX_FACT_CHARS + 1) : '';
            $from = \is_string($item['from'] ?? null) ? strtolower(trim($item['from'])) : null;

            if (isset($item['add']) && null !== $from) {
                $ops[] = ['op' => 'add', 'text' => $clean($item['add']), 'from' => $from];
            } elseif (isset($item['correct']) && is_numeric($item['correct']) && null !== $from) {
                $ops[] = ['op' => 'correct', 'id' => (int) $item['correct'], 'text' => $clean($item['text'] ?? null), 'from' => $from];
            } elseif (isset($item['pattern']) && \is_array($item['from'] ?? null)) {
                $ids = array_values(array_unique(array_map('intval', array_filter($item['from'], 'is_numeric'))));
                $ops[] = ['op' => 'pattern', 'text' => $clean($item['pattern']), 'ids' => $ids];
            }
        }

        return $ops;
    }

    /** an existing fact's id, or a new fact's "n3"; anything else is not a fact the model was shown */
    private static function factToken(mixed $raw): int|string|null
    {
        if (\is_int($raw)) {
            return $raw;
        }

        if (!\is_string($raw)) {
            return null;
        }

        $raw = strtolower(trim($raw, " \t[]"));

        if (1 === preg_match('/^n\d+$/', $raw)) {
            return $raw;
        }

        return 1 === preg_match('/^\d+$/', $raw) ? (int) $raw : null;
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

        $numbered = self::numbered($facts);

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

        $response = trim($this->oneShotLlm->invoke($prompt, 40 * \count($facts) + 100, $system, $this->options));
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

        $numbered = self::numbered($facts);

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

        $response = trim($this->oneShotLlm->invoke("FACTS:\n".implode("\n", $numbered), 15 * \count($facts) + 40, $system, $this->options));

        if ('' === $response) {
            $this->logger?->warning('Memory labelling returned nothing; the internal LLM call may have failed.', ['facts' => \count($facts)]);

            return null;
        }

        return self::numberedAnswers($response, \count($facts));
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
        $numbered = self::numbered($facts);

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

        $response = trim($this->oneShotLlm->invoke($prompt, 15 * \count($facts) + 40, $system, $this->options));

        if ('' === $response) {
            $this->logger?->warning('Memory subject labelling returned nothing; the internal LLM call may have failed.', ['facts' => \count($facts)]);

            return null;
        }

        return array_map(static fn (string $subject): ?string => self::isNoneSentinel($subject) ? null : $subject, self::numberedAnswers($response, \count($facts)));
    }

    /**
     * A theme of the memory, written twice: the index entry the system prompt carries instead of the
     * facts, and a synthesis, the theme as a note that reads like a page rather than a log. The index
     * says what the theme covers and its notable specifics ("Les voitures de Chloé : une Seat Ateca
     * au quotidien et un projet de passage à l'électrique") and never restates the facts one by one;
     * the synthesis tells the current situation first, then what changed. Names, numbers and dates
     * are copied, never computed. Both are plain text; the index is capped here because a model
     * overruns the limits it is told about, the synthesis is checked by the caller against its facts.
     *
     * @param list<string> $facts     oldest first, each "(YYYY-MM) content" when the day it was said is known
     * @param string|null  $locale    the owner's locale, null for the installation's
     * @param string|null  $firstName how the index names the user, null to leave them unnamed
     *
     * @return array{index: string, synthesis: string}|null null when the call broke down or no index could be read; an empty synthesis is a synthesis the caller will not use
     */
    public function writeTheme(string $name, array $facts, ?string $locale = null, ?string $firstName = null, int $maxChars = 1500): ?array
    {
        $language = $this->language($locale);
        $firstName = null !== $firstName && '' !== trim($firstName) ? trim($firstName) : null;

        $naming = null !== $firstName
            ? "Name the user as \"{$firstName}\".\n    Example: {$firstName}'s woodworking: furniture built from reclaimed oak in a garage workshop, and a preference for hand tools over machines"
            : "Do not name the user.\n    Example: Woodworking: furniture built from reclaimed oak in a garage workshop, and a preference for hand tools over machines";
        $words = max(80, (int) ($maxChars / 7));

        $system = <<<PROMPT
            You write one theme of a user's personal memory, in {$language}, in two parts.

            "index": one or two sentences, at most 40 words in total, saying what this theme covers about
            the user: the subjects and situations the facts are about, with their notable specifics (a
            name, a model, a project, a date). It is an index entry, not a summary: never list the facts.
            {$naming}

            "synthesis": the theme as a short note someone reads to know where things stand, in one to
            three paragraphs of plain prose (about 80 to {$words} words), with no list, no heading and no
            repetition. Tell the current situation first, then what changed or what is planned. When a
            later fact corrects an earlier one, keep the later; mention the change only if it matters.
            Facts come with the month they were said: use it to order them, never to compute a duration.
            A fact marked (inferred) was deduced, not said: word it as a likelihood ("seems to"), never as a certainty.

            Rules:
            - Only what the facts say: no advice, no guess, no detail they do not give.
            - Copy a name, a number or a date exactly as written in the facts; never compute, convert or
              add one (no counting, no totals, no ages).
            - Answer with JSON only: {"index": "…", "synthesis": "…"}
            PROMPT;

        $user = "TOPIC: {$name}\n\nFACTS:\n".implode("\n", array_map(static fn (string $f): string => '- '.$f, $facts));

        $response = trim($this->oneShotLlm->invoke($user, 250 + (int) ($maxChars / 2), $system, $this->options));
        $data = '' === $response ? null : self::decodeJson($response);

        if (null === $data || !\is_string($data['index'] ?? null) || '' === trim($data['index'])) {
            $this->logger?->warning('Theme writing returned nothing usable; the internal LLM call may have failed.', ['facts' => \count($facts), 'answer_chars' => mb_strlen($response)]);

            return null;
        }

        $index = trim((string) preg_replace('/\s+/u', ' ', $data['index']));

        if (mb_strlen($index) > self::MAX_SUMMARY_CHARS) {
            $index = rtrim(mb_substr($index, 0, self::MAX_SUMMARY_CHARS), ' ,;:-').'…';
        }

        // paragraphs are the one line break worth keeping
        $synthesis = \is_string($data['synthesis'] ?? null)
            ? trim((string) preg_replace(['/[ \t]+/u', '/ ?\n ?/u', '/\n{2,}/u'], [' ', "\n", "\n\n"], $data['synthesis']))
            : '';

        return ['index' => $index, 'synthesis' => $synthesis];
    }

    /**
     * @param array<int, string> $facts
     *
     * @return list<string> "1. fact", numbered from one
     */
    private static function numbered(array $facts): array
    {
        return array_map(static fn (int $i, string $fact): string => ($i + 1).'. '.$fact, array_keys($facts), $facts);
    }

    /**
     * What the model answered for each numbered line, keyed from zero: a line it garbled, a number out of
     * range or an answer given twice is left out, which the callers read as "no answer for that fact".
     *
     * @return array<int, string>
     */
    private static function numberedAnswers(string $response, int $count): array
    {
        $answers = [];

        foreach (explode("\n", $response) as $line) {
            if (1 !== preg_match('/^\s*(\d+)\s*[:.)\-]\s*(.+?)\s*$/u', $line, $m)) {
                continue;
            }

            $index = (int) $m[1] - 1;
            $answer = trim($m[2], " \t\"'*`[]");

            if ($index < 0 || $index >= $count || '' === $answer || isset($answers[$index])) {
                continue;
            }

            $answers[$index] = mb_substr((string) preg_replace('/\s+/u', ' ', $answer), 0, self::MAX_THEME_NAME_CHARS);
        }

        return $answers;
    }
}
