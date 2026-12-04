/**
 * The "Test connection" button of the Infobip numbers (list and edit page; Resources/views/Number/_test_button.html.twig).
 * Posts to the number's test url (NumberController::testAction) and writes the answer next to the button.
 * Delegated on the document: the list and the form are loaded by ajax, with no page load.
 */
(function (window, document) {
    'use strict';

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-infobip-test]') : null;

        if (!button) {
            return;
        }

        event.preventDefault();

        var result = button.parentNode.querySelector('.infobip-test__result');

        function show(ok, text) {
            result.className = 'infobip-test__result ' + (ok ? 'infobip-test__result--ok' : 'infobip-test__result--error');
            result.textContent = text;
            button.disabled = false;
        }

        button.disabled = true;
        result.className = 'infobip-test__result';
        result.textContent = '…';

        window.fetch(button.getAttribute('data-infobip-test'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': window.mauticAjaxCsrf, 'Accept': 'application/json'}
        }).then(function (response) {
            return response.json();
        }).then(function (data) {
            show(!!data.ok, data.message || '');
        }).catch(function () {
            show(false, 'Error');
        });
    });
})(window, document);
