(function () {
    var body = document.body;
    var sidebarToggle = document.getElementById('sidebar-toggle');
    var sidebarOpen = document.getElementById('sidebar-open');

    function isMobile() {
        return window.matchMedia('(max-width: 920px)').matches;
    }

    function applySavedSidebarState() {
        var saved = localStorage.getItem('sidebarCollapsed') === '1';
        if (!isMobile() && saved) {
            body.classList.add('sidebar-collapsed');
        }
    }

    applySavedSidebarState();

    function describeSidebarToggle() {
        var collapsed = body.classList.contains('sidebar-collapsed');
        var label = collapsed ? 'Expand menu' : 'Collapse menu';
        sidebarToggle.setAttribute('aria-pressed', collapsed ? 'true' : 'false');
        sidebarToggle.setAttribute('aria-label', label);
        sidebarToggle.title = label;
        sidebarToggle.querySelector('i').className = collapsed ? 'fa-solid fa-angles-right' : 'fa-solid fa-angles-left';
    }

    function setMobileMenu(open) {
        var wasOpen = body.classList.contains('sidebar-mobile-open');
        body.classList.toggle('sidebar-mobile-open', open);
        if (sidebarOpen) {
            sidebarOpen.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        if (open) {
            document.querySelector('.sidebar a').focus();
        } else if (wasOpen && sidebarOpen) {
            sidebarOpen.focus();
        }
    }

    if (sidebarToggle) {
        sidebarToggle.addEventListener('click', function () {
            body.classList.toggle('sidebar-collapsed');
            localStorage.setItem('sidebarCollapsed', body.classList.contains('sidebar-collapsed') ? '1' : '0');
            describeSidebarToggle();
        });
        describeSidebarToggle();
    }

    if (sidebarOpen) {
        sidebarOpen.addEventListener('click', function () {
            setMobileMenu(true);
        });
    }

    document.addEventListener('click', function (event) {
        var confirmTarget = event.target.closest('[data-confirm]');
        if (confirmTarget) {
            var msg = confirmTarget.getAttribute('data-confirm') || 'Are you sure?';
            if (!window.confirm(msg)) {
                event.preventDefault();
                return;
            }
        }

        var modalOpener = event.target.closest('[data-modal-open]');
        if (modalOpener) {
            var dialog = document.getElementById(modalOpener.getAttribute('data-modal-open'));
            if (dialog) {
                dialog.classList.add('open');
            }
        }
        var modalCloser = event.target.closest('[data-modal-close]') || (event.target.matches('.modal-backdrop') ? event.target : null);
        if (modalCloser) {
            modalCloser.closest('.modal-backdrop').classList.remove('open');
        }

        var closeTarget = event.target.closest('[data-sidebar-close]');
        if (closeTarget) {
            setMobileMenu(false);
        }

        var navLink = event.target.closest('.sidebar a');
        if (navLink && isMobile()) {
            body.classList.remove('sidebar-mobile-open');
        }

        var submenuToggle = event.target.closest('[data-submenu-toggle]');
        if (submenuToggle) {
            if (!body.classList.contains('sidebar-collapsed') || isMobile()) {
                var group = submenuToggle.closest('.menu-group');
                if (group) {
                    var opened = group.classList.toggle('open');
                    submenuToggle.setAttribute('aria-expanded', opened ? 'true' : 'false');
                }
            }
        }
    });

    /* One press, one record: the button stays off until the next page arrives. */
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (event.defaultPrevented || form.method !== 'post') {
            return;
        }
        if (form.dataset.sending) {
            event.preventDefault();
            return;
        }
        form.dataset.sending = '1';
        form.querySelectorAll('button[type="submit"]').forEach(function (button) {
            button.setAttribute('aria-disabled', 'true');
        });
    });
    window.addEventListener('pageshow', function () {
        document.querySelectorAll('form[data-sending]').forEach(function (form) {
            delete form.dataset.sending;
            form.querySelectorAll('button[type="submit"]').forEach(function (button) {
                button.removeAttribute('aria-disabled');
            });
        });
    });

    window.addEventListener('resize', function () {
        if (!isMobile()) {
            body.classList.remove('sidebar-mobile-open');
            applySavedSidebarState();
        }
    });

    var clockEl = document.getElementById('live-clock');
    if (clockEl) {
        var renderClock = function () {
            var now = new Date();
            var formatted = now.toLocaleString(undefined, {
                weekday: 'short',
                year: 'numeric',
                month: 'short',
                day: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit'
            });
            clockEl.textContent = formatted;
        };
        renderClock();
        window.setInterval(renderClock, 1000);
    }

    /* Every pop-up form in the modules shares .modal-backdrop and opens by gaining the class "open". */
    var FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), summary';
    var returnFocus = null;

    function openDialog() {
        return document.querySelector('.modal-backdrop.open');
    }

    function visibleControls(container) {
        return Array.prototype.filter.call(container.querySelectorAll(FOCUSABLE), function (el) {
            return el.offsetParent !== null;
        });
    }

    document.querySelectorAll('.modal-backdrop').forEach(function (backdrop, index) {
        var card = backdrop.querySelector('.modal-card') || backdrop.firstElementChild;
        var title = backdrop.querySelector('h1, h2, h3');
        if (!card) {
            return;
        }
        card.setAttribute('role', 'dialog');
        card.setAttribute('aria-modal', 'true');
        if (title) {
            title.id = title.id || 'dialog-title-' + index;
            card.setAttribute('aria-labelledby', title.id);
        }

        var wasOpen = false;
        new MutationObserver(function () {
            var isOpen = backdrop.classList.contains('open');
            if (isOpen === wasOpen) {
                return;
            }
            wasOpen = isOpen;
            if (isOpen) {
                returnFocus = document.activeElement;
                var field = card.querySelector('input:not([type="hidden"]):not([disabled]), select, textarea') || visibleControls(card)[0];
                if (field) {
                    field.focus();
                }
            } else if (returnFocus && !openDialog()) {
                returnFocus.focus();
            }
        }).observe(backdrop, { attributes: true, attributeFilter: ['class'] });
    });

    document.addEventListener('keydown', function (event) {
        var dialog = openDialog();
        if (event.key === 'Escape') {
            if (dialog) {
                dialog.classList.remove('open');
            } else if (body.classList.contains('sidebar-mobile-open')) {
                setMobileMenu(false);
            }
            return;
        }
        if (event.key !== 'Tab' || !dialog) {
            return;
        }
        var controls = visibleControls(dialog);
        var first = controls[0];
        var last = controls[controls.length - 1];
        if (!first) {
            return;
        }
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });

    /* Give each field its visible label, and each icon-only control the words in its tooltip. */
    document.querySelectorAll('.field > label:not([for])').forEach(function (label, index) {
        var control = label.parentElement.querySelector('input:not([type="hidden"]), select, textarea');
        if (control && !label.contains(control)) {
            control.id = control.id || 'field-' + index;
            label.htmlFor = control.id;
        }
    });
    document.querySelectorAll('button[title]:not([aria-label]), a[title]:not([aria-label])').forEach(function (el) {
        if (el.textContent.trim() === '') {
            el.setAttribute('aria-label', el.title);
        }
    });
    document.querySelectorAll('i[class*="fa-"]').forEach(function (icon) {
        icon.setAttribute('aria-hidden', 'true');
    });
})();
