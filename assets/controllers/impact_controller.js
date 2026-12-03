import { Controller } from '@hotwired/stimulus';

/**
 * Confirmation d'impact : un formulaire utilisé par des formations ne se modifie qu'avec
 * l'accord explicite de l'utilisateur, donné AVANT toute modification.
 *
 * La case « Je confirme… » (`[data-impact-confirm]`) de la page vaut accord pour toutes les
 * modifications envoyées depuis cette page. Tant qu'elle n'est pas cochée, toute tentative de
 * modification est arrêtée et la page défile jusqu'à la case, mise en évidence :
 *  - saisie dans un champ, case à cocher, liste déroulante ou bouton d'un formulaire de la page ;
 *  - envoi d'un formulaire (bouton, Entrée, enregistrement automatique) ;
 *  - bouton marqué `[data-impact-gate]` (ouvrir une modale d'ajout, renommer un onglet…)
 *    et poignée de glisser-déposer (`.drag-handle`).
 * Ce qui ne modifie pas le formulaire (aperçu, suppression du type, recherche d'icône) est
 * marqué `[data-impact-free]`. Une fois la case cochée, `confirmImpact=1` est ajouté à chaque
 * formulaire envoyé ; l'accord est gardé pour la session, par clé (`data-form-key` : un
 * formulaire, ou une version de diplôme pour toutes ses étapes).
 */
export default class extends Controller {
    connect() {
        this.applyRemembered();
        // rafraîchissement par morphing après chaque enregistrement : le contrôleur reste
        // connecté mais le HTML du serveur décoche la case → on remet l'accord de la session
        document.addEventListener('turbo:morph', this.applyRemembered);
        this.element.addEventListener('submit', this.onSubmit, true);
        this.element.addEventListener('beforeinput', this.onBeforeInput, true);
        this.element.addEventListener('click', this.onClick, true);
        this.element.addEventListener('pointerdown', this.onPointerDown, true);
        this.element.addEventListener('keydown', this.onKeyDown, true);
        this.element.addEventListener('change', this.onChange);
    }

    disconnect() {
        document.removeEventListener('turbo:morph', this.applyRemembered);
        this.element.removeEventListener('submit', this.onSubmit, true);
        this.element.removeEventListener('beforeinput', this.onBeforeInput, true);
        this.element.removeEventListener('click', this.onClick, true);
        this.element.removeEventListener('pointerdown', this.onPointerDown, true);
        this.element.removeEventListener('keydown', this.onKeyDown, true);
        this.element.removeEventListener('change', this.onChange);
    }

    applyRemembered = () => {
        if (this._remembered() && this.box) this.box.checked = true;
    };

    get box() {
        return this.element.querySelector('[data-impact-confirm]');
    }

    /** Une modification est-elle encore interdite (case présente, pas cochée) ? */
    get gated() {
        const box = this.box;

        return null !== box && !box.checked;
    }

    /** Élément d'un formulaire qui modifie le formulaire édité (hors case d'accord et zones libres). */
    _editable(el) {
        if (!(el instanceof Element) || el.matches('[data-impact-confirm]') || el.closest('[data-impact-free]')) return false;
        // aperçu (nouvel onglet) : rien n'est enregistré
        if (el.matches('[formtarget="_blank"]') || '_blank' === el.closest('form')?.target) return false;

        return null !== el.closest('form');
    }

    _stop(event) {
        event.preventDefault();
        event.stopImmediatePropagation();
        this.reveal();
    }

    onSubmit = (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.closest('[data-impact-free]') || '_blank' === form.target) return;
        if (event.submitter && (event.submitter.closest('[data-impact-free]') || '_blank' === event.submitter.formTarget)) return;
        if (this.gated) {
            this._stop(event);

            return;
        }
        if (null === this.box || form.querySelector('input[name="confirmImpact"]')) return;

        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'confirmImpact';
        input.value = '1';
        form.appendChild(input);
    };

    onBeforeInput = (event) => {
        if (this.gated && this._editable(event.target)) this._stop(event);
    };

    onClick = (event) => {
        if (!this.gated) return;
        const el = event.target instanceof Element ? event.target : null;
        if (null === el) return;
        const button = el.closest('button');
        if (el.closest('[data-impact-gate]') || (button && this._editable(button))) {
            this._stop(event);

            return;
        }
        const input = el.closest('input[type="checkbox"], input[type="radio"]') ?? (el.closest('label')?.control ?? null);
        if (input && input.matches('input[type="checkbox"], input[type="radio"]') && this._editable(input)) this._stop(event);
    };

    onPointerDown = (event) => {
        if (!this.gated || !(event.target instanceof Element)) return;
        const select = event.target.closest('select');
        if (event.target.closest('.drag-handle') || (select && this._editable(select))) this._stop(event);
    };

    onKeyDown = (event) => {
        if (!this.gated || !(event.target instanceof HTMLSelectElement) || !this._editable(event.target)) return;
        if (['Tab', 'Escape', 'Shift'].includes(event.key)) return;
        this._stop(event);
    };

    onChange = (event) => {
        if (!event.target.matches?.('[data-impact-confirm]')) return;
        this.element.querySelectorAll('[data-impact-hint]').forEach((h) => { h.hidden = event.target.checked; });
        try {
            if (event.target.checked) sessionStorage.setItem(this._key(), '1');
            else sessionStorage.removeItem(this._key());
        } catch { /* stockage indisponible */ }
    };

    /** Fait défiler jusqu'à la case d'accord et la met en évidence. */
    reveal() {
        const box = this.box;
        if (null === box) return;
        document.querySelectorAll('dialog[open]').forEach((d) => d.close());
        const zone = box.closest('label') ?? box;
        zone.scrollIntoView({ behavior: 'smooth', block: 'center' });
        box.focus({ preventScroll: true });
        this.element.querySelectorAll('[data-impact-hint]').forEach((h) => { h.hidden = false; });
        zone.classList.remove('impact-attention');
        void zone.offsetWidth; // relance l'animation à chaque tentative
        zone.classList.add('impact-attention');
    }

    _key() {
        return this.element.dataset.formKey ? `impact-ok:${this.element.dataset.formKey}` : `impact-ok:${location.pathname}`;
    }

    _remembered() {
        try { return sessionStorage.getItem(this._key()) === '1'; } catch { return false; }
    }
}
