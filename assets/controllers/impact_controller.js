import { Controller } from '@hotwired/stimulus';

/**
 * Confirmation d'impact : un formulaire de la bibliothèque utilisé par des
 * diplômes ne se modifie qu'avec l'accord explicite de l'utilisateur.
 *
 * La case « Je confirme… » (`[data-impact-confirm]`) de la page vaut accord
 * pour toutes les modifications envoyées depuis cette page : à la soumission,
 * on ajoute alors `confirmImpact=1` au formulaire soumis (une seule fois).
 */
export default class extends Controller {
    connect() {
        // l'accord survit au rechargement du cadre après chaque action (même page, même session)
        if (this._remembered()) {
            this.element.querySelectorAll('[data-impact-confirm], [data-impact-mirror]').forEach((box) => { box.checked = true; });
        }
        this.element.addEventListener('submit', this.onSubmit, true);
        this.element.addEventListener('change', this.onChange);
    }

    disconnect() {
        this.element.removeEventListener('submit', this.onSubmit, true);
        this.element.removeEventListener('change', this.onChange);
    }

    /** Les cases recopiées dans les modales (`[data-impact-mirror]`) restent alignées sur celle de la page. */
    onChange = (event) => {
        const el = event.target;
        if (!el.matches?.('[data-impact-confirm], [data-impact-mirror]')) return;
        this.element.querySelectorAll('[data-impact-confirm], [data-impact-mirror]').forEach((box) => { box.checked = el.checked; });
        try {
            if (el.checked) sessionStorage.setItem(this._key(), '1');
            else sessionStorage.removeItem(this._key());
        } catch { /* stockage indisponible */ }
    };

    _key() {
        return `impact-ok:${location.pathname}`;
    }

    _remembered() {
        try { return sessionStorage.getItem(this._key()) === '1'; } catch { return false; }
    }

    onSubmit = (event) => {
        const box = this.element.querySelector('[data-impact-confirm]');
        if (!box || !box.checked) return;

        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (form.querySelector('input[name="confirmImpact"]')) return;

        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'confirmImpact';
        input.value = '1';
        form.appendChild(input);
    };
}
