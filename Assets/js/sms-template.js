/**
 * The variable rows of the SMS template form (Resources/views/SmsTemplate/form.html.twig): one row per {{n}} of the text, below it, to say
 * where each value comes from: a text typed once ("static") or a field of the contact. The rows are written, as JSON, into the hidden
 * field of the form ({"1": {"source": "field", "field": "firstname"}, ...}), which is what the template saves.
 */
(function (Mautic, mQuery) {
    'use strict';

    if (typeof Mautic === 'undefined' || typeof mQuery === 'undefined') {
        return;
    }

    var DEBOUNCE_MS = 300;
    var debounceTimer;

    /** The numbers inside {{ }}, once each, in the order they appear (a placeholder that is not a plain number is skipped: the server says why). */
    function placeholders(text) {
        var found = [], pattern = /\{\{\s*(\d+)\s*\}\}/g, match;

        while ((match = pattern.exec(text)) !== null) {
            if (found.indexOf(match[1]) === -1) { found.push(match[1]); }
        }

        return found;
    }

    function saved($hidden) {
        try {
            var data = JSON.parse($hidden.val() || '{}');

            return data && typeof data === 'object' ? data : {};
        } catch (e) {
            return {};
        }
    }

    function sync($box, $hidden) {
        var data = {};

        $box.find('.infobip-variable-row').each(function () {
            var $row = mQuery(this), name = $row.attr('data-name'), source = $row.find('.infobip-variable-source').val();

            data[name] = source === 'field'
                ? {source: 'field', field: $row.find('.infobip-variable-field').val() || ''}
                : {source: 'static', value: $row.find('.infobip-variable-value').val() || ''};
        });

        $hidden.val(JSON.stringify(data));
    }

    function buildRow(name, entry, fields, labels) {
        var source = entry && entry.source === 'field' ? 'field' : 'static';
        var $row = mQuery('<div class="panel infobip-variable-row infobip-vgrid-row"></div>').attr('data-name', name);
        var $main = mQuery('<div class="panel-body infobip-vgrid-main"></div>').appendTo($row);
        var $name = mQuery('<div class="infobip-vgrid-name"><code></code></div>');
        $name.find('code').text('{{' + name + '}}');
        var $source = mQuery('<select class="form-control infobip-variable-source"></select>')
            .append(mQuery('<option></option>').val('static').text(labels.static))
            .append(mQuery('<option></option>').val('field').text(labels.field))
            .val(source);
        var $value = mQuery('<input type="text" class="form-control infobip-variable-value">').val(entry && entry.value ? entry.value : '');
        var $field = mQuery('<select class="form-control infobip-variable-field"></select>')
            .append(mQuery('<option></option>').val('').text(labels.pick));

        Object.keys(fields).forEach(function (alias) {
            $field.append(mQuery('<option></option>').val(alias).text(fields[alias]));
        });
        $field.val(entry && entry.field ? entry.field : '');

        function toggle() {
            var isField = $source.val() === 'field';
            $value.toggle(!isField);
            $field.toggle(isField);
        }
        toggle();
        $source.on('change', toggle);

        $main.append($name).append(mQuery('<div class="infobip-vgrid-value"></div>').append($source).append($value).append($field));

        return $row;
    }

    function buildHead(labels) {
        return mQuery('<div class="infobip-vgrid-head infobip-vgrid-main"></div>')
            .append(mQuery('<span class="infobip-vgrid-name"></span>').text(labels.variable))
            .append(mQuery('<span class="infobip-vgrid-value"></span>').text(labels.value));
    }

    function render($text) {
        if (!document.body.contains($text[0])) { return; }

        var $config = mQuery('#infobip-sms-config'), $hidden = mQuery('input.infobip-variables-json');
        var fields = $config.data('fields') || {}, labels = {
            static: $config.data('label-static'),
            field: $config.data('label-field'),
            pick: $config.data('label-pick'),
            variable: $config.data('label-variable'),
            value: $config.data('label-value')
        };
        var previous = saved($hidden), $anchor = $text.closest('.row');
        var $box = mQuery('#infobip-variable-rows');

        if (!$box.length) {
            $box = mQuery('<div id="infobip-variable-rows"></div>').insertAfter($anchor);
        }

        $box.empty();

        var names = placeholders($text.val());

        if (names.length) {
            var $grid = mQuery('<div class="infobip-vgrid"></div>').append(buildHead(labels)).appendTo($box);

            names.forEach(function (name) {
                $grid.append(buildRow(name, previous[name], fields, labels));
            });
        }

        $box.off('change input').on('change input', function () { sync($box, $hidden); });
        sync($box, $hidden);
    }

    // data-onload-callback convention (CoreBundle 1a.content.js): fires once when the template form opens.
    Mautic.infobipSmsTemplateInit = function (el) {
        render(mQuery(el));
    };

    Mautic.infobipSmsTemplateOnTextChange = function (el) {
        var $el = mQuery(el);

        window.clearTimeout(debounceTimer);
        debounceTimer = window.setTimeout(function () { render($el); }, DEBOUNCE_MS);
    };
})(window.Mautic, window.mQuery);
