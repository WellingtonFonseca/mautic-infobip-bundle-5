/*
 * The step-by-step log as its own tab ("Log") on Settings > Plugins > Infobip, before the change log. Core gives a plugin no tab, so
 * Resources/views/Integration/_event_log.html.twig (the 'custom' note of the first tab) marks the block with
 * data-onload-callback="mauticinfobipLogTab" and this moves it into a new tab once the modal is up. Nothing is loaded on the screen:
 * the two buttons open the download route (CSV or Excel) with the period typed in the date fields.
 */
(function (root) {
    'use strict';

    var PANE_ID = 'mauticinfobip-log-container';

    function moveToTab($, element) {
        var $block = $(element);
        var $content = $block.closest('.tab-content');
        // core draws the tab list just before the form that holds the tab content
        var $tabs = $content.closest('form').prev('ul.nav-tabs');

        if (!$content.length || !$tabs.length || $('#' + PANE_ID).length) { return false; }

        $block.find('.mauticinfobip-event-log-title').remove();

        var $tab = $('<li id="mauticinfobip-log-tab"></li>')
            .append($('<a role="tab" data-toggle="tab"></a>').attr('href', '#' + PANE_ID).text($block.attr('data-tab-label')));
        var $changelog = $tabs.children('#mauticinfobip-changelog-tab');

        if ($changelog.length) { $tab.insertBefore($changelog); } else { $tab.appendTo($tabs); }

        $('<div class="tab-pane fade bdr-w-0"></div>').attr('id', PANE_ID).append($block).appendTo($content);

        bindDownload($, $block);

        return true;
    }

    function bindDownload($, $block) {
        var query = function () {
            var params = [];

            $block.find('[data-log-filter]').each(function () {
                var value = $.trim($(this).val());

                if (value !== '') { params.push($(this).attr('data-log-filter') + '=' + encodeURIComponent(value)); }
            });

            return params.join('&');
        };

        $block.on('click', '[data-log-download]', function (event) {
            event.preventDefault();
            var url = $block.attr('data-download-url') + '?format=' + $(this).attr('data-log-download') + (query() ? '&' + query() : '');
            var $error = $block.find('.mauticinfobip-log-error');

            if (!$error.length) { $error = $('<p class="text-danger mauticinfobip-log-error"></p>').appendTo($block); }

            $error.text('');

            // a refused period (a date that does not parse) must show an error here instead of leaving the screen
            root.fetch(url, {credentials: 'same-origin'}).then(function (response) {
                if (!response.ok) {
                    return response.text().then(function (text) {
                        $error.text(response.status === 400 ? text : response.status + ' ' + response.statusText);
                    });
                }

                var disposition = response.headers.get('Content-Disposition') || '';

                // an expired session answers with the login page (a redirect, 200 OK): never saved as the log file
                if (response.redirected || disposition.indexOf('attachment') === -1) {
                    $error.text($block.attr(response.redirected ? 'data-msg-session' : 'data-msg-nofile'));

                    return;
                }

                var match = /filename="([^"]+)"/.exec(disposition);

                return response.blob().then(function (blob) {
                    var link = root.document.createElement('a');

                    link.href = root.URL.createObjectURL(blob);
                    link.download = match ? match[1] : 'infobip-log';
                    root.document.body.appendChild(link);
                    link.click();
                    root.document.body.removeChild(link);
                    root.setTimeout(function () { root.URL.revokeObjectURL(link.href); }, 1000);
                });
            }).catch(function (error) {
                $error.text(String(error));
            });
        });
    }

    root.Mautic.mauticinfobipLogTab = function (element) { moveToTab(root.mQuery, element); };
}(window));
