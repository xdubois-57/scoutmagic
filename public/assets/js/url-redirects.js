/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Configuration > Redirections d'URL (core/View/templates/config/
// redirections.html.twig): the dialog that writes a rule, and the icons of
// each row.
//
// Nothing is decided here. The server reads the pasted link, says which
// field is refused and why, and checks everything again on saving; this file
// carries the fields there and puts the sentence where it belongs.
(function () {
    var FIELDS = ['link', 'source', 'params', 'destination'];

    var form = /** @type {HTMLFormElement|null} */ (document.getElementById('redirect-form'));
    var modal = document.getElementById('redirect-modal');
    if (!form || !modal) {
        return;
    }

    var api = window.ScoutMagicApi;
    var rows = /** @type {HTMLElement} */ (document.getElementById('redirect-params'));
    var template = /** @type {HTMLTemplateElement} */ (document.getElementById('redirect-param-template'));
    var saveButton = /** @type {HTMLButtonElement} */ (document.getElementById('redirect-save'));
    var found = /** @type {HTMLElement} */ (document.getElementById('redirect-destination-found'));
    var active = /** @type {HTMLInputElement} */ (document.getElementById('redirect-active'));
    var link = input('link');
    var ruleId = 0;
    // Only an answer about what the form still says may write on it: two
    // can come back in the other order, or after the person typed again.
    // The pasted link is counted apart, because typing a destination while
    // it is being read does not make its answer wrong.
    var round = 0;
    var linkRound = 0;
    // Two reasons to hold « Enregistrer », and lifting one keeps the other.
    var saving = false;
    var refused = false;

    /**
     * @param {string} field
     * @returns {HTMLInputElement}
     */
    function input(field) {
        return /** @type {HTMLInputElement} */ (document.getElementById('redirect-' + field));
    }

    /**
     * @param {string} name
     * @param {string} value
     * @returns {HTMLInputElement} the name's field
     */
    function addParam(name, value) {
        var row = /** @type {HTMLElement} */ (
            /** @type {Element} */ (template.content.firstElementChild).cloneNode(true)
        );
        var nameField = /** @type {HTMLInputElement} */ (row.querySelector('[data-param-name]'));
        nameField.value = name;
        /** @type {HTMLInputElement} */ (row.querySelector('[data-param-value]')).value = value;
        rows.appendChild(row);

        return nameField;
    }

    /** @param {Array<{name: string, value: string}>} params */
    function setParams(params) {
        rows.replaceChildren();
        params.forEach(function (param) { addParam(param.name, param.value); });
    }

    function readParams() {
        return Array.from(rows.querySelectorAll('[data-redirect-param]'), function (row) {
            return {
                name: /** @type {HTMLInputElement} */ (row.querySelector('[data-param-name]')).value,
                value: /** @type {HTMLInputElement} */ (row.querySelector('[data-param-value]')).value
            };
        });
    }

    function readForm() {
        return {
            id: ruleId,
            source: input('source').value,
            params: readParams(),
            destination: input('destination').value,
            active: active.checked
        };
    }

    function updateSaveButton() {
        saveButton.disabled = saving || refused;
    }

    function clearErrors() {
        FIELDS.forEach(function (field) {
            var error = /** @type {HTMLElement} */ (document.getElementById('redirect-' + field + '-error'));
            error.hidden = true;
            error.textContent = '';
            document.getElementById('redirect-' + field)?.classList.remove('is-invalid');
        });
        found.hidden = true;
        refused = false;
        updateSaveButton();
    }

    /**
     * @param {{status: number, data: any}} res
     * @param {boolean} blocking whether « Enregistrer » waits for a correction
     */
    function showRefusal(res, blocking) {
        var field = res.data?.field;
        if (!FIELDS.includes(field)) {
            window.ScoutMagicToast.show(
                res.status === 0 ? 'Erreur réseau.' : res.data?.error || 'La redirection n\'a pas pu être enregistrée.',
                { variant: 'error' }
            );
            return;
        }
        var error = /** @type {HTMLElement} */ (document.getElementById('redirect-' + field + '-error'));
        error.textContent = res.data.error;
        error.hidden = false;
        // The parameters are a list, not a field: nothing there to outline.
        if (field !== 'params') {
            input(field).classList.add('is-invalid');
        }
        refused = blocking;
        updateSaveButton();
    }

    /**
     * The page's own title says more than its kind (« Actualité »), and only
     * the page knows it. Read as this superadmin, parsed without running
     * anything; the header keeps this look out of the visit counts.
     *
     * @param {string} destination a path the server has just accepted
     * @param {string} label what the server calls that kind of page
     * @returns {Promise<string>}
     */
    function pageTitle(destination, label) {
        var url = new URL(destination, window.location.origin);
        if (url.origin !== window.location.origin) {
            return Promise.resolve(label);
        }

        return fetch(url.href, { headers: { Accept: 'text/html', 'X-Offline-Precache': '1' } }).then(function (res) {
            if (!res.ok || !(res.headers.get('Content-Type') || '').includes('text/html')) {
                return res.status === 404 ? '' : label;
            }
            return res.text().then(function (html) {
                var title = new DOMParser().parseFromString(html, 'text/html').title;
                return title.split(' — ')[0].trim() || label;
            });
        }).catch(function () { return label; });
    }

    /** @returns {Promise<void>} */
    function check() {
        clearErrors();
        var current = ++round;
        var fields = readForm();
        // Nothing to say about a form still being filled in.
        if (fields.source.trim() === '') {
            return Promise.resolve();
        }

        return api.postJson('/config/redirections/verification', fields).then(function (res) {
            if (current !== round) {
                return undefined;
            }
            if (!res.data?.success) {
                if (res.data?.field === 'destination' && fields.destination.trim() === '') {
                    return undefined;
                }
                showRefusal(res, true);
                return undefined;
            }

            return pageTitle(res.data.destination, res.data.destination_label).then(function (title) {
                if (current !== round) {
                    return;
                }
                if (title === '') {
                    showRefusal({ status: 404, data: {
                        field: 'destination',
                        error: 'Cette page n\'existe pas : vérifiez son adresse.'
                    } }, true);
                    return;
                }
                /** @type {HTMLElement} */ (found.querySelector('span')).textContent = 'Page du site : « ' + title
                    + ' ». Les règles d\'accès de cette page s\'appliquent au visiteur.';
                found.hidden = false;
            });
        });
    }

    /** @returns {Promise<void>} */
    function readLink() {
        clearErrors();
        round++;
        var current = ++linkRound;
        if (link.value.trim() === '') {
            return Promise.resolve();
        }

        return api.postJson('/config/redirections/lien', { link: link.value }).then(function (res) {
            if (current !== linkRound) {
                return undefined;
            }
            if (!res.data?.success) {
                showRefusal(res, true);
                return undefined;
            }
            input('source').value = res.data.source;
            setParams(res.data.params);
            return check();
        });
    }

    /** @param {{id: number, source: string, params: Array<{name: string, value: string}>, destination: string, active: boolean}} rule */
    function open(rule) {
        round++;
        linkRound++;
        clearErrors();
        ruleId = rule.id;
        link.value = '';
        input('source').value = rule.source;
        setParams(rule.params);
        input('destination').value = rule.destination;
        active.checked = rule.active;
        bootstrap.Modal.getOrCreateInstance(/** @type {HTMLElement} */ (modal)).show();
        if (rule.id !== 0) {
            void check();
        }
    }

    link.addEventListener('change', function () { void readLink(); });
    // A field emptied of its mistake frees the button before the next check,
    // and what was asked about its former content no longer matters.
    form.addEventListener('input', function (event) {
        if (event.target === active) {
            return;
        }
        round++;
        if (event.target !== input('destination')) {
            linkRound++;
        }
        clearErrors();
    });
    form.addEventListener('change', function (event) {
        if (event.target !== link && event.target !== active) {
            void check();
        }
    });
    form.addEventListener('keydown', function (event) {
        // Enter in the pasted link reads it, rather than saving half a form.
        if (event.key === 'Enter' && event.target === link) {
            event.preventDefault();
            void readLink();
        }
    });

    /** @type {HTMLElement} */ (document.getElementById('redirect-param-add')).addEventListener('click', function () {
        linkRound++;
        addParam('', '').focus();
    });
    rows.addEventListener('click', function (event) {
        var remove = /** @type {HTMLElement} */ (event.target).closest('[data-param-remove]');
        if (remove) {
            linkRound++;
            remove.closest('[data-redirect-param]')?.remove();
            void check();
        }
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (saveButton.disabled) {
            return;
        }
        round++;
        linkRound++;
        saving = true;
        updateSaveButton();
        void api.postJson('/config/redirections/enregistrement', readForm()).then(function (res) {
            if (res.data?.success) {
                // Held until the page is replaced.
                window.location.reload();
                return;
            }
            saving = false;
            clearErrors();
            showRefusal(res, false);
        });
    });

    document.querySelector('[data-redirect-new]')?.addEventListener('click', function () {
        open({ id: 0, source: '', params: [], destination: '', active: true });
    });

    /**
     * @param {HTMLButtonElement} button
     * @param {string} url
     * @param {object} body
     */
    function act(button, url, body) {
        void api.withDisabled(button, function () { return api.postJson(url, body); }).then(function (res) {
            if (res.data?.success) {
                window.location.reload();
                return;
            }
            window.ScoutMagicToast.show(
                res.status === 0 ? 'Erreur réseau.' : res.data?.error || 'La redirection n\'a pas pu être modifiée.',
                { variant: 'error' }
            );
        });
    }

    document.getElementById('redirect-table')?.addEventListener('click', function (event) {
        var button = /** @type {HTMLButtonElement|null} */ (
            /** @type {HTMLElement} */ (event.target).closest('button')
        );
        var row = /** @type {HTMLElement|null} */ (button?.closest('[data-redirect]'));
        if (!button || !row) {
            return;
        }
        var rule = JSON.parse(row.dataset.redirect || '{}');

        if (button.matches('[data-redirect-edit]')) {
            open(rule);
        } else if (button.matches('[data-redirect-toggle]')) {
            act(button, '/config/redirections/activation', { id: rule.id, active: !rule.active });
        } else if (button.matches('[data-redirect-delete]')) {
            var pressed = button;
            void window.ScoutMagicConfirm.ask({
                message: 'Supprimer la redirection de ' + rule.source + ' ? Cet ancien lien répondra de nouveau '
                    + '« page introuvable ».',
                confirmLabel: 'Supprimer'
            }).then(function (confirmed) {
                if (confirmed) {
                    act(pressed, '/config/redirections/suppression', { id: rule.id });
                }
            });
        }
    });
})();
