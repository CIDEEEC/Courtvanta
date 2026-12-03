// Courtvanta - small UI helpers (vanilla JavaScript)

document.addEventListener('DOMContentLoaded', function () {

    // 1) mobile menu toggle
    var toggle = document.querySelector('.nav-toggle');
    var nav = document.querySelector('.main-nav');
    if (toggle && nav) {
        toggle.addEventListener('click', function () {
            var isOpen = nav.classList.toggle('open');
            toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        });
    }

    // 2) ask before destructive actions: <form data-confirm="Are you sure?">
    document.querySelectorAll('form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!confirm(form.dataset.confirm)) {
                event.preventDefault();
            }
        });
    });

    // 3) tabs: <button class="tab" data-tab="panelId">
    //    One listener on the page handles every tab, so tabs that are swapped in
    //    later (the shuffled homepage section) keep working too.
    document.addEventListener('click', function (event) {
        var tab = event.target.closest('.tabs .tab[data-tab]');
        if (!tab) {
            return;
        }
        tab.closest('.tabs').querySelectorAll('.tab[data-tab]').forEach(function (other) {
            other.classList.remove('active');
            other.setAttribute('aria-selected', 'false');
            var otherPanel = document.getElementById(other.dataset.tab);
            if (otherPanel) {
                otherPanel.hidden = true;
            }
        });
        tab.classList.add('active');
        tab.setAttribute('aria-selected', 'true');
        var panel = document.getElementById(tab.dataset.tab);
        if (panel) {
            panel.hidden = false;
        }
    });

    // 4) live total: <select data-price="250" data-total="#totalId">
    document.querySelectorAll('[data-price]').forEach(function (input) {
        var output = document.querySelector(input.dataset.total);
        function updateTotal() {
            var total = parseFloat(input.dataset.price) * parseInt(input.value, 10);
            output.textContent = '₱' + total.toLocaleString('en-PH', { minimumFractionDigits: 2 });
        }
        input.addEventListener('change', updateTotal);
        updateTotal();
    });

    // 5) end time label on booking page: <select id="hours" data-start="9">
    var hours = document.getElementById('hours');
    var endLabel = document.getElementById('endTime');
    if (hours && endLabel) {
        var updateEnd = function () {
            var end = parseInt(hours.dataset.start, 10) + parseInt(hours.value, 10);
            var suffix = end >= 12 && end < 24 ? 'PM' : 'AM';
            var hour12 = end % 12 === 0 ? 12 : end % 12;
            endLabel.textContent = hour12 + ':00 ' + suffix;
        };
        hours.addEventListener('change', updateEnd);
        updateEnd();
    }

    // 6) image preview before upload: <input type="file" data-preview="#imgId">
    document.querySelectorAll('input[type=file][data-preview]').forEach(function (input) {
        input.addEventListener('change', function () {
            var preview = document.querySelector(input.dataset.preview);
            if (input.files && input.files[0] && preview) {
                preview.src = URL.createObjectURL(input.files[0]);
            }
        });
    });

    // 7) password confirmation check
    var confirmField = document.getElementById('confirm_password');
    var passwordField = document.getElementById('password');
    if (confirmField && passwordField) {
        var checkMatch = function () {
            confirmField.setCustomValidity(
                confirmField.value !== passwordField.value ? 'Passwords do not match.' : ''
            );
        };
        confirmField.addEventListener('input', checkMatch);
        passwordField.addEventListener('input', checkMatch);
    }

    // 8) fade sections in while scrolling: <section data-reveal>
    var revealItems = document.querySelectorAll('[data-reveal]');
    if ('IntersectionObserver' in window) {
        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    entry.target.classList.add('visible');
                    observer.unobserve(entry.target);
                }
            });
        }, { threshold: 0.12 });
        revealItems.forEach(function (item) {
            item.classList.add('reveal');
            observer.observe(item);
        });
    }

    // 8b) upload as soon as a file is picked: <input type="file" data-autosubmit>
    document.querySelectorAll('input[type=file][data-autosubmit]').forEach(function (input) {
        input.addEventListener('change', function () {
            if (input.files && input.files.length) {
                input.form.submit();
            }
        });
    });

    // 8c) "Venues players love" reshuffles every 5 minutes on the server.
    //     When the current 5 minutes are up, load the page again in the background
    //     and swap only that grid, so the visitor does not lose their place.
    //     The same happens for the "Partner venues" logos in the hero.
    var shuffledIds = ['featuredVenues', 'partnerLogos', 'liveShuffle'].filter(function (id) {
        return document.getElementById(id);
    });
    if (shuffledIds.length && window.fetch && window.DOMParser) {
        var refreshShuffled = function () {
            fetch(window.location.href, { credentials: 'same-origin' })
                .then(function (response) { return response.text(); })
                .then(function (html) {
                    var freshPage = new DOMParser().parseFromString(html, 'text/html');
                    var nextIn = 300;
                    shuffledIds.forEach(function (id) {
                        var current = document.getElementById(id);
                        var fresh = freshPage.getElementById(id);
                        if (!current || !fresh) {
                            return;
                        }
                        nextIn = parseInt(fresh.dataset.refreshIn, 10) || 300;
                        current.classList.add('shuffle-swap');
                        setTimeout(function () {
                            current.innerHTML = fresh.innerHTML;
                            current.classList.remove('shuffle-swap');
                        }, 300);
                    });
                    setTimeout(refreshShuffled, (nextIn + 2) * 1000);
                })
                .catch(function () { /* offline or server busy: keep the current set */ });
        };
        var firstIn = parseInt(document.getElementById(shuffledIds[0]).dataset.refreshIn, 10) || 300;
        setTimeout(refreshShuffled, (firstIn + 2) * 1000);
    }

    // 8d) "Open 24 hours" switch hides the opening / closing times: <input data-toggle-hours="#rowId">
    document.querySelectorAll('[data-toggle-hours]').forEach(function (box) {
        var row = document.querySelector(box.dataset.toggleHours);
        var update = function () {
            row.hidden = box.checked;
            row.querySelectorAll('input').forEach(function (input) {
                input.required = !box.checked;
            });
        };
        box.addEventListener('change', update);
        update();
    });

    // 8e) show a block only for one radio choice:
    //     <input type="radio" value="First" data-show-target="#rowId" data-show-when="First">
    document.querySelectorAll('input[type=radio][data-show-target]').forEach(function (radio) {
        var target = document.querySelector(radio.dataset.showTarget);
        if (!target) {
            return;
        }
        var update = function () {
            var checked = document.querySelector('input[name="' + radio.name + '"]:checked');
            var show = checked && checked.value === radio.dataset.showWhen;
            target.hidden = !show;
            target.querySelectorAll('input, textarea').forEach(function (field) {
                field.required = !!show;
            });
        };
        radio.addEventListener('change', update);
        update();
    });

    // 9) show / hide password: <button data-toggle-password="#password">
    document.querySelectorAll('[data-toggle-password]').forEach(function (button) {
        var field = document.querySelector(button.dataset.togglePassword);
        button.addEventListener('click', function () {
            var hidden = field.type === 'password';
            field.type = hidden ? 'text' : 'password';
            button.textContent = hidden ? 'Hide' : 'Show';
            button.setAttribute('aria-label', hidden ? 'Hide password' : 'Show password');
        });
    });

    // 10) date picker on venue page: changing the date reloads with ?date=
    var datePicker = document.getElementById('datePicker');
    if (datePicker) {
        datePicker.addEventListener('change', function () {
            datePicker.form.submit();
        });
    }
});
