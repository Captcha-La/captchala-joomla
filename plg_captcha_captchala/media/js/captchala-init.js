/*
 * @package     plg_captcha_captchala
 * @copyright   (C) 2026 CaptchaLa
 * @license     GPL-2.0-or-later
 *
 * Bridges the CaptchaLa loader's success event into Joomla forms by writing
 * the returned pt_<token> into the hidden input named `captchala_token`.
 *
 * The Widget already emits `<input type="hidden" name="captchala_token">`
 * (Widget::renderHtml with hidden_input: true). The loader fires
 * `captchala:success` on the host element with detail.token, plus a
 * window-level `captchala:success` for popup/float modes that aren't
 * scoped to a single element.
 *
 * In "bind" mode the widget submits the form programmatically after a
 * successful check, and a programmatic submit does not include the clicked
 * submit button. When that button has a name, its name/value is carried in
 * a hidden field so the server sees the same request as for a normal click.
 */
(function () {
    'use strict';

    function writeToken(form, token) {
        if (!form || !token) {
            return;
        }
        var input = form.querySelector('input[name="captchala_token"]');
        if (!input) {
            input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'captchala_token';
            form.appendChild(input);
        }
        input.value = token;
    }

    function nearestForm(node) {
        while (node && node !== document) {
            if (node.tagName === 'FORM') {
                return node;
            }
            node = node.parentNode;
        }
        return null;
    }

    // Same order the widget boot script uses to pick the button it binds to.
    var SUBMIT_SELECTORS = ['button[type=submit]', 'input[type=submit]', 'button:not([type])'];

    function keepSubmitter(widget, form) {
        if (!widget || !widget.getAttribute || (widget.getAttribute('data-product') || 'bind') !== 'bind') {
            return;
        }
        if (form.querySelector('input[data-captchala-submitter]')) {
            return;
        }
        var btn = null;
        var sel = widget.getAttribute('data-bind-to');
        if (sel) {
            btn = document.querySelector(sel);
        } else {
            for (var i = 0; i < SUBMIT_SELECTORS.length && !btn; i++) {
                btn = form.querySelector(SUBMIT_SELECTORS[i]);
            }
        }
        if (!btn || !btn.name) {
            return;
        }
        var hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = btn.name;
        hidden.value = btn.value || '';
        hidden.setAttribute('data-captchala-submitter', '1');
        form.appendChild(hidden);
    }

    function onSuccess(event) {
        var detail = event && event.detail ? event.detail : {};
        var token  = detail.token || detail.passToken || detail.pass_token;
        if (!token) {
            return;
        }
        var origin = event.target && event.target.nodeType === 1 ? event.target : null;
        var form   = nearestForm(origin);
        if (form) {
            writeToken(form, token);
            keepSubmitter(origin, form);
            return;
        }
        // Fallback: every form on the page that hosts a captchala widget.
        var widgets = document.querySelectorAll('[data-captchala]');
        for (var i = 0; i < widgets.length; i++) {
            var f = nearestForm(widgets[i]);
            if (f) {
                writeToken(f, token);
            }
        }
    }

    document.addEventListener('captchala:success', onSuccess, false);
    window.addEventListener('captchala:success', onSuccess, false);
})();
