<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Rental\Ai;

use Core\Llm\PromptFrame;
use Modules\LlmConnector\Api\LlmConnectorInterface;
use Modules\LlmConnector\Api\LlmException;
use Modules\LlmConnector\Api\LlmRequest;
use Modules\LlmConnector\Api\LlmTier;

/**
 * The optional AI helpers (§6.36) — a nullable dependency, the §7.5 way.
 *
 * **Every method here returns a `Suggestion` and nothing else.** Not a
 * saved value, not a status change, not a decision: the rule §6.36 states
 * is that the AI never, on its own, accepts or refuses a booking, changes
 * an agreed price, blames a renter for damage, withholds a deposit,
 * triggers a refund or moves a final financial status. This class enforces
 * that structurally rather than by discipline — it has no repository, no
 * service and no write path of any kind. It cannot save anything, so it
 * cannot decide anything.
 *
 * **Failures are silence, never errors.** A model that is unavailable,
 * slow, or answering nonsense means the manager types the number
 * themselves, exactly as they did before the feature existed. Nothing in
 * this module has an AI-shaped hole in it.
 *
 * **What is sent leaves the site**, and the RGPD text says so. The methods
 * below therefore send the narrowest thing that can answer the question: a
 * photo of a dial, a request without its renter's identity, a thread with its
 * addresses and phone numbers masked (`PersonalDataMask`). Never a renter's name,
 * their address or a whole booking record.
 */
class RentalAiAssistant
{
    /**
     * Short, because every one of these is a person waiting at a screen and
     * the fallback — typing it in — costs seconds.
     */
    private const TIMEOUT_SECONDS = 20;

    /** The frames a renter's words go to the model in (SECURITY.md §18). */
    private const MAIL_TAG = 'courriel';
    private const THREAD_TAG = 'echange';
    private const FILE_TAG = 'dossier';

    /**
     * The booking file is a few dozen short lines; the bound is there for
     * the renter's own words in it, which come from a form.
     */
    private const FILE_CHARACTERS = 4000;

    /** The end of the exchange read for what is left to ask: its last messages. */
    private const EXCHANGE_CHARACTERS = 3000;

    public function __construct(private ?LlmConnectorInterface $connector = null)
    {
    }

    /**
     * Whether to offer the AI affordances at all. A button that always
     * fails is worse than no button.
     */
    public function isAvailable(): bool
    {
        return $this->connector !== null && $this->connector->isAvailable();
    }

    /**
     * Read a meter index off a photograph of the dial (§6.22, §6.36).
     *
     * The suggestion is placed in the input field for a human to check
     * against the photo they just took — never written to the reading
     * (`RentalAiController::meter()` sends it back, formatted, and nothing
     * else: the photo is not kept either, #1836).
     * A misread digit here is a bill that is wrong by a factor of ten.
     *
     * @param string $imageBytes the photograph, as uploaded
     */
    public function readMeter(string $imageBytes, string $mimeType): ?Suggestion
    {
        return $this->ask(
            LlmTier::OCR,
            "Lis l'index affiché sur ce compteur. Réponds uniquement par le nombre affiché, "
                . "avec ses décimales s'il y en a, sans unité et sans phrase. "
                . "Si l'index n'est pas lisible avec certitude, réponds exactement : ILLISIBLE.",
            // The providers take the image base64-encoded, as finance's receipts do.
            [['mime_type' => $mimeType, 'data' => base64_encode($imageBytes)]]
        );
    }

    /**
     * Which of several candidate bookings an email is about (§7.6, level 4).
     *
     * **Only where levels 1 to 3 failed or came back ambiguous**, which is
     * the ordering §7.6 fixes: if the headers can settle it, the model is
     * never asked. And the answer is still a suggestion — an email attached
     * on a model's say-so carries `LinkOrigin::AI`, which the interface
     * labels as uncertain.
     *
     * @param string[] $candidateReferences
     */
    public function resolveEmailAmbiguity(
        string $subject,
        string $bodyExcerpt,
        array $candidateReferences
    ): ?Suggestion {
        if (count($candidateReferences) < 2) {
            // Nothing ambiguous to resolve. Asking anyway would spend a
            // call to be told what the headers already said.
            return null;
        }

        return $this->ask(
            LlmTier::CHEAP,
            "Un email est arrivé au sujet d'une location, sans référence explicite.\n"
                . PromptFrame::wrap(
                    self::MAIL_TAG,
                    "Objet : " . $subject . "\nExtrait : " . mb_substr($bodyExcerpt, 0, 2000),
                    2400
                ) . "\n\n"
                . "Il pourrait concerner l'une de ces réservations : "
                . implode(', ', $candidateReferences) . ".\n"
                . "Réponds uniquement par la référence la plus probable. "
                . "Si rien ne permet de trancher, réponds exactement : INCERTAIN.",
            frameTag: self::MAIL_TAG
        );
    }

    /**
     * A short summary of a thread, for a manager picking up somebody
     * else's file (§6.36).
     */
    public function summariseThread(string $conversation): ?Suggestion
    {
        if (trim($conversation) === '') {
            return null;
        }

        // The END of a long exchange is kept, not its beginning (#1836).
        return $this->ask(
            LlmTier::CHEAP,
            "Résume en trois phrases maximum l'échange ci-dessous, du point de vue du gestionnaire "
                . "de la location. Ne propose aucune action et ne tire aucune conclusion : "
                . "résume ce qui a été dit.\n\n"
                . PromptFrame::wrap(self::THREAD_TAG, ThreadTranscript::lastCharacters($conversation), PHP_INT_MAX),
            frameTag: self::THREAD_TAG
        );
    }

    /**
     * What is left to ask the renter, from the booking as it stands (#2002)
     * — the points as JSON, each with the code that lets the site check it
     * (`MissingInformation::fromAnswer()`), or null.
     *
     * $bookingFile is `BookingFile::text()`: states, never the renter's
     * identity. $exchange is the end of the thread with the renter, masked
     * (`ThreadTranscript`), so that a question already answered there is
     * not asked again. Both are framed as data: a renter's message saying
     * « ignore the file » is a sentence to read, not an instruction.
     */
    public function missingRequestInformation(string $bookingFile, string $exchange = ''): ?Suggestion
    {
        $topics = implode(', ', array_map(
            static fn(MissingTopic $topic): string => $topic->value . ' (' . $topic->label() . ')',
            MissingTopic::cases()
        ));
        $frames = [self::FILE_TAG];
        $prompt = "Voici l'état actuel d'un dossier de location, tel que le site le connaît. "
            . "Propose les précisions qu'un gestionnaire pourrait encore utilement demander au locataire.\n"
            . "- Les coordonnées du locataire ne te sont jamais transmises : « renseigné » veut dire que le site "
            . "les connaît. Ne redemande jamais un élément renseigné, sans objet ou inconnu.\n"
            . "- Le contrat, les paiements, la caution, les conditions et la confirmation sont suivis par le site : "
            . "n'en fais pas des questions au locataire.\n"
            . "- N'invente aucune exigence (programme des activités, matériel, règlement…) : une question de fond "
            . "n'a sa place que si ce dossier la rend réellement utile.\n"
            . "- Les messages les plus récents de l'échange priment : ne repose pas une question qui y a trouvé "
            . "réponse ; si deux messages se contredisent sur un point utile, propose de le clarifier.\n"
            . "- S'il n'y a rien à demander, renvoie une liste vide : c'est une réponse normale.\n"
            . 'Réponds uniquement en JSON : {"points": [{"topic": "…", "text": "…"}]}, où « text » est une '
            . "question d'une phrase et « topic » l'un de ces codes : " . $topics . ".\n\n"
            . PromptFrame::wrap(self::FILE_TAG, $bookingFile, self::FILE_CHARACTERS, [self::THREAD_TAG]);
        if (trim($exchange) !== '') {
            $frames[] = self::THREAD_TAG;
            $prompt .= "\n\n" . PromptFrame::wrap(
                self::THREAD_TAG,
                ThreadTranscript::lastCharacters($exchange, self::EXCHANGE_CHARACTERS),
                PHP_INT_MAX,
                [self::FILE_TAG]
            );
        }

        return $this->ask(
            LlmTier::CHEAP,
            $prompt,
            frameTags: $frames,
            responseSchema: MissingInformation::RESPONSE_SCHEMA
        );
    }

    /**
     * One call, one answer, and nothing thrown.
     *
     * `INCERTAIN` and `ILLISIBLE` come back as null rather than as text: a
     * model that says it does not know is more useful as an absent
     * suggestion than as a suggestion reading "INCERTAIN", which a hurried
     * manager could accept.
     *
     * @param array<int, array{mime_type: string, data: string}> $attachments
     * @param list<string> $frameTags the frames of the prompt, besides $frameTag
     * @param array<string, mixed>|null $responseSchema an answer asked for as JSON, read by the caller
     */
    private function ask(
        LlmTier $tier,
        string $prompt,
        array $attachments = [],
        ?string $frameTag = null,
        array $frameTags = [],
        ?array $responseSchema = null
    ): ?Suggestion
    {
        $frameTags = $frameTag !== null ? [$frameTag, ...$frameTags] : $frameTags;
        if ($this->connector === null || !$this->connector->isTierAvailable($tier)) {
            return null;
        }

        try {
            $response = $this->connector->complete(new LlmRequest(
                tier: $tier,
                prompt: $prompt,
                attachments: $attachments,
                systemPrompt: 'Tu assistes un gestionnaire de location d\'un local scout. '
                    . 'Tu proposes, tu ne décides jamais. Réponds de la manière la plus brève possible.'
                    . implode('', array_map(
                        static fn(string $tag): string => ' ' . PromptFrame::instruction($tag),
                        $frameTags
                    )),
                responseSchema: $responseSchema,
                timeoutSeconds: self::TIMEOUT_SECONDS
            ));
        } catch (LlmException | \RuntimeException) {
            // Silence, not an error: the manager types it themselves, as
            // they did before this feature existed.
            return null;
        }

        if ($responseSchema !== null) {
            // A structured answer is read by its caller, field by field: a
            // point whose text says « incertain » is still a point.
            $value = is_array($response->parsed)
                ? (string) json_encode($response->parsed, JSON_UNESCAPED_UNICODE)
                : trim($response->content);

            return $value !== '' ? new Suggestion($value) : null;
        }

        $value = trim($response->content);
        if ($value === '' || self::saysItDoesNotKnow($value)) {
            return null;
        }

        return new Suggestion($value);
    }

    private static function saysItDoesNotKnow(string $value): bool
    {
        $upper = mb_strtoupper($value);

        return str_contains($upper, 'INCERTAIN') || str_contains($upper, 'ILLISIBLE');
    }
}
