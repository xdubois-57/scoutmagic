/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Ambient declaration for ScoutMagic's own small cross-file globals. Each
// script attaches its namespace defensively (`window.X = window.X || {}`)
// so other scripts loaded on the same page can call into it without a
// module system — see public/assets/js/nav.js and
// public/assets/js/select-bar.js for the definitions. Declared optional
// since a page may load one script without the other.
// Ambient declaration for Chart.js, exposed as a global by the vendored
// public/assets/vendor/chartjs/chart.umd.min.js <script> tag (no npm
// package, no bundler — see AGENTS.md § CSS / frontend). Deliberately
// loose on the config object: mirroring Chart.js's full option surface here
// would be a second, always-stale copy of its type definitions.
interface ChartConstructor {
    new (canvas: HTMLCanvasElement, config: any): unknown;
}

// One record of the help corpus, as Core\Help\HelpSearchIndex serializes
// it into #help-search-index and public/assets/js/help-search.js ranks it.
interface HelpSearchEntry {
    id: string;
    title: string;
    summary: string;
    category: string;
    questions: string[];
    link: { path: string; label: string } | null;
}

// public/assets/js/rich-text-link.js — what a surface may hold beyond the
// common canonical grammar (issue #844).
// What a form() field's action can do with the dialog's fields
// (public/assets/js/confirm.js).
// The Desk import page's island (#desk-import-years), as
// core/View/templates/admin/import.html.twig writes it and
// public/assets/js/admin-import.js reads it: one entry per year the
// import policy offers today.
interface DeskImportConfirmation {
    title: string;
    message: string;
    confirmLabel: string;
}
interface DeskImportYear {
    id: number;
    label: string;
    confirm: DeskImportConfirmation | null;
    lastImport: { id: number; summary: string } | null;
}
interface DeskImportIsland {
    years?: DeskImportYear[];
}

interface ScoutMagicFormControl {
    inputs: HTMLInputElement[];
    value: (name: string) => string;
    set: (name: string, value: string) => void;
    note: (name: string, text: string, tone?: 'muted' | 'warning' | 'danger') => void;
    values: () => Record<string, string>;
}

interface ScoutMagicRichTextOptions {
    images?: boolean;
    stored?: boolean;
    siteImages?: boolean;
    decorate?: (container: HTMLElement) => void;
}

// public/assets/js/passkey-register.js — what one registration attempt
// came to. `reauthUrl` is always a `/login?` address.
interface PasskeyRegistrationResult {
    status: 'registered' | 'cancelled' | 'reauth' | 'error';
    message?: string;
    reauthUrl?: string;
}

interface Window {
    // public/assets/js/search-picker.js — wires pickers inserted after load.
    ScoutMagicSearchPicker?: { wireAll: (root: ParentNode) => void };
    // public/assets/vendor/chartjs/chart.umd.min.js — present only on the
    // pages that load it.
    Chart?: ChartConstructor;
    // Bootstrap 5's global, also reachable as the bare `bootstrap` binding
    // (see types/bootstrap.d.ts) — declared here too for the scripts that
    // access it defensively through `window`, since a page may not have
    // loaded the bundle at all.
    bootstrap?: typeof bootstrap;
    // public/assets/js/api.js — the site-wide fetch toolbox, loaded by
    // base.html.twig on every page (see its header for the envelope).
    ScoutMagicApi?: {
        csrfToken: () => string;
        postJson: (url: string, body?: object, options?: { method?: string }) => Promise<{ ok: boolean, status: number, data: any }>;
        getJson: (url: string) => Promise<{ ok: boolean, status: number, data: any }>;
        withDisabled: <T>(control: HTMLButtonElement | HTMLInputElement | null, run: () => Promise<T>) => Promise<T>;
        escapeHtml: (value: unknown) => string;
        debounce: (fn: (...args: any[]) => void, delayMs: number) => (...args: any[]) => void;
        // Reads a `<script type="application/json" id="...">` island;
        // null when it is absent or unparseable.
        pageData: (id: string) => any;
        poll: (tick: () => (boolean | void | Promise<boolean | void>), options?: {
            intervalMs?: number;
            delaysMs?: number[];
            maxMs?: number;
            resumeOnVisible?: boolean;
            onExpire?: () => void;
        }) => { stop: () => void };
        // Holds at most one running poll() and stops it idempotently.
        pollSlot: () => {
            start: (handle: { stop: () => void }) => void;
            stop: () => void;
            isRunning: () => boolean;
        };
    };
    // public/assets/js/social-card.js — the card that is published,
    // drawn in the browser (issue #706, IT-02), loaded by the social
    // composer. `wrapTitle` and `fitLine` take their measure function as
    // an argument rather than reaching for a 2D context, which is what
    // makes the title's line breaking unit-testable: jsdom has no context
    // at all.
    ScoutMagicCard?: {
        wrapTitle: (text: string, measure: (text: string) => number, maxWidth: number) => string[];
        fitLine: (
            line: string,
            measure: (text: string) => number,
            maxWidth: number,
            forceEllipsis?: boolean
        ) => string;
        drawCard: (canvas: HTMLCanvasElement | null, card: {
            image: HTMLImageElement | ImageBitmap | HTMLCanvasElement | null;
            title: string;
            address: string;
            blurRatio: number;
            // Forced by a test; the page lets the probe decide.
            blurEngine?: 'filter' | 'pixels';
        }) => boolean;
        toJpeg: (canvas: HTMLCanvasElement) => Promise<Blob | null>;
        // Whether `ctx.filter` really blurs here, found out from pixels
        // (issue #928), and which way the card is therefore blurred.
        veilStrength: (x: number, y: number, box: { left: number; top: number; right: number; bottom: number }) => number;
        probeFilterBlur: () => boolean;
        blurEngine: () => 'filter' | 'pixels';
        blurFailure: () => string;
        blurPixels: (pixels: Uint8ClampedArray, width: number, height: number, sigma: number) => void;
        // CardRenderer's geometry, so a test can state the
        // correspondence instead of restating the numbers.
        cardConstants: () => {
            size: number;
            safeLeft: number;
            safeBottom: number;
            textInset: number;
            addressBaseline: number;
            maxTextWidth: number;
            // `titleSize`/`addressSize` are the POINT sizes
            // `imagettftext()` is handed; `titlePixels`/`addressPixels`
            // are those converted at GD's 96 dpi, which is what the
            // canvas draws with.
            titleSize: number;
            titlePixels: number;
            titleMaxLines: number;
            titleLineHeight: number;
            addressSize: number;
            addressPixels: number;
            addressToTitle: number;
            veilPad: number;
            veilFeather: number;
            veilCell: number;
            veilFullAlpha: number;
            backdrop: string;
            jpegQuality: number;
        };
    };
    // public/assets/js/map.js — every map's tiles and first view, loaded
    // after the vendored Leaflet by the pages that draw a map.
    ScoutMagicMap?: {
        TILE_URL: string;
        ATTRIBUTION: string;
        FALLBACK_CENTER: LeafletLatLng;
        FALLBACK_ZOOM: number;
        create: (container: HTMLElement, options?: { center?: LeafletLatLng; zoom?: number }) => LeafletMap | null;
    };
    // public/assets/js/point-picker.js — the core's point picker (#1353),
    // loaded after map.js by the pages whose form carries a point.
    ScoutMagicPointPicker?: {
        wire: (box: HTMLElement | null) => {
            locate: () => void;
            refresh: () => void;
            // #1894: a point the page already knows (a calendar event's).
            place: (latitude: number, longitude: number, isManual: boolean) => void;
        } | null;
    };
    // public/assets/js/theme.js — the light/dark/auto color-scheme
    // toolbox, loaded by base.html.twig on every page (design.md §7.8).
    ScoutMagicTheme?: {
        getPreference: () => string;
        setPreference: (pref: string) => void;
        cycle: () => void;
        hasFunctionalConsent: () => boolean;
    };
    // public/assets/js/drop-zone.js — the shared « drop files here »
    // zone (design.md §7.10), loaded only by the pages that show one.
    ScoutMagicDropZone?: {
        bind: (
            zone: HTMLElement | null,
            onFiles: (files: FileList) => void,
            options?: { input?: HTMLInputElement | null, pickOnClick?: boolean }
        ) => void;
    };
    // public/assets/js/photo-reduce.js — a photo reduced in the browser
    // before it is sent (2 400 px, JPEG 0.85), the original file given back
    // on any failure; loaded by the pages that show a photo tile (#989).
    ScoutMagicPhotoReduce?: {
        MAX_EDGE: number;
        QUALITY: number;
        reducePhoto: (file: File) => Promise<File>;
        targetSize: (width: number, height: number) => { width: number, height: number };
        jpegName: (name: string) => string;
    };
    // public/assets/js/upload-drop-zone.js — a drop_zone whose file rides
    // the surrounding form's own multipart POST; loaded by the pages that
    // show one (design.md §7.10).
    ScoutMagicUploadDropZone?: {
        bind: (root?: ParentNode) => void;
        describe: (zone: HTMLElement, files: FileList) => void;
    };
    // public/assets/js/form-submit-lock.js — « Envoi en cours… » and the
    // guard against a second tap sending the same file twice (issue #756),
    // loaded by the pages whose forms carry `data-submit-lock`.
    ScoutMagicFormSubmitLock?: {
        bind: (root?: ParentNode) => void;
        lock: (form: HTMLFormElement) => void;
        unlock: (form: HTMLFormElement) => void;
    };
    // public/assets/js/collapse-anchor.js — opens the collapsible section
    // a URL fragment points at, loaded by the pages whose boxes fold.
    ScoutMagicCollapseAnchor?: {
        openFromHash: (hash: string) => boolean;
    };
    // public/assets/js/section-editor.js — the « Modifier » dialogs of a
    // settings screen (design.md §1.9), loaded only by the pages that
    // split their sections into read cards and editing dialogs.
    ScoutMagicSectionEditor?: {
        bind: (root?: ParentNode) => void;
        focusFirstField: (modal: Element | null) => void;
        openFromHash: (hash: string, root?: ParentNode) => boolean;
    };
    // public/assets/js/camps-place-summary.js — the busy state of the
    // « Écrire le résumé » buttons on a camp place, loaded by that page.
    ScoutMagicCampsPlaceSummary?: {
        bind: (root?: ParentNode) => void;
        markBusy: (form: HTMLFormElement) => void;
        release: (form: HTMLFormElement) => void;
    };
    // public/assets/js/sortable.js — drag-and-drop reordering of a list,
    // loaded only by the pages that offer it.
    ScoutMagicSortable?: {
        bind: (
            container: HTMLElement | null,
            options: {
                itemSelector: string;
                axis?: string;
                draggingClass?: string;
                // Lists bound with the same group accept each other's
                // items (opt-in, issue #752).
                group?: string;
                // A grouped list that lends its items but takes none.
                receive?: boolean;
                onReorder?: (move?: { item: HTMLElement; from: HTMLElement; to: HTMLElement }) => void;
            }
        ) => void;
    };
    // public/assets/js/list-editor.js — the refresh of a list's « empty »
    // sentence and move arrows, for a caller that moves a row itself.
    ScoutMagicListEditor?: {
        refresh: (list: HTMLElement) => void;
    };
    // public/assets/js/registration-capacity-settings.js — the pure parts
    // of Formulaire d'inscription › Réglages, exposed for its tests.
    ScoutMagicRegistrationSettings?: {
        commitNumber: (draft: string, last: number, min: number, max: number) => number;
        movePair: (
            which: 'yes' | 'maybe',
            value: number,
            pair: { yes: number; maybe: number },
            bounds?: { min: number; max: number }
        ) => { yes: number; maybe: number };
        sliderGeometry: (
            pair: { yes: number; maybe: number },
            bounds?: { min: number; max: number }
        ) => { yes: number; maybe: number; no: number; full: number };
        barLength: (fraction: number, withHalfThumb: boolean) => string;
        maxOccupiedFor: (capacity: number, percent: number) => number;
        placesOccupied: (count: number) => string;
        exampleLines: (
            capacity: number,
            pair: { yes: number; maybe: number }
        ) => Array<{ level: 'yes' | 'maybe' | 'no'; before: string; strong: string; after: string }>;
        init: () => void;
    };
    // public/assets/js/registration-copy-settings.js — the box « Copie
    // des e-mails d'inscription » of the same page, exposed for its tests.
    ScoutMagicRegistrationCopySettings?: {
        syncAddress: (toggle: HTMLInputElement, address: HTMLInputElement) => void;
        init: () => void;
    };
    // public/assets/js/registration-automation-settings.js — the
    // automatic acceptance of the sub-box « Décisions automatiques » of the
    // same page, exposed for its tests.
    ScoutMagicRegistrationAutomationSettings?: {
        missingPrerequisite: (waitlist: boolean, autoSend: boolean) => string | null;
        sync: (form: HTMLFormElement) => void;
        init: () => void;
    };
    // public/assets/js/registration-decide-dialog.js — the decision
    // dialog of Formulaire d'inscription › Demandes, exposed for its tests.
    ScoutMagicDecideDialog?: {
        canConfirmRefusal: (reason: string) => boolean;
        setRefusing: (dialog: HTMLElement, refusing: boolean) => void;
        init: () => void;
    };
    // public/assets/js/pdf-thumbnail.js — the fallback for a PDF
    // thumbnail the server could not render, loaded only by the pages
    // that show receipts. `error` does not bubble, so every code path
    // that INSERTS such an image calls bind() again for it.
    ScoutMagicPdfThumbnail?: {
        bind: (
            root: ParentNode | null | undefined,
            options?: { height?: string, width?: string, iconClass?: string }
        ) => void;
    };
    // public/assets/js/display-mode.js — is this window the installed
    // application? Loaded in <head> by base.html.twig, ahead of every
    // deferred script that asks (offline-cache.js, pull-to-refresh.js).
    ScoutMagicDisplayMode?: {
        isStandalone: () => boolean;
    };
    // public/assets/js/offline-nav.js — the page's connectivity verdict
    // (issue #353's probe, never navigator.onLine alone). recheck() probes
    // now, repaints the page, and resolves true when it is online again.
    // Absent on a page without #offline-config-data.
    ScoutMagicConnectivity?: {
        isOfflineConfirmed: () => boolean;
        recheck: () => Promise<boolean>;
    };
    // public/assets/js/presences-search.js — the presences module's
    // search field, shared by the staff's register and the families'
    // « Absences » page (presences-absences.js).
    ScoutMagicPresencesSearch?: {
        attach: (options: {
            container: HTMLElement;
            input: HTMLInputElement;
            panel: HTMLElement;
            url: (query: string) => string;
            render: (results: any, panel: HTMLElement) => boolean;
            emptyText: string;
        }) => void;
        heading: (label: string) => HTMLElement;
        row: (url: string, label: string, trailing: string, tone?: string) => HTMLAnchorElement;
    };
    // public/assets/js/toast.js — the non-blocking replacement for
    // alert(), loaded by base.html.twig on every page. Every toast lasts
    // DURATION_MS and carries no action but its close cross (#1657): there
    // is deliberately no option for either.
    // public/assets/js/ai-button.js — the busy/enabled states every AI wand
    // button shares (partials/ai_button.html.twig), loaded by base.html.twig.
    ScoutMagicAiButton?: {
        setBusy: (button: HTMLButtonElement, busy: boolean) => void;
        setEnabled: (button: HTMLButtonElement, enabled: boolean) => void;
    };
    ScoutMagicToast?: {
        show: (message: string, options?: { variant?: 'success' | 'error' | 'warning' | 'info' }) => HTMLElement;
        DURATION_MS: number;
    };
    // public/assets/js/confirm.js — the site's one confirmation dialog and
    // the non-native replacement for confirm() (design.md §7.5), loaded by
    // base.html.twig on every page. A bare string is the message.
    ScoutMagicConfirm?: {
        ask: (input: string | {
            message: string;
            title?: string;
            confirmLabel?: string;
            cancelLabel?: string;
            variant?: 'danger' | 'primary';
            // Structured blocks under the message, rendered as text only:
            // what an action concerns, what it changes, its consequence.
            content?: Array<{
                kind?: 'box' | 'list';
                tone?: 'muted' | 'warning' | 'success';
                title?: string;
                text?: string;
                items?: string[];
                note?: string;
            }>;
        }) => Promise<boolean>;
        // The replacement for prompt(): resolves to what was typed, or
        // null when the dialog was dismissed.
        prompt: (input: string | {
            message: string;
            title?: string;
            value?: string;
            placeholder?: string;
            inputType?: string;
            readonly?: boolean;
            selectOnOpen?: boolean;
            // A textarea instead of a one-line input, with its own label
            // above it: the confirm-with-a-note case, where the message
            // states the decision and the label asks for the word to go
            // with it.
            multiline?: boolean;
            label?: string;
            confirmLabel?: string;
            cancelLabel?: string;
            variant?: 'danger' | 'primary';
        }) => Promise<string | null>;
        // Several labelled fields at once, resolved by name, or null when
        // the dialog was dismissed. A field may carry a small button that
        // fills it in (the link dialog's « baguette magique », #840).
        form: (input: {
            title: string;
            message?: string;
            fields: Array<{
                name: string;
                label: string;
                value?: string;
                placeholder?: string;
                inputType?: string;
                action?: {
                    label: string;
                    icon: string;
                    run: (control: ScoutMagicFormControl) => Promise<void> | void;
                };
            }>;
            confirmLabel?: string;
            cancelLabel?: string;
        }) => Promise<Record<string, string> | null>;
        // Why something cannot be done, with one button to acknowledge
        // it (issue #1783): resolves once the dialog is closed.
        inform: (input: {
            title: string;
            message: string;
            confirmLabel?: string;
            content?: Array<{
                kind?: 'box' | 'list';
                tone?: 'muted' | 'warning' | 'success';
                title?: string;
                text?: string;
                items?: string[];
                note?: string;
            }>;
        }) => Promise<void>;
    };
    // public/assets/js/news-scan.js — the door screen of « Scanner un
    // billet ». Exposed so the QR reader hands its scanned payload to the
    // one round trip that already exists, rather than writing a second.
    ScoutMagicNewsScan?: {
        lookup: (query: string) => Promise<void>;
        setQuery: (value: string) => Promise<void>;
    };
    // public/assets/js/news-scan-reader.js — the camera half of the door
    // screen, and the wake lock that keeps the phone awake while it is
    // open. Exposed for its unit test.
    ScoutMagicNewsScanReader?: {
        openCamera: () => Promise<void>;
        closeCamera: () => Promise<void>;
        handleDecoded: (decoded: string) => void;
        requestWakeLock: () => Promise<void>;
        releaseWakeLock: () => Promise<void>;
    };
    // public/assets/vendor/html5-qrcode/html5-qrcode.min.js — the vendored
    // reader's own global, loaded only on the door screen. Typed to what
    // news-scan-reader.js actually calls, and no further: this is a
    // declaration of the seam, not a re-description of the library.
    Html5Qrcode?: new (elementId: string, config?: { verbose?: boolean }) => {
        start: (
            cameraIdOrConfig: { facingMode: string } | string,
            config: { fps: number, qrbox: { width: number, height: number } },
            onDecoded: (decodedText: string) => void,
            onFailure: (error: string) => void
        ) => Promise<void>;
        stop: () => Promise<void>;
        clear: () => void;
    };
    // public/assets/js/news-event-details.js — the article editor's ICS
    // warning. Only the decision is exposed, and only for its unit test.
    ScoutMagicNewsEventDetails?: {
        needsIcsWarning: (state: {
            originalDate: string;
            originalLocation: string;
            date: string;
            location: string;
            icsAlreadySent: boolean;
        }) => boolean;
    };
    // public/assets/js/rich-text-link.js — the shared rich-text toolbox
    // behind every rich-text toolbar on the site, loaded by base.html.twig
    // on every page. insertLink resolves true when a link was actually
    // created; wireToolbar is idempotent per button, so two scripts driving
    // the same modal wire it once. There is deliberately no sanitiser here:
    // every save route answers with the string it stored, and the editors
    // repaint with that — see the file's own header. canonicalFragment and
    // canonicalHtml rebuild foreign HTML in the toolbar's own grammar (issue
    // #844); wireSurface gives a contenteditable that canonical paste.
    ScoutMagicRichText?: {
        canonicalFragment: (html: string, options?: ScoutMagicRichTextOptions) => DocumentFragment;
        canonicalHtml: (html: string, options?: ScoutMagicRichTextOptions) => string;
        insertLink: (surface: HTMLElement | null) => Promise<boolean>;
        isVariableSource: (src: string | null) => boolean;
        VARIABLE_SOURCE_ATTRIBUTE: string;
        VARIABLE_ALT_ATTRIBUTE: string;
        normalizeUrl: (raw: string | null) => string | null;
        wireSurface: (
            surface: HTMLElement,
            options?: ScoutMagicRichTextOptions,
            afterChange?: (() => void) | null
        ) => void;
        wireToolbar: (
            root: ParentNode,
            surface: HTMLElement,
            afterCommand?: (() => void) | null,
            options?: ScoutMagicRichTextOptions
        ) => void;
    };
    // public/assets/js/camps-booked-by.js — the « Réservation faite par »
    // field of the camps stay form, present only on that page. Exposed so
    // its matching rule can be exercised without a form (tests/js).
    ScoutMagicCampsBookedBy?: {
        matchMemberId: (members: Array<{ id: number, name: string }>, typed: string) => string;
        bind: (
            input: HTMLInputElement,
            hidden: HTMLInputElement,
            members: Array<{ id: number, name: string }>
        ) => HTMLDataListElement;
    };
    // public/assets/js/import-barrier.js — the danger zone of the Desk
    // import barrier, present only when that barrier is on screen. The
    // confirmation word is checked server-side; this only decides whether
    // the submit button looks clickable.
    ScoutMagicImportBarrier?: {
        matchesConfirmation: (typed: string, word: string) => boolean;
    };
    // public/assets/js/admin-import.js — the Desk import page: the year
    // confirmation asked before submitting, and the « Dernier import »
    // block that follows the selected year. The year policy itself is
    // enforced server-side (Core\Import\DeskImportYearPolicy).
    ScoutMagicDeskImport?: {
        confirmationFor: (data: DeskImportIsland | null, yearId: string | number) => DeskImportConfirmation | null;
        maySubmit: (data: DeskImportIsland | null, yearId: string, confirmedYear: string) => boolean;
        renderLastImport: (container: HTMLElement, year: DeskImportYear | null) => void;
    };
    // public/assets/js/push-subscribe.js — subscribing and unsubscribing
    // this device to Web Push, shared by the « Mon compte » switch and by
    // the installed application's welcome dialog (ARCHITECTURE.md §8.111).
    // Every call resolves a status string rather than throwing: both
    // callers have to tell "the browser said no" apart from "something
    // broke" to say the right sentence.
    ScoutMagicPush?: {
        isSupported: (vapidPublicKey: string) => boolean;
        currentSubscription: () => Promise<PushSubscription | null>;
        enable: (vapidPublicKey: string) => Promise<'enabled' | 'denied' | 'error'>;
        disable: () => Promise<'disabled' | 'error'>;
    };
    // public/assets/js/passkey-register.js — registering a digital key
    // (WebAuthn), shared by « Mon compte » and the installed
    // application's welcome dialog (#1810). register() resolves a status
    // rather than throwing, for ScoutMagicPush's reason.
    ScoutMagicPasskeys?: {
        isSupported: () => boolean;
        hasPlatformAuthenticator: () => Promise<boolean>;
        register: (deviceLabel: string) => Promise<PasskeyRegistrationResult>;
        readName: (input: HTMLInputElement | null, errorBox: Element | null) => string;
    };
    // public/assets/js/welcome-dialog.js — « Bienvenue dans votre
    // application ! » (ARCHITECTURE.md §8.111). `showing` is set
    // SYNCHRONOUSLY, before that file can return, because
    // /assets/js/help-discovery.js reads it on its first statement to know
    // whether the page already has a dialog in it.
    ScoutMagicWelcome?: {
        showing: boolean;
        // Settles once the dialog has decided: true when it opened.
        opened: Promise<boolean>;
    };
    ScoutMagicNav?: {
        showDesktopMenu?: (menuId: string) => void;
        syncSwitchAriaChecked?: (input: HTMLInputElement) => void;
    };
    // public/assets/js/attestations-deposit.js — the deposit form's file
    // picker; exposed for the unit tests, which exercise the real file.
    ScoutMagicAttestationsDeposit?: {
        adoptFiles: (input: HTMLInputElement, files: FileList) => boolean;
        showFileName: (target: HTMLElement, file: File | null) => void;
    };
    // public/assets/js/attestations-verification.js — the verification
    // screen's filtering, counters and bulk command; exposed for the unit
    // tests, which exercise the real file rather than a reimplementation.
    ScoutMagicAttestationsVerification?: {
        applyFilter: (rows: HTMLElement[], selectedFunctions: string[]) => number;
        shouldShow: (row: HTMLElement, selectedFunctions: string[]) => boolean;
        allVisibleChecked: (rows: HTMLElement[]) => boolean;
        refreshToggleLabel: (button: HTMLElement, rows: HTMLElement[]) => void;
        refreshCounters: (
            rows: HTMLElement[],
            visibleEl: HTMLElement | null,
            selectedEl: HTMLElement | null
        ) => void;
        toggleVisible: (rows: HTMLElement[]) => void;
        rowsOf: (list: HTMLElement) => HTMLElement[];
    };
    // public/assets/js/select-bar.js — the escape hatch a mode:multi
    // caller uses to revert its own optimistic toggle after the server
    // rejects it, without re-dispatching select-bar:change.
    SelectBar?: {
        setSelected?: (pickerId: string, id: string, selected: boolean) => void;
    };
    // public/assets/js/chunked-upload.js (audit M2) — consumed by
    // public/assets/js/gallery.js, public/assets/js/maintenance.js and
    // public/assets/js/data-migration.js.
    ScoutMagicChunkedUpload?: {
        uploadInChunks: (file: File, url: string, options?: {
            csrfToken?: string;
            fields?: Record<string, string>;
            lastFields?: Record<string, string>;
            onProgress?: (sentBytes: number, totalBytes: number) => void;
            chunkSize?: number;
            uploadId?: string;
            startOffset?: number;
        }) => Promise<{ uploadId: string, data: any }>;
        newUploadId: () => string;
        CHUNK_SIZE: number;
        CHUNK_THRESHOLD: number;
    };
    // public/assets/js/help-search.js — the instant, offline search over
    // the help corpus; exposed for the unit tests, which exercise the real
    // ranking rather than a reimplementation of it.
    ScoutMagicHelpSearch?: {
        search: (index: HelpSearchEntry[], query: string) => HelpSearchEntry[];
        tokenize: (value: string) => string[];
        normalize: (value: string) => string;
    };
    // public/assets/js/help-assistant.js — the conversation's rendering,
    // exposed for the unit tests: the staged exchange and the list of
    // topics the assistant read are the parts worth checking without a
    // provider on the other end.
    ScoutMagicHelpAssistant?: {
        openExchange: (question: string) => {
            block: HTMLElement;
            status: HTMLElement;
            answer: HTMLElement;
            topics: HTMLElement;
        };
        renderTopics: (target: HTMLElement, topics: Array<{ id: string, title: string }>) => void;
    };
    // public/assets/js/official-documents-event-picker.js — the « reprendre
    // les dates d'une activité » control on the parental authorization
    // screen. Only its parsing is exposed, and only for the unit tests: the
    // picker carries the two dates itself, so there is nothing else here.
    ScoutMagicEventPicker?: {
        datesFrom: (value: string) => { start: string, end: string } | null;
    };
    // public/assets/js/data-migration.js — its pure helpers, exposed for
    // the unit tests.
    ScoutMagicDataMigration?: {
        uploadKey: (importer: string, file: { name: string, size: number, lastModified: number }) => string;
        percentOf: (sent: number, total: number) => number;
        needsReload: (drawnFor: string | null, answer: { state?: string } | null) => boolean;
        isMigrationUrl: (url: unknown) => boolean;
    };
}
