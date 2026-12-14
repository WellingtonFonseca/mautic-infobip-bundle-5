/**
 * The "Sobre" block of the plugin as the FIRST tab on Settings > Plugins > Infobip. Core gives a plugin no way to add a tab, so
 * Resources/views/Integration/_about.html.twig (the 'custom' note of the first tab) marks the block with data-onload-callback and
 * this moves it into a new tab, put before the others and made the active one, once the modal is up. The classes are set by hand
 * (not .tab('show')) so the result does not depend on the fade timing. Without the script the block stays under the first tab's fields.
 */
(function (window) {
    'use strict';

    var Mautic = window.Mautic;
    var PANE_ID = 'mauticinfobip-about-container';

    Mautic.mauticinfobipAboutTab = function (element) {
        var $ = window.mQuery;
        var $block = $(element);
        var $content = $block.closest('.tab-content');
        // core draws the tab list just before the form that holds the tab content
        var $tabs = $content.closest('form').prev('ul.nav-tabs');

        if (!$content.length || !$tabs.length || $('#' + PANE_ID).length) {
            return;
        }

        // a save that failed re-draws the modal on its first tab (where the errors are): "Sobre" is then added without being active
        var failed = $content.find('.has-error').length > 0;

        if (!failed) {
            $tabs.children('li').removeClass('active');
            $content.children('.tab-pane').removeClass('in active');
        }

        $('<li id="mauticinfobip-about-tab"' + (failed ? '' : ' class="active"') + '></li>')
            .append($('<a role="tab" data-toggle="tab"></a>').attr('href', '#' + PANE_ID).text($block.attr('data-tab-label')))
            .prependTo($tabs);

        $('<div class="tab-pane fade' + (failed ? '' : ' in active') + ' bdr-w-0"></div>').attr('id', PANE_ID).append($block).prependTo($content);
    };
}(window));
