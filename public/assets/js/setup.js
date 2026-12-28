/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

(function() {
    var form = /** @type {HTMLFormElement} */ (document.getElementById('setup-form'));
    /**
     * A form field's value, or '' when the field is not on this page.
     *
     * Several of this form's inputs are rendered on the first run only —
     * the mail identity moved to « Courrier sortant \u203a Authentification »
     * once the site is installed. Reading `.value` off the missing input
     * throws before anything else runs, which is how a button ends up
     * spinning for ever.
     *
     * @param {string} id
     * @returns {string}
     */
    function fieldValue(id) {
        var field = /** @type {HTMLInputElement|null} */ (document.getElementById(id));

        return field ? field.value : '';
    }

    /**
     * Append a field only when the page actually has it.
     *
     * An ABSENT field and an EMPTY one are different answers on the
     * server: SetupController::mailSecretsUnderTest() falls back to the
     * stored value for a key the request does not carry, and takes an
     * empty string at face value. Sending '' for an address the installed
     * site keeps in its settings would test the send with no From at all,
     * which PHPMailer refuses outright.
     *
     * @param {FormData} data
     * @param {string} id
     */
    function appendIfPresent(data, id) {
        var field = /** @type {HTMLInputElement|null} */ (document.getElementById(id));
        if (field) {
            data.append(id, field.value);
        }
    }

    var mailMode = /** @type {HTMLSelectElement} */ (document.getElementById('mail_mode'));
    var smtpFields = document.getElementById('smtp-fields');
    var btnTestDb = document.getElementById('btn-test-db');
    var btnSave = /** @type {HTMLButtonElement|null} */ (document.getElementById('btn-save'));
    var saveHint = document.getElementById('save-hint');
    var dbSpinner = document.getElementById('db-spinner');
    var dbResult = document.getElementById('db-test-result');
    var btnCheckDns = document.getElementById('btn-check-dns');
    var dnsSpinner = document.getElementById('dns-spinner');
    var dnsRecords = document.getElementById('dns-records');
    var dbNotEmptyWarning = document.getElementById('db-not-empty-warning');
    var dbNotEmptyCount = document.getElementById('db-not-empty-count');
    var btnBackupEmptyDb = /** @type {HTMLButtonElement} */ (document.getElementById('btn-backup-empty-db'));
    var backupEmptySpinner = document.getElementById('backup-empty-spinner');
    var backupEmptyResult = document.getElementById('backup-empty-result');

    function escapeHtml(text) {
        var div = document.createElement('div');
        div.textContent = text == null ? '' : text;
        return div.innerHTML;
    }

    // escapeHtml alone doesn't escape quotes (not required in text-node
    // context), so any value interpolated inside a double-quoted HTML
    // attribute (value="...") needs this instead.
    function escapeAttr(text) {
        return String(text == null ? '' : text)
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');
    }

    // Copy-to-clipboard for the DKIM key and DNS record values. Delegated
    // on document (not inline onclick="" attributes) because this app's
    // CSP has no 'unsafe-inline' in script-src \u2014 inline event handler
    // attributes are silently blocked by the browser, which is exactly
    // why these buttons previously did nothing. navigator.clipboard also
    // requires a secure context (HTTPS), so a first-time HTTP install
    // falls back to the older select()+execCommand('copy') approach,
    // which works everywhere the async API doesn't.
    function copyValue(button) {
        var input = button.dataset.copyTarget ? document.getElementById(button.dataset.copyTarget) : button.previousElementSibling;
        if (!input) {
            return;
        }

        var originalLabel = button.textContent;
        function showCopied() {
            button.textContent = 'Copi\u00e9 !';
            setTimeout(function() { button.textContent = originalLabel; }, 1500);
        }
        function showFailed() {
            button.textContent = '\u00c9chec';
            setTimeout(function() { button.textContent = originalLabel; }, 1500);
        }
        function fallbackCopy() {
            input.select();
            input.setSelectionRange(0, 99999);
            try {
                if (document.execCommand('copy')) {
                    showCopied();
                } else {
                    showFailed();
                }
            } catch (e) {
                showFailed();
            }
        }

        if (navigator.clipboard?.writeText && window.isSecureContext) {
            navigator.clipboard.writeText(input.value).then(showCopied).catch(fallbackCopy);
        } else {
            fallbackCopy();
        }
    }

    document.addEventListener('click', function(event) {
        var target = /** @type {HTMLElement} */ (event.target);
        if (target.classList?.contains('btn-copy-value')) {
            copyValue(target);
        }
    });

    // Toggle SMTP fields visibility.
    //
    // **Guarded, because these two only exist during first-run** (#336): the
    // mode and the SMTP block moved to « Courrier sortant › Fournisseurs »
    // once the site is installed, so `mail_mode` is null on that page. This
    // whole file is one top-level IIFE with no try/catch, so the TypeError
    // an unguarded listener throws aborts EVERY statement below it —
    // including updateSaveState(), the only thing that ever clears
    // `disabled` on #btn-save. The page was left unable to save anything at
    // all, with the database test, the cron chip and the backup handlers
    // dead beside it, from one null lookup. The same hazard is why
    // fieldValue() and appendIfPresent() above exist; these two had not been
    // converted with them.
    function toggleSmtp() {
        smtpFields.style.display = mailMode.value === 'smtp' ? 'block' : 'none';
    }
    if (mailMode && smtpFields) {
        mailMode.addEventListener('change', toggleSmtp);
        toggleSmtp();
    }

    // --- Cron status chip + save gate -------------------------------------
    //
    // A real crontab is the engine behind every background task, and a
    // first install finished without one silently does none of them. The
    // page therefore polls GET /setup/cron-status and keeps the install
    // button disabled until the answer is 'active'. On an already-
    // configured site (/setup doubles as « Installation & serveur ») the
    // chip is shown but never blocks anything — see SetupController::save(),
    // which enforces the same asymmetry server-side.
    var isFirstRun = form.dataset.initialized !== '1';
    var cronChip = document.getElementById('cron-status-chip');
    var cronSaveHint = document.getElementById('cron-save-hint');
    var cronActive = false;

    // Test DB connection
    var dbTestPassed = form.dataset.initialized === '1';

    /**
     * Refreshes the portable-restore button, when that block exists.
     *
     * A hook rather than five call sites: every path that flips
     * `dbTestPassed` already calls updateSaveState(), so hanging this off
     * it means a future branch cannot forget one. The first version did
     * forget — the button stayed disabled after a successful database
     * install whenever the operator had filled the archive and passphrase
     * first, because the only refresh was a timer fired at click time,
     * before the request had settled.
     */
    var refreshPortableState = function () {};

    function updateSaveState() {
        refreshPortableState();

        var blockedByDb = !dbTestPassed;
        var blockedByCron = isFirstRun && !cronActive;

        // Absent in the restore mode (#719): nothing is saved there, the
        // restore button has its own conditions.
        if (btnSave && saveHint) {
            btnSave.disabled = blockedByDb || blockedByCron;
            saveHint.style.display = blockedByDb ? 'block' : 'none';
        }
        if (cronSaveHint) {
            cronSaveHint.classList.toggle('d-none', !blockedByCron);
        }
    }

    /**
     * @param {string} state 'never' | 'stale' | 'active'
     * @param {number|null} secondsSince seconds since the last detected pass
     * @returns {void}
     */
    function renderCronChip(state, secondsSince) {
        cronActive = state === 'active';
        if (cronChip) {
            cronChip.className = 'badge ' + (cronActive ? 'text-bg-success' : 'text-bg-danger');
            if (cronActive) {
                cronChip.textContent = secondsSince === null
                    ? 'Actif'
                    : 'Actif — dernier passage il y a ' + secondsSince + ' s';
            } else if (state === 'stale') {
                cronChip.textContent = secondsSince === null
                    ? 'Plus vu depuis longtemps'
                    : 'Plus vu depuis ' + describeDelay(secondsSince);
            } else {
                cronChip.textContent = 'Jamais détecté';
            }
        }
        updateSaveState();
    }

    /**
     * @param {number} seconds
     * @returns {string}
     */
    function describeDelay(seconds) {
        if (seconds < 60) {
            return seconds + ' s';
        }
        if (seconds < 3600) {
            return Math.floor(seconds / 60) + ' min';
        }
        if (seconds < 86400) {
            return Math.floor(seconds / 3600) + ' h';
        }
        return Math.floor(seconds / 86400) + ' j';
    }

    function pollCronStatus() {
        fetch('/setup/cron-status')
            .then(function(r) { return r.json(); })
            .then(function(json) {
                renderCronChip(String(json.state || 'never'), typeof json.seconds_since_heartbeat === 'number' ? json.seconds_since_heartbeat : null);
            })
            .catch(function() {
                // A failed poll says nothing about the crontab — leave the
                // last known verdict in place rather than flipping the
                // chip red on a dropped request.
            });
    }

    if (cronChip) {
        // The server rendered its own verdict into the chip's dataset a
        // moment ago, so the page starts correct and there is nothing to
        // ask for yet — the poll only has to notice the crontab the
        // operator is configuring RIGHT NOW, which is what the interval is
        // for. Polling immediately on load would just repeat the answer
        // the page was built with.
        renderCronChip(cronChip.dataset.initialState || 'never', null);
        setInterval(pollCronStatus, 5000);
    }

    updateSaveState();

    // For first-time setup, btn-test-db's data-action points at
    // /setup/install-database instead of /setup/test-db \u2014 same button,
    // same spinner/result elements, but the server-side action now also
    // runs the actual schema migration once the connection/emptiness
    // checks pass, rather than deferring that to the big final form
    // submission. The already-initialized "update settings" flow keeps
    // pointing at the lightweight test-only endpoint (see the Twig
    // conditional on the button itself).
    function runDbTestOrInstall() {
        dbSpinner.classList.remove('d-none');
        dbResult.textContent = '';

        var data = new FormData();
        data.append('_csrf_token', form.elements['_csrf_token'].value);
        data.append('db_host', /** @type {HTMLInputElement} */ (document.getElementById('db_host')).value);
        data.append('db_port', /** @type {HTMLInputElement} */ (document.getElementById('db_port')).value);
        data.append('db_name', /** @type {HTMLInputElement} */ (document.getElementById('db_name')).value);
        data.append('db_user', /** @type {HTMLInputElement} */ (document.getElementById('db_user')).value);
        data.append('db_password', /** @type {HTMLInputElement} */ (document.getElementById('db_password')).value);

        fetch(btnTestDb.dataset.action || '/setup/test-db', { method: 'POST', body: data })
            .then(function(r) { return r.json(); })
            .then(function(json) {
                dbSpinner.classList.add('d-none');
                if (json.success) {
                    if (json.has_existing_tables) {
                        // Proceeding straight to install here would generate
                        // a fresh encryption key against these old rows \u2014
                        // guaranteed DecryptionException down the line.
                        // Block Save until the operator explicitly backs up
                        // and empties this database (or picks another one).
                        dbResult.innerHTML = '<span class="text-success">\u2713 Connexion r\u00e9ussie</span>';
                        dbTestPassed = false;
                        updateSaveState();
                        if (dbNotEmptyWarning) {
                            dbNotEmptyCount.textContent = json.table_count + (json.table_count > 1 ? ' tables' : ' table');
                            dbNotEmptyWarning.classList.remove('d-none');
                            backupEmptyResult.textContent = '';
                            // Reachable more than once (e.g. a retry after a
                            // transient failure on the previous attempt) —
                            // without resetting these, a button left
                            // disabled by an earlier runBackupAndEmpty() call
                            // would stay disabled forever with no way for
                            // the operator to retry.
                            btnBackupEmptyDb.disabled = false;
                            if (btnEmptyWithoutBackup) {
                                btnEmptyWithoutBackup.classList.add('d-none');
                                btnEmptyWithoutBackup.disabled = false;
                            }
                        }
                    } else if (json.migrated) {
                        if (json.statements_executed === 0) {
                            // Already there: this same step before the page was
                            // reloaded, or a full reset (issue #2138).
                            dbResult.innerHTML = '<span class="text-success">\u2713 Base de donn\u00e9es d\u00e9j\u00e0 install\u00e9e et vide : reprise telle quelle (' + Number(json.table_count) + ' tables).</span>';
                        } else {
                            dbResult.innerHTML = '<span class="text-success">\u2713 Base de donn\u00e9es install\u00e9e (' + json.statements_executed + ' instruction' + (json.statements_executed > 1 ? 's' : '') + ', ' + json.table_count + ' table' + (json.table_count > 1 ? 's' : '') + ').</span>';
                        }
                        dbTestPassed = true;
                        updateSaveState();
                        if (dbNotEmptyWarning) { dbNotEmptyWarning.classList.add('d-none'); }
                    } else {
                        dbResult.innerHTML = '<span class="text-success">\u2713 Connexion r\u00e9ussie</span>';
                        dbTestPassed = true;
                        updateSaveState();
                        if (dbNotEmptyWarning) { dbNotEmptyWarning.classList.add('d-none'); }
                    }
                } else {
                    dbResult.innerHTML = '<span class="text-danger">\u2717 ' + escapeHtml(json.message) + '</span>';
                    dbTestPassed = false;
                    updateSaveState();
                    if (dbNotEmptyWarning) { dbNotEmptyWarning.classList.add('d-none'); }
                }
            })
            .catch(function() {
                dbSpinner.classList.add('d-none');
                dbResult.innerHTML = '<span class="text-danger">\u2717 Erreur r\u00e9seau</span>';
            });
    }

    btnTestDb.addEventListener('click', runDbTestOrInstall);

    var btnEmptyWithoutBackup = /** @type {HTMLButtonElement} */ (document.getElementById('btn-empty-without-backup'));

    function runBackupAndEmpty(forceWithoutBackup) {
        btnBackupEmptyDb.disabled = true;
        if (btnEmptyWithoutBackup) { btnEmptyWithoutBackup.disabled = true; }
        backupEmptySpinner.classList.remove('d-none');
        backupEmptyResult.textContent = '';

        var data = new FormData();
        data.append('_csrf_token', form.elements['_csrf_token'].value);
        data.append('db_host', /** @type {HTMLInputElement} */ (document.getElementById('db_host')).value);
        data.append('db_port', /** @type {HTMLInputElement} */ (document.getElementById('db_port')).value);
        data.append('db_name', /** @type {HTMLInputElement} */ (document.getElementById('db_name')).value);
        data.append('db_user', /** @type {HTMLInputElement} */ (document.getElementById('db_user')).value);
        data.append('db_password', /** @type {HTMLInputElement} */ (document.getElementById('db_password')).value);
        if (forceWithoutBackup) { data.append('force_without_backup', '1'); }

        fetch('/setup/backup-and-empty-db', { method: 'POST', body: data })
            .then(function(r) { return r.json(); })
            .then(function(json) {
                backupEmptySpinner.classList.add('d-none');
                if (!json.success) {
                    backupEmptyResult.innerHTML = '<span class="text-danger">\u2717 ' + escapeHtml(json.message) + '</span>';
                    btnBackupEmptyDb.disabled = false;
                    // Only offer "empty anyway" once the backup step itself
                    // is confirmed to be what failed (not e.g. a wrong
                    // password) \u2014 otherwise this button would appear for
                    // errors it can't actually fix.
                    if (json.backup_failed && btnEmptyWithoutBackup) {
                        btnEmptyWithoutBackup.classList.remove('d-none');
                        btnEmptyWithoutBackup.disabled = false;
                    }
                    return;
                }
                if (json.backup_skipped) {
                    backupEmptyResult.innerHTML = '<span class="text-warning">\u26a0 Base vid\u00e9e SANS sauvegarde (' + json.table_count + ' table' + (json.table_count > 1 ? 's' : '') + ') \u2014 les donn\u00e9es existantes sont d\u00e9finitivement perdues. Vous pouvez poursuivre l\u2019installation.</span>';
                } else {
                    // Trigger the actual file download in a way that can
                    // never race the chained runDbTestOrInstall() fetch()
                    // just below, and without needing to load the response
                    // into any browsing context. window.location.href and a
                    // plain <a>.click() both go through the browser's
                    // normal top-level-navigation machinery \u2014 a click is
                    // only reclassified as "just a download, don't
                    // navigate" once the response's Content-Disposition:
                    // attachment header actually arrives, and until then it
                    // can interfere with the chained fetch() (abort it, or
                    // stall it behind a connection-limit queue with no
                    // response at all). A hidden <iframe> avoids that race
                    // but hits a different wall: every response here
                    // carries X-Frame-Options: DENY / frame-ancestors
                    // 'none' (Core\Http\Response::getSecurityHeaders(),
                    // deliberately unconditional clickjacking protection \u2014
                    // not something to weaken just for this), so the
                    // browser correctly refuses to load the download
                    // response into any frame, same-origin or not. The
                    // `download` attribute sidesteps both problems: it
                    // tells the browser before the request is even made
                    // that this is a forced save, so it never enters
                    // navigation/rendering semantics at all \u2014 no race with
                    // the fetch, and no browsing context for the
                    // frame-related headers to apply to.
                    var downloadLink = document.createElement('a');
                    downloadLink.href = json.download_url;
                    downloadLink.setAttribute('download', '');
                    downloadLink.style.display = 'none';
                    document.body.appendChild(downloadLink);
                    downloadLink.click();
                    document.body.removeChild(downloadLink);
                    backupEmptyResult.innerHTML = '<span class="text-success">\u2713 Sauvegarde t\u00e9l\u00e9charg\u00e9e, base vid\u00e9e (' + json.table_count + ' table' + (json.table_count > 1 ? 's' : '') + '). Vous pouvez poursuivre l\u2019installation.</span>';
                }
                if (btnEmptyWithoutBackup) { btnEmptyWithoutBackup.classList.add('d-none'); }
                dbNotEmptyWarning.classList.add('d-none');
                // The database is now confirmed empty — chain straight into
                // the actual install rather than leaving that as a separate
                // required click, since it's now guaranteed to succeed.
                runDbTestOrInstall();
            })
            .catch(function() {
                backupEmptySpinner.classList.add('d-none');
                backupEmptyResult.innerHTML = '<span class="text-danger">\u2717 Erreur r\u00e9seau</span>';
                btnBackupEmptyDb.disabled = false;
                if (btnEmptyWithoutBackup) { btnEmptyWithoutBackup.disabled = false; }
            });
    }

    if (btnBackupEmptyDb) {
        btnBackupEmptyDb.addEventListener('click', function() {
            if (btnEmptyWithoutBackup) { btnEmptyWithoutBackup.classList.add('d-none'); }
            runBackupAndEmpty(false);
        });
    }

    if (btnEmptyWithoutBackup) {
        btnEmptyWithoutBackup.addEventListener('click', async function() {
            var confirmed = await window.ScoutMagicConfirm.ask({
                message: 'Vider la base de données SANS sauvegarde ? Les données actuellement en base seront définitivement perdues.',
                confirmLabel: 'Vider sans sauvegarde'
            });
            if (!confirmed) {
                return;
            }
            runBackupAndEmpty(true);
        });
    }

    // Test email
    var btnTestEmail = document.getElementById('btn-test-email');
    var emailSpinner = document.getElementById('email-spinner');
    var emailResult = document.getElementById('email-test-result');

    if (btnTestEmail) {
        btnTestEmail.addEventListener('click', function() {
            var recipient = /** @type {HTMLInputElement} */ (document.getElementById('test_email_recipient')).value.trim();
            if (!recipient) {
                emailResult.innerHTML = '<span class="text-danger">\u2717 Veuillez entrer une adresse email.</span>';
                return;
            }
            emailSpinner.classList.remove('d-none');
            emailResult.textContent = '';

            var data = new FormData();
            data.append('_csrf_token', form.elements['_csrf_token'].value);
            data.append('recipient', recipient);
            // Needed for the not-yet-initialized case, where testEmail()
            // reads mail settings straight from the request body instead
            // of persisted secrets (harmless extra fields once
            // initialized \u2014 that path reads from secrets.enc instead).
            data.append('mail_mode', mailMode.value);
            appendIfPresent(data, 'smtp_host');
            appendIfPresent(data, 'smtp_port');
            appendIfPresent(data, 'smtp_user');
            appendIfPresent(data, 'smtp_password');
            // Absent once the site is installed: the mail identity moved
            // to « Courrier sortant \u203a Authentification ». Reading `.value`
            // off the missing input threw a TypeError before fetch() ran,
            // so the spinner started and the button hung for ever.
            appendIfPresent(data, 'mail_from_address');
            appendIfPresent(data, 'mail_from_name');
            appendIfPresent(data, 'short_name');
            appendIfPresent(data, 'dkim_selector');

            fetch('/setup/test-email', { method: 'POST', body: data })
                .then(function(r) { return r.json(); })
                .then(function(json) {
                    emailSpinner.classList.add('d-none');
                    if (json.success) {
                        emailResult.innerHTML = '<span class="text-success">\u2713 ' + escapeHtml(json.message) + '</span>';
                    } else {
                        emailResult.innerHTML = '<span class="text-danger">\u2717 ' + escapeHtml(json.message) + '</span>';
                    }
                })
                .catch(function() {
                    emailSpinner.classList.add('d-none');
                    emailResult.innerHTML = '<span class="text-danger">\u2717 Erreur r\u00e9seau</span>';
                });
        });
    }

    // Generate DKIM key on demand (before the rest of setup is finished)
    var btnGenerateDkim = document.getElementById('btn-generate-dkim');
    if (btnGenerateDkim) {
        var dkimGenSpinner = document.getElementById('dkim-gen-spinner');
        var dkimGenResult = document.getElementById('dkim-gen-result');

        btnGenerateDkim.addEventListener('click', function() {
            dkimGenSpinner.classList.remove('d-none');
            dkimGenResult.textContent = '';

            var data = new FormData();
            data.append('_csrf_token', form.elements['_csrf_token'].value);

            fetch('/setup/generate-dkim-key', { method: 'POST', body: data })
                .then(function(r) { return r.json(); })
                .then(function(json) {
                    dkimGenSpinner.classList.add('d-none');
                    if (!json.success) {
                        dkimGenResult.innerHTML = '<span class="text-danger">\u2717 ' + escapeHtml(json.message) + '</span>';
                        return;
                    }
                    // Rebuilt in place (no location.reload()) so the rest
                    // of the \u2014 possibly already partly filled \u2014 form isn't
                    // lost just because the DKIM key got generated early.
                    // Same absence as above, on an installed site with no
                    // key yet: the null dereference was swallowed by the
                    // .catch() below and surfaced as a misleading
                    // « Erreur r\u00e9seau » over a request that had succeeded.
                    var selector = fieldValue('dkim_selector')
                        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                    var html = '<p class="mb-2 small">Cl\u00e9 DKIM g\u00e9n\u00e9r\u00e9e. S\u00e9lecteur : <strong>' + selector + '</strong>.</p>';
                    html += '<div class="mb-2">';
                    html += '<small class="text-body-secondary">Cl\u00e9 publique (pour l\'enregistrement DNS) :</small>';
                    html += '<div class="input-group input-group-sm mt-1">';
                    html += '<input type="text" class="form-control font-monospace" value="' + escapeAttr(json.public_key) + '" readonly id="dkim-pubkey-display">';
                    html += '<button type="button" class="btn btn-outline-secondary btn-copy-value" data-copy-target="dkim-pubkey-display">Copier</button>';
                    html += '</div>';
                    html += '</div>';
                    document.getElementById('dkim-key-section').innerHTML = html;
                })
                .catch(function() {
                    dkimGenSpinner.classList.add('d-none');
                    dkimGenResult.innerHTML = '<span class="text-danger">\u2717 Erreur r\u00e9seau</span>';
                });
        });
    }

    // Check DNS — first run only. Once the site is installed the panel is
    // not rendered at all: the live check moved to « Courrier sortant ›
    // Authentification » (roadmap IT-03), so there is no button to bind.
    //
    // An `if` and not an early `return`: everything below — the portable
    // restore — has to keep running on an installed site, which is
    // exactly where this button is absent.
    if (btnCheckDns && dnsSpinner && dnsRecords) {
        btnCheckDns.addEventListener('click', function() {
            dnsSpinner.classList.remove('d-none');

            var fromAddress = /** @type {HTMLInputElement} */ (document.getElementById('mail_from_address')).value;
            var domain = fromAddress.indexOf('@') !== -1 ? fromAddress.split('@')[1] : '';
            var selector = /** @type {HTMLInputElement} */ (document.getElementById('dkim_selector')).value;
            var mode = mailMode.value;
            var smtpHost = /** @type {HTMLInputElement} */ (document.getElementById('smtp_host')).value;
            var dmarcFieldValue = /** @type {HTMLInputElement} */ (document.getElementById('dmarc_report_email')).value.trim();
            var dmarcEmail = dmarcFieldValue || fromAddress;

            if (!domain || !selector) {
                dnsSpinner.classList.add('d-none');
                dnsRecords.innerHTML = '<p class="text-warning small">Veuillez remplir l\'adresse d\'exp\u00e9dition et le s\u00e9lecteur DKIM.</p>';
                return;
            }

            var params = new URLSearchParams({ domain: domain, selector: selector, mode: mode, smtp_host: smtpHost, dmarc_email: dmarcEmail });
            fetch('/setup/dns?' + params.toString())
                .then(function(r) { return r.json(); })
                .then(function(json) {
                    dnsSpinner.classList.add('d-none');
                    // "name" is the record name relative to the zone root, as
                    // most DNS provider UIs expect it (they already scope
                    // everything to the domain you're editing) \u2014 "host" is
                    // the full name, kept as a fallback for providers that want
                    // it spelled out completely instead.
                    var records = [
                        { key: 'spf', label: 'SPF', name: '@', host: domain, type: 'TXT' },
                        { key: 'dkim', label: 'DKIM', name: selector + '._domainkey', host: selector + '._domainkey.' + domain, type: 'TXT' },
                        { key: 'dmarc', label: 'DMARC', name: '_dmarc', host: '_dmarc.' + domain, type: 'TXT' }
                    ];
                    var html = '<p class="text-body-secondary small mb-2">Chez la plupart des h\u00e9bergeurs, la zone DNS demande un <strong>Type</strong>, un <strong>Nom</strong> (parfois appel\u00e9 \u00ab\u00a0Enregistrement\u00a0\u00bb ou \u00ab\u00a0H\u00f4te\u00a0\u00bb) et une <strong>Valeur</strong>. Utilisez le nom court ci-dessous (\u00ab\u00a0@\u00a0\u00bb d\u00e9signe la racine du domaine)\u00a0; si l\'interface de votre h\u00e9bergeur demande le nom complet plut\u00f4t que le nom court, utilisez celui indiqu\u00e9 en bas de chaque bloc.</p>';
                    records.forEach(function(rec) {
                        var data = json[rec.key];
                        html += '<div class="mb-3 small border-bottom pb-2">';

                        if (data.key_missing) {
                            html += '<strong>' + rec.label + '</strong> <span class="badge text-bg-warning">Cl\u00e9 DKIM requise</span><br>';
                            html += '<span class="text-warning">G\u00e9n\u00e9rez d\'abord la cl\u00e9 DKIM (section \u00ab\u00a0Cl\u00e9 DKIM\u00a0\u00bb ci-dessus), puis relancez cette v\u00e9rification.</span>';
                            html += '</div>';
                            return;
                        }

                        if (rec.key === 'dmarc' && !dmarcFieldValue) {
                            // No report address was provided: this app doesn't
                            // require an rua= tag for anything to work, so
                            // there's nothing to suggest changing \u2014 don't push
                            // an edit the operator didn't ask for.
                            html += '<strong>' + rec.label + '</strong> <span class="badge bg-secondary">Optionnel</span><br>';
                            html += '<span class="text-body-secondary">Aucune adresse de rapport DMARC renseign\u00e9e \u2014 aucune modification de votre DNS n\'est n\u00e9cessaire pour cela. Renseignez une adresse dans le champ \u00ab\u00a0Email rapports DMARC\u00a0\u00bb ci-dessus si vous souhaitez recevoir des rapports.</span>';
                            if (data.actual) {
                                html += '<br><span class="text-body-secondary">Enregistrement DMARC actuel :</span> <code class="text-break">' + escapeHtml(data.actual) + '</code>';
                            }
                            html += '</div>';
                            return;
                        }

                        var badge = data.exists
                            ? '<span class="badge bg-success">OK</span>'
                            : '<span class="badge text-bg-warning">Manquant</span>';
                        var expectedLabel = data.actual ? 'Valeur sugg\u00e9r\u00e9e (remplace l\'actuelle)' : 'Valeur attendue';
                        html += '<strong>' + rec.label + '</strong> ' + badge + '<br>';
                        html += '<span class="text-body-secondary">Type :</span> <code>' + rec.type + '</code><br>';
                        html += '<span class="text-body-secondary">Nom :</span> ';
                        html += '<div class="input-group input-group-sm mt-1 mb-1">';
                        html += '<input type="text" class="form-control form-control-sm font-monospace" value="' + escapeAttr(rec.name) + '" readonly>';
                        html += '<button type="button" class="btn btn-outline-secondary btn-sm btn-copy-value">Copier</button>';
                        html += '</div>';
                        html += '<span class="text-body-secondary">' + expectedLabel + ' :</span> ';
                        html += '<div class="input-group input-group-sm mt-1 mb-1">';
                        html += '<input type="text" class="form-control form-control-sm font-monospace" value="' + escapeAttr(data.expected) + '" readonly>';
                        html += '<button type="button" class="btn btn-outline-secondary btn-sm btn-copy-value">Copier</button>';
                        html += '</div>';
                        if (data.actual) {
                            html += '<span class="text-body-secondary">Valeur actuelle :</span> <code class="text-break">' + escapeHtml(data.actual) + '</code><br>';
                        }
                        html += '<span class="text-body-secondary">Nom complet (si votre h\u00e9bergeur le demande \u00e0 la place du nom court) :</span> <code class="text-break">' + escapeHtml(rec.host) + '</code>';
                        html += '</div>';
                    });
                    dnsRecords.innerHTML = html;
                })
                .catch(function() {
                    dnsSpinner.classList.add('d-none');
                    dnsRecords.innerHTML = '<p class="text-danger small">Erreur lors de la v\u00e9rification DNS.</p>';
                });
        });
    }

    // ------------------------------------------------------------------
    // Restoring from a portable backup.
    //
    // The day a portable backup is needed is the day there is no site left:
    // no database, no Maintenance page, no login. So this branch lives
    // here, immediately after the database step — the only thing it needs.
    // ------------------------------------------------------------------
    var portableFile = /** @type {HTMLInputElement} */ (document.getElementById('portable-file'));
    var portablePassphrase = /** @type {HTMLInputElement} */ (document.getElementById('portable-passphrase'));
    var btnPortable = /** @type {HTMLButtonElement} */ (document.getElementById('btn-portable-restore'));
    var portableSpinner = document.getElementById('portable-spinner');
    var portableResult = document.getElementById('portable-restore-result');
    var portableProgress = document.getElementById('portable-progress');

    /**
     * The database fields a restore writes into — the one thing the archive
     * must not bring with it.
     *
     * @returns {Object<string, string>}
     */
    function databaseCredentials() {
        return {
            db_host: fieldValue('db_host'),
            db_port: fieldValue('db_port'),
            db_name: fieldValue('db_name'),
            db_user: fieldValue('db_user'),
            db_password: fieldValue('db_password')
        };
    }

    /**
     * What a restore answered, said on the page — the same words for an
     * uploaded and a deposited archive.
     *
     * @param {{success?: boolean, migrated?: boolean, message?: string, token_deleted?: boolean}|null} json
     * @param {HTMLElement} result
     * @param {HTMLElement} progress
     * @returns {boolean} whether the site was restored
     */
    function showRestoreOutcome(json, result, progress) {
        if (json && json.success) {
            // Nothing left to fill in: the restored site already has its
            // unit, its accounts and its settings. All that remains is to
            // log into it. `migrated` says whether the schema finished
            // being brought forward inside this request; when it did not,
            // the first pages show the update screen while it finishes.
            result.innerHTML = '<span class="text-success">✓ Site restauré.</span>';
            progress.textContent = json.migrated === false
                ? 'La restauration est faite, la mise à jour du schéma se termine en arrière-plan : les premières pages peuvent afficher un écran de mise à jour. Vous pourrez ensuite vous connecter avec vos identifiants habituels.'
                : 'Vous pouvez maintenant vous connecter avec vos identifiants habituels.';
            // The wizard's token could not be deleted (#1582): the session
            // generation was rotated by the restore, so a flash message
            // would never be seen — say it here, where the operator is.
            if (json.token_deleted === false) {
                progress.textContent += ' Attention : token.php n’a pas pu être supprimé automatiquement — '
                    + 'retirez-le du serveur via FTP pour des raisons de sécurité.';
            }
            progress.classList.remove('d-none');
            return true;
        }
        result.innerHTML = '<span class="text-danger">✗ '
            + escapeHtml((json && json.message) || 'La restauration a échoué.') + '</span>';
        return false;
    }

    // ------------------------------------------------------------------
    // The restore mode (#719): an archive already waits on the server,
    // deposited by the bootstrap, uploaded here earlier, or copied by FTP.
    // The passphrase first, checked at once; then the database; then the
    // restore. A wrong passphrase keeps the archive — it is only retyped.
    // ------------------------------------------------------------------
    var depositedPassphrase = /** @type {HTMLInputElement|null} */ (document.getElementById('deposited-passphrase'));
    var btnDepositedCheck = /** @type {HTMLButtonElement|null} */ (document.getElementById('btn-deposited-check'));
    var btnDepositedRestore = /** @type {HTMLButtonElement|null} */ (document.getElementById('btn-deposited-restore'));
    var btnDepositedDiscard = /** @type {HTMLButtonElement|null} */ (document.getElementById('btn-deposited-discard'));
    var depositedCheckSpinner = document.getElementById('deposited-check-spinner');
    var depositedCheckResult = document.getElementById('deposited-check-result');
    var depositedRestoreSpinner = document.getElementById('deposited-restore-spinner');
    var depositedRestoreResult = document.getElementById('deposited-restore-result');
    var depositedRestoreProgress = document.getElementById('deposited-restore-progress');

    if (depositedPassphrase && btnDepositedCheck && btnDepositedRestore && btnDepositedDiscard
        && depositedCheckSpinner && depositedCheckResult && depositedRestoreSpinner
        && depositedRestoreResult && depositedRestoreProgress) {
        var passphraseVerified = false;
        var checkSpinner = depositedCheckSpinner;
        var checkResult = depositedCheckResult;
        var restoreSpinner = depositedRestoreSpinner;
        var restoreResult = depositedRestoreResult;
        var restoreProgress = depositedRestoreProgress;
        var restoreButton = btnDepositedRestore;
        var passphraseField = depositedPassphrase;

        var updateDepositedState = function () {
            restoreButton.disabled = !(dbTestPassed && passphraseVerified);
        };
        refreshPortableState = updateDepositedState;

        passphraseField.addEventListener('input', function () {
            // A phrase edited after its check is a phrase not checked.
            passphraseVerified = false;
            checkResult.textContent = '';
            updateDepositedState();
        });

        btnDepositedCheck.addEventListener('click', function () {
            var data = new FormData();
            data.append('_csrf_token', form.elements['_csrf_token'].value);
            data.append('passphrase', passphraseField.value);
            checkSpinner.classList.remove('d-none');
            checkResult.textContent = '';

            fetch('/setup/restore-deposited/check', { method: 'POST', body: data })
                .then(function (r) { return r.json(); })
                .then(function (json) {
                    checkSpinner.classList.add('d-none');
                    passphraseVerified = Boolean(json && json.success);
                    checkResult.innerHTML = passphraseVerified
                        ? '<span class="text-success">✓ Phrase correcte — sauvegarde de la version '
                            + escapeHtml(json.version) + ' (installée ici : ' + escapeHtml(json.installed_version)
                            + ').</span>'
                        : '<span class="text-danger">✗ ' + escapeHtml((json && json.message) || 'Vérification impossible.') + '</span>';
                    updateDepositedState();
                })
                .catch(function () {
                    checkSpinner.classList.add('d-none');
                    checkResult.innerHTML = '<span class="text-danger">✗ Erreur réseau.</span>';
                });
        });

        restoreButton.addEventListener('click', function () {
            var data = new FormData();
            data.append('_csrf_token', form.elements['_csrf_token'].value);
            data.append('source', 'deposited');
            data.append('passphrase', passphraseField.value);
            var credentials = databaseCredentials();
            Object.keys(credentials).forEach(function (key) { data.append(key, credentials[key]); });

            restoreButton.disabled = true;
            restoreResult.textContent = '';
            restoreSpinner.classList.remove('d-none');
            restoreProgress.textContent = 'Restauration en cours… ne fermez pas cette page.';
            restoreProgress.classList.remove('d-none');

            void fetch('/setup/restore-portable', { method: 'POST', body: data })
                .then(function (r) { return r.json(); })
                .catch(function () { return { success: false, message: 'Erreur réseau.' }; })
                .then(function (json) {
                    restoreSpinner.classList.add('d-none');
                    restoreProgress.classList.add('d-none');
                    if (!showRestoreOutcome(json, restoreResult, restoreProgress)) {
                        restoreButton.disabled = false;
                    }
                });
        });

        btnDepositedDiscard.addEventListener('click', async function () {
            var confirmed = await window.ScoutMagicConfirm.ask({
                message: 'Abandonner cette sauvegarde ? Elle sera supprimée du serveur, et l’installation reprendra à vide.',
                confirmLabel: 'Abandonner',
                variant: 'danger'
            });
            if (!confirmed) {
                return;
            }
            var data = new FormData();
            data.append('_csrf_token', form.elements['_csrf_token'].value);
            fetch('/setup/restore-deposited/discard', { method: 'POST', body: data })
                .then(function (r) { return r.json(); })
                .then(function (json) {
                    if (json && json.success) {
                        window.location.assign('/setup');
                    }
                })
                .catch(function () { /* the archive stays; nothing to undo */ });
        });

        updateDepositedState();
    }

    if (portableFile && portablePassphrase && btnPortable) {
        function updatePortableState() {
            // The database has to be installed first: the restore writes
            // over it, and the operator must have seen that it was empty.
            btnPortable.disabled = !(dbTestPassed && portableFile.files.length > 0
                && portablePassphrase.value !== '');
        }

        portableFile.addEventListener('change', updatePortableState);
        portablePassphrase.addEventListener('input', updatePortableState);
        // And whenever the database step settles, which is the other half
        // of this button's condition.
        refreshPortableState = updatePortableState;

        function portableCredentials() {
            var fields = databaseCredentials();
            fields.passphrase = portablePassphrase.value;
            return fields;
        }

        function finishPortable(json) {
            portableSpinner.classList.add('d-none');
            portableProgress.classList.add('d-none');
            var restored = showRestoreOutcome(json, portableResult, portableProgress);
            btnPortable.disabled = restored;
            // Kept on the server after a refusal (#719): reloading the page
            // offers it again, with only the passphrase to retype.
            if (!restored && json && json.kept) {
                portableProgress.textContent = 'L’archive reste sur le serveur : rechargez la page pour retaper la phrase de passe sans la renvoyer.';
                portableProgress.classList.remove('d-none');
            }
        }

        /**
         * @param {Object<string, string>} fields the request body's fields
         * @param {File|null} file the archive, or null when it was already sent in chunks
         * @returns {Promise<void>}
         */
        function postPortable(fields, file) {
            var data = new FormData();
            data.append('_csrf_token', form.elements['_csrf_token'].value);
            Object.keys(fields).forEach(function (key) { data.append(key, fields[key]); });
            if (file) { data.append('portable_file', file); }

            return fetch('/setup/restore-portable', { method: 'POST', body: data })
                .then(function (r) { return r.json(); })
                .then(finishPortable)
                .catch(function () { finishPortable({ success: false, message: 'Erreur réseau.' }); });
        }

        btnPortable.addEventListener('click', function () {
            var file = portableFile.files[0];
            if (!file) { return; }

            btnPortable.disabled = true;
            portableResult.textContent = '';
            portableSpinner.classList.remove('d-none');

            var chunker = window.ScoutMagicChunkedUpload;
            if (chunker && file.size > chunker.CHUNK_THRESHOLD) {
                portableProgress.classList.remove('d-none');
                portableProgress.textContent = 'Envoi de l’archive…';
                chunker.uploadInChunks(file, '/setup/restore-portable-chunk', {
                    csrfToken: form.elements['_csrf_token'].value,
                    onProgress: function (sent, total) {
                        portableProgress.textContent = 'Envoi de l’archive… '
                            + Math.round((sent / total) * 100) + ' %';
                    }
                }).then(function (res) {
                    portableProgress.textContent = 'Restauration en cours… ne fermez pas cette page.';
                    var fields = portableCredentials();
                    fields.upload_id = res.uploadId;
                    return postPortable(fields, null);
                }).catch(function (err) {
                    finishPortable({ success: false, message: (err && err.message) || 'Le téléversement a échoué.' });
                });
                return;
            }

            portableProgress.classList.remove('d-none');
            portableProgress.textContent = 'Restauration en cours… ne fermez pas cette page.';
            void postPortable(portableCredentials(), file);
        });
    }

    // A first install over plain HTTP (#719, #751): the browser knows how it
    // loaded this page, the server behind a TLS terminator does not.
    var insecureWarning = document.getElementById('setup-insecure-warning');
    if (insecureWarning && (window.location.protocol !== 'https:' || window.isSecureContext !== true)) {
        insecureWarning.classList.remove('d-none');
    }

})();
