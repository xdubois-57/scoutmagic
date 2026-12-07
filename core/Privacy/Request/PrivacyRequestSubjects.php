<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request;

use Core\Privacy\PrivacySubject;
use Core\Privacy\PrivacySubjectResolver;

/**
 * The person a request is about, as the RGPD contract names one
 * ({@see PrivacySubject}) — what a copy is prepared for and an erasure
 * executed on (chantier RGPD, IT-11). Exactly what the request names, and
 * no more:
 *
 * - **a member**: the record and those merged into it, by
 *   {@see PrivacySubjectResolver::forMember()} — no account, no address;
 * - **an account**: the account and the address it signs in with;
 * - **an address**: the address and the accounts that sign in with it.
 *
 * **A parent's copy does not hold their children's data** (roadmap,
 * « Pièges »): an account or an address never brings the member records
 * that share it — the resolver adds none —, so a child's records, years,
 * notes and photos reach a copy only through a request filed for the child.
 * What a module finds by the address itself (a registration the parent
 * sent) is the parent's own submission, shown on the review to be
 * discarded where it is about the child alone.
 */
final class PrivacyRequestSubjects
{
    public function __construct(private readonly PrivacySubjectResolver $resolver)
    {
    }

    /** Null when the record the request names is gone (erased, deleted). */
    public function subjectOf(PrivacyRequest $request): ?PrivacySubject
    {
        return match ($request->subjectKind) {
            PrivacyRequestSubjectKind::Member => $request->subjectMemberId === null
                ? null
                : $this->resolver->forMember($request->subjectMemberId),
            PrivacyRequestSubjectKind::Account => $request->subjectUserAccountId === null
                ? null
                : $this->resolver->forUserAccount($request->subjectUserAccountId),
            // For an address, the label noted at reception IS the address
            // (PrivacyRequestService::subject()).
            PrivacyRequestSubjectKind::Email => filter_var($request->subjectLabel, FILTER_VALIDATE_EMAIL) === false
                ? null
                : $this->resolver->forEmailAddress($request->subjectLabel),
            null => null,
        };
    }

    /** Whether a copy of the data may be prepared for this request: access (article 15) or portability (article 20). */
    public static function allowsCopy(PrivacyRequest $request): bool
    {
        return $request->type === PrivacyRequestType::Access || $request->type === PrivacyRequestType::Portability;
    }

    public static function allowsErasure(PrivacyRequest $request): bool
    {
        return $request->type === PrivacyRequestType::Erasure;
    }
}
