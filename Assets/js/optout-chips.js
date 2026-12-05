// Opt-out words of the number form: the textarea becomes chips (one per word), the same look and keys as the segment "including"
// filter chips (own copy: this plugin does not depend on the patches plugin). The textarea stays, hidden, and holds the words
// joined with ", ", which is what the server reads. Type a word and press Enter (or comma); Backspace on empty removes the last chip.
(function (root) {
    'use strict';

    var SELECTOR = 'textarea[id$="_optOutKeywords"]';

    /** Splits what is typed or pasted on comma, semicolon, | and new lines; trims, drops blanks and repeats (ignoring case). */
    function add(values, raw) {
        var result = values.slice();
        String(raw == null ? '' : raw).split(/[,;|\r\n\t]+/).forEach(function (part) {
            part = part.trim();
            if (part !== '' && !result.some(function (v) { return v.toLowerCase() === part.toLowerCase(); })) {
                result.push(part);
            }
        });

        return result;
    }

    function join(values) { return values.join(', '); }

    function enhance($, input) {
        var $input  = $(input);
        var values  = add([], $input.val());
        var $box    = $('<div class="form-control segment-in-chips infobip-optout-chips" style="height:auto;min-height:34px;padding:3px 6px;position:relative;cursor:text;display:flex;flex-wrap:wrap;gap:4px;align-items:center"></div>');
        var $typing = $('<input type="text" autocomplete="off" style="border:0;outline:0;background:transparent;color:inherit;min-width:140px;width:auto;flex:1">');

        $input.hide().attr('data-optout-chips', '1');
        $input.after($box);

        function store() { $input.val(join(values)).trigger('change'); }

        function draw() {
            $box.children('.segment-in-chip').remove();
            values.forEach(function (value, i) {
                var $chip = $('<span class="label label-gray segment-in-chip" style="font-size:12px;padding:4px 6px;font-weight:normal;display:inline-flex;align-items:center;gap:4px"></span>').text(value);
                $('<a href="#" style="color:inherit;text-decoration:none" title="×">×</a>').on('click', function (e) {
                    e.preventDefault();
                    values = values.filter(function (_, n) { return n !== i; });
                    store();
                    draw();
                }).appendTo($chip);
                $chip.insertBefore($typing);
            });
        }

        function commit(raw) {
            var next = add(values, raw);
            if (next.length !== values.length) {
                values = next;
                store();
                draw();
            }
            $typing.val('');
        }

        $typing.on('keydown', function (e) {
            if (e.which === 13 || e.key === ',') {
                e.preventDefault();
                commit($typing.val());
            } else if (e.which === 8 && $typing.val() === '' && values.length) {
                values = values.slice(0, -1);
                store();
                draw();
            }
        }).on('paste', function (e) {
            var data = (e.originalEvent || e).clipboardData;
            if (data) {
                e.preventDefault();
                commit(data.getData('text'));
            }
        }).on('blur', function () {
            // What is typed and not confirmed is kept, so it is not lost when the user goes straight to Save.
            commit($typing.val());
        });

        $box.on('click', function () { $typing.focus(); }).append($typing);
        draw();
    }

    function scan($) {
        $(SELECTOR).each(function () {
            if (!$(this).attr('data-optout-chips')) { enhance($, this); }
        });
    }

    var api = {add: add, join: join, enhance: enhance, scan: scan};

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    } else if (root.mQuery && !root.infobipOptoutChips) {
        root.infobipOptoutChips = api;
        var $ = root.mQuery;
        // The form arrives by ajax (no page load): scan after every ajax answer and on load.
        $(root.document).ajaxComplete(function () { scan($); });
        $(function () { scan($); });
    }
})(typeof window !== 'undefined' ? window : this);
