<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * A notification addressed to a MEMBER reaches every account of that member
 * (#2015): the Desk address's and each confirmed secondary address's,
 * through Core\Member\MemberAccountResolver::accountIdsForMembers() or the
 * module's resolver built on it. Five modules once turned a member into the
 * one account of their Desk address — a chef who signs in by their own
 * address never heard of a camp, a treasurer of a receipt, a parent of a
 * group's posts.
 *
 * What this reads: every PHP file of core/ and modules/<x>/src/ that holds a
 * NotificationService and dispatches. Such a file must not
 *
 *  - turn a member into ONE account (`accountIdForMember()`), nor ask the
 *    Desk-only list of cadres (`findStaffAndSuperAdminIds()`), whose
 *    member-aware twin is SectionAccountRepository::cadreAccountIds();
 *  - look accounts up by blind index (`findIdsByBlindIndexes()`,
 *    `findByBlindIndex()`), or join member_years to user_accounts by
 *    address in its own SQL, without also resolving the member — unless
 *    the notification is addressed to that exact ADDRESS, which is then
 *    written down below with its reason.
 *
 * Its blind spot: a file that resolves the member for one notification and
 * reads only the Desk address for another passes. The per-module tests of
 * #2015 (every account of a manager, an animator, a treasurer, a chef…) are
 * what hold each path.
 */
final class NotificationRecipientsResolveTheMemberTest extends TestCase
{
    /**
     * A file whose direct lookup is deliberate, with why. An entry that no
     * longer matches fails, so the list cannot outlive its reason.
     *
     * @var array<string, string>
     */
    private const ALLOWED = [
        'core/Mail/Feedback/Bounce/MemberBounceNotifier.php'
            => 'about an ADDRESS that bounced: the account of that exact address is told, nobody else',
        'modules/sos_staff/src/Service/RedirectService.php'
            => 'the admin alert\'s direct e-mail is a business message to the Desk record\'s addresses and keeps'
                . ' that list; its notification asks cadreAccountIds()',
    ];

    /** Calls that answer "every account of this member". */
    private const MEMBER_RESOLUTIONS = [
        'accountIdsForMembers(',
        'accountIdsForMember(',
        'readerAccountsForMember(',
        'cadreAccountIds(',
        'accountsThatCanRead(',
        'accountIdsLinkedToSections(',
    ];

    public function testNoNotificationPathTurnsAMemberIntoTheirDeskAccountAlone(): void
    {
        $root = dirname(__DIR__, 2);
        $files = $this->dispatchingFiles($root);
        $this->assertNotEmpty($files);

        $offenders = [];
        $matchedAllowances = [];
        foreach ($files as $relative => $code) {
            $problems = $this->problemsIn($code);
            if ($problems === []) {
                continue;
            }
            if (isset(self::ALLOWED[$relative])) {
                $matchedAllowances[] = $relative;
                continue;
            }
            $offenders[] = $relative . ': ' . implode('; ', $problems);
        }

        $this->assertSame(
            [],
            $offenders,
            'A notification for a member reaches every account of theirs (#2015): resolve it through'
                . ' MemberAccountResolver::accountIdsForMembers() or SectionAccountRepository::cadreAccountIds(),'
                . ' or, for a notification about one exact address, add the file to ALLOWED with its reason.'
        );

        $stale = array_values(array_diff(array_keys(self::ALLOWED), $matchedAllowances));
        $this->assertSame([], $stale, 'These ALLOWED entries no longer do what they excuse: remove them.');
    }

    /**
     * @return list<string> what the file does that the rule refuses
     */
    private function problemsIn(string $code): array
    {
        $problems = [];
        foreach (['->accountIdForMember(', '->findStaffAndSuperAdminIds('] as $call) {
            if (str_contains($code, $call)) {
                $problems[] = 'calls ' . ltrim($call, '->') . ')';
            }
        }

        $resolvesTheMember = false;
        foreach (self::MEMBER_RESOLUTIONS as $call) {
            if (str_contains($code, $call)) {
                $resolvesTheMember = true;
            }
        }
        if (!$resolvesTheMember) {
            foreach (['->findIdsByBlindIndexes(', '->findByBlindIndex('] as $call) {
                if (str_contains($code, $call)) {
                    $problems[] = 'looks accounts up by address (' . ltrim($call, '->') . ')) without resolving the member';
                }
            }
            $deskJoin = '/member_years\s+\w+\s+ON\s+\w+\.email_blind_index\s*=\s*\w+\.email_blind_index/i';
            if (preg_match($deskJoin, $code) === 1 && !str_contains($code, 'member_emails')) {
                $problems[] = 'joins member_years to user_accounts by the Desk address alone';
            }
        }

        return $problems;
    }

    /**
     * Every PHP file of core/ and of a module's src/ that holds a
     * NotificationService and dispatches, comments removed, by its path
     * from the repository root.
     *
     * @return array<string, string>
     */
    private function dispatchingFiles(string $root): array
    {
        $directories = [$root . '/core', ...(glob($root . '/modules/*/src', GLOB_ONLYDIR) ?: [])];
        $files = [];
        foreach ($directories as $directory) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory));
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $code = $this->withoutComments((string) file_get_contents($file->getPathname()));
                if (!str_contains($code, 'NotificationService') || !str_contains($code, '->dispatch(')) {
                    continue;
                }
                $files[substr($file->getPathname(), strlen($root) + 1)] = $code;
            }
        }
        ksort($files);

        return $files;
    }

    private function withoutComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $code .= $token[1];
                continue;
            }
            $code .= $token;
        }

        return $code;
    }
}
