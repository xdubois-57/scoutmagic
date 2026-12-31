<?php

declare(strict_types=1);

namespace Tests\Core\Member\Controller;

use PHPUnit\Framework\TestCase;
use Tests\TestTwig;

/**
 * The « Connexion » card of a member's page (issue #2261, decision D16, the
 * mock-up's « Fiche du membre »): one row per account, its cause, and the two
 * actions behind a confirmation — offered only where they mean something, and
 * replaced by the reason where the staff may not act.
 */
final class MemberSignInCardTest extends TestCase
{
    public function testARowPerAccountWithItsStateAndBothActions(): void
    {
        $html = $this->render([
            $this->row(30, 'claire.lambert@example.org', ['has_password' => true, 'strong_auth' => 'on',
                'strong_auth_cause' => 'role', 'app_added_at' => new \DateTimeImmutable('2026-12-30')]),
            $this->row(31, 'c.lambert@example.net'),
        ]);

        $this->assertStringContainsString('id="member-sign-in"', $html);
        $this->assertStringContainsString('Connexion renforcée · exigée pour son rôle', $html);
        $this->assertStringContainsString('Connexion normale', $html);
        $this->assertStringContainsString('Ajoutée le 30/12/2026', $html);
        $this->assertStringContainsString('Aucun (lien de connexion)', $html);
        $this->assertStringContainsString('/admin/members/12/connexion/30/retirer-application', $html);
        $this->assertStringContainsString('/admin/members/12/connexion/30/reinitialiser-mot-de-passe', $html);
        $this->assertStringContainsString('/admin/members/12/connexion/31/reinitialiser-mot-de-passe', $html);
        $this->assertStringNotContainsString(
            '/admin/members/12/connexion/31/retirer-application',
            $html,
            'no « Retirer l\'application » without an app'
        );
        $this->assertStringContainsString('Retirer l\'application de Claire Lambert ?', $html);
        $this->assertStringContainsString('la personne sera guidée', $html);
        $this->assertSame(3, substr_count($html, 'data-confirm='), 'every action behind a confirmation');
    }

    public function testAChoiceSaysTheLinkComesBack(): void
    {
        $html = $this->render([$this->row(30, 'cheffe@example.org', ['strong_auth' => 'on',
            'strong_auth_cause' => 'choice', 'app_added_at' => new \DateTimeImmutable('2026-12-30')])]);

        $this->assertStringContainsString('activée par la personne', $html);
        $this->assertStringContainsString('le lien de connexion par e-mail fonctionne de nouveau', $html);
    }

    public function testAnIncompleteAccountSaysSo(): void
    {
        $html = $this->render([$this->row(30, 'chef@example.org', ['strong_auth' => 'incomplete',
            'strong_auth_cause' => 'role'])]);

        $this->assertStringContainsString('à configurer', $html);
    }

    public function testWhereTheStaffMayNotActTheReasonReplacesTheButtons(): void
    {
        $html = $this->render([$this->row(7, 'akela@example.org', ['refusal' => 'C\'est votre propre compte.',
            'app_added_at' => new \DateTimeImmutable('2026-12-30')])]);

        $this->assertStringContainsString('C&#039;est votre propre compte.', $html);
        $this->assertStringNotContainsString('<form', $html);
    }

    public function testAMemberWithoutAccountSaysSo(): void
    {
        $this->assertStringContainsString('n\'ouvre encore de compte', $this->render([]));
    }

    /** @param list<array<string, mixed>> $rows */
    private function render(array $rows): string
    {
        return TestTwig::create()->render('admin/members/_sign_in.html.twig', [
            'sign_in_accounts' => $rows,
            'member' => (object) ['memberYearId' => 12, 'firstName' => 'Claire', 'lastName' => 'Lambert'],
        ]);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function row(int $id, string $email, array $overrides = []): array
    {
        return $overrides + [
            'account_id' => $id,
            'email' => $email,
            'has_password' => false,
            'app_added_at' => null,
            'passkeys' => 0,
            'strong_auth' => 'off',
            'strong_auth_cause' => null,
            'refusal' => null,
        ];
    }
}
