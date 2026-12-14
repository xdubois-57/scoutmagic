// A setting's `validation_regex` is read twice: by PHP (PCRE, wrapped in
// `/…/`) and by settings.js, which puts it in an <input pattern>. The browser
// compiles a pattern as a JavaScript RegExp with the `v` flag and silently
// drops the check when it does not compile — a PCRE-only escape such as `\z`
// leaves the field unchecked with no error anywhere (issue #1520).
import { describe, expect, it } from 'vitest';
import { readFileSync, readdirSync, existsSync } from 'node:fs';
import { join } from 'node:path';

const modulesDir = join(__dirname, '..', '..', 'modules');
const declared = readdirSync(modulesDir)
    .map((name) => join(modulesDir, name, 'module.json'))
    .filter((path) => existsSync(path))
    .flatMap((path) => {
        const manifest = JSON.parse(readFileSync(path, 'utf8'));
        return (manifest.settings || [])
            .filter((setting) => typeof setting.validation_regex === 'string' && setting.validation_regex !== '')
            .map((setting) => [`${manifest.id || path} ${setting.key}`, setting.validation_regex]);
    });

describe('module setting validation_regex', () => {
    it('declares some patterns to check', () => {
        expect(declared.length).toBeGreaterThan(0);
    });

    it.each(declared)('%s compiles as an HTML pattern', (_name, regex) => {
        expect(() => new RegExp(`^(?:${regex})$`, 'v')).not.toThrow();
    });
});

describe('sos_staff transition_hour pattern', () => {
    it('accepts an HH:MM hour and refuses anything else', () => {
        const regex = declared.find(([name]) => name.endsWith(' transition_hour'))[1];
        const pattern = new RegExp(`^(?:${regex})$`, 'v');
        expect(pattern.test('10:00')).toBe(true);
        expect(pattern.test('23:59')).toBe(true);
        for (const notAnHour of ['10h', '25:00', '9:30', '10:60', '10:00 ', '10:00\n']) {
            expect(pattern.test(notAnHour)).toBe(false);
        }
    });
});
