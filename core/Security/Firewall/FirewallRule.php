<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

/**
 * The name of what was recognised — the ONLY thing about a request the
 * firewall ever writes down (#2108): never a parameter, a value or an
 * address typed by a visitor.
 */
enum FirewallRule: string
{
    case ProbePath = 'probe_path';
    case PathTraversal = 'path_traversal';
    case StreamWrapper = 'stream_wrapper';
    case JndiLookup = 'jndi_lookup';
    case NullByte = 'null_byte';
    case SqlUnion = 'sql_union';
    case SqlFunction = 'sql_function';
    case TemplateExpression = 'template_expression';
    case ScriptTag = 'script_tag';
    case NotFoundBurst = 'not_found_burst';
    case CsrfBurst = 'csrf_burst';
    case CheckFailed = 'check_failed';
    /** Only once a second opinion confirms it (D5). */
    case HoneypotFilled = 'honeypot_filled';

    /** The daily counter this rule adds to — one of FirewallCounterRepository's. */
    public function counter(): string
    {
        return match ($this) {
            self::ProbePath => FirewallCounterRepository::PROBES,
            self::PathTraversal, self::StreamWrapper, self::JndiLookup,
            self::NullByte, self::SqlUnion, self::SqlFunction,
            self::TemplateExpression, self::ScriptTag => FirewallCounterRepository::PARAMETERS,
            self::NotFoundBurst, self::CsrfBurst => FirewallCounterRepository::BURSTS,
            self::CheckFailed => FirewallCounterRepository::CHECKS_FAILED,
            self::HoneypotFilled => FirewallCounterRepository::HONEYPOTS,
        };
    }

    /** `event_log.event_type`: always `waf_…`, at level `security`. */
    public function eventType(): string
    {
        return match ($this) {
            self::ProbePath => 'waf_probe',
            self::PathTraversal, self::StreamWrapper, self::JndiLookup,
            self::NullByte, self::SqlUnion, self::SqlFunction,
            self::TemplateExpression, self::ScriptTag => 'waf_parameter',
            self::NotFoundBurst, self::CsrfBurst => 'waf_burst',
            self::CheckFailed => 'waf_check_failed',
            self::HoneypotFilled => 'waf_honeypot',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::ProbePath => 'sondes de fichiers connus',
            self::PathTraversal => 'traversée de chemin',
            self::StreamWrapper => 'enveloppe de flux',
            self::JndiLookup => 'injection JNDI',
            self::NullByte => 'octet nul',
            self::SqlUnion, self::SqlFunction => 'injection SQL',
            self::TemplateExpression => 'injection de gabarit',
            self::ScriptTag => 'injection de script',
            self::NotFoundBurst => 'rafale de 404',
            self::CsrfBurst => 'rafale de formulaires refusés',
            self::CheckFailed => 'vérification échouée',
            self::HoneypotFilled => 'honeypot rempli',
        };
    }
}
