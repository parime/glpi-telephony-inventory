/*
 * -------------------------------------------------------------------------
 * Telephony inventory for GLPI
 * Copyright (C) 2026 Vincent GUILLOTTE
 * https://github.com/parime/glpi-telephony-inventory
 * -------------------------------------------------------------------------
 * LICENSE
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version. See LICENSE for the full text.
 * -------------------------------------------------------------------------
 */

/*
 * Accessibilité (#97), sur les seules pages du plugin (voir setup.php) :
 * - texte d'aide relié au champ qui le précède (WCAG 1.3.1) ;
 * - champ refusé, par le navigateur ou par le serveur (attribut data-telephonyinventory-errors du
 *   formulaire) : aria-invalid et message écrit dessous, relié au champ ; l'onglet qui le contient
 *   s'ouvre (WCAG 3.3.1) ;
 * - tableau qui défile sans rien contenir d'atteignable : atteint au clavier (WCAG 2.1.1).
 */
(function () {
    'use strict';

    const errors = new WeakMap();
    let nextId = 0;

    // Une liste select2 cache le champ d'origine : l'élément qui a le focus reçoit les mêmes attributs.
    const focusTargets = function (field) {
        const next = field.nextElementSibling;
        const selection = next === null ? null : next.querySelector('.select2-selection');
        return selection === null ? [field] : [field, selection];
    };
    const describe = function (field, node, add) {
        if (node.id === '') {
            nextId += 1;
            node.id = 'telephonyinventory-text-' + String(nextId);
        }
        focusTargets(field).forEach(function (target) {
            const ids = new Set((target.getAttribute('aria-describedby') || '').split(' ').filter(Boolean));
            if (add) {
                ids.add(node.id);
            } else {
                ids.delete(node.id);
            }
            target.setAttribute('aria-describedby', Array.from(ids).join(' '));
        });
    };

    const fieldSelector = ':is(select, textarea, input:not([type="hidden"])):not(.select2-search__field)';
    const linkHint = function (hint) {
        const fields = hint.parentElement.querySelectorAll(fieldSelector);
        // Plusieurs champs : le gabarit relie lui-même l'aide au groupe, rien n'est deviné.
        if (fields.length === 1) {
            describe(fields[0], hint, true);
        }
    };

    const clearError = function (field) {
        const message = errors.get(field);
        describe(field, message, false);
        message.remove();
        errors.delete(field);
        field.classList.remove('is-invalid');
        field.removeAttribute('aria-invalid');
    };
    const showError = function (field, text) {
        let message = errors.get(field);
        if (message === undefined) {
            message = document.createElement('div');
            message.className = 'small text-danger mt-1';
            (field.closest('.input-group') || field).insertAdjacentElement('afterend', message);
            errors.set(field, message);
            describe(field, message, true);
            field.classList.add('is-invalid');
            field.setAttribute('aria-invalid', 'true');
        }
        message.textContent = text;
    };
    // Forme refusée (attribut pattern) : le navigateur ne dit pas laquelle il attend, le gabarit si.
    const reason = function (field) {
        return (field.validity.patternMismatch && field.dataset.telephonyinventoryFormat) || field.validationMessage;
    };
    // Le navigateur ne peut pas donner le focus à un champ d'un onglet fermé : l'envoi échouait sans rien dire.
    const reveal = function (field) {
        const pane = field.closest('.tab-pane:not(.active)');
        if (pane === null) {
            field.focus();
            return;
        }
        const tab = document.getElementById(pane.getAttribute('aria-labelledby'));
        tab.addEventListener('shown.bs.tab', function () { field.focus(); }, {once: true});
        tab.click();
    };

    const watchErrors = function () {
        let revealing = false;
        // « invalid » ne remonte pas : écouté à la descente.
        document.addEventListener('invalid', function (event) {
            const field = event.target;
            if (field.closest('.page-body') === null) {
                return;
            }
            showError(field, reason(field));
            if (!revealing) {
                // Le premier champ refusé seulement.
                revealing = true;
                window.setTimeout(function () { revealing = false; }, 0);
                if (field.closest('.tab-pane:not(.active)') !== null) {
                    reveal(field);
                }
            }
        }, true);
        document.addEventListener('input', function (event) {
            const field = event.target;
            if (!errors.has(field)) {
                return;
            }
            if (field.validity.valid) {
                clearError(field);
            } else {
                showError(field, reason(field));
            }
        });
        document.querySelectorAll('form[data-telephonyinventory-errors]').forEach(function (form) {
            const refused = Object.entries(JSON.parse(form.dataset.telephonyinventoryErrors)).map(function (entry) {
                const field = form.elements.namedItem(entry[0]);
                showError(field, entry[1]);
                return field;
            });
            if (refused.length > 0) {
                reveal(refused[0]);
            }
        });
    };

    const focusable = 'a[href], button:not([disabled]), input:not([type="hidden"]):not([disabled])';
    const setScroller = function (box) {
        const scrolls = box.scrollWidth > box.clientWidth + 1 && box.querySelector(focusable) === null;
        if (scrolls) {
            box.setAttribute('tabindex', '0');
            box.setAttribute('role', 'region');
            box.setAttribute('aria-label', box.querySelector('table').getAttribute('aria-label'));
        } else {
            ['tabindex', 'role', 'aria-label'].forEach(function (name) { box.removeAttribute(name); });
        }
    };
    const setScrollers = function () {
        document.querySelectorAll('.page-body .table-responsive').forEach(setScroller);
    };

    window.addEventListener('load', function () {
        document.querySelectorAll('.page-body .form-hint').forEach(linkHint);
        watchErrors();
        setScrollers();
        window.addEventListener('resize', setScrollers);
    });
})();
