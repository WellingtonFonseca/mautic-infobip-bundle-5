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
})(window, document);
