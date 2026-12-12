<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Template;

use Core\Config\SettingService;

/**
 * What the frame of every e-mail says about who sent it (issue #1765, F):
 * the unit's name, the site's address written as text, and an address to
 * write to.
 *
 * A message that names its sender, says where it comes from and how to
 * answer is one a filter — and a person — can place; « Message envoyé
 * automatiquement par » with nothing after it is what a phishing kit
 * leaves behind. So the frame (email/base.html.twig, signature.text.twig)
 * prints all three, and EmailTemplateRenderer supplies them to every
 * render it makes, shipped or customised.
 *
 * **Built from the settings, at each composition root.** The web front
 * controller and every scheduled task construct their own renderer; a
 * task that forgot `site_name` used to sign « Bien à vous, » and nothing
 * else. Handing the renderer this value instead of trusting each caller's
 * context closes that gap once.
 */
final readonly class EmailFrame
{
    public function __construct(
        public string $siteName,
        public string $siteAddress = '',
        public string $contactEmail = ''
    ) {
    }

    /**
     * The unit's name, its public address and its contact: the configured
     * contact address, else the address the site sends from — the one a
     * reply reaches anyway.
     */
    public static function fromSettings(SettingService $settings): self
    {
        return new self(
            (string) ($settings->get('site_name') ?: 'Unité scoute'),
            self::displayAddress((string) ($settings->get('base_url') ?? '')),
            (string) ($settings->get('contact_email') ?: $settings->get('mail_from_address') ?: '')
        );
    }

    /**
     * The site's address as a person reads it — `scouts.exemple.be`, no
     * scheme, no trailing slash. Written as text, never as a link: a
     * message that tells somebody where to go without handing them a link
     * is the one shape a phishing message cannot copy.
     */
    public static function displayAddress(string $baseUrl): string
    {
        $baseUrl = trim($baseUrl);
        $host = parse_url($baseUrl, PHP_URL_HOST);
        $path = rtrim((string) parse_url($baseUrl, PHP_URL_PATH), '/');

        return is_string($host) && $host !== '' ? $host . $path : rtrim($baseUrl, '/');
    }

    /**
     * @return array{site_name: string, site_address: string, site_contact: string}
     */
    public function toContext(): array
    {
        return [
            'site_name' => $this->siteName,
            'site_address' => $this->siteAddress,
            'site_contact' => $this->contactEmail,
        ];
    }
}
