/**
 * Quince AI Feed: komponenty Alpine ekranów (`x-data="QAFScreens.<nazwa>({...})"`).
 *
 * Dane startowe przychodzą z szablonu jako JSON, zapisy idą przez `QAF.post`
 * (panel.js). Teksty są tłumaczone w szablonach; tu tylko komunikaty z serwera.
 */
window.QAFScreens = (function () {
    'use strict';

    function reload(url) {
        window.location.href = url || window.location.href;
    }

    /** Nowy feed: kraj, język, waluta, format, kopia ustawień z istniejącego feedu. */
    function newFeed(cfg) {
        return {
            busy: false,
            form: {
                country: cfg.defaults.country || '',
                id_lang: cfg.defaults.id_lang || 0,
                id_currency: cfg.defaults.id_currency || 0,
                format: 'jsonl',
                copy_from: cfg.defaults.copy_from || 0
            },

            exists: function () {
                return (cfg.existing || []).indexOf(this.form.country + '-' + this.form.id_lang + '-' + this.form.id_currency) !== -1;
            },

            create: function () {
                var self = this;

                this.busy = true;
                QAF.post(cfg.createUrl, this.form).then(function (r) {
                    self.busy = false;

                    if (r.ok) {
                        reload(r.redirect);
                    }
                });
            }
        };
    }

    /**
     * Przegląd feedu: budowa pliku z paskiem postępu (start, potem kolejne paczki),
     * stan feedu, format i nowy adres.
     */
    function feedOverview(cfg) {
        return {
            running: false,
            offset: cfg.offset || 0,
            total: cfg.total || 0,
            percent: 0,
            format: cfg.format,
            url: cfg.url,

            init: function () {
                // Budowa zaczęta wcześniej (inna karta, przerwane odświeżenie): panel ją dokończy.
                if (cfg.building) {
                    this.running = true;
                    this.step(false);
                }
            },

            build: function (activate) {
                var self = this;

                this.running = true;
                this.percent = 0;
                QAF.post(cfg.startUrl, { feed: cfg.feed }).then(function (r) {
                    if (!r.ok) {
                        self.running = false;

                        return;
                    }

                    self.apply(r.build);
                    self.step(activate);
                });
            },

            step: function (activate) {
                var self = this;

                QAF.post(cfg.stepUrl, { feed: cfg.feed }).then(function (r) {
                    if (!r.ok) {
                        self.running = false;

                        return;
                    }

                    self.apply(r.build);

                    if (!r.build.done) {
                        self.step(activate);

                        return;
                    }

                    if (activate) {
                        QAF.post(cfg.actionUrl, { feed: cfg.feed, action: 'activate' }).then(function () {
                            reload();
                        });
                    } else {
                        reload();
                    }
                });
            },

            apply: function (build) {
                this.offset = build.offset;
                this.total = build.total;
                this.percent = build.percent;
            },

            act: function (action) {
                QAF.post(cfg.actionUrl, { feed: cfg.feed, action: action }).then(function (r) {
                    if (r.ok) {
                        reload();
                    }
                });
            },

            setFormat: function (format) {
                var self = this;

                if (format === this.format) {
                    return;
                }

                QAF.post(cfg.actionUrl, { feed: cfg.feed, action: 'format', format: format }).then(function (r) {
                    if (r.ok) {
                        self.format = format;
                        QAF.toast(r.message, 'success');
                    }
                });
            },

            newKey: function () {
                var self = this;

                if (!window.confirm(cfg.confirmKey)) {
                    return;
                }

                QAF.post(cfg.actionUrl, { feed: cfg.feed, action: 'new_key' }).then(function (r) {
                    if (r.ok) {
                        self.url = r.url;
                        QAF.toast(r.message, 'success');
                    }
                });
            }
        };
    }

    /** Co trafia do feedu: filtry, licznik pozycji przeliczany na serwerze, zapis. */
    function filters(cfg) {
        var timer = null;

        return {
            open: '',
            f: JSON.parse(JSON.stringify(cfg.filters)),
            count: cfg.count,
            names: cfg.excludedNames || {},
            excludeId: '',
            saved: true,
            busy: false,

            changed: function () {
                var self = this;

                this.saved = false;
                clearTimeout(timer);
                timer = setTimeout(function () {
                    QAF.post(cfg.url, { feed: cfg.feed, filters: self.f, preview: true }, { quiet: true }).then(function (r) {
                        if (r.ok) {
                            self.count = r.count;
                        }
                    });
                }, 400);
            },

            active: function () {
                var t = cfg.i18n;
                var out = [];

                if (this.f.categories.length) {
                    out.push((this.f.categories_mode === 'include' ? t.only : t.except).replace('%count%', this.f.categories.length) + ' ' + t.categories);
                }

                if (this.f.manufacturers.length) {
                    out.push((this.f.manufacturers_mode === 'include' ? t.only : t.except).replace('%count%', this.f.manufacturers.length) + ' ' + t.manufacturers);
                }

                if (this.f.skip_out_of_stock) {
                    out.push(t.stock.replace('%count%', this.f.min_stock));
                }

                if (this.f.excluded_products.length) {
                    out.push((this.f.excluded_products.length === 1 ? t.excludedOne : t.excludedMany).replace('%count%', this.f.excluded_products.length));
                }

                return out;
            },

            addExcluded: function () {
                var id = parseInt(this.excludeId, 10);

                if (id > 0 && this.f.excluded_products.indexOf(id) === -1) {
                    this.f.excluded_products.push(id);
                    this.changed();
                }

                this.excludeId = '';
            },

            save: function () {
                var self = this;

                this.busy = true;
                QAF.post(cfg.url, { feed: cfg.feed, filters: this.f }).then(function (r) {
                    self.busy = false;

                    if (r.ok) {
                        self.saved = true;
                        self.count = r.count;
                        QAF.toast(r.message, 'success');
                    }
                });
            }
        };
    }

    /** Mapowanie: jeden zapis całego formularza. */
    function mapping(cfg) {
        var m = JSON.parse(JSON.stringify(cfg.mapping));

        if (!m.image_type && cfg.defaultImage) {
            m.image_type = cfg.defaultImage;
        }

        return {
            m: m,
            busy: false,

            save: function () {
                var self = this;

                this.busy = true;
                QAF.post(cfg.url, { feed: cfg.feed, mapping: this.m }).then(function (r) {
                    self.busy = false;

                    if (r.ok) {
                        QAF.toast(r.message, 'success');
                    }
                });
            }
        };
    }

    /** Produkty: zaznaczanie na stronie, wykluczenie z feedu i przywrócenie. */
    function products(cfg) {
        return {
            selected: {},
            expanded: null,
            busy: false,

            ids: function () {
                var self = this;

                return Object.keys(this.selected).filter(function (k) {
                    return self.selected[k];
                }).map(Number);
            },

            count: function () {
                return this.ids().length;
            },

            pageAll: function () {
                var self = this;

                return cfg.pageIds.length > 0 && cfg.pageIds.every(function (id) {
                    return self.selected[id];
                });
            },

            setPage: function (on) {
                var self = this;
                var next = {};

                if (on) {
                    cfg.pageIds.forEach(function (id) {
                        next[id] = true;
                    });
                }

                self.selected = next;
            },

            run: function (action) {
                var self = this;

                this.busy = true;
                QAF.post(cfg.url, { feed: cfg.feed, action: action, ids: this.ids() }).then(function (r) {
                    self.busy = false;

                    if (r.ok) {
                        QAF.toast(r.message, 'success');
                        setTimeout(reload, 900);
                    }
                });
            }
        };
    }

    /** Ustawienia: nazwa sprzedawcy, przerwa między budowami, linia crona. */
    function settings(cfg) {
        return {
            sellerName: cfg.sellerName,
            interval: cfg.interval,
            busy: false,

            line: function () {
                var hours = parseInt(this.interval, 10) || 6;

                return (hours >= 24 ? '0 3 * * *' : '0 */' + hours + ' * * *') + ' curl -s "' + cfg.cronUrl + '" > /dev/null';
            },

            save: function () {
                var self = this;

                this.busy = true;
                QAF.post(cfg.url, { seller_name: this.sellerName, interval: this.interval }).then(function (r) {
                    self.busy = false;

                    if (r.ok) {
                        QAF.toast(r.message, 'success');
                    }
                });
            }
        };
    }

    return {
        newFeed: newFeed,
        feedOverview: feedOverview,
        filters: filters,
        mapping: mapping,
        products: products,
        settings: settings
    };
})();
