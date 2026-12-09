/**
 * Quince AI Feed: warstwa panelu.
 *
 * Część 1 i 2 to kopia skryptu z Quince Insight (toasty z komunikatów PrestaShopa,
 * pomiar przyklejonych pasków, nawigacja na telefonie, potwierdzenia): moduł ma
 * działać w sklepie, w którym innych modułów Quince nie ma.
 *
 * Część 3: globalny obiekt `QAF` dla ekranów modułu: `QAF.post`, `QAF.toast`, `QAF.copy`.
 * Plik ładuje się przed Alpine (oba z `defer`).
 */
(function () {
    'use strict';

    var TYPES = {
        'alert-success': 'success',
        'alert-danger':  'danger',
        'alert-warning': 'warning',
        'alert-info':    'info'
    };

    var ICONS = {
        success: 'M5.3 8.2l1.8 1.8 3.6-4.4M14.5 8A6.5 6.5 0 111.5 8a6.5 6.5 0 0113 0z',
        danger:  'M8 5v4m0 3h.01M14.5 8A6.5 6.5 0 111.5 8a6.5 6.5 0 0113 0z',
        warning: 'M8 6v3m0 2.5h.01M8.9 2.6l6 10.4a1 1 0 01-.9 1.5H2a1 1 0 01-.9-1.5l6-10.4a1 1 0 011.8 0z',
        info:    'M8 7v4m0-6.5h.01M14.5 8A6.5 6.5 0 111.5 8a6.5 6.5 0 0113 0z'
    };

    function stack() {
        var el = document.querySelector('.qc-toasts');
        if (!el) {
            el = document.createElement('div');
            el.className = 'qc-toasts';
            document.body.appendChild(el);
        }
        return el;
    }

    /**
     * Przepisuje tresc alertu PrestaShopa, zachowujac jej strukture.
     * Komunikaty bywaja wielopunktowe (lista bledow walidacji) albo zawieraja odnosnik
     * do miejsca, w ktorym trzeba cos poprawic - splaszczenie do jednego zdania gubi
     * jedno i drugie. Przepuszczamy wylacznie znaczniki z listy: alert idzie do nas
     * jako gotowy HTML, wiec wstawienie go bez filtra byloby otwarciem na wstrzykniecie.
     */
    var ALLOWED = {
        A: ['href', 'target', 'rel'],
        STRONG: [], B: [], EM: [], I: [], U: [], SMALL: [], CODE: [], BR: [],
        UL: [], OL: [], LI: [], P: [], SPAN: [], DIV: []
    };

    function sanitize(node) {
        Array.prototype.slice.call(node.childNodes).forEach(function (child) {
            if (child.nodeType === Node.TEXT_NODE) {
                return;
            }
            if (child.nodeType !== Node.ELEMENT_NODE) {
                child.remove();
                return;
            }

            var allowed = ALLOWED[child.tagName];
            if (!allowed) {
                // Znacznik odpada, ale jego tresc zostaje - inaczej zniknalby caly komunikat
                // opakowany w nieznany kontener.
                while (child.firstChild) {
                    node.insertBefore(child.firstChild, child);
                }
                child.remove();
                return;
            }

            Array.prototype.slice.call(child.attributes).forEach(function (attr) {
                if (allowed.indexOf(attr.name) === -1) {
                    child.removeAttribute(attr.name);
                }
            });

            // Odnosniki tylko na zwykle adresy - javascript: i data: wypadaja.
            var href = child.getAttribute && child.getAttribute('href');
            if (href && !/^(https?:|\/|#|mailto:)/i.test(href.trim())) {
                child.removeAttribute('href');
            }

            sanitize(child);
        });

        return node;
    }

    /**
     * @param {string|Node} message tekst albo gotowy wezel z trescia komunikatu
     */
    function toast(message, type) {
        var el = document.createElement('div');
        el.className = 'qc-toast qc-toast--' + type;
        el.setAttribute('role', type === 'danger' ? 'alert' : 'status');
        el.innerHTML =
            '<svg class="qc-toast-icon" width="16" height="16" viewBox="0 0 16 16" fill="none" ' +
            'stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">' +
            '<path d="' + ICONS[type] + '"/></svg>' +
            '<span class="qc-toast-text"></span>' +
            '<button type="button" class="qc-toast-close" aria-label="Close">&times;</button>';
        var body = el.querySelector('.qc-toast-text');
        if (typeof message === 'string') {
            body.textContent = message;
        } else {
            body.appendChild(message);
        }

        var close = function () {
            el.classList.add('is-leaving');
            setTimeout(function () { el.remove(); }, 200);
        };
        el.querySelector('.qc-toast-close').addEventListener('click', close);

        stack().appendChild(el);
        requestAnimationFrame(function () { el.classList.add('is-visible'); });

        // Bledy zostaja - uzytkownik musi je przeczytac i zwykle cos poprawic.
        if (type !== 'danger') {
            setTimeout(close, 4500);
        }
    }

    /**
     * Mierzy, jak wysoko siegaja przyklejone elementy PrestaShopa, i zapisuje wynik
     * w --qc-top-offset. Sztywna liczba nie wystarcza: na gorze siedzi czarny pasek,
     * breadcrumb i tytul strony, a ich laczna wysokosc zmienia sie z dlugoscia tytulu
     * i szerokoscia okna.
     */
    function syncTopOffset() {
        var root = document.querySelector('.qc-root');
        if (!root) {
            return;
        }

        var bottom = 0;
        document.querySelectorAll('body *').forEach(function (el) {
            if (el.closest('.qc-root')) {
                return;                        // nasze wlasne elementy nie licza sie
            }
            var pos = getComputedStyle(el).position;
            if (pos !== 'fixed' && pos !== 'sticky') {
                return;
            }
            var r = el.getBoundingClientRect();

            // Paski ukladaja sie pietrowo: czarny z wyszukiwarka stoi na top: 0,
            // bialy z tytulem strony dopiero pod nim. Warunek `top <= 4` wylapywal
            // tylko pierwszy z nich, przez co offset byl o wysokosc naglowka za maly.
            // Bierzemy najnizsza krawedz wszystkiego, co trzyma sie gornej czesci ekranu.
            if (r.height > 0 && r.top >= -2 && r.top < 240
                && r.bottom > bottom && r.bottom < window.innerHeight / 2) {
                bottom = r.bottom;
            }
        });

        document.documentElement.style.setProperty('--qc-top-offset', Math.round(bottom) + 'px');
    }

    /**
     * Mierzy, co przykleja sie do DOLU ekranu - w praktyce pasek debugowania Symfony,
     * ktory w trybie deweloperskim zaslanialby pasek akcji. Ma inna wysokosc na
     * desktopie i na telefonie, a na produkcji nie ma go wcale.
     *
     * Bez paska zostaje sam przeswit, wiec akcje nie wisza wysoko nad krawedzia.
     */
    function syncBottomOffset() {
        var GAP = 14;
        var height = 0;

        document.querySelectorAll('body *').forEach(function (el) {
            if (el.closest('.qc-root') || el.closest('.qc-toasts')) {
                return;                        // nasze elementy sie nie licza
            }
            var pos = getComputedStyle(el).position;
            if (pos !== 'fixed' && pos !== 'sticky') {
                return;
            }
            var r = el.getBoundingClientRect();
            // Przyklejone do dolnej krawedzi, o sensownej wysokosci i szerokosci
            if (r.height > 0 && r.height < 200
                && Math.abs(r.bottom - window.innerHeight) < 4
                && r.width > window.innerWidth * 0.5
                && r.height > height) {
                height = r.height;
            }
        });

        document.documentElement.style.setProperty('--qc-bottom-offset', Math.round(height + GAP) + 'px');
    }

    document.addEventListener('DOMContentLoaded', function () {
        // Dzialamy tylko na stronach Quince, zeby nie zmieniac zachowania reszty panelu.
        if (!document.querySelector('.qc-root')) {
            return;
        }

        var sync = function () { syncTopOffset(); syncBottomOffset(); };

        sync();
        window.addEventListener('resize', sync);
        // Paski doklejaja sie dopiero po przewinieciu - mierzymy ponownie.
        window.addEventListener('scroll', sync, { passive: true });
        // Pasek debugowania Symfony montuje sie asynchronicznie, juz po DOMContentLoaded.
        setTimeout(sync, 400);
        setTimeout(sync, 1500);

        document.querySelectorAll('.alert').forEach(function (alert) {
            if (alert.closest('.qc-root')) {
                return;                       // nasze wlasne alerty zostawiamy w spokoju
            }

            var type = null;
            Object.keys(TYPES).forEach(function (cls) {
                if (alert.classList.contains(cls)) {
                    type = TYPES[cls];
                }
            });
            if (!type) {
                return;
            }

            // Bierzemy cala tresc alertu - z listami bledow i odnosnikami - odrzucajac
            // wylacznie sterowanie samego alertu (przycisk zamkniecia, ikony materialowe).
            var clone = alert.cloneNode(true);
            clone.querySelectorAll('button, .close, svg, .material-icons').forEach(function (n) { n.remove(); });

            var content = document.createDocumentFragment();
            var source = clone.querySelector('.alert-text') || clone;
            while (source.firstChild) {
                content.appendChild(source.firstChild);
            }
            sanitize(content);

            if (content.textContent.trim()) {
                toast(content, type);
                alert.remove();
            }
        });
    });

    window.quinceToast = toast;
})();

/**
 * Nawigacja na telefonie.
 *
 * Ponizej 767 px lista pozycji jest schowana, a nad trescia stoi przycisk
 * z nazwa biezacej strony. Obsluga siedzi tutaj, a nie w Alpine, bo Alpine
 * laduja poszczegolne widoki, a nawigacja ma dzialac na kazdym z nich.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var toggle = document.querySelector('.qc-nav-mobile');
        var shell = document.querySelector('.qc-shell');

        if (!toggle || !shell) {
            return;
        }

        toggle.addEventListener('click', function () {
            var open = shell.classList.toggle('qc-nav-open');
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });

        // Wybor pozycji przenosi na inna strone, ale gdy ktos dotknie pozycji
        // zaplanowanej albo biezacej, nic sie nie dzieje i lista zostaje otwarta.
        // Zamkniecie po dotknieciu poza nia jest wtedy jedynym wyjsciem.
        document.addEventListener('click', function (event) {
            if (!shell.classList.contains('qc-nav-open')) {
                return;
            }

            if (!event.target.closest('#qc-sidenav') && !event.target.closest('.qc-nav-mobile')) {
                shell.classList.remove('qc-nav-open');
                toggle.setAttribute('aria-expanded', 'false');
            }
        });
    });

    /*
     * Potwierdzenie przed operacja, ktorej nie da sie cofnac.
     *
     * Natywne `confirm` zamiast wlasnego okna: blokuje wyslanie formularza bez
     * przechwytywania zdarzenia, wiec przycisk dziala tak samo, gdy skrypt sie
     * nie wczyta. Operacja bez potwierdzenia jest gorsza niz brzydkie okno.
     */
    document.addEventListener('click', function (event) {
        var el = event.target.closest('[data-qc-confirm]');

        if (el && !window.confirm(el.getAttribute('data-qc-confirm'))) {
            event.preventDefault();
        }
    });
})();

/**
 * Część 3: globalny obiekt `QAF`.
 *
 *   QAF.post(url, data, opts) -> Promise<json>  (POST JSON + token CSRF; {ok:false} = toast z błędem)
 *   QAF.toast(message, kind)                    (kind: success | danger | warning | info)
 *   QAF.copy(text)            -> Promise<bool>  (kopiowanie także w panelu po HTTP)
 *
 * Teksty komunikatów przychodzą z layoutu (`data-qaf-i18n` na `.qc-root`).
 */
window.QAF = (function () {
    'use strict';

    function root() {
        return document.querySelector('.qc-root');
    }

    function text(key, fallback) {
        var el = root();
        var map = {};

        try {
            map = JSON.parse((el && el.getAttribute('data-qaf-i18n')) || '{}');
        } catch (e) {
            map = {};
        }

        return map[key] || fallback;
    }

    function toast(message, kind) {
        var type = kind === 'error' ? 'danger' : (kind || 'info');

        if (['success', 'danger', 'warning', 'info'].indexOf(type) === -1) {
            type = 'info';
        }

        if (typeof window.quinceToast === 'function' && message) {
            window.quinceToast(String(message), type);
        }
    }

    /**
     * POST do trasy panelu. Adres z `path()` ma już `?_token=`, więc dane idą w treści
     * jako JSON. Odpowiedź zawsze ma `ok`; błąd sieci albo strona HTML zamiast JSON
     * zamieniają się w {ok:false, error} i bez `opts.quiet` pokazują toast.
     */
    function post(url, data, opts) {
        var options = opts || {};
        var el = root();

        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-Token': el ? (el.getAttribute('data-qaf-csrf') || '') : ''
            },
            body: JSON.stringify(data || {})
        }).then(function (response) {
            return response.text().then(function (body) {
                var json = null;

                try {
                    json = JSON.parse(body);
                } catch (e) {
                    json = null;
                }

                if (!json || typeof json !== 'object') {
                    json = {
                        ok: false,
                        error: response.status === 403
                            ? text('denied', 'You do not have permission to do this, or the page has expired. Reload the page and try again.')
                            : text('failed', 'Something went wrong. Reload the page and try again.')
                    };
                }

                if (typeof json.ok === 'undefined') {
                    json.ok = response.ok;
                }

                if (!json.ok && !options.quiet) {
                    toast(json.error || text('failed', 'Something went wrong. Reload the page and try again.'), 'danger');
                }

                return json;
            });
        }, function () {
            var json = { ok: false, error: text('network', 'No connection to the shop. Check your network and try again.') };

            if (!options.quiet) {
                toast(json.error, 'danger');
            }

            return json;
        });
    }

    /** `navigator.clipboard` działa tylko po HTTPS; inaczej pole tekstowe i `execCommand`. */
    function copy(value) {
        var done = function (ok) {
            toast(ok ? text('copied', 'Copied') : text('copyFailed', 'Could not copy. Select the text and copy it manually.'), ok ? 'success' : 'warning');

            return ok;
        };

        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(String(value)).then(function () {
                return done(true);
            }, function () {
                return done(fallbackCopy(value));
            });
        }

        return Promise.resolve(done(fallbackCopy(value)));
    }

    function fallbackCopy(value) {
        var area = document.createElement('textarea');
        var ok = false;

        area.value = String(value);
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.top = '-1000px';
        document.body.appendChild(area);
        area.select();

        try {
            ok = document.execCommand('copy');
        } catch (e) {
            ok = false;
        }

        area.remove();

        return ok;
    }

    return { post: post, toast: toast, copy: copy };
})();
