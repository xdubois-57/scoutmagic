<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Url\Redirect;

/**
 * The rules of Configuration > Redirections d'URL: what may be written, and
 * what each written rule is worth today.
 */
final class RedirectRuleService
{
    private const MAX_PARAMS = 10;
    private const MAX_PARAM_NAME = 100;
    private const MAX_PARAM_VALUE = 500;
    private const MAX_DESTINATION = 1000;

    public function __construct(
        private readonly RedirectRuleRepository $rules,
        private readonly OccupiedPaths $occupied,
        private readonly RedirectDestinations $destinations,
        private readonly SiteOrigin $origin,
    ) {
    }

    /** « https://25sv.be », shown before both addresses. */
    public function sitePrefix(): string
    {
        return $this->origin->prefix();
    }

    /**
     * Every rule with what stands in its way today: `conflict` when the
     * site took its address, `warning` when it leads nowhere any more. Both
     * null for a rule that does what it says.
     *
     * @return list<array{rule: RedirectRule, conflict: ?string, warning: ?string}>
     */
    public function listWithState(): array
    {
        $rules = $this->rules->findAll();

        return array_map(
            fn (RedirectRule $rule): array => [
                'rule' => $rule,
                'conflict' => $this->conflictOf($rule),
                'warning' => $this->warningOf($rule, $rules),
            ],
            $rules
        );
    }

    /**
     * What an old link pasted whole says: its path, and the parameters worth
     * requiring. A one-time token and an advertising tag are left out — they
     * differ from one copy of the link to the next, so a rule requiring one
     * would match nobody.
     *
     * @return array{path: string, params: array<string, string>}
     */
    public function readLink(string $link): array
    {
        $parts = $this->origin->split($link, RedirectException::FIELD_LINK);
        $path = AddressParts::path($parts['path']);
        if ($path === null) {
            throw new RedirectException(RedirectException::FIELD_LINK, 'Cette adresse n\'est pas lisible.');
        }

        $params = [];
        foreach (AddressParts::query($parts['query']) as $name => $values) {
            $name = (string) $name;
            if (AddressParts::namesAToken($name) || AddressParts::namesTracking($name)) {
                continue;
            }
            // One by one: two halves of a character are valid once joined.
            if (!mb_check_encoding([$name, ...$values], 'UTF-8')) {
                throw new RedirectException(
                    RedirectException::FIELD_LINK,
                    'Un paramètre de ce lien contient des caractères illisibles : retirez-le du lien.'
                );
            }
            if ($values[0] === null && count($values) === 1) {
                throw new RedirectException(
                    RedirectException::FIELD_LINK,
                    'Le paramètre « ' . $name . ' » de ce lien est une liste : une redirection demande une seule '
                    . 'valeur. Retirez-le du lien.'
                );
            }
            if (count($values) > 1) {
                throw new RedirectException(
                    RedirectException::FIELD_LINK,
                    'Le paramètre « ' . $name . ' » figure plusieurs fois dans ce lien : on ne peut pas savoir '
                    . 'quelle valeur compte.'
                );
            }
            $params[$name] = (string) $values[0];
        }

        return ['path' => $path, 'params' => $params];
    }

    /**
     * The rule these fields describe, checked and in its stored form.
     *
     * @param list<array{name: string, value: string}> $params
     */
    public function check(int $id, string $source, array $params, string $destination, bool $active): RedirectRule
    {
        $rule = new RedirectRule(
            $id,
            $this->checkedSource($source),
            $this->checkedParams($params),
            $this->destinationAddress($destination),
            $active
        );
        $this->refuseClashes($rule);

        return $rule;
    }

    /** What the other rules, and the pages of today, say against this one. */
    private function refuseClashes(RedirectRule $rule): void
    {
        $others = array_filter($this->rules->findAll(), static fn (RedirectRule $r): bool => $r->id !== $rule->id);

        foreach ($others as $other) {
            if ($rule->overlaps($other)) {
                throw new RedirectException(
                    RedirectException::FIELD_PARAMS,
                    'Une autre redirection pourrait répondre au même lien : ' . $other->sourceLabel()
                    . ($other->params === [] ? ' sans paramètre' : '') . '. Deux redirections du même chemin '
                    . 'doivent porter sur des valeurs différentes d\'un même paramètre.'
                );
            }
            if ($other->destinationPath() === $rule->sourcePath) {
                throw new RedirectException(
                    RedirectException::FIELD_SOURCE,
                    'Une autre redirection mène déjà à cette adresse (' . $other->sourceLabel() . ') : deux '
                    . 'redirections ne s\'enchaînent pas.'
                );
            }
        }
        $this->checkDestination($rule, $others);
    }

    /**
     * Writes a rule check() returned, and returns its id. The other rules are
     * asked again while nobody else can write one: two superadmins saving
     * together could each pass the check, and leave two rules that answer
     * the same link.
     */
    public function save(RedirectRule $rule): int
    {
        return $this->alone(function () use ($rule): int {
            $this->refuseClashes($rule);
            if ($rule->id === 0) {
                return $this->rules->insert($rule);
            }
            $this->find($rule->id);
            $this->rules->update($rule);

            return $rule->id;
        });
    }

    /**
     * Switching a rule back on goes through every check again: a page may
     * have taken its address, or its destination may be gone.
     */
    public function setActive(int $id, bool $active): RedirectRule
    {
        return $this->alone(function () use ($id, $active): RedirectRule {
            $rule = $this->find($id);
            if ($active) {
                $params = [];
                foreach ($rule->params as $name => $value) {
                    $params[] = ['name' => (string) $name, 'value' => $value];
                }
                $this->check($id, $rule->sourcePath, $params, $rule->destination, true);
            }
            $this->rules->setActive($id, $active);

            return $rule;
        });
    }

    /**
     * @template T
     * @param \Closure(): T $write
     * @return T
     */
    private function alone(\Closure $write): mixed
    {
        if (!$this->rules->lock()) {
            throw new RedirectException(
                RedirectException::FIELD_NONE,
                'Une autre redirection est en cours d\'enregistrement. Réessayez dans un instant.'
            );
        }
        try {
            return $write();
        } finally {
            $this->rules->unlock();
        }
    }

    public function delete(int $id): RedirectRule
    {
        $rule = $this->find($id);
        $this->rules->delete($id);

        return $rule;
    }

    /** The name of the page a destination leads to, for the form's confirmation. */
    public function destinationLabel(RedirectRule $rule): string
    {
        return (string) $this->destinations->pageLabel($rule->destination);
    }

    public function find(int $id): RedirectRule
    {
        return $this->rules->findById($id) ?? throw new RedirectException(
            RedirectException::FIELD_SOURCE,
            'Cette redirection n\'existe plus. Rechargez la page.'
        );
    }

    private function checkedSource(string $source): string
    {
        $source = trim($source);
        if ($source === '') {
            throw new RedirectException(RedirectException::FIELD_SOURCE, 'Indiquez l\'ancienne adresse.');
        }
        if (str_contains($source, '?')) {
            throw new RedirectException(
                RedirectException::FIELD_SOURCE,
                'Indiquez ici le chemin seul : ce qui suit le « ? » se met dans les paramètres. Vous pouvez aussi '
                . 'coller le lien entier au-dessus.'
            );
        }
        $path = AddressParts::path($source);
        if ($path === null) {
            throw new RedirectException(
                RedirectException::FIELD_SOURCE,
                'Ce chemin n\'est pas valide : il commence par une seule barre oblique, comme /v4/nouvelles.php.'
            );
        }

        $occupant = $this->occupied->occupantOf($path);
        if ($occupant !== null) {
            throw new RedirectException(
                RedirectException::FIELD_SOURCE,
                'Cette adresse appartient à ' . $occupant->describe() . ' : une redirection ne peut pas la '
                . 'remplacer, même avec des paramètres.'
            );
        }

        return $path;
    }

    /**
     * @param list<array{name: string, value: string}> $params
     * @return array<string, string>
     */
    private function checkedParams(array $params): array
    {
        $checked = [];
        foreach ($params as $param) {
            $name = trim($param['name']);
            $value = $param['value'];
            if ($name === '' && $value === '') {
                continue;
            }
            $problem = match (true) {
                $name === '' => 'Donnez un nom à chaque paramètre.',
                isset($checked[$name]) => 'Le paramètre « ' . $name . ' » est indiqué deux fois.',
                // Brackets make a list of a name; in a value they are text.
                preg_match('/[\[\]]/', $name) === 1,
                preg_match('/[\x00-\x1f\x7f]/', $name . $value) === 1,
                !mb_check_encoding([$name, $value], 'UTF-8')
                    => 'Un paramètre contient un caractère qui n\'est pas accepté.',
                strlen($name) > self::MAX_PARAM_NAME, strlen($value) > self::MAX_PARAM_VALUE
                    => 'Un paramètre est trop long.',
                count($checked) >= self::MAX_PARAMS => 'Dix paramètres au plus.',
                default => null,
            };
            if ($problem !== null) {
                throw new RedirectException(RedirectException::FIELD_PARAMS, $problem);
            }
            $checked[$name] = $value;
        }
        ksort($checked, SORT_STRING);

        return $checked;
    }

    private function destinationAddress(string $destination): string
    {
        $destination = trim($destination);
        if ($destination === '') {
            throw new RedirectException(RedirectException::FIELD_DESTINATION, 'Indiquez la page de destination.');
        }
        $parts = $this->origin->split($destination, RedirectException::FIELD_DESTINATION);
        $path = AddressParts::path($parts['path']);
        $query = (string) preg_replace_callback(
            '#[^A-Za-z0-9\-._~!$&\'()*+,;=:@%/?]#',
            static fn (array $match): string => rawurlencode($match[0]),
            $parts['query']
        );
        $address = $path . ($query === '' ? '' : '?' . $query);
        if ($path === null || strlen($address) > self::MAX_DESTINATION) {
            throw new RedirectException(RedirectException::FIELD_DESTINATION, 'Cette adresse n\'est pas valide.');
        }

        return $address;
    }

    /** @param iterable<RedirectRule> $others */
    private function checkDestination(RedirectRule $rule, iterable $others): void
    {
        $refuse = static fn (string $message): RedirectException
            => new RedirectException(RedirectException::FIELD_DESTINATION, $message);

        if ($rule->destinationPath() === $rule->sourcePath) {
            throw $refuse('L\'ancienne adresse et la destination sont la même.');
        }
        foreach ($others as $other) {
            if ($other->sourcePath === $rule->destinationPath()) {
                throw $refuse(
                    'Cette destination est elle-même l\'ancienne adresse d\'une autre redirection : indiquez '
                    . 'directement la page finale.'
                );
            }
        }
        if ($this->destinations->carriesToken($rule->destination)) {
            throw $refuse(
                'Cette adresse est un lien privé, avec un code : une redirection la donnerait à tout le monde.'
            );
        }
        if ($this->destinations->pageLabel($rule->destination) === null) {
            throw $refuse('Aucune page du site ne répond à cette adresse.');
        }
    }

    private function conflictOf(RedirectRule $rule): ?string
    {
        $occupant = $this->occupied->occupantOf($rule->sourcePath);

        return $occupant === null ? null : match ($occupant->kind) {
            PathOccupant::FILE => 'Un fichier du site occupe maintenant cette adresse : il l\'emporte.',
            PathOccupant::TECHNICAL => 'Cette adresse fait partie d\'un espace technique du site : il l\'emporte.',
            default => 'Une page du site occupe maintenant cette adresse'
                . ($occupant->moduleName === null ? '' : ' (module ' . $occupant->moduleName . ')')
                . ' : elle l\'emporte.',
        };
    }

    /** @param list<RedirectRule> $rules */
    private function warningOf(RedirectRule $rule, array $rules): ?string
    {
        if ($this->destinations->pageLabel($rule->destination) === null) {
            return 'La page de destination n\'existe plus : ce lien répond « page introuvable ».';
        }
        foreach ($rules as $other) {
            if ($other->id !== $rule->id && $other->isActive && $rule->isActive && $rule->overlaps($other)) {
                return 'Une autre redirection répond au même lien : aucune des deux ne s\'applique.';
            }
        }

        return null;
    }
}
