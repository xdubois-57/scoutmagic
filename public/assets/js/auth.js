/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

(function() {
    // --- Tab switching ---
    var tabs = document.querySelectorAll('[data-tab]');
    var tabContents = {
        'magic-link': document.getElementById('tab-magic-link'),
        'password': document.getElementById('tab-password'),
        'passkey': document.getElementById('tab-passkey')
    };

    tabs.forEach(function(tab) {
        tab.addEventListener('click', function() {
            var target = tab.getAttribute('data-tab');
            tabs.forEach(function(t) { t.classList.remove('active'); });
            tab.classList.add('active');
            Object.keys(tabContents).forEach(function(key) {
                if (tabContents[key]) {
                    tabContents[key].classList.toggle('d-none', key !== target);
                }
            });
        });
    });

    /**
     * Where a successful login goes: the path the server read back from the
     * session (Core\Security\LoginReturn, issue #833), or `/`. The server
     * only ever sends an internal path; this refuses anything else anyway,
     * so a broken or tampered answer cannot send the visitor off the site.
     * Control characters included, as SafeRedirect::internalPath() does: a
     * browser drops a tab or a line break from a URL before reading it, so
     * `/<tab>/evil.example` would land on `//evil.example`.
     *
     * @param {unknown} target
     * @returns {string}
     */
    function afterLogin(target) {
        if (typeof target !== 'string' || target.charAt(0) !== '/'
            || target.indexOf('//') !== -1 || target.indexOf('\\') !== -1
            || Array.from(target).some((c) => c.charCodeAt(0) < 0x20 || c.charCodeAt(0) === 0x7f)) {
            return '/';
        }
        return target;
    }

    function getCsrf() {
        return /** @type {HTMLInputElement} */ (document.getElementById('csrf-token')).value;
    }

    // --- Core\Security\HumanCheck (magic-link form only, per module spec) ---
    function humanCheckParams() {
        var params = '';
        var token = /** @type {HTMLInputElement} */ (document.querySelector('input[name="human_check_token"]'));
        if (token) {
            params += '&human_check_token=' + encodeURIComponent(token.value);
        }
        var trap = /** @type {HTMLInputElement} */ (document.querySelector('.hc-trap input'));
        if (trap) {
            params += '&' + encodeURIComponent(trap.name) + '=' + encodeURIComponent(trap.value);
        }
        return params;
    }

    // --- Mandatory acknowledgement of the privacy policy (chantier RGPD, IT-06) — one checkbox per tab,
    // each inside its own login box. Its value is the version of the policy the page shows: it is sent
    // as `policy_acknowledged`, and the session records it when it opens. ---
    function hasAcknowledgedPolicy(tab) {
        var checkbox = /** @type {HTMLInputElement} */ (document.getElementById('policy-acknowledged-checkbox-' + tab));
        var error = document.getElementById('policy-acknowledged-error-' + tab);
        var ok = checkbox.checked;
        error.classList.toggle('d-none', ok);
        return ok;
    }

    // The server reads anything that names no archived version — « 1 » from a page that could not read
    // it — as the version in force (Core\Privacy\PrivacyPolicyService::acknowledgedVersion()).
    function acknowledgedPolicyVersion(tab) {
        var checkbox = /** @type {HTMLInputElement} */ (document.getElementById('policy-acknowledged-checkbox-' + tab));
        return checkbox.value;
    }

    // --- Magic Link ---
    var stateEmail = document.getElementById('state-email');
    var stateWaiting = document.getElementById('state-waiting');
    var stateConfirmed = document.getElementById('state-confirmed');
    var sendBtn = /** @type {HTMLButtonElement} */ (document.getElementById('send-magic-link'));
    var backBtn = document.getElementById('back-btn');
    var emailInput = /** @type {HTMLInputElement} */ (document.getElementById('email'));
    var emailError = document.getElementById('email-error');
    var sentEmailSpan = document.getElementById('sent-email');
    var waitingPending = document.getElementById('waiting-pending');
    var waitingExpired = document.getElementById('waiting-expired');
    var resendBtn = /** @type {HTMLButtonElement} */ (document.getElementById('resend-magic-link'));
    var resendError = document.getElementById('resend-error');
    var matchCodeEl = document.getElementById('match-code');

    /**
     * The code to type when the link is opened in another browser (issue
     * #1099), shown in two groups of three so it reads aloud.
     * @param {unknown} code
     */
    function showMatchCode(code) {
        if (!matchCodeEl) return;
        var digits = typeof code === 'string' ? code : '';
        matchCodeEl.textContent = digits.length === 6 ? digits.slice(0, 3) + ' ' + digits.slice(3) : digits;
    }
    var pollingInterval = null;
    var visibilityHandler = null;
    var expiryTimeout = null;

    function stopPolling() {
        if (pollingInterval) {
            clearInterval(pollingInterval);
            pollingInterval = null;
        }
        if (visibilityHandler) {
            document.removeEventListener('visibilitychange', visibilityHandler);
            visibilityHandler = null;
        }
        // Clear the 15-minute expiry timer too — an abandoned attempt's
        // timer must never mark a later attempt as expired.
        if (expiryTimeout) {
            clearTimeout(expiryTimeout);
            expiryTimeout = null;
        }
    }

    // Toggles the waiting card between "spinner + waiting" and "link
    // expired" inside the aria-live region, so the switch is announced.
    function setWaitingExpired(expired) {
        waitingPending.classList.toggle('d-none', expired);
        waitingExpired.classList.toggle('d-none', !expired);
    }

    function magicLinkBody(email) {
        return 'email=' + encodeURIComponent(email)
            + '&_csrf_token=' + encodeURIComponent(getCsrf())
            + '&policy_acknowledged=' + encodeURIComponent(acknowledgedPolicyVersion('magic-link'))
            + humanCheckParams();
    }

    function showState(state) {
        stateEmail.classList.add('d-none');
        stateWaiting.classList.add('d-none');
        stateConfirmed.classList.add('d-none');
        state.classList.remove('d-none');
    }

    function showError(msg) {
        emailError.textContent = msg;
        emailError.classList.remove('d-none');
    }

    function hideError() {
        emailError.classList.add('d-none');
    }

    sendBtn.addEventListener('click', function() {
        hideError();
        var email = emailInput.value.trim();

        if (!hasAcknowledgedPolicy('magic-link')) {
            return;
        }

        if (!email) {
            showError('Veuillez entrer une adresse email.');
            return;
        }

        sendBtn.disabled = true;
        sendBtn.textContent = 'Envoi en cours…';

        fetch('/login/magic-link', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: magicLinkBody(email)
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            sendBtn.disabled = false;
            sendBtn.textContent = 'Envoyer le lien de connexion';

            if (data.success) {
                sentEmailSpan.textContent = email;
                showMatchCode(data.match_code);
                setWaitingExpired(false);
                resendError.classList.add('d-none');
                showState(stateWaiting);
                startPolling(data.poll_id, data.poll_token);
            } else {
                showError(data.error || 'Une erreur est survenue.');
            }
        })
        .catch(function() {
            sendBtn.disabled = false;
            sendBtn.textContent = 'Envoyer le lien de connexion';
            showError('Erreur réseau. Veuillez réessayer.');
        });
    });

    backBtn.addEventListener('click', function() {
        stopPolling();
        showState(stateEmail);
    });

    emailInput.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            sendBtn.click();
        }
    });

    /**
     * @param {number} pollId
     * @param {string} pollToken Held here, in memory only, and sent with
     *   every poll: the server answers a poll without it as if nothing
     *   were confirmed, so a copy of this session's cookie cannot collect
     *   the link this page asked for (issue #1115). A reload loses it on
     *   purpose — the page then starts over from the address form.
     */
    function startPolling(pollId, pollToken) {
        // One poll at a time. The 3s tick and the visibility handler below
        // can fire together (a throttled tab brought back), and the first
        // confirmed answer spends the return path server-side
        // (LoginReturn::consume(), issue #833): a second request in flight
        // would get `/`, and could be the answer acted on.
        var inFlight = false;

        function checkOnce() {
            if (inFlight) {
                return;
            }
            inFlight = true;
            fetch('/auth/poll/' + pollId, { headers: { 'X-Magic-Link-Poll-Token': String(pollToken || '') } })
                .finally(function() { inFlight = false; })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    if (!pollingInterval || pollingInterval !== ownInterval) {
                        return;
                    }
                    if (data.expired) {
                        stopPolling();
                        setWaitingExpired(true);
                        return;
                    }
                    if (data.confirmed) {
                        stopPolling();
                        showState(stateConfirmed);
                        setTimeout(function() {
                            window.location.href = afterLogin(data.redirect);
                        }, 2000);
                    }
                })
                .catch(function() {});
        }

        // Confirming the magic link happens in a different tab/app (the
        // mail client) — when the user switches back to this tab, check
        // immediately rather than waiting for the next 3s tick. Needed
        // because backgrounded tabs (especially an installed PWA) can
        // have their setInterval throttled or fully suspended by the
        // browser/OS, so the regular poll may not fire promptly (or at
        // all) while this tab was out of view.
        visibilityHandler = function() {
            if (document.visibilityState === 'visible') {
                checkOnce();
            }
        };
        document.addEventListener('visibilitychange', visibilityHandler);

        var ownInterval = setInterval(checkOnce, 3000);
        pollingInterval = ownInterval;

        // Magic links expire after 15 minutes: stop polling AND tell the
        // user, instead of leaving the spinner running forever (which
        // stranded addresses not yet registered in the unit — the copy is
        // identical for everyone, so enumeration stays impossible).
        expiryTimeout = setTimeout(function() {
            stopPolling();
            setWaitingExpired(true);
        }, 15 * 60 * 1000);
    }

    // --- "Renvoyer le lien" (waiting screen) ---
    // Reuses the exact same endpoint as the initial send, so server-side
    // throttling and the uniform anti-enumeration response both apply.
    resendBtn.addEventListener('click', function() {
        resendError.classList.add('d-none');
        var email = emailInput.value.trim();
        if (!email) {
            stopPolling();
            showState(stateEmail);
            return;
        }

        resendBtn.disabled = true;
        resendBtn.textContent = 'Envoi en cours…';

        fetch('/login/magic-link', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: magicLinkBody(email)
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            resendBtn.disabled = false;
            resendBtn.textContent = 'Renvoyer le lien';

            if (data.success) {
                stopPolling();
                showMatchCode(data.match_code);
                setWaitingExpired(false);
                startPolling(data.poll_id, data.poll_token);
            } else {
                resendError.textContent = data.error || 'Une erreur est survenue.';
                resendError.classList.remove('d-none');
            }
        })
        .catch(function() {
            resendBtn.disabled = false;
            resendBtn.textContent = 'Renvoyer le lien';
            resendError.textContent = 'Erreur réseau. Veuillez réessayer.';
            resendError.classList.remove('d-none');
        });
    });

    // --- Password login ---
    var passwordBtn = document.getElementById('password-login-btn');
    if (passwordBtn) {
        // The authenticator app's code (issue #2261): the server answers
        // `code_required` only after a right password, with a token for this
        // page alone; the field then appears in the same card and the button
        // sends the code instead. Changing the address or the password goes
        // back to the password step.
        var codeSection = document.getElementById('password-code-section');
        var codeInput = /** @type {HTMLInputElement|null} */ (document.getElementById('password-code-input'));
        var codeError = document.getElementById('password-code-error');
        var codeLost = document.getElementById('password-code-lost');
        /** @type {string|null} */
        var codeToken = null;

        /** @param {string} token */
        var showCodeStep = function (token) {
            codeToken = token;
            if (codeSection) codeSection.classList.remove('d-none');
            if (codeLost) codeLost.classList.remove('d-none');
            if (codeInput) {
                codeInput.value = '';
                codeInput.focus();
            }
        };
        var hideCodeStep = function () {
            codeToken = null;
            if (codeSection) codeSection.classList.add('d-none');
            if (codeLost) codeLost.classList.add('d-none');
            if (codeError) codeError.classList.add('d-none');
            if (codeInput) codeInput.value = '';
        };

        /**
         * @param {HTMLElement} errorEl
         * @param {HTMLElement} lockoutEl
         */
        var submitCode = async function (errorEl, lockoutEl) {
            if (codeError) codeError.classList.add('d-none');
            var code = codeInput ? codeInput.value.trim() : '';
            if (!code) {
                if (codeError) {
                    codeError.textContent = 'Recopiez le code affiché par votre application.';
                    codeError.classList.remove('d-none');
                }
                return;
            }
            try {
                var res = await fetch('/login/password/code', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ code: code, code_token: codeToken, _csrf_token: getCsrf() })
                });
                var data = await res.json();
                if (data.success) {
                    window.location.href = afterLogin(data.redirect);
                } else if (data.code_expired) {
                    hideCodeStep();
                    errorEl.textContent = data.error || 'Saisissez de nouveau votre mot de passe.';
                    errorEl.classList.remove('d-none');
                } else if (data.locked_seconds) {
                    lockoutEl.textContent =
                        'Trop de tentatives. Réessayez dans ' + Math.ceil(data.locked_seconds / 60) + ' minute(s).';
                    lockoutEl.classList.remove('d-none');
                } else if (codeError) {
                    codeError.textContent = data.error || 'Ce code ne correspond pas.';
                    codeError.classList.remove('d-none');
                }
            } catch (err) {
                errorEl.textContent = 'Erreur réseau. Veuillez réessayer.';
                errorEl.classList.remove('d-none');
            }
        };

        passwordBtn.addEventListener('click', async function() {
            var email = /** @type {HTMLInputElement} */ (document.getElementById('password-email')).value.trim();
            var password = /** @type {HTMLInputElement} */ (document.getElementById('password-input')).value;
            var csrf = getCsrf();

            var errorEl = document.getElementById('password-error');
            var lockoutEl = document.getElementById('password-lockout');
            errorEl.classList.add('d-none');
            lockoutEl.classList.add('d-none');

            if (codeToken !== null) {
                await submitCode(errorEl, lockoutEl);
                return;
            }

            if (!hasAcknowledgedPolicy('password')) {
                return;
            }

            if (!email || !password) {
                errorEl.textContent = 'Veuillez remplir tous les champs.';
                errorEl.classList.remove('d-none');
                return;
            }

            try {
                var res = await fetch('/login/password', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        email: email,
                        password: password,
                        _csrf_token: csrf,
                        policy_acknowledged: acknowledgedPolicyVersion('password')
                    })
                });
                var data = await res.json();

                if (data.success) {
                    window.location.href = afterLogin(data.redirect);
                } else if (data.code_required && typeof data.code_token === 'string' && codeSection) {
                    showCodeStep(data.code_token);
                } else if (data.locked_seconds) {
                    lockoutEl.textContent =
                        'Trop de tentatives. Réessayez dans ' + Math.ceil(data.locked_seconds / 60) + ' minute(s).';
                    lockoutEl.classList.remove('d-none');
                } else {
                    errorEl.textContent = data.error || 'Identifiants invalides.';
                    errorEl.classList.remove('d-none');
                }
            } catch (err) {
                errorEl.textContent = 'Erreur réseau. Veuillez réessayer.';
                errorEl.classList.remove('d-none');
            }
        });

        // Enter key in password field
        document.getElementById('password-input').addEventListener('keydown', function(e) {
            if (e.key === 'Enter') { e.preventDefault(); passwordBtn.click(); }
        });
        if (codeInput) {
            codeInput.addEventListener('keydown', function(e) {
                if (e.key === 'Enter') { e.preventDefault(); passwordBtn.click(); }
            });
        }
        ['password-email', 'password-input'].forEach(function (id) {
            var field = document.getElementById(id);
            if (field) {
                field.addEventListener('input', function () {
                    if (codeToken !== null) hideCodeStep();
                });
            }
        });
    }

    // --- "Mot de passe oublié ?" (module addendum) ---
    var forgotLink = document.getElementById('forgot-password-link');
    var forgotForm = document.getElementById('forgot-password-form');
    if (forgotLink && forgotForm) {
        forgotLink.addEventListener('click', function (e) {
            e.preventDefault();
            forgotForm.classList.toggle('d-none');
            if (!forgotForm.classList.contains('d-none')) {
                var prefill = /** @type {HTMLInputElement} */ (document.getElementById('password-email')).value.trim();
                if (prefill) /** @type {HTMLInputElement} */ (document.getElementById('forgot-password-email')).value = prefill;
                document.getElementById('forgot-password-email').focus();
            }
        });

        document.getElementById('forgot-password-submit-btn').addEventListener('click', async function () {
            var email = /** @type {HTMLInputElement} */ (document.getElementById('forgot-password-email')).value.trim();
            var messageEl = document.getElementById('forgot-password-message');
            messageEl.classList.add('d-none');

            if (!email) return;

            var btn = /** @type {HTMLButtonElement} */ (this);
            btn.disabled = true;
            try {
                // Include this form's anti-bot fields (audit M3): the token and
                // the honeypot trap (empty for a human). The trap field name is
                // randomised per render, so read it from the DOM rather than
                // hard-coding it.
                var body = 'email=' + encodeURIComponent(email) + '&_csrf_token=' + encodeURIComponent(getCsrf());
                var hcToken = document.querySelector('#forgot-password-form input[name="human_check_token"]');
                if (hcToken) body += '&human_check_token=' + encodeURIComponent(/** @type {HTMLInputElement} */ (hcToken).value);
                var hcTrap = document.querySelector('#forgot-password-form .hc-trap input');
                if (hcTrap) {
                    var trap = /** @type {HTMLInputElement} */ (hcTrap);
                    body += '&' + encodeURIComponent(trap.name) + '=' + encodeURIComponent(trap.value);
                }
                var res = await fetch('/password-reset/request', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: body
                });
                var data = await res.json();
                messageEl.textContent = data.success
                    ? 'Si cette adresse correspond à un compte, un email de réinitialisation vient d\'être envoyé.'
                    : (data.error || 'Une erreur est survenue.');
                messageEl.classList.remove('text-danger', 'text-success');
                messageEl.classList.add(data.success ? 'text-success' : 'text-danger');
                messageEl.classList.remove('d-none');
            } catch (err) {
                messageEl.textContent = 'Erreur réseau. Veuillez réessayer.';
                messageEl.classList.remove('text-success');
                messageEl.classList.add('text-danger');
                messageEl.classList.remove('d-none');
            } finally {
                btn.disabled = false;
            }
        });
    }

    // --- Passkey login ---
    var passkeyBtn = /** @type {HTMLButtonElement} */ (document.getElementById('passkey-login-btn'));
    if (passkeyBtn) {
        if (!window.PublicKeyCredential) {
            passkeyBtn.disabled = true;
            document.getElementById('passkey-unsupported').classList.remove('d-none');
        }

        passkeyBtn.addEventListener('click', async function() {
            var errorEl = document.getElementById('passkey-error');
            errorEl.classList.add('d-none');

            if (!hasAcknowledgedPolicy('passkey')) {
                return;
            }

            try {
                var optRes = await fetch('/login/passkey/options');
                var options = await optRes.json();
                if (!options.challenge) {
                    errorEl.textContent = options.error || 'L\'authentification a échoué.';
                    errorEl.classList.remove('d-none');
                    return;
                }

                options.challenge = base64ToBuffer(options.challenge);
                if (options.allowCredentials) {
                    options.allowCredentials = options.allowCredentials.map(function(c) {
                        return Object.assign({}, c, { id: base64ToBuffer(c.id) });
                    });
                }

                var credential = /** @type {PublicKeyCredential} */ (await navigator.credentials.get({ publicKey: options }));
                var assertionResponse = /** @type {AuthenticatorAssertionResponse} */ (credential.response);

                var verifyRes = await fetch('/login/passkey/verify', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrf() },
                    body: JSON.stringify({
                        id: credential.id,
                        rawId: bufferToBase64(credential.rawId),
                        response: {
                            authenticatorData: bufferToBase64(assertionResponse.authenticatorData),
                            clientDataJSON: bufferToBase64(assertionResponse.clientDataJSON),
                            signature: bufferToBase64(assertionResponse.signature),
                            userHandle: assertionResponse.userHandle
                                ? bufferToBase64(assertionResponse.userHandle) : null
                        },
                        type: credential.type,
                        policy_acknowledged: acknowledgedPolicyVersion('passkey')
                    })
                });
                var result = await verifyRes.json();

                if (result.success) {
                    window.location.href = afterLogin(result.redirect);
                } else {
                    errorEl.textContent = result.error || 'L\'authentification a échoué.';
                    errorEl.classList.remove('d-none');
                }
            } catch (err) {
                errorEl.textContent = 'L\'authentification a été annulée ou a échoué.';
                errorEl.classList.remove('d-none');
            }
        });
    }

    // --- Utilities ---
    function base64ToBuffer(b64) {
        var bin = atob(b64.replace(/-/g, '+').replace(/_/g, '/'));
        return Uint8Array.from(bin, function(c) { return c.charCodeAt(0); }).buffer;
    }
    function bufferToBase64(buf) {
        return btoa(String.fromCharCode.apply(null, new Uint8Array(buf)))
            .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    // --- Test seam (no behavioural effect) ---------------------------------
    // Everything above lives inside this IIFE and is therefore module-private.
    // This adds ONE namespaced global so tests/js/auth.test.js can reach the
    // base64url encode/decode helpers directly and exercise their edge cases
    // (padding, empty buffers, URL-safe characters) exhaustively, rather than
    // only through a fully mocked WebAuthn round-trip — same precedent as
    // window.SelectBar, window.ScoutMagicNav and
    // news-form-builder.js's own ScoutMagicNewsFormBuilderInternals.
    //
    // Test-only: nothing in production reads this.
    globalThis.ScoutMagicAuthInternals = {
        base64ToBuffer: base64ToBuffer,
        bufferToBase64: bufferToBase64,
        afterLogin: afterLogin,
    };
})();
