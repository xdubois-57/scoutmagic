<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * A core table that keeps something encrypted has said, once, what it keeps
 * — and the RGPD documentation was told when that changed.
 *
 * **The rule this stands under, and it has no other net.** `AGENTS.md`
 * § RGPD — documenting what the site processes: a new field of personal
 * data updates the declaration that covers it — for a core table,
 * `core/Privacy/CoreProvider/CoreProcessingDeclarations.php` — and, when
 * there is something to explain, the section of `docs/privacy/core.md`
 * that tells it. A PR that adds personal data processing without updating
 * the RGPD documentation is incomplete. Until this test,
 * that rule was held by nothing at all: it was caught on pull request #562
 * by a reviewer who happened to remember it, three columns after the fact.
 *
 * **What this test is NOT, and cannot be.** It does not read the RGPD
 * documentation and decide whether the prose covers a column — prose is not checkable, and
 * a guard that demanded phrases would be satisfied by pasting them. It is a
 * tripwire: the column count of every core table whose storage looks like
 * ciphertext is written down here, so adding or removing one fails, and the
 * failure arrives with the declaration and the section to go and read. The
 * author still decides; they simply cannot forget to.
 *
 * **Two signals, and the first version had only one.** A column is read as
 * ciphertext if its name ends in `_encrypted` OR its type is a `BLOB`. The
 * suffix alone missed four core tables, `member_notes` among them — the
 * schema calls its `body` « probably the most sensitive free text on the
 * site » — so the very change this guard exists to catch could be made in
 * them silently. On today's schema the two signals agree exactly: all twelve
 * suffixed columns are BLOBs. **They are kept both, and that is not the
 * usual two-mechanisms-for-one-boundary mistake**, because they are two
 * different rules that happen to coincide: one is a naming convention, the
 * other a storage type, and each catches what the other cannot — a
 * `notes_encrypted TEXT` holding base64 is invisible to the type test, and a
 * `body BLOB` is invisible to the name test. Both are shown firing alone, on
 * a fixture, rather than asserted to be useful.
 *
 * **A BLOB is not a promise of ciphertext either**, and one table says so:
 * `webauthn_credentials.public_key` is stored raw and read raw, because a
 * public key is public. It is inventoried all the same — the reader cannot
 * tell one BLOB from another, and the point of writing this list by hand is
 * that somebody has looked.
 *
 * **The notes point at sections of `docs/privacy/core.md`, since IT-05 of
 * the RGPD chantier.** They used to point at the numbered rules of the AI
 * generation prompt (`Core\View\RgpdContentService`), each of which made the
 * generated page keep one paragraph of the former default page. That page
 * moved, as it was, into `docs/privacy/core.md` and the modules'
 * `PRIVACY.md`; the prompt fell to ten rules that name no feature, which
 * closed issue #616 — the gap a vocabulary check between those rules and
 * the page could not hold, measured and abandoned here before. A note now
 * names the section that tells what the table holds, by the number its
 * heading carries (« section 2.6 »), and quotes its words; both are
 * resolved below. « section N.M », never « §N.M »: the sigil is reserved
 * for this repository's own cross-references
 * (Tests\Architecture\CrossReferenceResolutionRatchetTest).
 *
 * **`*_encrypted` is not a marker of personal data, and that is the first
 * thing this inventory had to settle.** Encryption at rest is applied to
 * secrets as much as to people: `storage_locations.secret_encrypted` is a
 * remote storage credential, `mail_seed_copies.seed_address_encrypted` is a
 * witness mailbox the unit rents from a measurement service, and
 * `mail_return_probes.address_encrypted` is the site's own address. A guard
 * keyed on the suffix alone would demand an RGPD section for a Drive
 * password.
 *
 * It fails in the other direction too, which is why the inventory is written
 * by hand and can never be derived: `mail_dmarc_reports` holds no encrypted
 * column at all and still has a section of its own (2.11), whose whole
 * point is to say that what it holds is **not** the reader's personal data.
 * Deciding which of these is which is a judgement, made once per table, and
 * this file is where it is recorded.
 *
 * **Core only, deliberately.** Fifteen module schemas carry encrypted
 * columns; none of them belongs here. `AGENTS.md` routes a module's data
 * processing elsewhere — to its own `ProcessingDeclarationProvider`, checked
 * by its `ModulePrivacyTestCase`, to its `modules/<id>/PRIVACY.md` and to
 * the `SubProcessorProvider` hook. Extending this list to modules would
 * assert a rule that does not exist.
 */
final class EncryptedCoreColumnsAreAccountedForTest extends TestCase
{
    private const SCHEMA = 'schema/core.sql';
    private const RGPD = 'docs/privacy/core.md';

    /** What the core declares it processes — where a new field is decided first. */
    private const DECLARATIONS = 'core/Privacy/CoreProvider/CoreProcessingDeclarations.php';

    /**
     * Every `schema/core.sql` table whose storage looks like ciphertext: how
     * many columns it has, and what the RGPD documentation says about it.
     *
     * The count is the tripwire. The note is the judgement — either the
     * section of docs/privacy/core.md that tells what this table holds, or
     * the reason there is none.
     *
     * @var array<string, array{0: int, 1: string}>
     */
    private const ACCOUNTED_FOR = [
        // The three mail features the documentation describes one by one,
        // each in its own section. These are the entries a new column will
        // most often land in, and the ones whose section is unambiguous.
        // Twelve since issue #1454 added `origin`, the sender's own opaque
        // reference (`mass_mail.delivery:42`) for telling it what became of
        // the message. An id, never an address (Core\Mail\SendTracking
        // refuses one), so what section 2.6 says the queue keeps — the whole
        // message, encrypted — is unchanged and the prose did not have to move.
        // Thirteen since issue #2188 added `unseen`, a flag on an abandoned
        // message that no module shows its sender, for the « E-mails jamais
        // partis » alert: a state of the row, about nobody, so section 2.6
        // is unchanged again.
        'mail_deferred_messages' => [13, 'section 2.6 « Messages en attente d\'envoi »'],
        // Twelve since issue #419 added the traced bounce: the category, the
        // enhanced status code and the moment. Section 2.9 already carries
        // all three, and says in the same breath that the server's diagnostic
        // text is never kept because it recites the address — so the count
        // moved and the prose did not have to.
        'mail_probes' => [12, 'section 2.9 « Vérification de la délivrabilité des e-mails (sonde) »'],
        'mail_bounce_states' => [12, 'section 2.10 « Adresses qui refusent nos messages (rebonds) »'],

        // The member data itself. The documentation describes it in its
        // opening sections, which enumerate no table — so no section is
        // claimed here rather than inventing one; the declaration that covers
        // it is `member_records`. A column added to any of these three is
        // a change to what the unit collects about its members, which is the
        // heart of the document.
        'member_years' => [27, 'the document\'s opening sections (what the unit collects about a member)'],
        'member_addresses' => [11, 'the document\'s opening sections (what the unit collects about a member)'],
        'member_emails' => [12, 'the document\'s opening sections (what the unit collects about a member)'],
        // Issue #722: the totem a leader carries in one section for one
        // year (Akela), kept apart from the Desk totem so the import
        // never rewrites it. Same nature as the Desk totem, same place in
        // the documentation.
        'member_section_totems' => [6, 'the document\'s opening sections (what the unit collects about a member)'],
        // Issue #1131 added webauthn_user_handle: 32 random bytes naming the
        // account to its passkeys, no more about the person than the
        // passkeys already say — nothing for the documentation to add.
        // Issue #1810 added passkey_invitation_dismissed_at, the date the
        // welcome dialog's key proposal was declined; docs/privacy/core.md
        // § « Réponses à la fenêtre de bienvenue de l'application ».
        // Issue #1812 added getting_started_hidden_at, the date « Ne plus
        // afficher » was chosen on the home page's getting-started card;
        // docs/privacy/core.md § « Carte « Bien démarrer dans votre unité » ».
        // Issue #2261 added strong_auth_chosen_at, the date its holder turned
        // the connexion renforcée on; docs/privacy/core.md section 2.1.
        'user_accounts' => [22, 'the document\'s opening sections (a member\'s or a leader\'s account)'],
        // Chantier RGPD IT-06: which version of the privacy policy an
        // address took note of when its session opened. The address is the
        // one encrypted column; section 1.3 says what is kept and why,
        // section 3.1 for how long.
        'privacy_policy_acknowledgements' => [
            6,
            'section 1.3 « Prise de connaissance de cette politique », and section 3.1 for its retention',
        ],
        // Chantier RGPD IT-08: the register of processing activities. The
        // texts the unit types into it describe processings, but may name
        // somebody, so every one is encrypted; section 2.16 says so.
        'privacy_register_complements' => [10, 'section 2.16 « Registre des activités de traitement »'],
        'privacy_register_processings' => [13, 'section 2.16 « Registre des activités de traitement »'],
        // Chantier RGPD IT-10: the requests a person made to exercise a
        // right, and their follow-up notes. Who the request is about, the
        // requester, the content and every note are encrypted; section 2.17
        // says what is kept, and section 3.1 for how long.
        'privacy_requests' => [16, 'section 2.17 « Demandes d\'exercice des droits », and section 3.1 for its retention'],
        'privacy_request_notes' => [4, 'section 2.17 « Demandes d\'exercice des droits »'],
        // Chantier RGPD IT-11: the copy of a person's data being prepared
        // for a request. The review (passages masked name third parties)
        // and the archive's password are encrypted until the build task
        // empties them; section 2.17 says what is kept and for how long.
        'privacy_exports' => [13, 'section 2.17 « Demandes d\'exercice des droits », copie des données'],
        // Issue #926: the signature an account keeps for signing documents
        // in any module. The image only — never the stroke's dynamics — and
        // readable by its owner alone; sections 2.1 and 3.1 say so, with its
        // consent basis and its erasure at deactivation.
        'user_account_signatures' => [3, 'section 2.1 « Signature personnelle », and section 3.1 for its retention'],

        // Encrypted, and NOT the reader's personal data. Each of these is a
        // secret or an address the unit itself owns, and the reason is the
        // decision this list exists to record.
        'storage_locations' => [11, 'none: `secret_encrypted` is a remote storage credential'],
        'firewall_credentials' => [2, 'none: the unit\'s own access to CrowdSec and to a reputation service'],
        'mail_return_probes' => [9, 'none: the address is the site\'s own, never a member\'s'],
        // Section 4.1's « Boîtes témoins de délivrabilité » documents this
        // table at length — the hosting providers as full sub-processors, the
        // copy deleted once its folder has been read, the option off by
        // default. An earlier note here said « none », which sent a future
        // author to read nothing: the judgement that the address is not a
        // member's is right, and it is that paragraph that says why and
        // bounds it.
        // `relay_id` (#1831) names which of the unit's own relays carried a
        // copy — a relay, not a person — and the two sentences of section
        // 4.1 and of the retention list that enumerate the « constat » now
        // name it too.
        'mail_seed_copies' => [
            10,
            'section 4.1 « Boîtes témoins de délivrabilité » (the box is the unit\'s own)',
        ],

        // The domain half of every address the mailing lane writes to, noted
        // by `DomainPreferences::reorder()` so a scheduled task can read its
        // MX records. **Encrypted because it can name a family**: most rows
        // are `gmail.com`, but a household with its own domain is one row of
        // its own, which is exactly the case the encryption is for. The
        // documentation made this decision when the table arrived (issue
        // #422) — its paragraph says the site reads the PUBLIC MX records of
        // the domains it writes to, that « seul le nom de domaine est
        // interrogé, jamais l'adresse », and that it keeps only the matching.
        'mail_domain_providers' => [
            9,
            'section 4.1, paragraph « Rattachement d\'un domaine à son fournisseur de messagerie »',
        ],

        // A routing exception on an exact recipient domain (issue #1831),
        // written by the superadmin or proposed by the seed boxes. Encrypted
        // for the reason `mail_domain_providers` is: an exception on a
        // household's own domain names that household. A family rule
        // (« Microsoft ») stores no domain at all.
        'mail_routing_rules' => [
            12,
            'section 4.1, paragraph « Exceptions d\'acheminement par destinataire »',
        ],

        // A shortened link's target. Encrypted because a target can name a
        // person (a member page, a document), never because the link itself
        // is one.
        'short_urls' => [5, 'no section of its own: the target is encrypted because it can name a member\'s page'],

        // ── The four the `_encrypted` suffix never reached ────────────────
        //
        // Each of these encrypts through `Core\Security\EncryptionService`
        // with a purpose string naming the column, and none of them advertises
        // it in the column name. They were invisible to this guard until the
        // BLOB signal was added, which is the review finding that added it.

        // `body`, and the schema calls it « probably the most sensitive free
        // text on the site ». Sections 2.2 and 3.1 say such a note exists,
        // who may read it, and that it appears in no audit-journal entry,
        // error message, export or mailing.
        'member_notes' => [6, 'section 2.2 « Notes internes sur un membre »'],

        // The notification centre. `title` and `body` are encrypted although
        // neither is in SECURITY.md §5's nominative list, because a
        // notification's text quotes what it is about — a member's name, a
        // mailing's personalised subject. Section 3.1's retention list is the
        // one that tells them: an unread notification is kept without limit,
        // except the one describing an Excel mailing, which dies with the
        // data it quotes.
        // `shown_in_centre` (issue #1579) changes none of that: a row hidden
        // from the centre is written already read, so it is purged after the
        // read-notification retention like any other read row.
        // `sender_key` (issue #1934) changes what is kept, not for how long:
        // a keyed fingerprint of who caused the row, said in core.md with
        // the notification centre.
        'notifications' => [
            12,
            'section 3.1, the retention list: « Une notification non lue n\'est jamais supprimée automatiquement »',
        ],

        // A browser's push endpoint and the two keys that go with it —
        // encrypted like any other personal-data field, because an endpoint
        // identifies a device. Section 2.1 lists the subscription, section
        // 5.2 the push services it travels through.
        'push_subscriptions' => [11, 'section 2.1 « Souscription aux notifications push »'],

        // **The audit journal, and the only table here the documentation
        // never describes as a feature — which is itself the thing to know.**
        // What it does instead, paragraph after paragraph of section 2.2, is
        // constrain what may REACH the journal: a private document's every
        // opening and resending logged by identifier only, « identifiants
        // techniques uniquement, jamais de contenu », a merge logged by
        // identifier, a member note that appears in it never. Those promises
        // are about this table's INPUTS, so a column added here is exactly how
        // one of them would quietly stop being true. Its three are encrypted
        // under a single purpose, `entity_changes.value`, because they hold
        // the old and the new value of whatever changed — the journal keeps
        // content, and the promises above bound whose.
        //
        // The note names section 2.2 rather than saying « none », so that
        // this file's own reference check resolves it: a promise about the
        // journal is the nearest thing to a section governing the journal,
        // and an entry pointing at nothing is the mistake `mail_seed_copies`
        // already made here once.
        'entity_changes' => [
            11,
            'no section of its own: section 2.2\'s « identifiants techniques uniquement, jamais de contenu »'
                . ' and its repeats bound what may reach the journal',
        ],

        // ── And one BLOB that is not ciphertext at all ────────────────────
        //
        // A WebAuthn public key is public by construction: stored raw, read
        // raw by `Core\Security\WebAuthnService`, and encrypting it would
        // protect nothing. Inventoried because the reader cannot tell this
        // BLOB from an encrypted one — the judgement is the whole reason this
        // list is written by hand. The documentation lists the passkeys in
        // section 2.1 and names WebAuthn again in section 6.2 as a security
        // measure; a column added here would still be worth a look, since
        // `device_label` is a name its owner typed.
        // The authenticator app's shared secret (issue #2261), under its own
        // context `account_totp_secrets.secret`: unlike a passkey, a TOTP
        // secret is the credential itself.
        'account_totp_secrets' => [5, 'section 2.1 « Application d\'authentification »'],
        'webauthn_credentials' => [8, 'section 2.1 « Clés WebAuthn »: the BLOB is a public key, not ciphertext'],
    ];

    public function testEveryCoreTableThatLooksEncryptedIsInTheInventory(): void
    {
        $missing = array_diff(array_keys($this->ciphertextTablesInSchema()), array_keys(self::ACCOUNTED_FOR));

        $this->assertSame(
            [],
            array_values($missing),
            "A core table keeps something that looks like ciphertext and this inventory has never\n"
                . "said what. Decide it in " . self::DECLARATIONS . ", then add it to\n"
                . "ACCOUNTED_FOR with its column count and one of three things: the section of\n"
                . self::RGPD . " that tells what it holds, the reason there is none — a secret, an\n"
                . "address the site owns — or, if the BLOB is not ciphertext at all, that. AGENTS.md\n"
                . '§ RGPD — documenting what the site processes is what this stands under.'
        );
    }

    public function testTheInventoryNamesNoTableThatIsGone(): void
    {
        $gone = array_diff(array_keys(self::ACCOUNTED_FOR), array_keys($this->ciphertextTablesInSchema()));

        $this->assertSame(
            [],
            array_values($gone),
            'This inventory names a table that schema/core.sql no longer has, or that no longer '
                . 'keeps anything encrypted. Take the line out — a list that outlives its subject '
                . 'is the kind of documentation this test exists to prevent.'
        );
    }

    /**
     * The tripwire itself.
     *
     * A count is a blunt instrument on purpose: it cannot tell a column that
     * needs an RGPD sentence from one that does not, and it does not try.
     * What it does is make the decision unavoidable at the moment the column
     * is added, with the declaration and the section named in the failure — instead of three columns
     * later, in review, by luck.
     */
    public function testAColumnAddedOrRemovedForcesTheRgpdDecision(): void
    {
        $actual = $this->ciphertextTablesInSchema();

        foreach (self::ACCOUNTED_FOR as $table => [$expected, $where]) {
            if (!isset($actual[$table])) {
                continue; // The test above is the one that reports this.
            }

            $this->assertSame(
                $expected,
                $actual[$table],
                sprintf(
                    "`%s` no longer has %d columns but %d.\n\n"
                        . "Go and read the declaration in %s and, in %s, %s.\n"
                        . "Decide whether what you changed alters what the unit tells its members it\n"
                        . "keeps, update the declaration and that section if it does — then correct\n"
                        . "the count here. A PR that adds personal data processing without updating\n"
                        . 'the RGPD documentation is incomplete (AGENTS.md).',
                    $table,
                    $expected,
                    $actual[$table],
                    self::DECLARATIONS,
                    self::RGPD,
                    $where
                )
            );
        }
    }

    /**
     * The sections this inventory points at are really in the document —
     * number and words both.
     *
     * Cheap, and it catches the failure mode the rest of this file cannot: a
     * section renumbered or retitled, leaving every note above pointing at
     * nothing. Only the entries naming a `section N.M` are checked for a
     * number — the others say in words that there is no section, or point at
     * the document's opening sections, neither of which is a reference to
     * resolve here.
     *
     * **Anchored, because a substring search resolves sections that do not
     * exist.** « 2.1 » is a substring of « 2.10 » and « 2.11 »: a citation's
     * number has to be a heading's own, `### 2.1.` at the start of a line.
     *
     * **And the number is only half of what a note claims.** Every « … »
     * quotation in a note is resolved too, as literal text, whether it is a
     * section's title, a paragraph's name or a phrase quoted from its body —
     * which is why they are not matched against the heading itself.
     */
    public function testEverySectionThisInventoryPointsAtExists(): void
    {
        $page = $this->read(self::RGPD);
        $claimed = 0;
        $quoted = 0;

        foreach (self::ACCOUNTED_FOR as $table => [, $where]) {
            foreach (self::quotationsIn($where) as $quotation) {
                ++$quoted;
                $this->assertStringContainsString(
                    $quotation,
                    $page,
                    sprintf('`%s` quotes « %s », which %s does not say.', $table, $quotation, self::RGPD)
                );
            }

            if (preg_match_all('/\bsection (\d+\.\d+)/u', $where, $markers) === 0) {
                continue;
            }

            foreach ($markers[1] as $number) {
                $claimed++;
                $this->assertMatchesRegularExpression(
                    '/(?:^|\n)#{2,3} ' . preg_quote($number, '/') . '\. /',
                    $page,
                    sprintf('`%s` points at section %s, which %s does not have.', $table, $number, self::RGPD)
                );
            }
        }

        // A floor, so a reader that stopped finding « … » cannot pass for
        // agreement: eleven quotations today.
        $this->assertGreaterThanOrEqual(
            11,
            $quoted,
            $quoted . ' inventory quotations were resolved, and eleven were. A note lost its « … », so a '
                . 'section retitled under it would no longer be reported.'
        );

        // The same floor for the numbers: twelve citations today. It reports
        // the drift rather than the absence — one entry respelled out of
        // « section N.M » is the likely cause.
        $this->assertGreaterThanOrEqual(
            12,
            $claimed,
            $claimed . ' section numbers were resolved, and twelve were. An entry that still points at one '
                . 'has been respelled out of « section N.M » and is now skipped in silence — which is the whole '
                . 'failure this method exists to report.'
        );
    }

    /**
     * The reader, on a literal fixture whose answer is known.
     *
     * Every count above agrees with the schema, so a reader that returned an
     * empty list — or counted index and constraint lines as columns — would
     * pass all three sweeps without a murmur.
     */
    public function testTheReaderCountsColumnsAndNotWhatSurroundsThem(): void
    {
        $fixture = <<<'SQL'
            CREATE TABLE IF NOT EXISTS with_a_secret (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                -- A comment line, and a column name inside it: decoy_encrypted BLOB
                label VARCHAR(50) NOT NULL,
                secret_encrypted BLOB NULL,
                UNIQUE INDEX idx_one (label),
                CONSTRAINT fk_two FOREIGN KEY (id) REFERENCES elsewhere(id),
                -- The multi-line style `schema/core.sql` uses for a long
                -- constraint (storage_protections, help_topics_seen,
                -- mail_dmarc_sources). Its continuation line begins with a
                -- word, so it is a column to any reader that skips only the
                -- keywords opening a constraint.
                CONSTRAINT fk_three FOREIGN KEY (label)
                    REFERENCES elsewhere(label) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE plain_as_day (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                note VARCHAR(50) NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            SQL;

        // Three columns: id, label, secret_encrypted. Not the comment, not
        // the index, not the constraint.
        $this->assertSame(['with_a_secret' => 3], $this->ciphertextTablesIn($fixture));
    }

    /**
     * Each signal fires on its own, and neither fires on prose.
     *
     * Two mechanisms for one boundary is this repository's most repeated
     * mistake, so the case for keeping both has to be shown rather than
     * argued: below, one table is found by its column NAME with no BLOB in
     * sight, another by its column TYPE with no suffix in sight. Remove
     * either half of the check and one of them goes missing. The third table
     * is the anchor's job — a column whose trailing comment says « BLOB » is
     * not a BLOB.
     */
    public function testEachCiphertextSignalFiresOnItsOwn(): void
    {
        $fixture = <<<'SQL'
            CREATE TABLE named_only (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                secret_encrypted TEXT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE typed_only (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                body MEDIUMBLOB NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE neither (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                note VARCHAR(50) NULL COMMENT 'was a BLOB once, and is not one now'
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            SQL;

        $this->assertSame(
            ['named_only' => 2, 'typed_only' => 2],
            $this->ciphertextTablesIn($fixture),
            'the two signals are not independent: one of them is doing no work'
        );
    }

    /**
     * The « … » quotations in a note, in order.
     *
     * Guillemets, not straight quotes: the notes are English prose that quotes
     * French documentation text, and the sigil is what tells one from the other. A
     * nested pair never occurs, and would be read as one span if it did — the
     * failure would be a quotation reported as unresolved, which is the safe
     * direction.
     *
     * @return list<string>
     */
    private static function quotationsIn(string $note): array
    {
        preg_match_all('/«\s*(.+?)\s*»/u', $note, $matches);

        return $matches[1];
    }

    /** @return array<string, int> table => column count, ciphertext-shaped tables only */
    private function ciphertextTablesInSchema(): array
    {
        return $this->ciphertextTablesIn($this->read(self::SCHEMA));
    }

    /**
     * @return array<string, int>
     */
    private function ciphertextTablesIn(string $sql): array
    {
        preg_match_all(
            '/CREATE TABLE (?:IF NOT EXISTS )?(\w+)\s*\((.*?)\n\s*\)\s*ENGINE/s',
            $sql,
            $tables,
            PREG_SET_ORDER
        );

        $found = [];
        foreach ($tables as [, $name, $body]) {
            $columns = 0;
            $ciphertext = false;

            foreach (explode("\n", $body) as $line) {
                $line = trim($line);
                if (preg_match('/^(?:PRIMARY|UNIQUE|INDEX|KEY|CONSTRAINT|FOREIGN|REFERENCES)\b/i', $line) === 1) {
                    continue;
                }
                // **Anchored, and that anchor is the only thing standing
                // between a comment and the column count.** A `--` line
                // cannot match `^(\w+)`, so an explicit « skip comments »
                // branch beside this one would be a second mechanism for one
                // boundary — and two defences that each hide the other's
                // absence are one defence and one ornament. (`schema/core.sql`
                // uses no `/* */` and no `#`; a block comment's CONTINUATION
                // line could start with a word, and would need real handling
                // rather than a prefix test, so the day one appears this is
                // where to look.)
                if (preg_match('/^(\w+)\s+(.+)$/', $line, $column) !== 1) {
                    continue;
                }

                $columns++;
                // The type is anchored to the start of what follows the name,
                // for the same reason: unanchored, `\bBLOB\b` would find the
                // word in a trailing COMMENT and read a VARCHAR as ciphertext.
                if (
                    str_ends_with($column[1], '_encrypted')
                    || preg_match('/^(?:TINY|MEDIUM|LONG)?BLOB\b/i', $column[2]) === 1
                ) {
                    $ciphertext = true;
                }
            }

            if ($ciphertext) {
                $found[$name] = $columns;
            }
        }

        return $found;
    }

    private function read(string $relativePath): string
    {
        $contents = file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
        $this->assertIsString($contents, $relativePath . ' could not be read.');

        return $contents;
    }
}
