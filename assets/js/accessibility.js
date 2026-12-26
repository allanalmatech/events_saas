/* Accessibility options, shared by public pages and the app. Runs in the head so choices apply before the first paint. */
(function () {
    var KEY = 'accessibility';
    var root = document.documentElement;
    var SWITCHES = ['contrast', 'motion', 'font', 'links'];
    var saved = {};

    try {
        saved = JSON.parse(localStorage.getItem(KEY)) || {};
    } catch (error) {
        saved = {};
    }

    function apply() {
        root.classList.toggle('a11y-text-large', saved.text === 'large');
        root.classList.toggle('a11y-text-larger', saved.text === 'larger');
        SWITCHES.forEach(function (name) {
            root.classList.toggle('a11y-' + name, saved[name] === true);
        });
    }

    function save() {
        apply();
        try {
            localStorage.setItem(KEY, JSON.stringify(saved));
        } catch (error) {
            /* Private browsing: the choice still holds for this page. */
        }
    }

    apply();

    document.addEventListener('DOMContentLoaded', function () {
        var panel = document.getElementById('accessibility-panel');

        function showChoices() {
            panel.querySelectorAll('[data-a11y]').forEach(function (input) {
                var name = input.getAttribute('data-a11y');
                input.checked = name === 'text' ? input.value === (saved.text || 'normal') : saved[name] === true;
            });
        }

        if (panel) {
            showChoices();
            panel.addEventListener('change', function (event) {
                var name = event.target.getAttribute('data-a11y');
                if (!name) {
                    return;
                }
                saved[name] = name === 'text' ? event.target.value : event.target.checked;
                save();
            });
            panel.querySelector('[data-a11y-reset]').addEventListener('click', function () {
                saved = {};
                save();
                showChoices();
            });
            panel.addEventListener('click', function (event) {
                if (event.target === panel) {
                    panel.close();
                }
            });
        }

        document.addEventListener('click', function (event) {
            if (panel && event.target.closest('[data-a11y-open]')) {
                panel.showModal();
            }
            var demo = event.target.closest('[data-fill-email]');
            if (demo) {
                document.getElementById('email').value = demo.getAttribute('data-fill-email');
                document.getElementById('password').value = demo.getAttribute('data-fill-password');
            }
        });

        document.querySelectorAll('[data-show-password]').forEach(function (box) {
            box.addEventListener('change', function () {
                document.getElementById(box.getAttribute('data-show-password')).type = box.checked ? 'text' : 'password';
            });
        });
    });
})();
