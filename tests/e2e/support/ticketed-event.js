// Shared end-to-end helper: seed an article whose form delivers a ticket,
// through scripts/e2e-support.php seed-ticketed-event.
//
// That is all `/news/scan/{form_id}` needs to open (issue #1774). Building one
// through the editor takes a cover image, form fields and a publication, none
// of which the door screen's own scenario is about, so the harness writes the
// rows and hands back the form id.
import { runSeedCommand } from './support-command.js';

/**
 * Seeds the event and resolves with its identifiers.
 *
 * @param {string} stamp [0-9a-z], at most 16 characters — makes the title
 *        unique, so a scenario replayed against the same instance
 *        (`--repeat-each`) seeds another event rather than colliding
 * @returns {Promise<{ form_id: number, article_id: number, title: string }>}
 */
export function seedTicketedEvent(stamp) {
    return runSeedCommand('seed-ticketed-event', stamp, 'the ticketed event');
}
