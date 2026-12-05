// Status of the Infobip numbers list: an "Ativo" / "Inativo" badge (an icon that opens on hover) in the Status column, and "Desativar" /
// "Ativar" in the row menu. Both follow core's toggle icon of the row (hidden by mauticinfobip.css): the menu item clicks it,
// so core sends the request and checks the permission, and the badge and the item are brought to the icon's state, spinning while
// core works. The texts come from data attributes the list template prints (translated there).
(function (root) {
    'use strict';

    var ROWS = '#infobipNumberTable tbody tr, #infobipSmsTemplateTable tbody tr';
    var BADGE = '.infobip-number-status';
    var ITEM = 'a[data-infobip-status-action]';

    function iconOf(row) { return row.querySelector('i[class*="-publish-icon"]'); }

    /** 'busy' while core's request runs, else the data-status of core's icon ('unpublished' or, for anything else, 'published'). */
    function stateOf(icon) {
        if (/\bri-spin\b/.test(icon.className)) { return 'busy'; }

        return icon.getAttribute('data-status') === 'unpublished' ? 'unpublished' : 'published';
    }

    /**
     * Writes the state into a badge: an icon (play on green, stop on red) plus the word, which is the badge's title and shows when it
     * opens on hover (mauticinfobip.css); while core works only a spinner, orange. Nothing is touched when it already shows the state.
     */
    function paintBadge(badge, state) {
        if (badge.getAttribute('data-state') === state) { return; }
        var color = window.mpBadgeClass(state === 'busy' ? 'pending' : (state === 'unpublished' ? 'failed' : 'production'));
        var size = badge.className.indexOf('badge-lg') > -1 ? 'badge-lg' : 'badge-sm', doc = badge.ownerDocument, icon = doc.createElement('i');
        badge.className = 'mp-badge badge-icon ' + size + ' infobip-number-status ' + color;
        badge.textContent = '';
        icon.setAttribute('aria-hidden', 'true');
        if (state === 'busy') {
            icon.className = 'ri-loader-3-line ri-spin';
            badge.appendChild(icon);
        } else {
            var text = badge.getAttribute('data-text-' + state), word = doc.createElement('span');
            icon.className = state === 'unpublished' ? 'ri-stop-fill' : 'ri-play-fill';
            word.className = 'badge-text';
            word.textContent = text;
            badge.appendChild(icon);
            badge.appendChild(word);
            badge.setAttribute('title', text);
            badge.setAttribute('aria-label', text);
        }
        badge.setAttribute('data-state', state);
    }

    function paintItem(item, state) {
        var action = state === 'unpublished' ? 'activate' : 'deactivate';
        if (state === 'busy' || item.getAttribute('data-infobip-status-action') === action) { return; }
        var text = item.getAttribute('data-text-' + action), span = item.querySelector('span'), icon = item.querySelector('i');
        item.setAttribute('data-infobip-status-action', action);
        item.setAttribute('aria-label', text);
        if (span) { span.textContent = text; }
        if (icon) { icon.className = action === 'activate' ? 'ri-checkbox-circle-line' : 'ri-close-circle-line'; }
    }

    /** Brings the badge and the menu item of every row of the lists to the state of its core icon. */
    function sync(doc) {
        var rows = doc.querySelectorAll(ROWS);
        for (var k = 0; k < rows.length; k++) {
            var icon = iconOf(rows[k]), badge = rows[k].querySelector(BADGE);
            if (!icon || !badge) { continue; }
            var state = stateOf(icon), item = rows[k].querySelector(ITEM);
            paintBadge(badge, state);
            if (item) { paintItem(item, state); }
        }
    }

    function install(doc, win) {
        doc.addEventListener('click', function (event) {
            var item = event.target.closest && event.target.closest(ITEM), row = item && item.closest('tr'), icon = row && iconOf(row);
            if (!item) { return; }
            event.preventDefault();
            if (icon) { icon.click(); }
        });

        var pending = false;
        new win.MutationObserver(function () {
            if (pending) { return; }
            pending = true;
            win.requestAnimationFrame(function () { pending = false; sync(doc); });
        }).observe(doc.body || doc.documentElement, {childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'data-status']});
    }

    var api = {stateOf: stateOf, paintBadge: paintBadge, sync: sync, install: install};

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    } else if (root.document && !root.infobipNumberStatus) {
        root.infobipNumberStatus = api;
        install(root.document, root);
    }
})(typeof window !== 'undefined' ? window : this);
