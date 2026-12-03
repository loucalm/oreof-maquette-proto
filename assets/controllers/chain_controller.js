import { Controller } from '@hotwired/stimulus';
import Sortable from 'sortablejs';

/**
 * Liste réordonnable par glisser-déposer (poignée `.drag-handle`) : squelette d'une formation,
 * champs d'un onglet, types d'éléments, formulaires de la colonne de l'éditeur. À chaque dépôt,
 * les clés `[data-chain-key]` sont envoyées dans leur nouvel ordre (`chain[]`), puis la page est
 * rafraîchie. Les flèches ↑/↓ posées à côté font la même chose au clavier, par un formulaire.
 *
 * Joints à l'envoi : le jeton CSRF (`csrf-value`, si la route en demande un) et l'accord d'impact
 * (« Je confirme… » coché). Tant que l'accord manque, le contrôleur `impact` bloque la poignée.
 */
export default class extends Controller {
    static values = { saveUrl: String, csrf: String };

    connect() {
        this.sortable = new Sortable(this.element, {
            handle: '.drag-handle',
            draggable: '[data-chain-key]',
            animation: 150,
            forceFallback: true,
            fallbackOnBody: true,
            ghostClass: 'sortable-ghost',
            onEnd: (event) => { if (event.oldIndex !== event.newIndex) this.save(); },
        });
    }

    disconnect() {
        this.sortable?.destroy();
        this.sortable = null;
    }

    async save() {
        const body = new URLSearchParams();
        this.element.querySelectorAll('[data-chain-key]').forEach((el) => body.append('chain[]', el.dataset.chainKey));
        if (this.csrfValue) body.append('_csrf_token', this.csrfValue);
        if (document.querySelector('[data-impact-confirm]')?.checked) body.append('confirmImpact', '1');

        try {
            await fetch(this.saveUrlValue, { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body });
        } catch (e) {
            console.error(e);
        }

        if (window.Turbo) window.Turbo.visit(window.location.href, { action: 'replace' });
        else window.location.reload();
    }
}
