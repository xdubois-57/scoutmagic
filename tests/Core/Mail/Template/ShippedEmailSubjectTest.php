<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Template;

use Core\Mail\Template\EmailTemplate;
use Core\Mail\Template\EmailTemplateRegistry;
use Core\Module\ModuleManifest;
use PHPUnit\Framework\TestCase;

/**
 * The subjects the site ships (issue #1765, D and E).
 *
 * An e-mail's subject says **what it is about** — the activity, the
 * reference, the year — never an alarm on its own. « Alerte »,
 * « Dernier rappel », « Nouvelle notification », « suspendu »: with a weak
 * sending reputation, that shape alone is enough for a filter to file a
 * real message as phishing (ARCHITECTURE.md §8.7bis, writing rule).
 *
 * Rendered with each template's declared examples, the way an
 * administrator previews it: a subject that only reads right with values
 * nobody declared is not the subject anyone will see.
 */
final class ShippedEmailSubjectTest extends TestCase
{
    /**
     * The words a shipped subject never opens with, or — for the last —
     * never contains.
     */
    private const FORBIDDEN_OPENINGS = ['Alerte', 'Dernier rappel', 'Nouvelle notification'];
    private const FORBIDDEN_ANYWHERE = ['suspendu'];

    /**
     * @return array<string, EmailTemplate>
     */
    private static function registry(): array
    {
        $registry = new EmailTemplateRegistry();
        foreach (glob(dirname(__DIR__, 4) . '/modules/*/module.json') ?: [] as $path) {
            $manifest = ModuleManifest::fromFile($path);
            if ($manifest->emails !== []) {
                $registry->registerModuleTemplates($manifest->id, $manifest->name, $manifest->emails);
            }
        }

        $templates = [];
        foreach ($registry->getAll() as $template) {
            $templates[$template->id] = $template;
        }

        return $templates;
    }

    /**
     * @return array<string, array{EmailTemplate}>
     */
    public static function everyDeclaredTemplate(): array
    {
        return array_map(static fn(EmailTemplate $t): array => [$t], self::registry());
    }

    /**
     * The subject as the preview shows it: every declared variable replaced
     * by its example.
     */
    private static function renderedSubject(EmailTemplate $template): string
    {
        $replacements = [];
        foreach ($template->variables as $variable) {
            $replacements['{{ ' . $variable->name . ' }}'] = $variable->example;
        }

        return strtr($template->defaultSubject, $replacements);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('everyDeclaredTemplate')]
    public function testNoShippedSubjectIsAnAlarm(EmailTemplate $template): void
    {
        $subject = self::renderedSubject($template);

        foreach (self::FORBIDDEN_OPENINGS as $word) {
            $this->assertStringStartsNotWith(
                $word,
                $subject,
                "« {$template->id} » opens its subject with « {$word} »: say what the e-mail is about instead."
            );
        }
        foreach (self::FORBIDDEN_ANYWHERE as $word) {
            $this->assertStringNotContainsStringIgnoringCase(
                $word,
                $subject,
                "« {$template->id} » says « {$word} » in its subject."
            );
        }
        $this->assertStringNotContainsString('{{', $subject, "« {$template->id} » names an undeclared variable.");
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function expectedSubjects(): array
    {
        return [
            // D — phishing-shaped
            'super_admin_deactivated' => ['super_admin_deactivated', 'Votre compte est mis en pause'],
            'member_email_confirmation' => ['member_email_confirmation', "Confirmez l'adresse ajoutée pour Camille"],
            'registration.secondary_email_confirmation' => [
                'registration.secondary_email_confirmation',
                "Confirmez l'adresse ajoutée pour la demande d'inscription de Camille",
            ],
            'super_admin_granted' => ['super_admin_granted', 'Vous êtes administrateur du site'],
            'sos_staff.admin_alert' => ['sos_staff.admin_alert', 'Redirection SOS : erreur du fournisseur de téléphonie'],
            // E — to improve
            'registration.reenrollment_reminder_1' => [
                'registration.reenrollment_reminder_1',
                "Réinscription 2027-2028 : il reste jusqu'au 15 mai 2027",
            ],
            'registration.reenrollment_reminder_2' => [
                'registration.reenrollment_reminder_2',
                'Réinscription 2027-2028 : clôture le 15 mai 2027',
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('expectedSubjects')]
    public function testTheSubjectSaysWhatTheEmailIsAbout(string $templateId, string $expected): void
    {
        $template = self::registry()[$templateId] ?? null;
        $this->assertNotNull($template, "« {$templateId} » is not declared.");

        $this->assertSame($expected, self::renderedSubject($template));
    }

    /**
     * Subjects whose examples are free text: what matters is that they
     * carry the thing the e-mail is about.
     *
     * @return array<string, array{string, string}>
     */
    public static function subjectsCarryingTheirSubjectMatter(): array
    {
        return [
            'news.confirmation' => ['news.confirmation', 'article_title'],
            'registration.request_receipt' => ['registration.request_receipt', 'prenom_enfant'],
            'registration.request_unit_alert' => ['registration.request_unit_alert', 'prenom_enfant'],
            'rental.tracking_link' => ['rental.tracking_link', 'asset_name'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('subjectsCarryingTheirSubjectMatter')]
    public function testTheSubjectNamesWhatItIsAbout(string $templateId, string $variable): void
    {
        $template = self::registry()[$templateId] ?? null;
        $this->assertNotNull($template);

        $example = null;
        foreach ($template->variables as $declared) {
            if ($declared->name === $variable) {
                $example = $declared->example;
            }
        }
        $this->assertNotNull($example, "« {$templateId} » does not declare {$variable}.");
        $this->assertStringContainsString($example, self::renderedSubject($template));
    }

    public function testTheNewsConfirmationSaysTheRegistrationIsRecorded(): void
    {
        $subject = self::renderedSubject(self::registry()['news.confirmation']);

        $this->assertStringStartsWith('Inscription à ', $subject);
        $this->assertStringEndsWith(' enregistrée', $subject);
    }
}
