/**
 * The "Test connection" button and the eye of the API key field of the Infobip numbers (edit page; Resources/views/Number/_test_button.html.twig).
 * Posts to the number's test url (NumberController::testAction) and writes the answer, in a green alert (passed checks) and a red one (failed checks), below the button.
 * Delegated on the document: the list and the form are loaded by ajax, with no page load.
 */
(function (window, document) {
    'use strict';

    // The eye of the API key field: shows / hides the key (the field is a password input).
    document.addEventListener('click', function (event) {
        var eye = event.target.closest ? event.target.closest('[data-infobip-reveal]') : null;

        if (!eye) {
            return;
        }

        event.preventDefault();

        var input = eye.closest('.input-group').querySelector('input');
        var show = 'password' === input.type;
        var text = eye.getAttribute(show ? 'data-text-hide' : 'data-text-show');

        input.type = show ? 'text' : 'password';
        eye.querySelector('i').className = show ? 'ri-eye-off-line' : 'ri-eye-line';
        eye.setAttribute('title', text);
        eye.setAttribute('aria-label', text);
    });

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-infobip-test]') : null;

        if (!button) {
            return;
        }

        event.preventDefault();

        var result = document.getElementById('infobip-test-result');

        function alertBox(type, text, items) {
            var box = document.createElement('div');
            box.className = 'alert alert-' + type;

            if (text) {
                box.appendChild(document.createTextNode(text));
            }

            if (items && items.length) {
                var list = document.createElement('ul');
                items.forEach(function (item) {
                    var li = document.createElement('li');
                    // `scope:name` in the text becomes an inline <pre>, to tell the key scopes apart from the sentence.
                    item.split('`').forEach(function (part, index) {
                        if (index % 2) {
                            var pre = document.createElement('pre');
                            pre.style.cssText = 'display:inline;padding:1px 4px;margin:0';
                            pre.textContent = part;
                            li.appendChild(pre);
                        } else {
                            li.appendChild(document.createTextNode(part));
                        }
                    });
                    list.appendChild(li);
                });
                box.appendChild(list);
            }

            result.appendChild(box);
        }

        // One green alert with the checks that passed, below it one red alert with the ones that failed (empty list: no alert).
        function show(data) {
            result.className = '';
            result.innerHTML = '';

            if (data.message) {
                alertBox('danger', data.message);
            } else {
                if (data.passed && data.passed.length) {
                    alertBox('success', '', data.passed);
                }
                if (data.failed && data.failed.length) {
                    alertBox('danger', '', data.failed);
                }
            }

            if (data.badges) {
                Array.prototype.forEach.call(document.querySelectorAll('[data-infobip-perm]'), function (badge) {
                    var color = data.badges[badge.getAttribute('data-infobip-perm')] || 'gray';
                    var state = {green: 'on', red: 'off'}[color] || 'unknown';
                    var text = badge.getAttribute('data-label') + ': ' + badge.getAttribute('data-text-' + state);

                    badge.className = badge.className.replace(/\bbadge-(green|red|gray)\b/g, 'badge-' + color);
                    badge.setAttribute('title', text);
                    badge.setAttribute('aria-label', text);
                });
            }

            button.disabled = false;
        }

        button.disabled = true;
        result.className = '';
        result.innerHTML = '';
        alertBox('info', '…');

        window.fetch(button.getAttribute('data-infobip-test'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': window.mauticAjaxCsrf, 'Accept': 'application/json'}
        }).then(function (response) {
            return response.json();
        }).then(function (data) {
            show(data);
        }).catch(function () {
            show({message: 'Error'});
        });
    });

    // Enter in the phone field sends the test (the modal lives outside the edit form, so it never saves it).
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && event.target && event.target.id === 'infobip-sendtest-phone') {
            event.preventDefault();
            document.getElementById('infobip-sendtest-send').click();
        }
    });

    // "Test HSM": the modal's Send posts the phone and writes the answer (info "…", then success or error) below the modal body.
    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-infobip-sendtest]') : null;

        if (!button) {
            return;
        }

        event.preventDefault();

        var result = document.getElementById('infobip-sendtest-result');
        var body = new window.URLSearchParams();

        function show(type, text) {
            result.className = 'modal-body';
            result.innerHTML = '';
            var box = document.createElement('div');
            box.className = 'alert alert-' + type + ' mb-0';
            box.textContent = text;
            result.appendChild(box);
        }

        function done() {
            button.disabled = false;
            // Rebuilt, not restored from a copy: core's button handlers may have swapped the icon.
            button.innerHTML = '';
            button.appendChild(document.createTextNode(button.getAttribute('data-label')));
            var icon = document.createElement('i');
            icon.className = 'ri-send-plane-line';
            button.appendChild(icon);
        }

        body.append('phone', document.getElementById('infobip-sendtest-phone').value);
        button.disabled = true;
        // Loading state: the button stays "Send", disabled, its icon is the spinner.
        button.querySelector('i').className = 'ri-loader-4-line ri-spin';
        show('info', '…');

        window.fetch(button.getAttribute('data-infobip-sendtest'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': window.mauticAjaxCsrf, 'Accept': 'application/json'},
            body: body
        }).then(function (response) {
            return response.json();
        }).then(function (data) {
            show(data.ok ? 'success' : 'danger', data.message || 'Error');
            done();
        }).catch(function () {
            show('danger', 'Error');
            done();
        });
    });
})(window, document);
