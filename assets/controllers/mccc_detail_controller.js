import { Controller } from '@hotwired/stimulus';

/**
 * Détail des MCCC d'un élément du résumé « structure et maquette » : un clic sur le badge MCCC d'une ligne
 * recopie son détail (le <template> qui suit le bouton) dans la modale du résumé, puis l'ouvre.
 */
export default class extends Controller {
    static targets = ['dialog', 'title', 'body'];

    open(event) {
        const button = event.currentTarget;
        const template = button.nextElementSibling;
        if (!(template instanceof HTMLTemplateElement)) return;
        this.titleTarget.textContent = button.dataset.mcccTitle ?? '';
        this.bodyTarget.replaceChildren(template.content.cloneNode(true));
        this.dialogTarget.showModal();
    }

    close() {
        this.dialogTarget.close();
    }

    clickOutside(event) {
        if (event.target === this.dialogTarget) this.dialogTarget.close();
    }
}
