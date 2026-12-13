/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Ambient declaration for `beforeinstallprompt` — the event Chromium
// browsers fire when the site may be installed, carrying the browser's own
// install prompt for a later, voluntary click (public/assets/js/
// getting-started.js, #1812). Not part of TypeScript's DOM lib since it is
// not a standard.
interface BeforeInstallPromptEvent extends Event {
    prompt(): Promise<void>;
    readonly userChoice: Promise<{ outcome: 'accepted' | 'dismissed', platform: string }>;
}
