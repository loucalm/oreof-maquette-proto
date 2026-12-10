import { Controller } from '@hotwired/stimulus';

/**
 * Case « tout l'onglet » de l'écran de synchro : coche ou décoche toutes les cases actives du groupe.
 * Les conflits restent à trancher un par un.
 */
export default class extends Controller {
    static targets = ['all', 'item'];

    toggle() {
        this.itemTargets.filter((box) => !box.disabled).forEach((box) => { box.checked = this.allTarget.checked; });
    }

    refresh() {
        const active = this.itemTargets.filter((box) => !box.disabled);
        this.allTarget.checked = active.length > 0 && active.every((box) => box.checked);
    }
}
