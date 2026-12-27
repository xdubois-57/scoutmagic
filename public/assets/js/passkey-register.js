/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Registering a digital key (a WebAuthn passkey), once for the two
// surfaces that do it: « Mon compte » (/assets/js/account-passkeys.js) and
// the installed application's welcome dialog (/assets/js/welcome-dialog.js,
// #1810). It defines `window.ScoutMagicPasskeys` and binds nothing.
//
// The ceremony is the same act whoever asked for it — fetch the options,
// decode them, call `navigator.credentials.create()`, encode the answer,
// POST it — so it lives here once, against the same two endpoints
// (`/account/passkey/register-options` and `/account/passkey/register`)
// and their protections: a recent sign-in at both ends, CSRF, WebAuthn
// verification and the security alert, all server-side.
//
// **register() never throws; it resolves to a status**, for the reason
// push-subscribe.js does: each caller has to tell the reader's own choice
// apart from something that broke, and say a different sentence for each.
//
//   {status: 'registered'}
//   {status: 'cancelled', message}          — the reader dismissed the
//                                             device's own prompt
//   {status: 'reauth', message, reauthUrl}  — the sign-in is more than ten
//                                             minutes old (issue #1115);
//                                             reauthUrl is always a
//                                             `/login?` address
//   {status: 'error', message}              — anything else
(function () {
    var MISSING_NAME = 'Donnez un nom à cette clé.';
    // Something must show: the server's rule (AccountController), so that
    // the refusal comes before the device's prompt. `trim()` alone keeps
    // zero-width characters.
    var VISIBLE = /[\p{L}\p{N}\p{P}\p{S}]/u;

    /**
     * @param {string|null|undefined} value
     * @returns {string} the trimmed name, or '' when nothing in it shows
     */
    function usableName(value) {
        var name = (value || '').trim();
        return VISIBLE.test(name) ? name : '';
    }

    /**
     * The key's name is required in both forms (#2110). Reads it from the
     * field, and says so beside the field when it is missing — the error
     * clears as soon as the reader types.
     *
     * @param {HTMLInputElement|null} input
     * @param {Element|null} errorBox the field's own error line
     * @returns {string} the trimmed name, or '' after marking the field
     */
    function readName(input, errorBox) {
        var name = usableName(input?.value);
        if (name || !input) {
            return name;
        }
        input.classList.add('is-invalid');
        input.setAttribute('aria-invalid', 'true');
        errorBox?.classList.remove('d-none');
        input.addEventListener('input', function () {
            input.classList.remove('is-invalid');
            input.removeAttribute('aria-invalid');
            errorBox?.classList.add('d-none');
        }, { once: true });
        input.focus();
        return '';
    }

    /**
     * WebAuthn speaks ArrayBuffer; the server speaks base64url. These two
     * are the whole translation.
     *
     * @param {string} b64
     * @returns {ArrayBuffer}
     */
    function base64ToBuffer(b64) {
        var bin = atob(String(b64).replaceAll('-', '+').replaceAll('_', '/'));
        // codePointAt is safe here where it would not be on arbitrary text:
        // atob() returns a BINARY string, every code unit 0-255, so no
        // surrogate pair can exist for the two to disagree about.
        return Uint8Array.from(bin, function (c) { return c.codePointAt(0); }).buffer;
    }

    /**
     * @param {ArrayBuffer} buf
     * @returns {string}
     */
    function bufferToBase64(buf) {
        // Same reasoning as base64ToBuffer: every byte is 0-255, so
        // fromCodePoint and fromCharCode agree exactly. The padding strip is
        // bounded to {1,2} rather than `+` because base64 never emits more,
        // which also removes the backtracking a bare `=+$` allows.
        return btoa(String.fromCodePoint.apply(null, /** @type {any} */ (new Uint8Array(buf))))
            .replaceAll('+', '-').replaceAll('/', '_').replace(/={1,2}$/, '');
    }

    /**
     * What to tell the owner when navigator.credentials.create() throws.
     *
     * @param {unknown} err
     * @returns {PasskeyRegistrationResult}
     */
    function creationFailure(err) {
        switch (/** @type {any} */ (err)?.name) {
            // The reader closed the device's prompt: a choice, not a fault.
            case 'NotAllowedError':
                return { status: 'cancelled', message: 'L\'enregistrement a été annulé.' };
            // The platform authenticator already holds a key for this
            // account on this device (excludeCredentials prevents a
            // duplicate).
            case 'InvalidStateError':
                return { status: 'error', message: 'Cet appareil possède déjà une clé enregistrée pour ce compte.' };
            default:
                return { status: 'error', message: 'L\'enregistrement a échoué.' };
        }
    }

    /**
     * The server refuses to add a key to a session whose last login is
     * older than ten minutes (issue #1115) and says where to confirm:
     * `{error, reauth_url}`. Only a login-page address is ever handed on,
     * whatever the answer holds.
     *
     * @param {any} data
     * @returns {PasskeyRegistrationResult|null}
     */
    function reauthentication(data) {
        var url = data?.reauth_url;
        if (typeof url !== 'string' || !url.startsWith('/login?')) {
            return null;
        }
        return {
            status: 'reauth',
            message: data.error || 'Pour votre sécurité, confirmez votre identité en vous reconnectant.',
            reauthUrl: url,
        };
    }

    /** @returns {boolean} whether this browser can create a key at all */
    function isSupported() {
        return window.PublicKeyCredential !== undefined
            && !!navigator.credentials
            && typeof navigator.credentials.create === 'function';
    }

    /**
     * Whether this device has a built-in authenticator — the only kind the
     * registration asks for (WebAuthnService sets `authenticatorAttachment:
     * 'platform'`). Asynchronous, so a caller that must decide on load
     * (welcome-dialog.js) asks isSupported() first and this afterwards.
     * Never rejects: an answer it cannot get reads as « yes », leaving the
     * device's own prompt to say otherwise rather than hiding a proposal
     * that may work.
     *
     * @returns {Promise<boolean>}
     */
    async function hasPlatformAuthenticator() {
        var check = window.PublicKeyCredential?.isUserVerifyingPlatformAuthenticatorAvailable;
        if (typeof check !== 'function') {
            return true;
        }
        try {
            return await check.call(window.PublicKeyCredential);
        } catch {
            return true;
        }
    }

    /**
     * @param {string} deviceLabel the key's name, required
     * @returns {Promise<PasskeyRegistrationResult>}
     */
    async function register(deviceLabel) {
        var api = window.ScoutMagicApi;
        var label = usableName(deviceLabel);
        if (!label) {
            return { status: 'error', message: MISSING_NAME };
        }

        var optRes = await api.getJson('/account/passkey/register-options');
        var refusal = reauthentication(optRes.data);
        if (refusal) {
            return refusal;
        }
        if (!optRes.ok || !optRes.data) {
            return { status: 'error', message: 'Les options d\'enregistrement n\'ont pas pu être obtenues.' };
        }

        var options = optRes.data;
        options.challenge = base64ToBuffer(options.challenge);
        options.user.id = base64ToBuffer(options.user.id);
        if (options.excludeCredentials) {
            options.excludeCredentials = options.excludeCredentials.map(function (/** @type {any} */ c) {
                return { ...c, id: base64ToBuffer(c.id) };
            });
        }

        /** @type {any} */
        var credential;
        try {
            credential = await navigator.credentials.create({ publicKey: options });
        } catch (err) {
            return creationFailure(err);
        }

        var res = await api.postJson('/account/passkey/register', {
            id: credential.id,
            rawId: bufferToBase64(credential.rawId),
            response: {
                attestationObject: bufferToBase64(credential.response.attestationObject),
                clientDataJSON: bufferToBase64(credential.response.clientDataJSON)
            },
            type: credential.type,
            device_label: label
        });

        if (res.data?.success) {
            return { status: 'registered' };
        }
        return reauthentication(res.data)
            || { status: 'error', message: res.data?.error || 'L\'enregistrement a échoué.' };
    }

    window.ScoutMagicPasskeys = {
        isSupported: isSupported,
        hasPlatformAuthenticator: hasPlatformAuthenticator,
        register: register,
        readName: readName,
    };
}());
