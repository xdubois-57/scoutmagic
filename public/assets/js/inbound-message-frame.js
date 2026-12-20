/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// The frame a received e-mail is read in (issue #1917,
// modules/inbound_mail/views/partials/message_text.html.twig): fits its
// height to the message and dresses it in the page's colours and face.
//
// Nothing here runs INSIDE the frame — its sandbox has no allow-scripts,
// and that is the point of it. The page reaches in from outside, which
// `allow-same-origin` permits, and only to read a height and set four
// custom properties.
//
// Every load is handled, not just the first: a frame moved in the
// document reloads (mail-message-dialog.js moves a body into its dialog
// and back), and a frame inside a closed <details> or a hidden dialog has
// no height until it is shown — the observer on its body catches that,
// as it catches a narrower window re-wrapping the text.
(function () {
    'use strict';

    var SELECTOR = 'iframe.inbound-message__frame';

    /** @type {WeakMap<HTMLIFrameElement, ResizeObserver>} */
    var observers = new WeakMap();

    /**
     * @param {HTMLIFrameElement} frame
     * @returns {Document|null}
     */
    function frameDocument(frame) {
        try {
            return frame.contentDocument;
        } catch (e) {
            return null;
        }
    }

    /** @param {HTMLIFrameElement} frame */
    function dress(frame) {
        var doc = frameDocument(frame);
        if (!doc?.documentElement) {
            return;
        }
        var outside = window.getComputedStyle(frame);
        var root = doc.documentElement.style;
        root.setProperty('--frame-color', outside.color);
        root.setProperty('--frame-font', outside.fontFamily);
        root.setProperty('--frame-size', outside.fontSize);
        var link = window.getComputedStyle(document.documentElement).getPropertyValue('--bs-link-color').trim();
        if (link !== '') {
            root.setProperty('--frame-link', link);
        }
        // The same colour scheme as the page, or the browser paints the
        // frame an opaque background of its own and the card stops
        // showing through.
        if (outside.colorScheme) {
            root.colorScheme = outside.colorScheme;
        }
    }

    /** @param {HTMLIFrameElement} frame */
    function fit(frame) {
        var doc = frameDocument(frame);
        if (!doc?.body) {
            return;
        }
        var height = Math.ceil(doc.body.getBoundingClientRect().height);
        // 0 while the frame is hidden: keep the last height rather than
        // collapse it, and wait for the observer to report it shown.
        if (height > 0) {
            frame.style.height = height + 'px';
        }
    }

    /**
     * Every link opens in a new tab, whatever target the sender gave it.
     *
     * The frame's `<base target="_blank">` is only a default: the sanitiser
     * keeps a link's own `target`, and inside the frame `_self` would
     * navigate the frame itself (refused by the page's policy for any other
     * site) while `_top` and `_parent` are refused by the sandbox — the link
     * would do nothing at all. Removing the attribute hands every link to
     * the base. Done here rather than in Core\Security\HtmlSanitizer, which
     * the news import shares, and so it reaches messages already stored.
     *
     * @param {Document} doc
     */
    function releaseLinks(doc) {
        doc.querySelectorAll('a[target]').forEach(function (link) {
            link.removeAttribute('target');
        });
    }

    /** @param {HTMLIFrameElement} frame */
    function prepare(frame) {
        var doc = frameDocument(frame);
        if (!doc?.body) {
            return;
        }
        releaseLinks(doc);
        dress(frame);
        fit(frame);
        var previous = observers.get(frame);
        if (previous) {
            previous.disconnect();
        }
        if (typeof window.ResizeObserver === 'function') {
            var observer = new window.ResizeObserver(function () { fit(frame); });
            observer.observe(doc.body);
            observers.set(frame, observer);
        }
    }

    /** @param {Event} event */
    function onLoad(event) {
        var target = event.target;
        if (target instanceof HTMLIFrameElement && target.matches(SELECTOR)) {
            prepare(target);
        }
    }

    function dressAll() {
        document.querySelectorAll(SELECTOR).forEach(function (frame) {
            dress(/** @type {HTMLIFrameElement} */ (frame));
        });
    }

    // `load` does not bubble: listened for in the capture phase, it is
    // seen for every frame, including one added to the page later.
    document.addEventListener('load', onLoad, true);

    // Frames that finished loading before this deferred script ran.
    document.querySelectorAll(SELECTOR).forEach(function (frame) {
        prepare(/** @type {HTMLIFrameElement} */ (frame));
    });

    // theme.js switches the page between light and dark by this attribute.
    if (typeof window.MutationObserver === 'function') {
        new window.MutationObserver(dressAll).observe(document.documentElement, {
            attributes: true,
            attributeFilter: ['data-bs-theme']
        });
    }
})();
