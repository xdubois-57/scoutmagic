<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Service;

use Core\Config\SettingService;
use Core\Member\SectionService;
use Core\Security\Role;
use Core\Service\DateInput;
use Modules\Finance\Api\FinanceException;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\Category;
use Modules\Finance\Repository\CategoryRepository;
use Modules\Finance\Repository\CategoryRule;
use Modules\Finance\Repository\CategoryRuleRepository;
use Modules\Finance\Repository\FiscalYear;
use Modules\Finance\Repository\FiscalYearRepository;
use Modules\Finance\Repository\TransactionRepository;

/**
 * Accounts, categories, fiscal years, and dashboard statistics — the
 * configuration data and aggregates the rest of the finance module
 * (dashboard, movements, import) is built on top of.
 */
class FinanceService
{
    private const VALID_ROLE_MIN_VIEW = ['intendant', 'chief', 'admin'];
    private const VALID_ACCOUNT_TYPES = [Account::TYPE_BANK, Account::TYPE_CASH];

    /**
     * The categorization baseline every unit is expected to start from —
     * created once ever, the first time the categories config page loads,
     * tracked via the internal 'categories_seeded' setting rather than
     * "the table happens to be empty right now": an admin emptying the
     * list out entirely (deleting every category, default or custom) must
     * never be mistaken for "never seeded" and have the whole default set
     * silently resurrected out from under them on the next page load —
     * see ensureDefaultCategories(). An admin is free to rename,
     * deactivate, or delete any of these afterward; they are never
     * re-created once removed (matched by name at ensure time only, and
     * only that one time). The description on each is what
     * Service\AiCategorizationService actually sends the model — a short
     * name alone rarely disambiguates well enough on its own.
     *
     * @var array<string, string>
     */
    private const DEFAULT_CATEGORY_DESCRIPTIONS = [
        "Fête d'unité" => "Dépenses et recettes de la fête d'unité annuelle (repas, animations, matériel, décoration).",
        'Camp été' => 'Dépenses et recettes du camp d\'été (nourriture, transport, hébergement, activités).',
        'Weekend de section' => 'Dépenses et recettes des weekends organisés par une section.',
        'Grande journée' => "Dépenses et recettes de la grande journée d'activités de la section.",
        'Formations' => 'Frais de formation des animateurs (BAFA, formations fédérales, brevets, etc.).',
        'Calendriers' => 'Dépenses et recettes de la vente annuelle de calendriers.',
        'Matériel' => 'Achat et entretien du matériel scout (camp, pharmacie, jeux, bricolage).',
        'Locaux' => "Frais liés aux locaux de l'unité (loyer, entretien, charges, assurance du bâtiment).",
        'Subsides' => 'Subsides et subventions reçus (commune, fédération, autres organismes).',
        'Cotisations' => 'Cotisations annuelles payées par les membres.',
        "Temps d'Unité (TU)" => "Dépenses et recettes du Temps d'Unité (TU), un weekend annuel de formation des "
            . "animateurs vécu en unité.",
    ];

    /**
     * Auto-categorization rules seeded alongside
     * DEFAULT_CATEGORY_DESCRIPTIONS's categories (ensureDefaultCategories()) and restorable on demand
     * (resetDefaultCategoryRules(), the config page's "Réinitialiser les
     * règles par défaut" button) — adapted from a similar unit's own
     * hand-tuned rule set (keyword patterns observed to actually appear
     * in real Belgian bank statement labels), trimmed to the patterns
     * generic enough to be a sensible starting point for any unit rather
     * than specific to that one (e.g. their own site/vendor names, IBANs,
     * and month-restricted catch-alls were left out). "Locaux" has no
     * equivalent in that source and gets no seeded rule. Every pattern is
     * written un-accented — CategoryRuleEngine folds accents on both
     * sides before matching, so this is just for readability, not a
     * requirement.
     *
     * @var array<string, string[]>
     */
    private const DEFAULT_CATEGORY_RULE_PATTERNS = [
        "Fête d'unité" => ['fete\\s*d.{0,3}u', '(^|\\s)fu(\\s|\\d|$)'],
        'Camp été' => ['camp'],
        'Weekend de section' => ['(we($|\\s)|weekend|week-end|w-e|wk)'],
        'Grande journée' => ['grande journee'],
        'Formations' => ['formation'],
        'Calendriers' => ['calendrier'],
        'Matériel' => ['materiel', 'pharmacie'],
        'Subsides' => ['subside|subvention'],
        'Cotisations' => ['cotisation', 'quadri'],
        "Temps d'Unité (TU)" => ['temps\\s*d.{0,3}u', '(^|\\s)tu(\\s|\\d|$)'],
    ];

    private const SEEDED_SETTING_KEY = 'categories_seeded';

    public function __construct(
        private AccountRepository $accountRepository,
        private CategoryRepository $categoryRepository,
        private FiscalYearRepository $fiscalYearRepository,
        private SectionService $sectionService,
        private TransactionRepository $transactionRepository,
        private BalanceService $balanceService,
        private SettingService $settingService,
        private CategoryRuleRepository $categoryRuleRepository,
        private AccountTransferCategoryService $accountTransferCategoryService,
        private AccountVisibility $accountVisibility
    ) {
    }

    // --- Accounts ---

    /**
     * Active accounts visible to $role — draft/archived accounts never
     * appear here regardless of role (they're not ready for day-to-day
     * use). Which of the active ones survive is isAccountVisibleTo()
     * below, the one place that answers that question.
     *
     * @return Account[]
     */
    public function getAccountsForUser(Role $role): array
    {
        return $this->withSectionNames(array_values(array_filter(
            $this->accountRepository->findAllOrdered(),
            fn(Account $account) => $account->status === Account::STATUS_ACTIVE
                && $this->isAccountVisibleTo($account, $role)
        )));
    }

    /**
     * Gives each section's default account the name its section has now,
     * read in one query, for {@see Account::label()} (issue #2159). The
     * stored name is left as it is: only what a page shows follows the
     * section. Only an account still named by its section's Desk code (or
     * already by its name) follows it: one created by hand with a section
     * is flagged default too (backfillDefaultAccountFlag()), and nothing
     * else tells it apart, so the name somebody chose for it stays.
     *
     * @param  Account[] $accounts
     * @return Account[]
     */
    public function withSectionNames(array $accounts): array
    {
        $sectionIds = [];
        foreach ($accounts as $account) {
            if ($account->isDefault && $account->sectionId !== null) {
                $sectionIds[] = $account->sectionId;
            }
        }
        if ($sectionIds === []) {
            return $accounts;
        }

        $sections = $this->sectionService->findByIds($sectionIds);

        return array_map(
            static function (Account $account) use ($sections): Account {
                $section = $account->isDefault && $account->sectionId !== null
                    ? $sections[$account->sectionId] ?? null
                    : null;
                $stored = trim($account->name);
                $namedAfterIt = $section !== null
                    && ($stored === $section['desk_code'] || $stored === trim((string) $section['name']));
                if (!$namedAfterIt) {
                    return $account;
                }

                return $account->withSectionName($section['name']);
            },
            $accounts
        );
    }

    /**
     * "May this session use this account at all" — role_min_view AND, for
     * an account attached to a section, being that section's treasurer.
     * Delegates to Service\AccountVisibility, which is where the rule
     * actually lives and which the reconciliation page consults directly;
     * this method exists so a controller that already holds the finance
     * service needs no new dependency for it.
     *
     * Every finance route that resolves an account from client input calls
     * this. Filtering a picker is UI, not authorization (SECURITY.md §3).
     */
    public function isAccountVisibleTo(?Account $account, Role $role): bool
    {
        return $this->accountVisibility->isVisibleTo($account, $role);
    }

    /**
     * "May this session see the receipts no account claims" — the unit's
     * sorting pile. Delegates to Service\AccountVisibility for the same
     * reason isAccountVisibleTo() does: the rule lives there, and a
     * controller holding the finance service needs no new dependency to
     * ask it.
     */
    public function isUnassignedReceiptVisibleTo(Role $role): bool
    {
        return $this->accountVisibility->isUnassignedReceiptVisibleTo($role);
    }

    /**
     * Every account regardless of status — for the config page, which
     * manages drafts and archived accounts too.
     *
     * @return Account[]
     */
    public function getAllAccountsForConfig(): array
    {
        return $this->withSectionNames($this->accountRepository->findAllOrdered());
    }

    public function getAccount(int $id): ?Account
    {
        return $this->accountRepository->findById($id);
    }

    /**
     * The account the "Finances" pages (dashboard, movements, receipts —
     * one shared account picker across all three) resolve to: the
     * requested id when it's valid and visible to $role, otherwise the
     * first visible account, or null when none are visible at all.
     *
     * $requestedAccountId is whatever the query string carried: a crafted
     * `?account_id[]=1` arrives as an array, and is treated as no request
     * at all rather than reaching a typed parameter and failing the page.
     */
    public function resolveSelectedAccount(Role $role, mixed $requestedAccountId): ?Account
    {
        $accounts = $this->getAccountsForUser($role);
        if ($accounts === []) {
            return null;
        }

        if (is_string($requestedAccountId) || is_int($requestedAccountId)) {
            foreach ($accounts as $account) {
                if ($account->id === (int) $requestedAccountId) {
                    return $account;
                }
            }
        }

        return $accounts[0];
    }

    /**
     * Idempotently creates a draft account for every active section that
     * doesn't already have one (module spec: "un compte par section est
     * créé par défaut") — same idempotent-ensure pattern as
     * Core\Badge\BadgeService::ensureDefaults(), called on every config
     * page load rather than only at module activation, so a section
     * added by a later Desk import also gets one.
     */
    public function ensureDefaultAccountsForSections(): void
    {
        $sectionIdsWithAccount = array_filter(
            array_map(fn(Account $account) => $account->sectionId, $this->accountRepository->findAllOrdered())
        );

        foreach ($this->sectionService->getAllWithBranches() as $section) {
            if (in_array($section['id'], $sectionIdsWithAccount, true)) {
                continue;
            }
            $this->accountRepository->create(
                $section['name'] ?? $section['desk_code'],
                Account::TYPE_BANK,
                $section['id'],
                null,
                null,
                Role::INTENDANT->value,
                isDefault: true
            );
        }

        $this->backfillDefaultAccountFlag();
    }

    /**
     * An account tied to a section, created before is_default existed,
     * never got the flag set — backfilled here by the same signal
     * ensureDefaultAccountsForSections() itself uses to decide "does
     * this section already have one" (section_id not null), matched
     * every call rather than once, same idempotent-backfill precedent as
     * Service\FinanceService::backfillMissingDefaultMetadata() for
     * categories. Never touches an account already correctly flagged.
     */
    private function backfillDefaultAccountFlag(): void
    {
        foreach ($this->accountRepository->findAllOrdered() as $account) {
            if (!$account->isDefault && $account->sectionId !== null) {
                $this->accountRepository->markDefault($account->id);
            }
        }
    }

    /**
     * Every account's "Virement <compte>" system category/rule normally
     * follows Service\AccountTransferCategoryService::sync() automatically
     * on every create/update/activate/deactivate — this catches drift for
     * an account that became eligible (active + IBAN) some other way, or
     * before this bookkeeping existed. Called on every categories config
     * page load, same idempotent-ensure precedent as
     * ensureDefaultCategories() — sync() itself is a no-op for an account
     * whose category/rule are already correct.
     */
    public function ensureAccountTransferRules(): void
    {
        foreach ($this->accountRepository->findAllOrdered() as $account) {
            $this->accountTransferCategoryService->sync($account);
        }
    }

    /**
     * Seeds DEFAULT_CATEGORY_DESCRIPTIONS's categories the first time the
     * categories page is ever opened, tracked by the internal
     * SEEDED_SETTING_KEY flag rather than "the table happens to be empty
     * right now" (a bug: an admin who deletes every category — the whole
     * point of being able to delete a default category at all — would
     * otherwise see the entire default set silently resurrected the next
     * time this page loads, undoing every deletion, not just the
     * defaults'). Unlike ensureDefaultAccountsForSections() this
     * deliberately does NOT re-merge by name on every load, because a
     * category has no stable identity besides its name: matching by name
     * forever would silently resurrect a default category an admin had
     * renamed or deleted on purpose. The seed-once block is a no-op once
     * the flag is set, which happens exactly once — but
     * backfillMissingDefaultMetadata() below it always runs, so an
     * installation whose default categories already existed before
     * description/is_default were introduced still gets them filled in.
     */
    public function ensureDefaultCategories(): void
    {
        if ($this->settingService->get(self::SEEDED_SETTING_KEY, 'finance', '0') !== '1') {
            // « Empty » ignores the « Virement <compte> » categories
            // AccountTransferCategoryService creates on its own the moment
            // an account is activated: an installation whose first step
            // was to activate an account would otherwise never get the
            // defaults, and every receivable picker (issue #838) would
            // offer nothing but transfers.
            $userCategories = array_filter(
                $this->categoryRepository->findAllOrdered(),
                static fn(Category $category): bool => $category->accountId === null
            );
            if ($userCategories === []) {
                foreach (self::DEFAULT_CATEGORY_DESCRIPTIONS as $name => $description) {
                    $this->categoryRepository->create($name, $description, isDefault: true);
                }
            }

            // Not gated behind the block above: on an existing
            // installation upgrading into this feature, the default
            // categories already exist from a previous run (so the block
            // above is skipped) but never got default rules — this still
            // finds them by name and seeds rules for them, exactly once.
            $this->seedDefaultCategoryRules();

            $this->settingService->register(
                self::SEEDED_SETTING_KEY,
                '0',
                'boolean',
                'Catégories par défaut initialisées',
                'Indicateur interne — ne pas modifier.',
                'finance',
                null,
                null,
                false
            );
            $this->settingService->setInternal(self::SEEDED_SETTING_KEY, '1', 'finance');
        }

        $this->backfillMissingDefaultMetadata();
    }

    /**
     * A default category created before description/is_default existed
     * (or recreated by name-match resetDefaultCategories() before that
     * category's own DEFAULT_CATEGORY_DESCRIPTIONS entry could be
     * attached) has an empty description and is_default = 0 — this fills
     * both in, matched by name, without touching a description an admin
     * has since written themselves (only ever touches a still-blank one).
     */
    private function backfillMissingDefaultMetadata(): void
    {
        foreach ($this->categoryRepository->findAllOrdered() as $category) {
            if ($category->description !== '') {
                continue;
            }
            $description = self::DEFAULT_CATEGORY_DESCRIPTIONS[$category->name] ?? null;
            if ($description !== null) {
                $this->categoryRepository->backfillDefaultMetadata($category->id, $description);
            }
        }
    }

    /**
     * Re-creates every is_default rule from DEFAULT_CATEGORY_RULE_PATTERNS
     * from scratch — the config page's "Réinitialiser les règles par
     * défaut" button, for undoing edits/deletions to that specific set
     * without touching an admin's own custom rules or a category renamed
     * away from its default name (silently skipped, same as
     * seedDefaultCategoryRules() — matched by name, not stable identity).
     * Also re-groups every is_default rule right after the (always-first,
     * untouched here) is_system rules, ahead of every custom rule — an
     * admin may have drag-and-drop-reordered a default rule below their
     * own custom ones since, and "reset" restores the whole default set's
     * priority as a group, not just its content.
     */
    public function resetDefaultCategoryRules(): void
    {
        $this->categoryRuleRepository->deleteAllDefault();
        $this->seedDefaultCategoryRules();
        $this->moveDefaultRulesToTop();
    }

    /**
     * @see resetDefaultCategoryRules(). System rules keep their own fixed
     * (very negative) priority untouched — CategoryRuleRepository::
     * reorder() is only ever given non-system rule ids, same as
     * Controller\ConfigRuleController's own "reorder" action. usort() is
     * stable (PHP 8+), so rules within the default group, and within the
     * remaining custom group, keep their existing relative order —
     * default rules simply move up as a block.
     */
    private function moveDefaultRulesToTop(): void
    {
        $nonSystemRules = array_values(array_filter(
            $this->categoryRuleRepository->findAllOrderedByPriority(),
            fn(CategoryRule $rule) => !$rule->isSystem
        ));

        usort(
            $nonSystemRules,
            fn(CategoryRule $a, CategoryRule $b) => ($b->isDefault ? 1 : 0) <=> ($a->isDefault ? 1 : 0)
        );

        $this->categoryRuleRepository->reorder(array_map(fn(CategoryRule $rule) => $rule->id, $nonSystemRules));
    }

    /**
     * Re-creates whichever of DEFAULT_CATEGORY_DESCRIPTIONS's categories
     * is currently missing — the config page's "Réinitialiser les
     * catégories par défaut" button, for undoing an accidental (or
     * since-regretted) deletion of one of them. Same name-matching
     * caveat as everywhere else in this class: a default category an
     * admin renamed rather than deleted looks identical to a deleted one
     * from here, and gets a fresh same-named category recreated
     * alongside it. Never touches a default category that's still
     * present, so it never duplicates that one's rules or overwrites an
     * admin-edited description.
     */
    public function resetDefaultCategories(): void
    {
        $existingNames = array_map(
            fn(Category $category) => $category->name,
            $this->categoryRepository->findAllOrdered()
        );

        $recreatedNames = [];
        foreach (self::DEFAULT_CATEGORY_DESCRIPTIONS as $name => $description) {
            if (!in_array($name, $existingNames, true)) {
                $this->categoryRepository->create($name, $description, isDefault: true);
                $recreatedNames[] = $name;
            }
        }

        if ($recreatedNames !== []) {
            $this->seedDefaultCategoryRulesFor($recreatedNames);
        }
    }

    private function seedDefaultCategoryRules(): void
    {
        $this->seedDefaultCategoryRulesFor(array_keys(self::DEFAULT_CATEGORY_RULE_PATTERNS));
    }

    /**
     * @param string[] $categoryNames
     */
    private function seedDefaultCategoryRulesFor(array $categoryNames): void
    {
        $categoriesByName = [];
        foreach ($this->categoryRepository->findAllOrdered() as $category) {
            $categoriesByName[$category->name] = $category;
        }

        foreach ($categoryNames as $categoryName) {
            $patterns = self::DEFAULT_CATEGORY_RULE_PATTERNS[$categoryName] ?? null;
            $category = $categoriesByName[$categoryName] ?? null;
            if ($patterns === null || $category === null) {
                continue;
            }

            foreach ($patterns as $pattern) {
                $priority = count($this->categoryRuleRepository->findAllOrderedByPriority());
                $this->categoryRuleRepository->create(
                    $category->id,
                    $priority,
                    $pattern,
                    null,
                    null,
                    isSystem: false,
                    isDefault: true
                );
            }
        }
    }

    /**
     * @throws FinanceException on an invalid account type or role_min_view
     */
    public function createAccount(
        string $name,
        string $accountType,
        ?int $sectionId,
        ?string $iban,
        ?string $holderName,
        string $roleMinView
    ): Account {
        $this->validateAccountFields($name, $accountType, $roleMinView);
        [$iban, $holderName] = $this->normalizeBankFields($accountType, $iban, $holderName);
        $id = $this->accountRepository->create($name, $accountType, $sectionId, $iban, $holderName, $roleMinView);
        $this->activateIfEligible($id);
        $account = $this->accountRepository->findById($id);
        \assert($account !== null);
        $this->accountTransferCategoryService->sync($account);
        return $account;
    }

    /**
     * @throws FinanceException on an invalid account type/role_min_view, or an unknown account
     */
    public function updateAccount(
        int $id,
        string $name,
        string $accountType,
        ?int $sectionId,
        ?string $iban,
        ?string $holderName,
        string $roleMinView
    ): Account {
        $existing = $this->accountRepository->findById($id);
        if ($existing === null) {
            throw new FinanceException('Compte introuvable.');
        }
        if ($existing->isDefault) {
            // A default (one-per-section) account's identity is fixed at
            // creation time by ensureDefaultAccountsForSections() — the
            // config page's edit dialog disables these three fields for
            // such an account; this is the server-side backstop for a
            // request crafted directly against the endpoint. IBAN,
            // holder, role_min_view, and active/inactive stay editable.
            $name = $existing->name;
            $accountType = $existing->accountType;
            $sectionId = $existing->sectionId;
        }
        $this->validateAccountFields($name, $accountType, $roleMinView);
        [$iban, $holderName] = $this->normalizeBankFields($accountType, $iban, $holderName);
        // No preserve-on-null dance here any more: the config form always
        // posts both bank fields, so a blank one means "cleared", and
        // Repository\AccountRepository::update() writes exactly what it is
        // given. Switching to "caisse" clears them for free, since
        // normalizeBankFields() already returns [null, null] for a cash
        // account.
        $this->accountRepository->update($id, $name, $accountType, $sectionId, $iban, $holderName, $roleMinView);
        $this->activateIfEligible($id);
        $account = $this->accountRepository->findById($id);
        \assert($account !== null);
        // Covers both "just activated" and "IBAN changed on an account
        // that was already active" — activateIfEligible() only ever acts
        // on a still-draft account, so this is the only place that also
        // catches the second case.
        $this->accountTransferCategoryService->sync($account);
        return $account;
    }

    /**
     * $work holding the account's row — Repository\AccountRepository::
     * withAccountLocked(), for an update whose comparison, write and
     * journal line must be one (issue #1544).
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function withAccountLocked(int $id, callable $work): mixed
    {
        return $this->accountRepository->withAccountLocked($id, $work);
    }

    /**
     * Whether an update would change where the account's payments go
     * (issue #1544): its IBAN or its holder, compared normalized, as
     * updateAccount() would store them. A first IBAN or holder given to a
     * DRAFT account is its setup, not a change: a draft never asked for a
     * payment. Any other account counts every difference, an empty value
     * included — an active account whose IBAN was cleared, or a cash
     * account turned bank, receives a new IBAN its requests will follow.
     * Every QR code of a payment request is drawn from the account as it
     * is when displayed, so a changed IBAN re-routes the requests already
     * in families' mailboxes.
     *
     * @return array{iban: bool, holder: bool}
     * @throws FinanceException for an unknown account or an invalid IBAN
     */
    public function paymentDetailsChanges(int $id, string $accountType, ?string $iban, ?string $holderName): array
    {
        $existing = $this->accountRepository->findById($id);
        if ($existing === null) {
            throw new FinanceException('Compte introuvable.');
        }
        if ($existing->isDefault) {
            $accountType = $existing->accountType;
        }
        [$iban, $holderName] = $this->normalizeBankFields($accountType, $iban, $holderName);

        $oldIban = $existing->iban !== null && $existing->iban !== ''
            ? IbanNormalizer::normalize($existing->iban)
            : null;
        $oldHolder = $existing->holderName !== null && trim($existing->holderName) !== ''
            ? trim($existing->holderName)
            : null;
        $newHolder = $holderName !== null ? trim($holderName) : null;
        $setup = $existing->status === Account::STATUS_DRAFT;

        return [
            'iban' => $oldIban !== $iban && !($setup && $oldIban === null),
            'holder' => $oldHolder !== $newHolder && !($setup && $oldHolder === null),
        ];
    }

    /**
     * A draft account activates itself the moment it no longer has
     * anything to wait for: a cash account has no bank details to
     * collect at all, and a bank account is ready as soon as it has both
     * an IBAN and a holder name. Never touches an already-active or
     * archived account.
     */
    private function activateIfEligible(int $id): void
    {
        $account = $this->accountRepository->findById($id);
        if ($account === null || $account->status !== Account::STATUS_DRAFT) {
            return;
        }

        $eligible = $account->accountType === Account::TYPE_CASH
            || ($account->iban !== null && $account->iban !== ''
                && $account->holderName !== null && $account->holderName !== '');

        if ($eligible) {
            $this->accountRepository->updateStatus($id, Account::STATUS_ACTIVE);
        }
    }

    /**
     * The config page's activate/deactivate toggle (mirrors Category's
     * own setCategoryActive()) — fully reversible either direction,
     * unlike the old one-way "archive". Re-syncs the account's own
     * "Virement <compte>" transfer category either way (Service\
     * AccountTransferCategoryService::sync() already knows to remove it
     * for a non-active account and (re)create it for an eligible active
     * one).
     *
     * @throws FinanceException when the account is unknown, or an
     *                           attempt to activate one that's still
     *                           draft (no IBAN/holder yet) — it must
     *                           reach STATUS_ACTIVE the normal way, once
     *                           eligible (activateIfEligible())
     */
    public function setAccountActive(int $id, bool $active): void
    {
        $account = $this->accountRepository->findById($id);
        if ($account === null) {
            throw new FinanceException('Compte introuvable.');
        }
        if ($active && $account->status === Account::STATUS_DRAFT) {
            throw new FinanceException("Ce compte n'a pas encore d'IBAN et de titulaire — il ne peut pas être activé "
                . "manuellement.");
        }
        $this->accountRepository->updateStatus($id, $active ? Account::STATUS_ACTIVE : Account::STATUS_INACTIVE);
        $updated = $this->accountRepository->findById($id);
        \assert($updated !== null);
        $this->accountTransferCategoryService->sync($updated);
    }

    private function validateAccountFields(string $name, string $accountType, string $roleMinView): void
    {
        if (trim($name) === '') {
            throw new FinanceException('Le nom du compte est obligatoire.');
        }
        if (!in_array($accountType, self::VALID_ACCOUNT_TYPES, true)) {
            throw new FinanceException('Type de compte invalide.');
        }
        // role_min_view can never go below 'intendant' — the module's own
        // access floor (module spec: enforced here, not just the form,
        // which only ever offers these three choices to begin with).
        if (!in_array($roleMinView, self::VALID_ROLE_MIN_VIEW, true)) {
            throw new FinanceException("Le rôle minimum de visualisation doit être 'intendant', 'chief' ou 'admin'.");
        }
    }

    /**
     * A cash account ("caisse") has no bank details at all — whatever the
     * client posted for iban/holder_name is discarded server-side rather
     * than trusted, since the config page only disables those fields in
     * the UI (Controller\ConfigAccountController), which a direct request
     * to the endpoint could bypass. A bank account's IBAN, if provided, is
     * normalized (uppercase, no spaces) and must be a real, checksum-valid
     * IBAN (Service\IbanNormalizer) — unlike a rule's counterparty account
     * condition, an account's own IBAN is never a deliberate fragment.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function normalizeBankFields(string $accountType, ?string $iban, ?string $holderName): array
    {
        if ($accountType === Account::TYPE_CASH) {
            return [null, null];
        }

        if ($iban !== null && trim($iban) !== '') {
            $normalizedIban = IbanNormalizer::normalize($iban);
            if (!IbanNormalizer::isValidFullIban($normalizedIban)) {
                throw new FinanceException("L'IBAN saisi n'est pas valide.");
            }
            $iban = $normalizedIban;
        } else {
            $iban = null;
        }

        // A blanked-out holder is null, like a blanked-out IBAN — the two
        // fields are cleared together from the form, and storing '' would
        // leave activateIfEligible() seeing a holder that isn't one.
        if ($holderName !== null && trim($holderName) === '') {
            $holderName = null;
        }

        return [$iban, $holderName];
    }

    // --- Categories ---

    /**
     * @return Category[]
     */
    public function getAllCategories(): array
    {
        return $this->categoryRepository->findAllOrdered();
    }

    /**
     * @return Category[]
     */
    public function getActiveCategories(): array
    {
        return $this->categoryRepository->findActiveOrdered();
    }

    /**
     * The categories a receivable can be booked under (issue #838), with
     * the defaults seeded first: a fresh installation used to meet them
     * only on the categories page, and a picker offering nothing would
     * make a campaign impossible to create.
     *
     * @return Category[]
     */
    public function getCategoriesForReceivables(): array
    {
        $this->ensureDefaultCategories();

        return $this->categoryRepository->findActiveOrdered();
    }

    /**
     * description is mandatory — it's what Service\AiCategorizationService
     * actually sends the model to help it tell categories apart, and a
     * short name alone is rarely enough for that on its own.
     *
     * @throws FinanceException on an empty name or description
     */
    public function createCategory(string $name, string $description): Category
    {
        [$name, $description] = $this->validateCategoryFields($name, $description);
        $id = $this->categoryRepository->create($name, $description);
        $category = $this->categoryRepository->findById($id);
        \assert($category !== null);
        return $category;
    }

    /**
     * @throws FinanceException on an empty name/description or unknown category
     */
    public function updateCategory(int $id, string $name, string $description): void
    {
        if ($this->categoryRepository->findById($id) === null) {
            throw new FinanceException('Catégorie introuvable.');
        }
        [$name, $description] = $this->validateCategoryFields($name, $description);
        $this->categoryRepository->update($id, $name, $description);
    }

    /**
     * @return array{0: string, 1: string}
     * @throws FinanceException on an empty name or description
     */
    private function validateCategoryFields(string $name, string $description): array
    {
        $name = trim($name);
        if ($name === '') {
            throw new FinanceException('Le nom de la catégorie est obligatoire.');
        }
        $description = trim($description);
        if ($description === '') {
            throw new FinanceException('La description de la catégorie est obligatoire.');
        }
        return [$name, $description];
    }

    /**
     * @throws FinanceException when the category is unknown
     */
    public function setCategoryActive(int $id, bool $active): void
    {
        if ($this->categoryRepository->findById($id) === null) {
            throw new FinanceException('Catégorie introuvable.');
        }
        $this->categoryRepository->setActive($id, $active);
    }

    /**
     * Deleting a category is blocked while any movement still references
     * it — the config page disables the delete button in that case
     * (Controller\ConfigCategoryController::index() passes a per-category
     * reference count), this is the server-side backstop. A category
     * with zero references (default or custom) deletes cleanly; any
     * categorization rule that targeted it is deleted too — a rule with
     * no category to assign is meaningless.
     *
     * @throws FinanceException when the category is unknown, or still referenced by a movement
     */
    public function deleteCategory(int $id): void
    {
        $category = $this->categoryRepository->findById($id);
        if ($category === null) {
            throw new FinanceException('Catégorie introuvable.');
        }
        if ($this->transactionRepository->countByCategoryId($id) > 0) {
            throw new FinanceException("Cette catégorie est utilisée par des mouvements et ne peut pas être "
                . "supprimée. Désactivez-la plutôt.");
        }
        if ($this->categoryRepository->isNamedByAReceivable($id)) {
            throw new FinanceException("Cette catégorie est utilisée par des créances et ne peut pas être "
                . "supprimée. Désactivez-la plutôt.");
        }
        $this->categoryRuleRepository->deleteAllForCategory($id);
        $this->categoryRepository->delete($id);
    }

    // --- Fiscal years ---
    //
    // A fiscal year is a scout year — there is nothing for finance to
    // create or set-current itself; see Repository\FiscalYearRepository.

    /**
     * @return FiscalYear[]
     */
    public function getFiscalYears(): array
    {
        return $this->fiscalYearRepository->findAllOrdered();
    }

    public function getCurrentFiscalYear(): ?FiscalYear
    {
        return $this->fiscalYearRepository->findCurrent();
    }

    // --- Dashboard statistics ---

    /**
     * Per-category income/expense/total for an account's fiscal year,
     * sorted by net balance descending — backs the dashboard's "bilan par
     * catégorie" table and its income/expense chart. Uncategorized movements group under a null
     * category_id/category_name (rendered as "Non catégorisé").
     *
     * @return array<int, array{category_id: ?int, category_name: ?string, income: float, expense: float, total: float}>
     */
    public function getCategorySummary(int $accountId, int $fiscalYearId): array
    {
        return $this->transactionRepository->getCategorySummary($accountId, $fiscalYearId);
    }

    /**
     * Month-end cumulative balance across a fiscal year, from its start
     * up to today (never projected into the future) — backs the
     * dashboard's balance-evolution line chart. Every point is still
     * seeded from whatever checkpoint is closest to ITS own month end,
     * exactly like every other balance figure in the module; the twelve
     * of them are simply asked for at once (Service\BalanceService::
     * getBalancesAt()) rather than one at a time, which is two queries
     * and one read of the account's history instead of twenty-four and
     * twelve.
     *
     * @return array<int, array{month: string, balance: ?float}>
     */
    public function getBalanceEvolution(int $accountId, int $fiscalYearId): array
    {
        $fiscalYear = $this->fiscalYearRepository->findById($fiscalYearId);
        $account = $this->accountRepository->findById($accountId);
        if ($fiscalYear === null || $account === null) {
            return [];
        }

        $end = DateInput::requireFromStorage($fiscalYear->endDate, 'finance_fiscal_years.end_date');
        $today = new \DateTimeImmutable('today');
        if ($end > $today) {
            $end = $today;
        }

        $cursor = DateInput::requireFromStorage($fiscalYear->startDate, 'finance_fiscal_years.start_date');
        if ($cursor > $end) {
            return [];
        }

        $monthEnds = [];
        while ($cursor <= $end) {
            $monthEnd = $cursor->modify('last day of this month');
            if ($monthEnd > $end) {
                $monthEnd = $end;
            }

            $monthEnds[$cursor->format('Y-m')] = $monthEnd;
            $cursor = $cursor->modify('first day of next month');
        }

        $balances = $this->balanceService->getBalancesAt($account, array_values($monthEnds));

        $evolution = [];
        foreach ($monthEnds as $month => $monthEnd) {
            $evolution[] = [
                'month' => $month,
                'balance' => $balances[$monthEnd->format('Y-m-d')] ?? null,
            ];
        }

        return $evolution;
    }

    /**
     * Splits a category summary into a net-per-category pie's two halves
     * — categories with a positive net (income categories) and
     * categories with a negative net (expense categories), each capped
     * at 4 entries (sorted by magnitude) with any remainder folded into
     * a single "Autres" bucket per side, per the dashboard's net-category
     * pie spec (top 4 + top 4 + up to 2 "autres" slices, never more).
     *
     * @param array<
     *     int,
     *     array{category_id: ?int, category_name: ?string, income: float, expense: float, total: float}
     * > $categorySummary
     * @return array{
     *     positive: array<int, array{label: string, net: float}>,
     *     negative: array<int, array{label: string, net: float}>
     * }
     */
    public function buildNetCategoryBreakdown(array $categorySummary): array
    {
        $positive = [];
        $negative = [];

        foreach ($categorySummary as $row) {
            $label = $row['category_name'] ?? 'Non catégorisé';
            if ($row['total'] > 0.0) {
                $positive[] = ['label' => $label, 'net' => $row['total'], 'income' => $row['income']];
            } elseif ($row['total'] < 0.0) {
                $negative[] = ['label' => $label, 'net' => $row['total'], 'income' => $row['income']];
            }
        }

        // Equal nets: the larger income first, whatever order the summary
        // arrives in — it decides which categories get their own slice.
        usort($positive, fn(array $a, array $b) => [$b['net'], $b['income']] <=> [$a['net'], $a['income']]);
        usort($negative, fn(array $a, array $b) => [$a['net'], $b['income']] <=> [$b['net'], $a['income']]);
        $slice = fn(array $row) => ['label' => $row['label'], 'net' => $row['net']];
        $positive = array_map($slice, $positive);
        $negative = array_map($slice, $negative);

        return [
            'positive' => $this->capWithOthers($positive, 'Autres (+)'),
            'negative' => $this->capWithOthers($negative, 'Autres (-)'),
        ];
    }

    /**
     * @param array<int, array{label: string, net: float}> $sorted
     * @return array<int, array{label: string, net: float}>
     */
    private function capWithOthers(array $sorted, string $othersLabel): array
    {
        if (count($sorted) <= 4) {
            return $sorted;
        }

        $top = array_slice($sorted, 0, 4);
        $top[] = ['label' => $othersLabel, 'net' => array_sum(array_column(array_slice($sorted, 4), 'net'))];
        return $top;
    }
}
