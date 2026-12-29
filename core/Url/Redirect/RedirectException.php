<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Url\Redirect;

use Core\Exception\UserFacingException;

/**
 * A redirection the superadmin asked for and the site refuses.
 *
 * Every message is a French sentence written in {@see RedirectRuleService}
 * or {@see SiteOrigin}: it quotes the addresses the person typed, the site's
 * own address and the name of a module, and never another exception's text,
 * a table or a file path.
 *
 * `$field` names the part of the form the sentence belongs under, or is
 * FIELD_NONE when it is about none of them.
 */
final class RedirectException extends \RuntimeException implements UserFacingException
{
    public const FIELD_NONE = '';
    public const FIELD_LINK = 'link';
    public const FIELD_SOURCE = 'source';
    public const FIELD_PARAMS = 'params';
    public const FIELD_DESTINATION = 'destination';

    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
