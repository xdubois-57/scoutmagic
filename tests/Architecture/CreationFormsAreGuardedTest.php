<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Every creation form protected against a double tap (issue #2144) has its
 * three halves: the composition root hands its controller the guard — which
 * is optional there, and silent when missing —, the page carries the token,
 * and the button is locked by the shared script.
 */
final class CreationFormsAreGuardedTest extends TestCase
{
    /** controller => the template of its form, or null when a script sends it */
    private const FORMS = [
        'Finance\\Controller\\CampaignController' => 'finance/views/campaigns/new.html.twig',
        'News\\Controller\\NewsController' => 'news/views/editor.html.twig',
        'Registration\\Controller\\PublicRegistrationController' => 'registration/views/public.html.twig',
        'Retro\\Controller\\RetroChiefController' => 'retro/views/config.html.twig',
        'MassMail\\Controller\\MassMailController' => 'mass_mail/views/compose.html.twig',
        'Gallery\\Controller\\GalleryChiefController' => 'gallery/views/album_form.html.twig',
        'Calendar\\Controller\\CalendarChiefController' => null,
        'Rental\\Controller\\RentalRequestController' => 'rental/views/public/request.html.twig',
    ];

    public function testTheCompositionRootHandsTheGuardToEveryOne(): void
    {
        $root = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        foreach (array_keys(self::FORMS) as $controller) {
            $built = explode('new \\Modules\\' . $controller . '(', $root);
            $this->assertGreaterThan(1, count($built), $controller . ' is built in public/index.php');
            foreach (array_slice($built, 1) as $rest) {
                // Up to the next thing index.php registers.
                $arguments = explode('->registerController(', $rest)[0];
                $this->assertStringContainsString('creations: $creationGuard', $arguments, $controller);
            }
        }
    }

    public function testEveryFormCarriesTheTokenAndTheLock(): void
    {
        foreach (array_filter(self::FORMS) as $template) {
            $source = (string) file_get_contents(dirname(__DIR__, 2) . '/modules/' . $template);
            $this->assertStringContainsString('creation_field()', $source, $template);
            $this->assertMatchesRegularExpression('/data-submit-lock\b/', $source, $template);
            $this->assertStringContainsString('/assets/js/form-submit-lock.js', $source, $template);
        }
    }
}
